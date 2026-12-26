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
 * A PayPal IPN must be about money paid to this site.
 *
 * Found while investigating a PayPal payment-bypass report against 1.0.24:
 * the IPN handler asked PayPal "did you send this?"
 * and, on VERIFIED, marked the order paid. It never asked who was paid. A
 * buyer could pay their own second PayPal account, point `notify_url` at the
 * shop and put a shop order id in `custom`; PayPal delivered and verified a
 * genuine notification, and the shop enrolled the buyer for a payment the
 * seller never received.
 *
 * PayPal's side is stood in for by answering the verification call VERIFIED,
 * which is exactly what it answers for the attacker's genuine message.
 *
 * @group security
 */
final class PayPalIpnReceiverIntegrationTest extends WP_UnitTestCase
{
    private const SELLER = 'seller@example.com';

    private ?WP_REST_Server $server;
    private OrderRepository $orders;
    private int $course = 0;
    private int $buyer = 0;
    private string $paypalAnswer = 'VERIFIED';
    private int $verifyCalls = 0;

    public function set_up(): void
    {
        parent::set_up();

        global $wp_rest_server;
        $this->server = new WP_REST_Server();
        $wp_rest_server = $this->server;
        do_action('rest_api_init', $this->server);

        // The plugin does not register this class's routes at present (see the
        // note in the 1.0.25 changelog), so the handler is unreachable on a
        // live site. It is wired up here so that it is correct before anyone
        // switches it back on.
        (new \Sikshya\Api\WebhooksRestRoutes(\Sikshya\Core\Plugin::getInstance()))->register();

        $this->orders = new OrderRepository();
        $this->course = (int) self::factory()->post->create(['post_type' => PostTypes::COURSE, 'post_status' => 'publish']);
        $this->buyer = (int) self::factory()->user->create(['role' => 'subscriber']);

        Settings::set('enable_paypal_payment', '1');
        Settings::set('paypal_integration_mode', 'simple');
        Settings::set('paypal_email', self::SELLER);

        $this->paypalAnswer = 'VERIFIED';
        $this->verifyCalls = 0;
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

    /** @return array<string, mixed>|false */
    public function answerForPayPal($pre, $args, $url)
    {
        if (strpos((string) $url, 'paypal.com/cgi-bin/webscr') === false) {
            return $pre;
        }
        $this->verifyCalls++;

        return ['headers' => [], 'body' => $this->paypalAnswer, 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
    }

    private function order(string $status = 'on-hold', ?string $intent = null, float $total = 49.00): int
    {
        $id = $this->orders->createOrder([
            'user_id' => $this->buyer,
            'status' => $status,
            'currency' => 'USD',
            'subtotal' => $total,
            'total' => $total,
            'gateway' => 'paypal',
        ]);
        $this->orders->addOrderItem($id, $this->course, 1, $total, $total);
        $this->orders->updateOrder($id, ['gateway_intent_id' => $intent ?? ('paypal-std-' . $id)]);

        return $id;
    }

    /** @param array<string, string> $overrides */
    private function ipn(int $order_id, array $overrides = []): \WP_REST_Response
    {
        $body = array_merge([
            'payment_status' => 'Completed',
            'txn_id' => 'TXN' . wp_rand(),
            'receiver_email' => self::SELLER,
            'business' => self::SELLER,
            'mc_gross' => '49.00',
            'mc_currency' => 'USD',
            'custom' => (string) wp_json_encode(['order_id' => $order_id]),
            'item_number' => (string) $order_id,
        ], $overrides);
        $body = array_filter($body, static fn ($v) => $v !== null);

        $req = new WP_REST_Request('POST', '/sikshya/v1/webhooks/paypal-ipn');
        $req->set_header('Content-Type', 'application/x-www-form-urlencoded');
        $req->set_body_params($body);

        return $this->server->dispatch($req);
    }

    private function status(int $order_id): string
    {
        return (string) $this->orders->findById($order_id)->status;
    }

    private function enrolled(): bool
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}sikshya_enrollments WHERE user_id = %d AND course_id = %d",
            $this->buyer,
            $this->course
        )) > 0;
    }

    public function testAPaymentToTheSellerCompletesTheOrder(): void
    {
        $id = $this->order();

        $res = $this->ipn($id);

        self::assertSame(200, $res->get_status(), (string) wp_json_encode($res->get_data()));
        self::assertSame(1, $this->verifyCalls);
        self::assertSame('paid', $this->status($id));
        self::assertTrue($this->enrolled());
    }

    public function testTheReportedBypassAPaymentToSomeoneElseDoesNothing(): void
    {
        $id = $this->order();

        // Genuine, PayPal-verified, right amount, right order — wrong recipient.
        $res = $this->ipn($id, ['receiver_email' => 'attacker-second@example.net', 'business' => 'attacker-second@example.net']);

        self::assertSame(200, $res->get_status(), 'Acknowledged so PayPal does not retry.');
        self::assertSame('on-hold', $this->status($id), 'The order must not be marked paid.');
        self::assertFalse($this->enrolled(), 'The buyer must not be enrolled.');
    }

    public function testAMessageThatNamesNoRecipientDoesNothing(): void
    {
        $id = $this->order();

        $this->ipn($id, ['receiver_email' => null, 'business' => null]);

        self::assertSame('on-hold', $this->status($id));
        self::assertFalse($this->enrolled());
    }

    public function testASecondaryAddressOrDifferentCaseStillCounts(): void
    {
        // The seller configured a secondary address: PayPal reports it in
        // `business` and the account's primary address in `receiver_email`.
        $id = $this->order();

        $this->ipn($id, ['receiver_email' => 'primary@example.com', 'business' => 'Seller@Example.com']);

        self::assertSame('paid', $this->status($id));
    }

    public function testNoIpnIsHonouredWhenPayPalIsOffOrHasNoAddress(): void
    {
        $id = $this->order();

        Settings::set('paypal_email', '');
        $this->ipn($id, ['receiver_email' => '', 'business' => '']);
        self::assertSame('on-hold', $this->status($id), 'An empty setting must not match an empty field.');

        Settings::set('paypal_email', self::SELLER);
        Settings::set('enable_paypal_payment', '0');
        $this->ipn($id);
        self::assertSame('on-hold', $this->status($id));
    }

    public function testAnOrderFromTheRestFlowCannotBeCompletedByAnIpn(): void
    {
        $id = $this->order('pending', '5O190127TN364715T');

        $this->ipn($id);

        self::assertSame('pending', $this->status($id));
        self::assertFalse($this->enrolled());
    }

    public function testAmountAndCurrencyAreRequired(): void
    {
        $id = $this->order();

        self::assertSame(400, $this->ipn($id, ['mc_gross' => null])->get_status());
        self::assertSame(400, $this->ipn($id, ['mc_currency' => null])->get_status());
        self::assertSame(400, $this->ipn($id, ['mc_gross' => '0.01'])->get_status());
        self::assertSame(400, $this->ipn($id, ['mc_currency' => 'INR'])->get_status());

        self::assertSame('on-hold', $this->status($id));
        self::assertFalse($this->enrolled());
    }

    public function testAnUnverifiedMessageIsRejected(): void
    {
        $id = $this->order();
        $this->paypalAnswer = 'INVALID';

        self::assertSame(400, $this->ipn($id)->get_status());
        self::assertSame('on-hold', $this->status($id));
    }

    public function testARefundedOrderIsNotReopened(): void
    {
        $id = $this->order('refunded');

        $this->ipn($id);

        self::assertSame('refunded', $this->status($id));
        self::assertFalse($this->enrolled());
    }

    public function testSomeoneElsesRefundCannotCancelAPaidOrder(): void
    {
        $id = $this->order();
        $this->ipn($id);
        self::assertSame('paid', $this->status($id));

        // The same trick in reverse: a refund between two outside accounts.
        $this->ipn($id, [
            'payment_status' => 'Refunded',
            'mc_gross' => '-49.00',
            'receiver_email' => 'attacker-second@example.net',
            'business' => 'attacker-second@example.net',
        ]);
        self::assertSame('paid', $this->status($id));
        self::assertTrue($this->enrolled());

        // The seller's own refund still goes through.
        $this->ipn($id, ['payment_status' => 'Refunded', 'mc_gross' => '-49.00']);
        self::assertSame('refunded', $this->status($id));
    }
}
