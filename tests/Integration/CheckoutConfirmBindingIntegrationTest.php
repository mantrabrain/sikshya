<?php

declare(strict_types=1);

namespace Sikshya\Tests\Integration;

use Sikshya\Constants\PostTypes;
use Sikshya\Database\Repositories\OrderRepository;
use Sikshya\Services\Settings;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * `/checkout/confirm` must tie the payment to the order being confirmed.
 *
 * Found while investigating a PayPal payment-bypass report against 1.0.24.
 * The PayPal branch captured whichever PayPal order id the request named and
 * then compared an order reference and an amount that PayPal's capture
 * response does not carry where the code looked — so the comparison never ran.
 * Paying for the cheapest course and presenting that PayPal order against an
 * expensive one enrolled the buyer in the expensive one.
 *
 * PayPal is stood in for with responses in the shape its Orders v2 capture
 * call returns by default (no top-level amount or custom_id).
 *
 * @group security
 */
final class CheckoutConfirmBindingIntegrationTest extends WP_UnitTestCase
{
    private ?WP_REST_Server $server;
    private OrderRepository $orders;
    private int $buyer = 0;
    /** @var array<string, array<string, mixed>> capture response per PayPal order id */
    private array $paypal = [];

    public function set_up(): void
    {
        parent::set_up();

        global $wp_rest_server;
        $this->server = new WP_REST_Server();
        $wp_rest_server = $this->server;
        do_action('rest_api_init', $this->server);

        $this->orders = new OrderRepository();
        $this->buyer = (int) self::factory()->user->create(['role' => 'subscriber']);
        wp_set_current_user($this->buyer);

        Settings::set('enable_paypal_payment', '1');
        Settings::set('paypal_integration_mode', 'advanced');
        Settings::set('paypal_client_id', 'client');
        Settings::set('paypal_secret', 'secret');

        $this->paypal = [];
        add_filter('pre_http_request', [$this, 'answerForPayPal'], 10, 3);
    }

    public function tear_down(): void
    {
        remove_filter('pre_http_request', [$this, 'answerForPayPal'], 10);
        global $wp_rest_server;
        $wp_rest_server = null;
        $this->server = null;
        parent::tear_down();
    }

    public function answerForPayPal($pre, $args, $url)
    {
        $url = (string) $url;
        if (strpos($url, 'paypal.com') === false) {
            return $pre;
        }
        $body = ['name' => 'RESOURCE_NOT_FOUND'];
        if (strpos($url, '/v1/oauth2/token') !== false) {
            $body = ['access_token' => 'token'];
        } elseif (preg_match('#/v2/checkout/orders/([^/]+)/capture$#', $url, $m) && isset($this->paypal[$m[1]])) {
            $body = $this->paypal[$m[1]];
        }

        return ['headers' => [], 'body' => (string) wp_json_encode($body), 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
    }

    /** @return array{0:int,1:int} order id, course id */
    private function order(float $total, string $paypal_id): array
    {
        $course = (int) self::factory()->post->create(['post_type' => PostTypes::COURSE, 'post_status' => 'publish']);
        $id = $this->orders->createOrder([
            'user_id' => $this->buyer,
            'status' => 'pending',
            'currency' => 'USD',
            'subtotal' => $total,
            'total' => $total,
            'gateway' => 'paypal',
        ]);
        $this->orders->addOrderItem($id, $course, 1, $total, $total);
        $this->orders->updateOrder($id, ['gateway_intent_id' => $paypal_id]);

        return [$id, $course];
    }

    /** What PayPal returns for a successful capture of a Sikshya-created order. */
    private function paid(string $paypal_id, int $for_order, string $value, string $capture_status = 'COMPLETED'): void
    {
        $this->paypal[$paypal_id] = [
            'id' => $paypal_id,
            'status' => 'COMPLETED',
            'purchase_units' => [[
                'reference_id' => (string) $for_order,
                'payments' => ['captures' => [[
                    'id' => 'CAP' . $paypal_id,
                    'status' => $capture_status,
                    'amount' => ['currency_code' => 'USD', 'value' => $value],
                    'custom_id' => (string) $for_order,
                    'final_capture' => true,
                ]]],
            ]],
        ];
    }

    private function confirm(int $order_id, string $paypal_id, string $gateway = 'paypal'): \WP_REST_Response
    {
        $req = new WP_REST_Request('POST', '/sikshya/v1/checkout/confirm');
        $req->set_header('Content-Type', 'application/json');
        $req->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        $req->set_body((string) wp_json_encode(['order_id' => $order_id, 'gateway' => $gateway, 'paypal_order_id' => $paypal_id]));

        return $this->server->dispatch($req);
    }

    private function status(int $order_id): string
    {
        return (string) $this->orders->findById($order_id)->status;
    }

    private function enrolledIn(int $course): bool
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}sikshya_enrollments WHERE user_id = %d AND course_id = %d",
            $this->buyer,
            $course
        )) > 0;
    }

    public function testAnHonestPayPalPaymentIsConfirmed(): void
    {
        [$order, $course] = $this->order(49.00, 'PP-HONEST');
        $this->paid('PP-HONEST', $order, '49.00');

        $res = $this->confirm($order, 'PP-HONEST');

        self::assertSame(200, $res->get_status(), (string) wp_json_encode($res->get_data()));
        self::assertSame('paid', $this->status($order));
        self::assertTrue($this->enrolledIn($course));
    }

    public function testACheapPaymentCannotConfirmAnExpensiveOrder(): void
    {
        [$cheap] = $this->order(1.00, 'PP-CHEAP');
        [$expensive, $course] = $this->order(500.00, 'PP-EXPENSIVE');
        $this->paid('PP-CHEAP', $cheap, '1.00');

        $res = $this->confirm($expensive, 'PP-CHEAP');

        self::assertSame(400, $res->get_status());
        self::assertSame('paypal_order_mismatch', $res->get_data()['code']);
        self::assertSame('pending', $this->status($expensive));
        self::assertFalse($this->enrolledIn($course));
    }

    public function testTheRightReferenceWithTheWrongAmountIsRefused(): void
    {
        [$order, $course] = $this->order(500.00, 'PP-SHORT');
        $this->paid('PP-SHORT', $order, '1.00');

        $res = $this->confirm($order, 'PP-SHORT');

        self::assertSame(400, $res->get_status());
        self::assertSame('amount_mismatch', $res->get_data()['code']);
        self::assertFalse($this->enrolledIn($course));
    }

    public function testACaptureThatHasNotSettledIsNotAPayment(): void
    {
        [$order, $course] = $this->order(49.00, 'PP-PENDING');
        $this->paid('PP-PENDING', $order, '49.00', 'PENDING');

        $res = $this->confirm($order, 'PP-PENDING');

        self::assertSame(400, $res->get_status());
        self::assertSame('payment_pending', $res->get_data()['code']);
        self::assertSame('pending', $this->status($order));
        self::assertFalse($this->enrolledIn($course));
    }

    public function testAResponseWithNoAmountIsRefusedNotWavedThrough(): void
    {
        [$order, $course] = $this->order(49.00, 'PP-BARE');
        $this->paypal['PP-BARE'] = ['id' => 'PP-BARE', 'status' => 'COMPLETED', 'purchase_units' => [['reference_id' => (string) $order]]];

        $res = $this->confirm($order, 'PP-BARE');

        self::assertSame(400, $res->get_status());
        self::assertFalse($this->enrolledIn($course));
    }

    public function testTheRequestCannotChooseADifferentGatewayForTheOrder(): void
    {
        [$order, $course] = $this->order(49.00, 'PP-X');

        $res = $this->confirm($order, 'PP-X', 'mollie');

        self::assertSame(400, $res->get_status());
        self::assertSame('bad_gateway', $res->get_data()['code']);
        self::assertFalse($this->enrolledIn($course));
    }
}
