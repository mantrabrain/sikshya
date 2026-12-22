<?php

declare(strict_types=1);

namespace Sikshya\Tests\Integration;

use Sikshya\Constants\PostTypes;
use Sikshya\Frontend\Site\QuizTemplateData;
use Sikshya\Services\QuizServedQuestions;
use Sikshya\Shortcodes\AuthShortcodes;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Three reports received against 1.0.23, each reproduced before it was fixed.
 *
 * 1. `GET /sikshya/v1/courses/{id}` returned unpublished courses to anyone.
 * 2. The registration paths created accounts with "Anyone can register" off.
 * 3. `POST /sikshya/v1/me/quiz-submit` graded only the questions the request
 *    named, so one correct answer scored 100%.
 *
 * @group security
 */
final class SecurityReports1023IntegrationTest extends WP_UnitTestCase
{
    private ?WP_REST_Server $server;

    public function set_up(): void
    {
        parent::set_up();

        global $wp_rest_server;
        $this->server = new WP_REST_Server();
        $wp_rest_server = $this->server;
        do_action('rest_api_init', $this->server);
    }

    public function tear_down(): void
    {
        global $wp_rest_server;
        $wp_rest_server = null;
        $this->server = null;
        remove_all_filters('sikshya_quiz_template_data');
        remove_all_filters('sikshya_quiz_allowed_qids');
        remove_all_filters('sikshya_quiz_require_client_question_ids');
        remove_all_filters('sikshya_registration_open');
        parent::tear_down();
    }

    // ------------------------------------------------------------------
    // 1. Unpublished courses
    // ------------------------------------------------------------------

    private function course(string $status, int $author = 0): int
    {
        return (int) self::factory()->post->create([
            'post_type' => PostTypes::COURSE,
            'post_status' => $status,
            'post_title' => 'Unannounced course ' . $status,
            'post_content' => 'Body that is not public yet.',
            'post_author' => $author,
            // Without a date ahead of now, core publishes a `future` post on insert.
            'post_date' => $status === 'future' ? gmdate('Y-m-d H:i:s', time() + WEEK_IN_SECONDS) : '',
        ]);
    }

    private function getCourse(int $id): \WP_REST_Response
    {
        return $this->server->dispatch(new WP_REST_Request('GET', '/sikshya/v1/courses/' . $id));
    }

    /**
     * @dataProvider hiddenStatuses
     */
    public function testAnonymousCannotReadAnUnpublishedCourse(string $status): void
    {
        $id = $this->course($status);
        if ($status === 'trash') {
            $id = $this->course('publish');
            wp_trash_post($id);
        }
        wp_set_current_user(0);

        $res = $this->getCourse($id);

        self::assertSame(404, $res->get_status(), "A {$status} course must look like a missing one.");
        self::assertStringNotContainsString('Unannounced', (string) wp_json_encode($res->get_data()));
        self::assertStringNotContainsString('not public yet', (string) wp_json_encode($res->get_data()));
    }

    public function hiddenStatuses(): array
    {
        return [['draft'], ['pending'], ['private'], ['future'], ['trash']];
    }

    public function testHiddenCourseAnswersExactlyLikeAMissingId(): void
    {
        wp_set_current_user(0);
        $hidden = $this->getCourse($this->course('draft'));
        $missing = $this->getCourse(99999999);

        self::assertSame($missing->get_status(), $hidden->get_status());
        self::assertSame($missing->get_data(), $hidden->get_data());
    }

    public function testAnonymousStillReadsAPublishedCourse(): void
    {
        $id = $this->course('publish');
        wp_set_current_user(0);

        $res = $this->getCourse($id);

        self::assertSame(200, $res->get_status());
        self::assertSame($id, $res->get_data()['id']);
        self::assertSame('Body that is not public yet.', $res->get_data()['content']);
    }

    public function testALoggedInLearnerCannotReadADraftEither(): void
    {
        $id = $this->course('draft');
        wp_set_current_user((int) self::factory()->user->create(['role' => 'subscriber']));

        self::assertSame(404, $this->getCourse($id)->get_status());
    }

    public function testAdministratorAndOwningInstructorStillSeeADraft(): void
    {
        $instructor = (int) self::factory()->user->create(['role' => 'sikshya_instructor']);
        $other = (int) self::factory()->user->create(['role' => 'sikshya_instructor']);
        $id = $this->course('draft', $instructor);

        wp_set_current_user((int) self::factory()->user->create(['role' => 'administrator']));
        self::assertSame(200, $this->getCourse($id)->get_status());

        wp_set_current_user($instructor);
        self::assertSame(200, $this->getCourse($id)->get_status(), 'The owner must keep access to their own draft.');

        wp_set_current_user($other);
        self::assertSame(404, $this->getCourse($id)->get_status(), 'Another instructor is not the owner.');
    }

    public function testPasswordProtectedCourseKeepsItsBodyPrivate(): void
    {
        $id = $this->course('publish');
        wp_update_post(['ID' => $id, 'post_password' => 'secret']);
        wp_set_current_user(0);

        $res = $this->getCourse($id);

        self::assertSame(200, $res->get_status());
        self::assertSame('', $res->get_data()['content']);
    }

    public function testUpdateStillReturnsTheCourseForStaff(): void
    {
        $id = $this->course('draft');
        wp_set_current_user((int) self::factory()->user->create(['role' => 'administrator']));

        $req = new WP_REST_Request('PUT', '/sikshya/v1/courses/' . $id);
        $req->set_header('Content-Type', 'application/json');
        $req->set_body((string) wp_json_encode(['title' => 'Renamed', 'content' => 'x']));
        $res = $this->server->dispatch($req);

        self::assertSame(200, $res->get_status());
        self::assertSame('Renamed', $res->get_data()['title']);
    }

    // ------------------------------------------------------------------
    // 2. Registration switch
    // ------------------------------------------------------------------

    private function restRegister(string $email): \WP_REST_Response
    {
        $req = new WP_REST_Request('POST', '/sikshya/v1/auth/web-register');
        $req->set_header('Content-Type', 'application/json');
        $req->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        $req->set_body((string) wp_json_encode(['email' => $email, 'password' => 'Str0ng-pass-phrase!', 'display_name' => 'N']));

        return $this->server->dispatch($req);
    }

    public function testRestRegistrationIsRefusedWhenRegistrationIsOff(): void
    {
        update_option('users_can_register', 0);
        wp_set_current_user(0);

        $res = $this->restRegister('closed-rest@example.com');

        self::assertSame(403, $res->get_status());
        self::assertSame('registration_closed', $res->get_data()['code']);
        self::assertFalse(email_exists('closed-rest@example.com'), 'No account may be created.');
    }

    public function testRestRegistrationWorksWhenRegistrationIsOn(): void
    {
        update_option('users_can_register', 1);
        wp_set_current_user(0);

        $res = $this->restRegister('open-rest@example.com');

        self::assertSame(200, $res->get_status(), (string) wp_json_encode($res->get_data()));
        self::assertNotFalse(email_exists('open-rest@example.com'));
    }

    public function testFormRegistrationIsRefusedWhenRegistrationIsOff(): void
    {
        update_option('users_can_register', 0);

        // Both the admin-post and the AJAX handler create the account here.
        $create = new \ReflectionMethod(AuthShortcodes::class, 'createRegisteredUser');
        $create->setAccessible(true);
        $result = $create->invoke(null, 'closed-form@example.com', 'Str0ng-pass-phrase!', 'N', 'student');

        self::assertWPError($result);
        self::assertSame('registration_closed', $result->get_error_code());
        self::assertFalse(email_exists('closed-form@example.com'));

        update_option('users_can_register', 1);
        $result = $create->invoke(null, 'open-form@example.com', 'Str0ng-pass-phrase!', 'N', 'student');
        self::assertIsInt($result);
        self::assertNotFalse(email_exists('open-form@example.com'));
    }

    public function testEveryFormHandlerGoesThroughTheGuardedCreator(): void
    {
        // The guard above protects the form only if nothing else in the class
        // creates users. Pin that structurally.
        $src = (string) file_get_contents((new \ReflectionClass(AuthShortcodes::class))->getFileName());

        self::assertSame(1, substr_count($src, 'wp_create_user('));
        self::assertSame(0, substr_count($src, 'wp_insert_user('));
        self::assertSame(2, substr_count($src, 'self::createRegisteredUser('));
    }

    public function testRegistrationFormIsNotOfferedWhenClosed(): void
    {
        wp_set_current_user(0);

        update_option('users_can_register', 0);
        $closed = AuthShortcodes::renderRegistration([]);
        self::assertStringNotContainsString('<form', $closed);
        self::assertStringContainsString('closed', $closed);

        update_option('users_can_register', 1);
        self::assertStringContainsString('<form', AuthShortcodes::renderRegistration([]));
    }

    public function testASiteCanOptBackInWithTheFilter(): void
    {
        update_option('users_can_register', 0);
        add_filter('sikshya_registration_open', '__return_true');
        wp_set_current_user(0);

        self::assertSame(200, $this->restRegister('filter-open@example.com')->get_status());
    }

    // ------------------------------------------------------------------
    // 3. Quiz graded on a client-chosen subset
    // ------------------------------------------------------------------

    /** @return array{0:int,1:int[],2:int} quiz id, question ids, learner id */
    private function quizWithQuestions(int $count): array
    {
        $course = (int) self::factory()->post->create(['post_type' => PostTypes::COURSE, 'post_status' => 'publish']);
        $user = (int) self::factory()->user->create(['role' => 'subscriber']);

        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'sikshya_enrollments', [
            'user_id' => $user,
            'course_id' => $course,
            'status' => 'enrolled',
            'enrolled_date' => current_time('mysql'),
        ]);

        $quiz = (int) self::factory()->post->create(['post_type' => PostTypes::QUIZ, 'post_status' => 'publish']);
        update_post_meta($quiz, '_sikshya_quiz_course', $course);
        update_post_meta($quiz, '_sikshya_quiz_attempts_allowed', 50);
        update_post_meta($quiz, '_sikshya_quiz_passing_score', 70);

        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $ids[] = $this->question();
        }
        update_post_meta($quiz, '_sikshya_quiz_questions', $ids);

        wp_set_current_user($user);

        return [$quiz, $ids, $user];
    }

    private function question(): int
    {
        $q = (int) self::factory()->post->create(['post_type' => PostTypes::QUESTION, 'post_status' => 'publish']);
        update_post_meta($q, '_sikshya_question_type', 'true_false');
        update_post_meta($q, '_sikshya_question_points', 1);
        update_post_meta($q, '_sikshya_question_correct_answer', 'true');

        return $q;
    }

    private function submit(array $body): \WP_REST_Response
    {
        $req = new WP_REST_Request('POST', '/sikshya/v1/me/quiz-submit');
        $req->set_header('Content-Type', 'application/json');
        $req->set_body((string) wp_json_encode($body));

        return $this->server->dispatch($req);
    }

    private function allTrue(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $out[(string) $id] = 'true';
        }

        return $out;
    }

    public function testTheReportedRequestNoLongerPasses(): void
    {
        [$quiz, $ids] = $this->quizWithQuestions(10);

        // Verbatim shape from the report: one id, one correct answer.
        $res = $this->submit([
            'quiz_id' => $quiz,
            'question_ids' => [$ids[0]],
            'answers' => [(string) $ids[0] => 'true'],
        ]);

        self::assertSame(400, $res->get_status());
        self::assertSame('invalid_questions', $res->get_data()['code']);

        global $wpdb;
        self::assertSame(
            0,
            (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}sikshya_quiz_attempts WHERE quiz_id = %d", $quiz)),
            'A refused submission must not record an attempt, passed or otherwise.'
        );
    }

    public function testOneCorrectAnswerOutOfTenScoresTenPercent(): void
    {
        [$quiz, $ids] = $this->quizWithQuestions(10);

        // The same single answer, without the narrowing list.
        $res = $this->submit(['quiz_id' => $quiz, 'answers' => [(string) $ids[0] => 'true']]);

        self::assertSame(200, $res->get_status());
        self::assertEqualsWithDelta(10.0, (float) $res->get_data()['data']['score_percent'], 0.01);
        self::assertFalse($res->get_data()['data']['passed']);
    }

    public function testAnHonestFullSubmissionStillPasses(): void
    {
        [$quiz, $ids] = $this->quizWithQuestions(10);
        $shuffled = array_reverse($ids);

        $res = $this->submit(['quiz_id' => $quiz, 'question_ids' => $shuffled, 'answers' => $this->allTrue($ids)]);

        self::assertSame(200, $res->get_status(), (string) wp_json_encode($res->get_data()));
        self::assertEqualsWithDelta(100.0, (float) $res->get_data()['data']['score_percent'], 0.01);
        self::assertTrue($res->get_data()['data']['passed']);
        self::assertCount(10, (array) $res->get_data()['data']['per_question_results']);
    }

    public function testADeletedQuestionDoesNotCountAgainstTheLearner(): void
    {
        [$quiz, $ids] = $this->quizWithQuestions(4);
        wp_delete_post($ids[3], true);
        $remaining = array_slice($ids, 0, 3);

        $res = $this->submit(['quiz_id' => $quiz, 'question_ids' => $remaining, 'answers' => $this->allTrue($remaining)]);

        self::assertSame(200, $res->get_status());
        self::assertEqualsWithDelta(100.0, (float) $res->get_data()['data']['score_percent'], 0.01);
    }

    /**
     * Stand-in for an add-on that draws $draw questions from a pool, the way
     * Sikshya Pro's question bank does: it replaces the rendered questions,
     * vouches for the whole pool, and marks the quiz as a draw.
     *
     * @param int[] $pool
     * @param int[] $draw
     */
    private function actAsDrawAddon(array $pool, array &$draw): void
    {
        add_filter('sikshya_quiz_template_data', static function ($vm) use (&$draw) {
            $vm['questions'] = array_map(static fn (int $id): array => ['id' => $id, 'type' => 'true_false'], $draw);

            return $vm;
        }, 30);
        add_filter('sikshya_quiz_allowed_qids', static fn () => $pool);
        add_filter('sikshya_quiz_require_client_question_ids', '__return_true');
    }

    public function testADrawIsGradedOnTheServedSetNotTheClaimedOne(): void
    {
        [$quiz, , $user] = $this->quizWithQuestions(2);
        $pool = [];
        for ($i = 0; $i < 8; $i++) {
            $pool[] = $this->question();
        }
        $draw = array_slice($pool, 0, 5);
        $this->actAsDrawAddon($pool, $draw);

        // Render the quiz page: this is when the draw is made and recorded.
        QuizTemplateData::legacyArrayForPost(get_post($quiz));
        self::assertSame($draw, QuizServedQuestions::recall($user, $quiz));

        // One pool question, answered correctly: refused.
        $res = $this->submit(['quiz_id' => $quiz, 'question_ids' => [$draw[0]], 'answers' => [(string) $draw[0] => 'true']]);
        self::assertSame(400, $res->get_status());

        // Five easy picks from the pool that are not the five served: refused.
        $picked = array_merge(array_slice($draw, 0, 2), array_slice($pool, 5, 3));
        $res = $this->submit(['quiz_id' => $quiz, 'question_ids' => $picked, 'answers' => $this->allTrue($picked)]);
        self::assertSame(400, $res->get_status());

        // The served five, two answered: 40%, not 100%.
        $res = $this->submit(['quiz_id' => $quiz, 'question_ids' => $draw, 'answers' => $this->allTrue(array_slice($draw, 0, 2))]);
        self::assertSame(200, $res->get_status(), (string) wp_json_encode($res->get_data()));
        self::assertEqualsWithDelta(40.0, (float) $res->get_data()['data']['score_percent'], 0.01);

        // The served five, all answered: passes.
        $res = $this->submit(['quiz_id' => $quiz, 'question_ids' => $draw, 'answers' => $this->allTrue($draw)]);
        self::assertSame(200, $res->get_status());
        self::assertTrue($res->get_data()['data']['passed']);
    }

    public function testADrawWithNothingOnRecordIsRefused(): void
    {
        [$quiz] = $this->quizWithQuestions(2);
        $pool = [$this->question(), $this->question(), $this->question()];
        $draw = $pool;
        $this->actAsDrawAddon($pool, $draw);

        // No render happened, so the only source for the set is the request.
        $res = $this->submit(['quiz_id' => $quiz, 'question_ids' => [$pool[0]], 'answers' => [(string) $pool[0] => 'true']]);

        self::assertSame(400, $res->get_status());
        self::assertSame('invalid_questions', $res->get_data()['code']);
    }

    public function testASecondRenderReplacesTheDrawAndTheOldTabIsToldToReload(): void
    {
        [$quiz, , $user] = $this->quizWithQuestions(2);
        $pool = [];
        for ($i = 0; $i < 6; $i++) {
            $pool[] = $this->question();
        }
        $draw = array_slice($pool, 0, 3);
        $this->actAsDrawAddon($pool, $draw);
        QuizTemplateData::legacyArrayForPost(get_post($quiz));
        $first = $draw;

        $draw = array_slice($pool, 3, 3);
        QuizTemplateData::legacyArrayForPost(get_post($quiz));
        self::assertSame($draw, QuizServedQuestions::recall($user, $quiz));

        $res = $this->submit(['quiz_id' => $quiz, 'question_ids' => $first, 'answers' => $this->allTrue($first)]);
        self::assertSame(400, $res->get_status(), 'The first tab shows a draw that is no longer the one on record.');
    }

    public function testAnOrdinaryQuizStoresNothingPerLearner(): void
    {
        [$quiz, , $user] = $this->quizWithQuestions(3);

        QuizTemplateData::legacyArrayForPost(get_post($quiz));

        self::assertNull(QuizServedQuestions::recall($user, $quiz));
        self::assertFalse(metadata_exists('user', $user, '_sikshya_quiz_served_' . $quiz));
    }

    public function testAQuestionPulledFromThePoolAfterRenderForcesAFreshDraw(): void
    {
        [$quiz] = $this->quizWithQuestions(2);
        $pool = [$this->question(), $this->question(), $this->question()];
        $draw = $pool;
        $this->actAsDrawAddon($pool, $draw);
        QuizTemplateData::legacyArrayForPost(get_post($quiz));

        remove_all_filters('sikshya_quiz_allowed_qids');
        add_filter('sikshya_quiz_allowed_qids', static fn () => [$pool[0], $pool[1]]);

        $res = $this->submit(['quiz_id' => $quiz, 'question_ids' => $draw, 'answers' => $this->allTrue($draw)]);
        self::assertSame(400, $res->get_status());
    }
}
