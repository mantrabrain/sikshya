<?php

declare(strict_types=1);

namespace Sikshya\Services;

/**
 * Whether a visitor may create their own account.
 *
 * WordPress has one switch for this — Settings → General → "Anyone can
 * register" — and until 1.0.24 Sikshya's sign-up paths did not read it. A site
 * that had turned registration off could still have accounts created through
 * the REST route, the registration form's `admin-post` handler and its AJAX
 * twin, while the plugin's own admin notice told the owner that "nobody can
 * create a student account". Reported against 1.0.23.
 *
 * Every self-service sign-up path asks this class, so there is one answer and
 * one place to change it. It does not cover accounts created as a side effect
 * of something else an administrator switched on deliberately: guest checkout,
 * the WooCommerce bridge, and staff creating users from the admin.
 */
final class RegistrationPolicy
{
    public static function isOpen(): bool
    {
        // On multisite core answers this option from the network's
        // registration setting, so the same read is correct there.
        $open = (bool) get_option('users_can_register');

        /**
         * Filters whether visitors may register through Sikshya.
         *
         * For a site that wants learner sign-up open while the WordPress
         * switch stays off, returning true here is the deliberate way to say
         * so.
         *
         * @param bool $open Whether "Anyone can register" is enabled.
         */
        return (bool) apply_filters('sikshya_registration_open', $open);
    }

    public static function closedMessage(): string
    {
        return __('Registration is currently closed on this site.', 'sikshya');
    }
}
