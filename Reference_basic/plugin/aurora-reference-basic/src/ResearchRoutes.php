<?php

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

final class ResearchRefusal extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly int $status = 409)
    {
        parent::__construct($message);
    }
}

final class ResearchRoutes
{
    public const API = 'aurora-reference-basic/v1';

    public static function register(): void
    {
        register_rest_route(self::API, '/guest-session', [
            'methods' => 'POST', 'permission_callback' => '__return_true',
            'callback' => [GuestResearch::class, 'bootstrap'],
        ]);
        foreach (['session' => 'GET', 'library-documents' => 'GET', 'research-status' => 'POST', 'research' => 'POST', 'citation' => 'POST'] as $path => $method) {
            register_rest_route(self::API, '/' . $path, [
                'methods' => $method, 'permission_callback' => [self::class, 'permission'],
                'callback' => static fn (\WP_REST_Request $request) => self::handle($path, $request),
            ]);
        }
    }

    public static function permission(\WP_REST_Request $request): bool|\WP_Error
    {
        if (!is_user_logged_in()) {
            return GuestResearch::verify(research_nonce($request)) ? true :
                self::error('login_required', 'Open the research assistant to start or renew your session.', 401);
        }
        if (!wp_verify_nonce($request->get_header('X-WP-Nonce'), 'wp_rest') || !Policy::permits()) {
            return self::error('forbidden', 'Research access is unavailable for this account.', 403);
        }
        return true;
    }

    private static function error(string $code, string $message, int $status): \WP_Error
    {
        return new \WP_Error('aurora_reference_basic_' . $code, $message, ['status' => $status]);
    }

    private static function handle(string $path, \WP_REST_Request $request): array|\WP_Error
    {
        $library = library();
        try {
            $state = $library->state();
            return match ($path) {
                'session' => self::session($library, $state),
                'research-status' => self::accountingStatus($request),
                'library-documents' => self::documents($request, $state),
                'research' => self::ask($request, $library, $state),
                'citation' => self::reopen($request, $library, $state),
            };
        } catch (ResearchRefusal $refusal) {
            return self::error($refusal->reason, $refusal->getMessage(), $refusal->status);
        } catch (\Throwable $error) {
            if ($path === 'citation') {
                return self::error('source_unavailable', 'This exact source is unavailable.', 404);
            }
            return self::error('unavailable', 'Research is temporarily unavailable.', 503);
        }
    }

    private static function session(Library $library, array $state): array
    {
        if (MeteredExecution::enabled()) {
            self::recover();
        }
        $openAI = OpenAIProvider::selected();
        return ['provider' => $openAI ? 'openai' : 'fictional',
            'research_mode' => $openAI ? usage_ledger()->researchMode() : 'local',
            'paused' => $openAI && !usage_ledger()->researchApproved(),
            'available' => $library->activeIndexReady($state), 'metered' => MeteredExecution::enabled(),
            'status_url' => MeteredExecution::enabled() ? rest_url(self::API . '/research-status') : null];
    }

    private static function recover(): void
    {
        $ledger = usage_ledger();
        $ledger->withExecutionOwner(static fn () => $ledger->recoverInterrupted(), false);
    }

    private static function documents(\WP_REST_Request $request, array $state): array|\WP_Error
    {
        $page = $request->get_param('library_page') ?? '1';
        if (!is_string($page) || preg_match('/\A[1-9][0-9]{0,3}\z/D', $page) !== 1) {
            return self::error('invalid_page', 'Choose a valid library page.', 400);
        }
        $items = [];
        foreach (array_slice($state['documents'], ((int) $page - 1) * 20, 20, true) as $id => $document) {
            $items[] = ['document' => 'D-' . $id, 'title' => $document['title']];
        }
        return ['documents' => $items, 'total' => count($state['documents']), 'page_size' => 20];
    }

    private static function payload(\WP_REST_Request $request, int $maximum): ?array
    {
        if (!$request->is_json_content_type() || strlen($request->get_body()) > $maximum) {
            return null;
        }
        $data = $request->get_json_params();
        return is_array($data) && !array_is_list($data) ? $data : null;
    }

    private static function accountingStatus(\WP_REST_Request $request): array|\WP_Error
    {
        $params = self::payload($request, 256);
        $id = $params['request_id'] ?? null;
        if (MeteredExecution::enabled() && is_string($id) && TextDocument::validId($id)) {
            try {
                $ledger = usage_ledger();
                // Verify the reader's ownership before attempting recovery of authenticated work.
                $ledger->status($id, true);
                self::recover();
                $status = $ledger->status($id, true);
                $outcome = $status['open'] ? 'finishing' : 'unsent';
                foreach ($status['stages'] as $stage) {
                    if ($outcome === 'finishing' || $stage['status'] === 'estimated') {
                        $outcome = $status['open'] ? 'finishing' : 'estimated';
                        break;
                    }
                    if ($stage['status'] === 'settled' && (int) $stage['tokens'] > 0) {
                        $outcome = 'recorded';
                    }
                }
                return ['outcome' => $outcome];
            } catch (\RuntimeException $error) {
                return ['outcome' => 'unknown'];
            }
        }
        return self::error('status_unavailable', 'Request status is unavailable.', 404);
    }

    private static function ask(\WP_REST_Request $request, Library $library, array $state): array|\WP_Error
    {
        $p = self::payload($request, 16_384);
        $question = $p['question'] ?? null;
        $scope = $p['source_scope'] ?? null;
        $id = $p['request_id'] ?? null;
        $openAI = OpenAIProvider::selected();
        if (!is_array($p) || count($p) !== ($openAI ? 5 : 4) ||
            ($openAI && ($p['disclosure'] ?? null) !== OpenAIProvider::DISCLOSURE) || ($p['mode'] ?? null) !== 'standard' ||
            !is_string($question) || !Research::validQuestion($question) || !is_string($scope) || !is_string($id) || !TextDocument::validId($id)) {
            return self::error('research_question', 'Choose documents and enter a question of at most 4,000 bytes.', 400);
        }
        if (isset($state['damaged'])) {
            return self::error('unavailable', 'Research is temporarily unavailable.', 503);
        }
        if (!$library->activeIndexReady($state)) {
            return self::error('no_publication', 'Research is unavailable until documents are published.', 409);
        }
        if ($scope === 'relevant') {
            $allowed = array_map(static fn (array $item): string => $item['revision'], $state['documents']);
        } elseif (preg_match('/\Adocument:D-([a-f0-9]{32})\z/D', $scope, $match) === 1 &&
            isset($state['documents'][$match[1]])) {
            $allowed = [$match[1] => $state['documents'][$match[1]]['revision']];
        } else {
            return self::error('source_unavailable', 'The selected document is unavailable.', 404);
        }
        $metered = MeteredExecution::enabled();
        $actor = research_account();
        $token = research_session();
        $authorize = static function () use ($request, $library, $state, $openAI, $actor, $token): void {
            if (!self::samePublication($library->state(), $state) ||
                (self::permission($request) !== true || !Policy::permitsCurrent($actor, $token))) {
                throw new \RuntimeException('The library or research access changed.');
            }
        };
        if ($openAI && !usage_ledger()->researchApproved()) {
            throw new ResearchRefusal('paused', 'Research is currently paused.');
        }
        if ($actor < 0) {
            GuestResearch::admit($actor);
        }
        if ($metered) {
            $answer = (new MeteredExecution(usage_ledger()))->ask($id, $question, $state, $allowed, $authorize);
        } else {
            $answer = self::offlineAnswer($library, $state, $allowed, $question, $authorize);
        }
        $authorize();
        foreach ($answer['sources'] as &$source) {
            $source['snapshot'] = $state['active'];
            $source['seal'] = self::seal($state['active'], $source['document_id'], $source['citation_id']);
        }
        unset($source);
        return $answer + [
            'schema' => 1, 'provider' => $openAI ? 'openai' : 'fictional', 'request_id' => $id, 'mode' => 'standard', 'source_scope' => $scope,
            'usage' => !empty($answer['direct']) ? 'free' : ($openAI ? 'metered' : ($metered ? 'fictional-metered' : 'free')),
            'message' => $answer['status'] === 'answer'
                ? ($openAI ? 'Verify the cited source wording.' : 'Offline preview. Verify the cited source wording.') .
                    (isset($answer['warning']) ? ' ' . $answer['warning'] : '')
                : 'The selected evidence could not support an answer.',
        ];
    }

    private static function offlineAnswer(Library $library, array $state, array $allowed, string $question,
        callable $authorize): array
    {
        $engine = new Research($library, $state);
        if (($direct = $engine->direct($state['active'], $allowed, $question, 6)) !== null) {
            $authorize();
            return $direct;
        }
        $prepared = $engine->prepare($state['active'], $allowed, OfflineProvider::PROFILE,
            OfflineProvider::vector($question), $question, 6, 0.14);
        $authorize();
        $engine->verifyEvidence($prepared, $allowed);
        return $engine->finish($prepared, OfflineProvider::answer($prepared), $state['active'], $allowed);
    }

    private static function samePublication(array $left, array $right): bool
    {
        return $left['active'] === $right['active'] && $left['documents'] === $right['documents'];
    }

    private static function seal(string $snapshot, string $document, string $citation): string
    {
        return hash_hmac('sha256', implode('|', [
            research_account(), research_session(), $snapshot, $document, $citation,
        ]), wp_salt('auth'));
    }

    private static function reopen(\WP_REST_Request $request, Library $library, array $state): array|\WP_Error
    {
        $p = self::payload($request, 2048);
        return self::resolveCitation($p, $library, $state, static fn () => self::permission($request) === true);
    }

    /** Recheck publication and reader authority after resolving the original. */
    private static function resolveCitation(?array $p, Library $library, array $state, callable $authorized,
        bool $describe = true): array|\WP_Error
    {
        $missing = self::error('source_unavailable', 'This exact source is unavailable.', 404);
        $snapshot = $p['snapshot'] ?? null;
        $document = $p['document_id'] ?? null;
        $citation = $p['citation_id'] ?? null;
        $seal = $p['seal'] ?? null;
        $original = $p['original'] ?? false;
        if (!is_array($p) || array_diff(array_keys($p), ['snapshot', 'document_id', 'citation_id', 'seal', 'original']) ||
            !is_bool($original) || !is_string($snapshot) || !TextDocument::validId($snapshot) ||
            !is_string($document) || !TextDocument::validId($document) || !isset($state['documents'][$document]) ||
            !is_string($citation) || preg_match('/\A(R-[a-f0-9]{64}):p-[a-f0-9]{64}\z/D', $citation, $match) !== 1 ||
            !is_string($seal) || !hash_equals(self::seal($snapshot, $document, $citation), $seal) ||
            Library::deleting($state, $document, $match[1])) {
            return $missing;
        }
        // The seal binds the exact passage to this reader and browser session.
        // Historical editions remain accessible while their document is published.
        $source = $library->evidence($match[1], $citation);
        $row = $source !== null && $source['document_id'] === $document ? $library->revision($match[1]) : null;
        if ($row === null) {
            return $missing;
        }
        $result = ['evidence' => $source, 'snapshot' => $snapshot, 'kind' => $row['kind']];
        if ($describe) {
            $result['headings'] = (new Research($library))->citationHeadings($source);
        }
        if ($original) {
            $bytes = $library->original($row);
            if (hash('sha256', $bytes) !== $source['original_sha256']) {
                return $missing;
            }
            if (!$describe || $row['kind'] !== 'pdf') {
                $result['original'] = $bytes;
            } else {
                $result['original_pdf'] = base64_encode($bytes);
            }
            if (!$describe && $row['kind'] !== 'pdf') {
                $result['text'] = $library->evidenceText($row);
            }
        }
        $current = $library->state();
        return isset($current['documents'][$document]) && !Library::deleting($current, $document, $match[1]) &&
            $library->revisionExists($match[1]) && $authorized() ? $result : $missing;
    }

    public static function original(): never
    {
        // As in Lite, open a protected POST in a new tab so the PDF viewer receives a page fragment.
        if (is_user_logged_in()) {
            check_admin_referer('wp_rest');
        } elseif (!is_string($_POST['_wpnonce'] ?? null) || !GuestResearch::verify(wp_unslash($_POST['_wpnonce']))) {
            wp_die('Research access is unavailable.', '', ['response' => 403]);
        }
        $actor = research_account();
        $token = research_session();
        $authorized = static fn (): bool => Policy::permitsCurrent($actor, $token);
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !$authorized()) {
            wp_die('Research access is unavailable for this account.', '', ['response' => 403]);
        }
        $raw = wp_unslash($_POST['citation'] ?? '');
        $download = ($_POST['download'] ?? '') === '1';
        try {
            $p = is_string($raw) && strlen($raw) <= 2048 ? json_decode($raw, true, 8) : null;
            $library = library();
            $result = self::resolveCitation(is_array($p) ? ['original' => true] + $p : null,
                $library, $library->state(), $authorized, false);
        } catch (\Throwable $error) {
            $result = self::error('source_unavailable', 'This exact source is unavailable.', 404);
        }
        if (is_wp_error($result)) {
            wp_die(esc_html($result->get_error_message()), '', ['response' => 404]);
        }
        nocache_headers();
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
        header('X-Robots-Tag: noindex, noarchive');
        $pdf = $result['kind'] === 'pdf';
        if ($pdf || $download) {
            $extension = $pdf || $result['kind'] === 'md' ? $result['kind'] : 'txt';
            header('Content-Type: ' . ($pdf ? 'application/pdf' : 'text/plain; charset=UTF-8'));
            header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="aurora-original.' . $extension . '"');
            header('Content-Length: ' . strlen($result['original']));
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Send the hash-verified, unmodified download or PDF bytes.
            echo $result['original'];
            exit;
        }
        $source = $result['evidence'];
        $text = $result['text'];
        $start = $source['byte_start'];
        $end = $source['byte_end'];
        header('Content-Type: text/html; charset=UTF-8');
        header("Content-Security-Policy: default-src 'none'; style-src 'self'; base-uri 'none'; frame-ancestors 'none'");
        ?>
        <!doctype html>
        <html <?php language_attributes(); ?>>
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title><?php echo esc_html($source['title']); ?></title>
            <?php
            $viewerStyle = 'aurora-reference-basic-citation-viewer';
            wp_enqueue_style($viewerStyle, asset('document-outline.css'), [], VERSION);
            wp_print_styles([$viewerStyle]);
            ?>
        </head>
        <body>
        <main class="aurora-text-viewer">
            <h1><?php echo esc_html($source['title']); ?></h1>
            <p><a href="#cited-passage">Jump to cited passage</a></p>
            <pre><?php
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escape the original UTF-8 slice and preserve literal entity text.
                echo htmlspecialchars(substr($text, 0, $start), ENT_QUOTES, 'UTF-8');
            ?><mark id="cited-passage"><?php
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Apply the same escaping to the cited byte range.
                echo htmlspecialchars(substr($text, $start, $end - $start), ENT_QUOTES, 'UTF-8');
            ?></mark><?php
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Apply the same escaping to the trailing source text.
                echo htmlspecialchars(substr($text, $end), ENT_QUOTES, 'UTF-8');
            ?></pre>
        </main>
        </body>
        </html>
        <?php
        exit;
    }

}

add_action('admin_post_aurora_reference_basic_original', [ResearchRoutes::class, 'original']);
add_action('admin_post_nopriv_aurora_reference_basic_original', [ResearchRoutes::class, 'original']);
add_action('rest_api_init', [ResearchRoutes::class, 'register']);
add_filter('rest_post_dispatch', static function ($response, $server, $request) {
    if (str_starts_with($request->get_route(), '/' . ResearchRoutes::API . '/')) {
        $response->header('Cache-Control', 'private, no-store, max-age=0');
    }
    return $response;
}, 10, 3);
