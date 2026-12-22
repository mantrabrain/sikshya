<?php

declare(strict_types=1);

namespace Sikshya\Services;

use Sikshya\Constants\PostTypes;

/**
 * Decides which questions a quiz submission is graded on.
 *
 * Until 1.0.24 the answer came from the request: the learner's browser sent
 * `question_ids`, the server checked that each id belonged to the quiz, and
 * then graded only those. Belonging is not the same as being the whole quiz. A
 * request naming one question and answering it correctly scored 100% and
 * passed, whatever the quiz contained. Reported against 1.0.23.
 *
 * The list exists for a real reason. An add-on may show each learner a random
 * draw from a larger pool, and the draw is made while the page is rendered, so
 * at submit time the server had no record of it and asked the browser. The fix
 * is to stop asking: the set that was rendered is remembered here, on the
 * server, and that set is what gets graded.
 *
 * - A quiz that shows its saved question list is graded on that whole list.
 *   Nothing is stored for it; the list is already the record.
 * - A quiz that shows anything else (a draw) is graded on the set last rendered
 *   for that learner, which is stored in their user meta until the next render
 *   replaces it.
 *
 * `question_ids` from the client is now only a consistency check. If it is
 * sent and does not name exactly the set the server is about to grade, the
 * learner is looking at a different quiz from the one on record (a second tab,
 * or the quiz was edited mid-attempt) and the submission is refused with a
 * "reload" message rather than graded against questions they never saw. It can
 * no longer shrink the set.
 */
final class QuizServedQuestions
{
    private const META_PREFIX = '_sikshya_quiz_served_';

    /**
     * The quiz's saved questions that still exist, in saved order. This mirrors
     * what the quiz template renders: an id whose post is gone is skipped there
     * too, so it must not count towards the total here.
     *
     * @return int[]
     */
    public static function canonicalIds(int $quiz_id): array
    {
        $ids = self::normalize(get_post_meta($quiz_id, '_sikshya_quiz_questions', true));
        if ($ids === []) {
            return [];
        }

        _prime_post_caches($ids, false, false);

        return array_values(
            array_filter(
                $ids,
                static function (int $id): bool {
                    $post = get_post($id);

                    return $post instanceof \WP_Post && $post->post_type === PostTypes::QUESTION;
                }
            )
        );
    }

    /**
     * Whether an add-on draws this quiz's questions per learner.
     */
    public static function isDrawQuiz(int $quiz_id): bool
    {
        return (bool) apply_filters('sikshya_quiz_require_client_question_ids', false, $quiz_id);
    }

    /**
     * Record the set of questions just rendered for a learner.
     *
     * @param mixed $rendered_ids Ids in the rendered view-model.
     */
    public static function remember(int $user_id, int $quiz_id, $rendered_ids): void
    {
        if ($user_id <= 0 || $quiz_id <= 0) {
            return;
        }

        $ids = self::normalize($rendered_ids);
        $key = self::META_PREFIX . $quiz_id;

        $is_plain = $ids === []
            || (!self::isDrawQuiz($quiz_id) && self::sameSet($ids, self::canonicalIds($quiz_id)));

        if ($is_plain) {
            // The saved list is the record. Clear anything left from a time
            // this quiz was a draw, and write nothing for the common case.
            if (metadata_exists('user', $user_id, $key)) {
                delete_user_meta($user_id, $key);
            }

            return;
        }

        update_user_meta($user_id, $key, $ids);
    }

    /**
     * @return int[]|null Null when nothing is on record.
     */
    public static function recall(int $user_id, int $quiz_id): ?array
    {
        if ($user_id <= 0 || $quiz_id <= 0) {
            return null;
        }

        $ids = self::normalize(get_user_meta($user_id, self::META_PREFIX . $quiz_id, true));

        return $ids === [] ? null : $ids;
    }

    /**
     * The exact set to grade.
     *
     * @param mixed $raw_client `question_ids` from the request body, if any.
     * @return int[]|null An empty array when the quiz has no questions; null
     *                    when the submission must be refused and the page
     *                    reloaded.
     */
    public static function resolve(int $quiz_id, int $user_id, $raw_client): ?array
    {
        $client = self::normalize($raw_client);
        $served = self::recall($user_id, $quiz_id);

        if ($served !== null) {
            // The recorded draw must still be drawable: every question still in
            // the pool the add-on vouches for. A question pulled from the pool
            // after the page was rendered means a fresh draw, not a silent
            // regrade.
            $meta_ids = self::normalize(get_post_meta($quiz_id, '_sikshya_quiz_questions', true));
            $allowed = apply_filters('sikshya_quiz_allowed_qids', $meta_ids, $quiz_id);
            $allowed = self::normalize($allowed);
            if ($allowed === []) {
                $allowed = $meta_ids;
            }
            if (array_diff($served, $allowed) !== []) {
                return null;
            }

            $expected = $served;
        } elseif (self::isDrawQuiz($quiz_id)) {
            // A draw with nothing on record cannot be graded honestly: the only
            // other source for "which questions" is the request.
            return null;
        } else {
            $expected = self::canonicalIds($quiz_id);
        }

        if ($client !== [] && !self::sameSet($client, $expected)) {
            return null;
        }

        return $expected;
    }

    /**
     * @param mixed $raw
     * @return int[] Positive, unique, order preserved.
     */
    private static function normalize($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $value) {
            if (!is_scalar($value)) {
                continue;
            }
            $id = absint($value);
            if ($id > 0) {
                $out[$id] = $id;
            }
        }

        return array_values($out);
    }

    /**
     * @param int[] $a
     * @param int[] $b
     */
    private static function sameSet(array $a, array $b): bool
    {
        sort($a);
        sort($b);

        return $a === $b;
    }
}
