<?php
namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

/** A short-lived browser principal for the shared published library. */
final class GuestResearch {
    private const LIFETIME = 8 * HOUR_IN_SECONDS;
    public const COUNTERS = 'aurora_reference_basic_guest_admission';

    /** Lite's rolling browser and network limits, serialized by Basic's writer. */
    public static function admit(int $actor): void {
        $network = self::network_key();
        if ($actor >= 0 || $network === null) throw new ResearchRefusal('guest_busy', 'Visitor research is temporarily unavailable.', 503);
        $ledger = usage_ledger();
        $admitted = $ledger->withExecutionOwner(static function () use ($actor, $network): bool {
            global $wpdb;
            $stored = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, self::COUNTERS));
            if ($wpdb->last_error !== '') throw new \RuntimeException('Visitor admission unavailable.');
            $now = time();
            $active = array_filter((array) maybe_unserialize($stored), static fn ($entry) =>
                is_array($entry) && ($entry[0] ?? 0) > $now && $entry[0] <= $now + MINUTE_IN_SECONDS);
            $limits = ['s:' . $actor => 4, 'n:' . $network => 24];
            if (count($active) + count(array_diff_key($limits, $active)) > 4096) return false;
            foreach ($limits as $key => $limit) {
                $active[$key] ??= [$now + MINUTE_IN_SECONDS, 0];
                if ($active[$key][1] >= $limit) return false;
                ++$active[$key][1];
            }
            // Read and write through the same writer, independent of persistent object-cache state.
            if ($wpdb->query($wpdb->prepare(
                'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s,%s,%s)
                 ON DUPLICATE KEY UPDATE option_value=%s',
                $wpdb->options, self::COUNTERS, maybe_serialize($active), 'no', maybe_serialize($active)
            )) === false) throw new \RuntimeException('Visitor admission unavailable.');
            return true;
        }, false);
        if ($admitted === null) throw new ResearchRefusal('guest_busy', 'The assistant is busy. Try again in a moment.', 503);
        if (!$admitted) throw new ResearchRefusal('guest_throttled', 'Too many requests. Wait a minute and try again.', 429);
    }

    private static function cookie_name(): string {
        return '__Host-aurora-basic-guest-' . COOKIEHASH;
    }

    private static function proof(string $purpose, string $value, string $epoch): string {
        return hash_hmac('sha256', wp_json_encode([
            'aurora-basic-guest-1', $purpose, home_url(), installation_identity(), $epoch, $value,
        ]), wp_salt('auth'));
    }

    private static function ticket(): ?array {
        if (!is_ssl() || is_user_logged_in()) return null;
        $epoch = Policy::website(true)['guest_epoch'] ?? '';
        if ($epoch === '') return null;
        $cookie = wp_unslash($_COOKIE[self::cookie_name()] ?? null);
        if (!is_string($cookie) || !preg_match('/\A([a-f0-9]{32})\.([1-9][0-9]{8,11})\.([a-f0-9]{64})\z/D', $cookie, $parts))
            return null;
        $expires = (int) $parts[2];
        if ($expires <= time() || $expires > time() + self::LIFETIME ||
            !hash_equals(self::proof('ticket', $parts[1].'.'.$parts[2], $epoch), $parts[3])) return null;
        // Negative values are reserved for ephemeral research subjects. WP user IDs are positive.
        return ['id'=>-1-(int) hexdec(substr($parts[1], 0, 15)), 'cookie'=>$cookie, 'epoch'=>$epoch];
    }

    public static function id(): int {
        return self::ticket()['id'] ?? 0;
    }

    public static function session(): string {
        $ticket = self::ticket();
        return $ticket ? self::proof('session', $ticket['cookie'], $ticket['epoch']) : '';
    }

    public static function verify(string $nonce): bool {
        $ticket = self::ticket();
        return $ticket && hash_equals('g.'.self::proof('csrf', $ticket['cookie'], $ticket['epoch']), $nonce);
    }

    public static function network_key(): ?string {
        $address = wp_unslash($_SERVER['REMOTE_ADDR'] ?? null);
        if (!is_string($address) || !filter_var($address, FILTER_VALIDATE_IP)) return null;
        $packed = inet_pton($address);
        if ($packed === false) return null;
        if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10)."\xff\xff") {
            $packed = substr($packed, 12);
        }
        // Group IPv6 privacy addresses on the same /64. Never trust forwarded headers.
        return self::proof('network', bin2hex(substr($packed, 0, 8)), '');
    }

    public static function bootstrap(\WP_REST_Request $request) {
        $home = wp_parse_url(home_url());
        $origin = isset($home['scheme'], $home['host'])
            ? $home['scheme'].'://'.$home['host'].(isset($home['port']) ? ':'.$home['port'] : '') : '';
        $settings = Policy::website(true);
        if (!is_ssl() || !isset($settings['guest_epoch']) || is_user_logged_in() ||
            $origin === '' || get_http_origin() !== $origin || $request->get_header('X-Aurora-Guest') !== 'start')
            return new \WP_Error('aurora_guest_unavailable', 'Visitor research is unavailable.', ['status'=>403]);

        $ticket = self::ticket();
        if ($ticket === null) {
            $epoch = $settings['guest_epoch'];
            $expires = time() + self::LIFETIME;
            $data = bin2hex(random_bytes(16)).'.'.$expires;
            $cookie = $data.'.'.self::proof('ticket', $data, $epoch);
            if (!setcookie(self::cookie_name(), $cookie, [
                'expires'=>$expires, 'path'=>'/', 'secure'=>true, 'httponly'=>true, 'samesite'=>'Strict',
            ])) return new \WP_Error('aurora_guest_unavailable', 'Visitor research is unavailable.', ['status'=>503]);
            $ticket = ['cookie'=>$cookie, 'epoch'=>$epoch];
        }
        $response = rest_ensure_response(['nonce'=>'g.'.self::proof('csrf', $ticket['cookie'], $ticket['epoch'])]);
        $response->header('Cache-Control', 'private, no-store, max-age=0');
        return $response;
    }
}

/** Internal research identity. Management always uses the native WordPress user. */
function research_account(): int {
    return get_current_user_id() ?: GuestResearch::id();
}

function research_session(): string {
    return is_user_logged_in() ? wp_get_session_token() : GuestResearch::session();
}

function research_nonce(\WP_REST_Request $request): string {
    return $request->get_header(is_user_logged_in() ? 'X-WP-Nonce' : 'X-Aurora-Guest') ?? '';
}
