<?php

declare(strict_types=1);

namespace Sikshya\Tests\Integration;

use Sikshya\Commerce\CheckoutService;
use Sikshya\Commerce\PaymentGatewayRegistry;
use WP_UnitTestCase;

/**
 * What the gateway registry advertises has to match what checkout enforces.
 *
 * These two drifted and nobody noticed for releases. `CheckoutService` had its
 * licence gate on Stripe deliberately removed — the docblock on
 * `isStripeEnabled()` records why: gating the ability to get paid was the
 * biggest barrier to adoption — but `PaymentGatewayRegistry` went on reporting
 * `tier => 'pro'` for Stripe.
 *
 * That is not a cosmetic mismatch. The registry's tier is what
 * `clientPayload()` turns into `locked` for the admin payment settings, and
 * what `CheckoutTemplateData` turns into `locked` at checkout, so a free site
 * was told it needed a paid plan for a gateway the plugin ships and the server
 * already honours. The bug was invisible because each half was correct on its
 * own terms.
 *
 * The rule these pin: a gateway whose `is…Enabled()` has no licence check is
 * free, and one that checks `TierCapabilities::isActive()` is pro. The registry
 * must say the same.
 *
 * @group commerce
 */
final class GatewayTierConsistencyTest extends WP_UnitTestCase
{
    /**
     * Gateway id => the CheckoutService method that decides availability.
     *
     * Listed explicitly rather than derived, so adding a gateway without
     * deciding its tier makes this test fail rather than silently pass.
     *
     * @return array<string, string>
     */
    private static function methodFor(): array
    {
        return [
            'offline' => 'isOfflinePaymentEnabled',
            'paypal' => 'isPayPalEnabled',
            'stripe' => 'isStripeEnabled',
            'bank_transfer' => 'isBankTransferEnabled',
            'mollie' => 'isMollieEnabled',
            'paystack' => 'isPaystackEnabled',
            'razorpay' => 'isRazorpayEnabled',
        ];
    }

    /**
     * @return array<string, string> Gateway id => declared tier.
     */
    private static function declaredTiers(): array
    {
        $tiers = [];
        foreach (PaymentGatewayRegistry::all() as $gateway) {
            $id = (string) ($gateway['id'] ?? '');
            if ($id !== '') {
                $tiers[$id] = (string) ($gateway['tier'] ?? 'free');
            }
        }

        return $tiers;
    }

    /**
     * Whether the method body consults the licence.
     *
     * Reading the source is deliberate: calling the method would only tell us
     * what it answers for this site's licence state, and the question here is
     * whether a gate exists at all.
     */
    private static function isLicenceGated(string $method): bool
    {
        $reflection = new \ReflectionMethod(CheckoutService::class, $method);
        $file = (string) $reflection->getFileName();
        $lines = file($file, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return false;
        }

        $body = implode("\n", array_slice(
            $lines,
            $reflection->getStartLine() - 1,
            $reflection->getEndLine() - $reflection->getStartLine() + 1
        ));

        return strpos($body, 'TierCapabilities::isActive()') !== false;
    }

    public function test_every_listed_gateway_has_a_checkout_method(): void
    {
        $declared = self::declaredTiers();
        $methods = self::methodFor();

        foreach (array_keys($declared) as $id) {
            // Square and Authorize.Net are registered for the settings UI but
            // are driven from Pro, so they have no CheckoutService method here.
            if (!isset($methods[$id])) {
                continue;
            }

            $this->assertTrue(
                method_exists(CheckoutService::class, $methods[$id]),
                sprintf('Gateway "%s" maps to missing method %s().', $id, $methods[$id])
            );
        }

        $this->assertNotEmpty($declared, 'The gateway registry returned nothing.');
    }

    /**
     * The regression this file exists for.
     */
    public function test_registry_tier_matches_whether_checkout_gates_on_the_licence(): void
    {
        $declared = self::declaredTiers();

        foreach (self::methodFor() as $id => $method) {
            $this->assertArrayHasKey($id, $declared, sprintf('Gateway "%s" is not in the registry.', $id));

            $gated = self::isLicenceGated($method);
            $expected = $gated ? 'pro' : 'free';

            $this->assertSame(
                $expected,
                $declared[$id],
                sprintf(
                    'Gateway "%s" is declared "%s" but CheckoutService::%s() %s the licence. '
                    . 'The registry tier drives the "locked" badge in the admin payment settings and at '
                    . 'checkout, so a mismatch either hides a gateway people have paid for or advertises '
                    . 'one they cannot use.',
                    $id,
                    $declared[$id],
                    $method,
                    $gated ? 'checks' : 'does not check'
                )
            );
        }
    }

    /**
     * Stripe specifically, because this is the one that drifted and because
     * "can a free site take card payments" is a question about the product,
     * not an implementation detail.
     */
    public function test_stripe_is_free(): void
    {
        $declared = self::declaredTiers();

        $this->assertSame('free', $declared['stripe'] ?? '', 'Stripe must be a free gateway.');
        $this->assertFalse(
            self::isLicenceGated('isStripeEnabled'),
            'isStripeEnabled() must not gate on the licence; see its docblock.'
        );
    }

    public function test_paid_gateways_are_still_gated(): void
    {
        $declared = self::declaredTiers();

        foreach (['mollie', 'razorpay', 'paystack', 'bank_transfer'] as $id) {
            $this->assertSame('pro', $declared[$id] ?? '', sprintf('Gateway "%s" should be pro.', $id));
        }
    }

    /**
     * The client payload is what the admin screen reads, so assert the thing
     * the user actually sees rather than only the data behind it.
     */
    public function test_stripe_is_not_locked_in_the_admin_payload(): void
    {
        foreach (PaymentGatewayRegistry::clientPayload() as $gateway) {
            if ((string) ($gateway['id'] ?? '') !== 'stripe') {
                continue;
            }

            $this->assertFalse(
                (bool) ($gateway['locked'] ?? true),
                'Stripe showed as locked in the payment settings, which tells a free site it must pay '
                . 'to switch on a gateway this plugin already ships.'
            );

            return;
        }

        $this->fail('Stripe was not present in the gateway client payload.');
    }
}
