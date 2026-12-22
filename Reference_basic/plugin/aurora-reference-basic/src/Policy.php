<?php

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

final class Policy
{
    public const MANAGE = 'aurora_reference_basic_manage';
    public const WEBSITE = 'aurora_reference_basic_website';

    public static function administrator(?\WP_User $user = null): bool
    {
        $user ??= wp_get_current_user();
        return $user->exists() && in_array('administrator', $user->roles, true) &&
            user_can($user, 'manage_options') && user_can($user, self::MANAGE);
    }

    public static function website(bool $current = false): array
    {
        if (!$current) return self::websiteSettings(get_option(self::WEBSITE, []));
        global $wpdb;
        $saved = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, self::WEBSITE));
        return self::websiteSettings(maybe_unserialize($saved));
    }

    private static function websiteSettings(mixed $value): array
    {
        if (is_array($value) && in_array($value['placement'] ?? null, ['none', 'page', 'widget', 'both'], true) &&
            in_array($value['audience'] ?? null, ['administrators', 'registered', 'everyone'], true) &&
            ($value['audience'] !== 'everyone' || ($value['placement'] !== 'none' &&
                is_string($value['guest_epoch'] ?? null) && TextDocument::validId($value['guest_epoch'])))) {
            return $value;
        }
        return ['placement' => 'none', 'audience' => 'administrators'];
    }

    public static function placement(string $placement): bool
    {
        return in_array(self::website()['placement'], [$placement, 'both'], true);
    }

    public static function permits(): bool
    {
        return self::allows(wp_get_current_user(), self::website());
    }

    /** Paid work must see revocation by another request even with a warm object cache. */
    public static function permitsCurrent(int $actor, string $token, bool $administratorOnly = false): bool
    {
        if ($actor < 0) {
            return !$administratorOnly && $actor === GuestResearch::id() && $token !== '' &&
                hash_equals($token, GuestResearch::session());
        }
        global $wpdb;
        $current = wp_get_current_user();
        if (!$actor || $current->ID !== $actor || wp_get_session_token() !== $token) {
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Detect current account changes and revocation across requests.
        $row = $wpdb->get_row($wpdb->prepare('SELECT ID, user_login, user_pass FROM %i WHERE ID=%d', $wpdb->users, $actor));
        if ($row === null || $row->user_login !== $current->user_login || $row->user_pass !== $current->user_pass) {
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current session tokens and capabilities without the object cache.
        $meta = $wpdb->get_results($wpdb->prepare('SELECT meta_key, meta_value FROM %i
            WHERE user_id=%d AND meta_key IN (%s,%s) ORDER BY umeta_id',
            $wpdb->usermeta, $actor, $wpdb->prefix . 'capabilities', 'session_tokens'), OBJECT_K);
        if ($wpdb->last_error !== '') {
            return false;
        }
        if ($token !== '') {
            $sessions = maybe_unserialize($meta['session_tokens']->meta_value ?? '');
            // Use WordPress's verifier with the current session inventory instead of cached user metadata.
            $readSessions = static fn ($value, $user, $key) =>
                (int) $user === $actor && $key === 'session_tokens' ? [$sessions] : $value;
            add_filter('get_user_metadata', $readSessions, PHP_INT_MAX, 3);
            try {
                if (!\WP_Session_Tokens::get_instance($actor)->verify($token)) {
                    return false;
                }
            } finally {
                remove_filter('get_user_metadata', $readSessions, PHP_INT_MAX);
            }
        } elseif (!defined('WP_CLI') || !WP_CLI) {
            return false;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current access settings and role assignments before dispatch.
        $options = $wpdb->get_results($wpdb->prepare('SELECT option_name, option_value FROM %i
            WHERE option_name IN (%s,%s)', $wpdb->options, self::WEBSITE, $wpdb->prefix . 'user_roles'), OBJECT_K);
        if ($wpdb->last_error !== '') {
            return false;
        }
        $settings = self::websiteSettings(maybe_unserialize($options[self::WEBSITE]->option_value ?? ''));
        $roles = maybe_unserialize($options[$wpdb->prefix . 'user_roles']->option_value ?? '');
        $caps = maybe_unserialize($meta[$wpdb->prefix . 'capabilities']->meta_value ?? '');
        $roles = is_array($roles) ? $roles : [];
        $user = clone $current;
        $user->caps = is_array($caps) ? $caps : [];
        $user->roles = [];
        $user->allcaps = [];
        // Resolve roles from the current definitions. administrator() still uses WordPress capability checks.
        foreach (array_keys($user->caps) as $role) {
            if (isset($roles[$role]['capabilities']) && is_array($roles[$role]['capabilities'])) {
                $user->roles[] = $role;
                $user->allcaps = array_merge($user->allcaps, $roles[$role]['capabilities']);
            }
        }
        $user->allcaps = array_merge($user->allcaps, $user->caps);
        return $administratorOnly ? self::administrator($user) : self::allows($user, $settings);
    }

    private static function allows(\WP_User $user, array $settings): bool
    {
        return self::administrator($user) || ($user->exists() && $settings['placement'] !== 'none' &&
            in_array($settings['audience'], ['registered', 'everyone'], true));
    }
}
