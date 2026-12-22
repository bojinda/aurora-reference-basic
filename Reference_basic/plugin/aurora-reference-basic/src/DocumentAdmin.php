<?php

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

final class DocumentAdmin
{
    public const COMPLETION = 'aurora_reference_basic_index_summary';
    private const ACTION = 'aurora_reference_basic_documents';

    public static function url(array $args = []): string
    {
        if (self::inWizard()) {
            return dashboard_url('setup', ['step' => 'documents'] + $args);
        }
        return admin_url('admin.php?' . http_build_query(['page' => 'aurora-reference-basic-documents'] + $args));
    }

    private static function inWizard(): bool
    {
        return self::adminInput('page') === 'aurora-reference-basic' && self::adminInput('tab') === 'setup' &&
            self::adminInput('step') === 'documents';
    }

    public static function adminInput(string $name): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only navigation. Each use validates the selector.
        $value = wp_unslash($_GET[$name] ?? '');
        return is_string($value) ? sanitize_text_field($value) : '';
    }

    private static function posted(string $name): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only called after check_admin_referer. Preserve text; callers validate IDs and choices.
        $value = wp_unslash($_POST[$name] ?? '');
        return is_string($value) ? $value : '';
    }

    public static function handle(): void
    {
        if (!Policy::administrator()) {
            wp_die(esc_html__('Access denied.', 'aurora-reference-basic'), '', ['response' => 403]);
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact HTTP method comparison.
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die(esc_html__('Submit this action from Documents.', 'aurora-reference-basic'), '', ['response' => 405]);
        }
        check_admin_referer(self::ACTION);
        $library = library();
        $kind = self::posted('operation');
        $revision = self::posted('revision');
        $live = self::posted('live') === '1';
        $args = [];
        $waiting = false;
        try {
            switch ($kind) {
                case 'import-prepared':
                    $args['review'] = $library->importPrepared(self::preparedUpload());
                    break;
                case 'export-prepared':
                    $row = $library->revision($revision);
                    if ($row === null || Library::deleting($library->state(), $row['document_id'], $revision)) {
                        throw new \RuntimeException('The prepared edition is unavailable.');
                    }
                    self::sendPrepared($library->exportPrepared($row));
                    break;
                case 'download-prepared-original':
                    $row = $library->revision($revision);
                    if ($row === null || $row['kind'] !== 'pdf' || $library->preparedPackage($row) === null ||
                        Library::deleting($library->state(),$row['document_id'],$revision)) {
                        throw new \RuntimeException('The original is unavailable.');
                    }
                    self::sendPrepared($library->original($row), 'aurora-original.pdf');
                    break;
                case 'save':
                    [$format, $text] = self::source();
                    $title = sanitize_text_field(self::posted('title'));
                    $args['review'] = $library->save($title, $format, $text, $revision === '' ? null : $revision);
                    break;
                case 'publish':
                    if (OpenAIProvider::selected() && self::posted('disclosure') !== OpenAIProvider::DISCLOSURE) {
                        throw new \RuntimeException('Refresh the review and approve sending passages to OpenAI.');
                    }
                    $library->approve($revision, self::reviewedGeneration(), self::posted('acknowledge_restrictions') === '1');
                    break;
                case 'review-required':
                    $args['review'] = $library->reviewRequired($revision, self::reviewedGeneration(),
                        self::requiredInput(self::posted('required')));
                    break;
                case 'unpublish':
                    $library->withdraw($revision, self::reviewedGeneration());
                    break;
                case 'advance':
                    $snapshot = self::posted('snapshot');
                    $progress = $library->advance($snapshot);
                    if ($progress !== null) {
                        $args['index_complete'] = implode(',', [$snapshot, $progress['retained'],
                            $progress['reused'] ?? '', $progress['written']]);
                        update_option(self::COMPLETION, $args['index_complete'], false);
                    }
                    break;
                case 'cancel':
                    $library->cancel(self::posted('snapshot'));
                    break;
                case 'cleanup':
                    $library->cleanup(self::posted('snapshot'));
                    break;
                case 'delete-revision':
                case 'delete-document':
                    $library->beginDeletion($revision, $kind === 'delete-document', self::reviewedGeneration(),
                        self::reviewedCount(), self::posted('confirmed') === '1');
                    break;
                case 'delete-library':
                    $library->beginLibraryDeletion(self::reviewedGeneration(), self::reviewedCount(),
                        self::posted('confirmed') === '1');
                    break;
                case 'continue-deletion':
                    $ledger = usage_ledger();
                    $deletion = self::posted('snapshot');
                    $waiting = $ledger->withExecutionOwner(static function () use ($library, $ledger, $deletion): bool {
                        $state = $library->state();
                        if (($state['deletion']['id'] ?? null) !== $deletion) {
                            return true;
                        }
                        $ledger->recoverInterrupted();
                        $library->continueDeletion($deletion, $ledger);
                        return true;
                    }, false) === null;
                    if ($library->state()['deletion'] ?? null) {
                        break;
                    }
                    $args['deletion_complete'] = '1';
                    break;
                default:
                    throw new \InvalidArgumentException('Unknown document action.');
            }
            if ($live) {
                $state = $library->state();
                wp_send_json_success([
                    'pending' => $state['pending']['id'] ?? null,
                    'target' => self::posted('wizard') === '1' ? SetupWizard::url('documents') : self::url(),
                    'retired' => $state['retired'][0] ?? null,
                    'deletion' => $state['deletion']['id'] ?? null,
                    'deletion_complete' => isset($args['deletion_complete']),
                    'waiting' => $waiting,
                    'index_complete' => $args['index_complete'] ?? null,
                ] + Library::indexProgress($state));
            }
        } catch (\InvalidArgumentException|\RuntimeException|\JsonException $error) {
            if ($live) {
                wp_send_json_error(['message' => $error->getMessage()], 409);
            }
            wp_die(esc_html($error->getMessage()), '', ['response' => 409, 'back_link' => true]);
        }
        $target = self::posted('wizard') === '1' ? dashboard_url('setup', ['step' => 'documents'] + $args) : self::url($args);
        wp_safe_redirect($target, 303);
        exit;
    }

    private static function reviewedGeneration(): int
    {
        $value = self::posted('base');
        if (preg_match('/\A[1-9][0-9]{0,18}\z/D', $value) !== 1 || (string) (int) $value !== $value) {
            throw new \InvalidArgumentException('Refresh the document review before continuing.');
        }
        return (int) $value;
    }

    private static function reviewedCount(): int
    {
        $value = self::posted('reviewed_count');
        if (preg_match('/\A[0-9]{1,18}\z/D', $value) !== 1 || (string) (int) $value !== $value) {
            throw new \InvalidArgumentException('Refresh the deletion review before continuing.');
        }
        return (int) $value;
    }

    /** Each line identifies one reviewed source and at most two required passage numbers. */
    private static function requiredInput(string $text): array
    {
        if (strlen($text) > TextDocument::MAX_BYTES || preg_match('//u', $text) !== 1) {
            throw new \InvalidArgumentException('Enter a valid UTF-8 relationship list within the document limit.');
        }
        $edges = [];
        foreach (preg_split('/\R/u', trim($text)) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (!preg_match('/\A([1-9][0-9]{0,3})[ \t]*:[ \t]*([1-9][0-9]{0,3})(?:[ \t]*,[ \t]*([1-9][0-9]{0,3}))?[ \t]*\z/D',
                $line, $parts) || isset($edges[(int) $parts[1] - 1])) {
                throw new \InvalidArgumentException('Enter one source passage and up to two required passage numbers per line.');
            }
            $edges[(int) $parts[1] - 1] = array_map(static fn (string $part): int => (int) $part - 1, array_slice($parts, 2));
        }
        return $edges;
    }

    private static function preparedUpload(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The administrator POST and nonce were checked before accessing PHP's upload metadata.
        $file = $_FILES['prepared_document'] ?? [];
        if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) ||
            !is_uploaded_file($file['tmp_name']) || !is_int($file['size'] ?? null) ||
            $file['size'] < 1 || $file['size'] > PreparedDocument::LIMIT) {
            throw new \InvalidArgumentException('Choose a prepared document within the upload limit.');
        }
        $raw = file_get_contents($file['tmp_name'], false, null, 0, PreparedDocument::LIMIT+1);
        if (!is_string($raw) || strlen($raw) !== $file['size']) {
            throw new \RuntimeException('The prepared document could not be read.');
        }
        return $raw;
    }

    private static function sendPrepared(string $data, string $filename = 'aurora-prepared-document.json'): never
    {
        nocache_headers();
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($data));
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Private attachment must retain exact bytes.
        echo $data;
        exit;
    }

    private static function source(): array
    {
        $paste = self::posted('text');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Authenticated upload. Validate each used field before accessing the temporary file.
        $file = $_FILES['document'] ?? [];
        if (!$file || ($file['error'] ?? null) === UPLOAD_ERR_NO_FILE) {
            return ['paste', $paste];
        }
        if ($paste !== '' || ($file['error'] ?? null) !== UPLOAD_ERR_OK ||
            !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name']) ||
            !is_string($file['name'] ?? null) || !is_int($file['size'] ?? null) ||
            $file['size'] < 1 || $file['size'] > TextDocument::MAX_BYTES) {
            throw new \InvalidArgumentException('Choose one UTF-8 source within the size shown.');
        }
        $kind = strtolower(pathinfo(sanitize_file_name($file['name']), PATHINFO_EXTENSION));
        if (!in_array($kind, ['txt', 'md'], true)) {
            throw new \InvalidArgumentException('Upload a TXT or Markdown file.');
        }
        // Read only PHP's validated temporary upload. Do not move it to a public uploads directory.
        $bytes = file_get_contents($file['tmp_name'], false, null, 0, TextDocument::MAX_BYTES + 1);
        if (!is_string($bytes) || strlen($bytes) !== $file['size']) {
            throw new \RuntimeException('The temporary upload could not be read.');
        }
        return [$kind, $bytes];
    }

    public static function page(): void
    {
        if (!Policy::administrator()) {
            wp_die(esc_html__('Access denied.', 'aurora-reference-basic'), '', ['response' => 403]);
        }
        echo '<div class="wrap tcrc-ca-admin"><h1>Aurora Reference</h1>';
        dashboard_navigation('documents');
        self::render();
        echo '</div>';
    }

    public static function render(): void
    {
        if (!Policy::administrator()) {
            return;
        }
        $library = library();
        try {
            $state = $library->state();
        } catch (\RuntimeException|\JsonException $error) {
            wp_die(esc_html__('The library database needs administrator attention.', 'aurora-reference-basic'), '', ['response' => 503]);
        }
        if (isset($state['deletion']['reset'])) {
            echo '<p><a href="' . esc_url(dashboard_url('data')) . '">Continue the factory reset in Settings</a>.</p>';
            return;
        }
        if (!isset($state['deletion'])) {
            $ledger = usage_ledger();
            if (MeteredExecution::enabled()) {
                $ledger->withExecutionOwner(static fn () => $ledger->recoverInterrupted(), false);
            }
        }
        if (self::adminInput('deletion_complete') === '1') {
            echo '<div class="notice notice-success inline"><p>' .
                esc_html__('Permanent deletion completed.', 'aurora-reference-basic') . '</p></div>';
        }
        self::indexCompletion($state);
        $reviewId = self::adminInput('review');
        $replaceId = self::adminInput('replace');
        $ready = $library->activeIndexReady($state);
        if (isset($state['damaged'])) {
            echo '<div class="notice notice-error inline"><p>' .
                esc_html__('The published search index is damaged. Research is unavailable. Your published documents are still selected. Review the index rebuild to restore research.', 'aurora-reference-basic') .
                '</p></div>';
        }
        $step = $state['pending'] ? 'Publish' :
            ($reviewId !== '' ? 'Review passages' : ($ready ? 'Ready for research' : 'Upload'));
        ?>
        <section class="postbox" aria-label="Document workflow"><div class="inside">
            <p aria-label="Document workflow steps">
            <?php foreach (['Upload', 'Review passages', 'Publish', 'Ready for research'] as $label): ?>
                <?php if ($label !== 'Upload'): ?><span aria-hidden="true"> → </span><?php endif; ?>
                <?php if ($label === $step): ?><strong aria-current="step"><?php echo esc_html($label); ?></strong>
                <?php else: ?><?php echo esc_html($label); ?><?php endif; ?>
            <?php endforeach; ?>
            </p>
            <?php if ($reviewId !== '' || $replaceId !== ''): ?>
                <p><a href="<?php echo esc_url(self::url()); ?>">Back to documents</a></p>
            <?php endif; ?>
        <?php
        if (isset($state['deletion'])) {
            self::listing($library, $state);
            echo '</div></section>';
            return;
        }
        $review = $library->revision($reviewId);
        $replace = $library->revision($replaceId);
        if ($state['pending'] || $state['retired']) {
            self::status($state, $ready);
        }
        if ($review && !$state['pending']) {
            self::review($library, $state, $review, $ready);
        } elseif (!$state['pending'] && $reviewId !== '' && ($selection = $library->deletionReview($reviewId, $state)) !== null) {
            echo '<p>' . esc_html__('The original is unavailable.', 'aurora-reference-basic') . '</p>';
            if (($state['documents'][$selection['document_id']]['revision'] ?? null) === $reviewId) {
                self::withdrawForm($reviewId, $state['generation']);
            }
            self::deletionButtons($selection, $state);
        } elseif (!$state['pending'] && !$state['retired']) {
            self::upload($replace, $library);
            self::listing($library, $state);
            if (!$state['pending'] && !$state['retired'] && $state['active'] !== null) {
                self::status($state, $ready);
            }
        }
        echo '</div></section>';
    }

    private static function edition(array $row): string
    {
        $code = strtoupper(substr($row['revision'], 2, 16));
        $saved = $row['saved_at'] ?? null;
        return 'Edition ' . implode('-', str_split($code, 4)) . ($saved === null ? '' : ' · Saved ' . $saved . ' UTC');
    }

    private static function publicationStatus(array $row, array $state): string
    {
        $id = $row['document_id'];
        if (($state['documents'][$id]['revision'] ?? null) === $row['revision']) {
            return 'Published';
        }
        if (($state['pending']['documents'][$id]['revision'] ?? null) === $row['revision']) {
            return 'Indexing for publication';
        }
        return !empty($row['was_published']) ? 'Previously published' : 'Not currently published';
    }

    private static function deletionButtons(array $row, array $state): void
    {
        echo '<div class="aurora-document-toolbar aurora-document-actions">';
        self::deletionButton('delete-revision', $state['generation'], 'Delete this edition',
            'Permanently delete this edition of “' . $row['title'] . '”? ' . self::edition($row) .
            '. Its citations will become unavailable.', $row['revision']);
        if (isset($row['total'])) {
            self::deletionButton('delete-document', $state['generation'], 'Delete all editions',
                'Permanently delete the entire document “' . $row['title'] . '” and all its editions? Its citations will become unavailable.',
                $row['revision'], $row['total']);
        }
        echo '</div>';
    }

    private static function deletionButton(string $operation, int $generation, string $label, string $message,
        string $revision = '', int $count = 0): void
    {
        self::openForm($operation, $revision, '', (string) $generation);
        ?>
            <input type="hidden" name="reviewed_count" value="<?php echo esc_attr((string) $count); ?>">
            <input type="hidden" name="confirmed" value="0">
            <button type="submit" class="button button-link-delete" data-basic-confirm="<?php echo esc_attr($message); ?>"
                disabled><?php echo esc_html($label); ?></button>
        </form>
        <?php
    }

    private static function deletionProgress(array $deletion): void
    {
        self::openForm('continue-deletion', '', $deletion['id']);
        ?>
            <span data-basic-work-status role="status">Removing document data…</span>
        </form>
        <?php
    }

    private static function publicationHelp(): void
    {
        settings_help('publish-index', 'Publication and indexing', [
            'Publish' => 'Basic makes this edition available for research after indexing. An earlier publication stays available during the build.',
            'OpenAI indexing' => 'If enabled, Basic sends passages that need new embeddings to OpenAI within your approved allowance.',
        ]);
    }

    private static function embeddingHelp(): void
    {
        settings_help('embedding-counts', 'Indexing counts', [
            'Carried forward' => 'Unchanged published passages that Basic keeps in the new index.',
            'Reused embeddings' => 'Passages that use an existing compatible embedding.',
            'New embeddings' => 'Passages for which Basic generated a new searchable representation.',
        ]);
    }

    private static function openForm(string $operation, string $revision = '', string $snapshot = '', string $base = ''): void
    {
        ?>
        <form <?php if ($operation === 'publish'): ?>data-basic-publish<?php endif; ?>
            <?php if (in_array($operation, ['save','import-prepared','review-required','unpublish'], true)): ?>data-basic-preparation<?php endif; ?>
            method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" <?php if (in_array($operation, ['advance', 'cleanup', 'continue-deletion'], true)): ?>data-basic-index-step<?php endif; ?>>
            <?php wp_nonce_field(self::ACTION); ?>
            <?php if ($operation === 'publish' && OpenAIProvider::selected()): ?>
                <input type="hidden" name="disclosure" value="<?php echo esc_attr(OpenAIProvider::DISCLOSURE); ?>">
            <?php endif; ?>
            <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
            <input type="hidden" name="operation" value="<?php echo esc_attr($operation); ?>">
            <input type="hidden" name="revision" value="<?php echo esc_attr($revision); ?>">
            <input type="hidden" name="snapshot" value="<?php echo esc_attr($snapshot); ?>">
            <input type="hidden" name="base" value="<?php echo esc_attr($base); ?>">
            <?php if (self::inWizard()): ?><input type="hidden" name="wizard" value="1"><?php endif; ?>
        <?php
    }

    private static function indexCompletion(array $state): void
    {
        if (!preg_match('/\A([a-f0-9]{32}),([0-9]{1,4}),([0-9]{0,4}),([0-9]{1,4})\z/D',
            (string) get_option(self::COMPLETION, ''), $counts) || $state['active'] !== $counts[1] || $state['pending'] !== null) {
            return;
        }
        [, , $retained, $reused, $written] = $counts;
        if ((int) $retained + (int) $written !== array_sum(array_column($state['documents'], 'passages')) ||
            ($reused !== '' && (int) $reused > (int) $written)) {
            return;
        }
        $message = $reused === ''
            /* translators: %d: processed passages in a build approved before reuse counts were available. */
            ? sprintf(__('Indexing complete. %d passages processed.', 'aurora-reference-basic'), (int) $written)
            : sprintf(
                /* translators: 1: unchanged passages, 2: passages reusing embeddings, 3: passages with new embeddings. */
                __('Indexing complete. %1$d carried forward · %2$d with reused embeddings · %3$d with newly generated embeddings',
                    'aurora-reference-basic'),
                (int) $retained, (int) $reused, (int) $written - (int) $reused
            );
        echo '<div class="notice notice-success inline" data-basic-index-complete><p><span role="status">' . esc_html($message) . '</span> ';
        self::embeddingHelp();
        echo '</p></div>';
    }

    private static function status(array $state, bool $ready): void
    {
        $build = $state['pending'];
        ?>
        <section class="tcrc-dash-panel">
            <h2><?php echo $build ? 'Publishing' : ($ready ? 'Ready for research' : 'Published library'); ?></h2>
            <?php if ($build): ?>
                <?php $progress = Library::indexProgress($state); ?>
                <progress data-basic-index-progress aria-label="Passages indexed" max="<?php echo esc_attr((string) max(1, (int) $progress['total'])); ?>"
                    value="<?php echo (int) $progress['written']; ?>"></progress>
                <?php self::embeddingHelp(); ?>
                <p data-basic-index-status role="status"><?php echo esc_html($progress['reused'] === null
                    ? sprintf(
                        /* translators: 1: number of passages processed, 2: total number of passages. */
                        __('%1$d of %2$d passages processed.', 'aurora-reference-basic'),
                        $progress['written'], $progress['total']
                    )
                    : sprintf(
                        /* translators: 1: unchanged, 2: reused embeddings, 3: newly indexed, 4: passages to process. */
                        __('%1$d carried forward · %2$d with reused embeddings · %3$d newly indexed · %4$d remaining', 'aurora-reference-basic'),
                        $progress['retained'], $progress['reused'], $progress['written'] - $progress['reused'],
                        $progress['total'] - $progress['written']
                    )); ?></p>
                <?php if (!isset($state['damaged'])): ?>
                    <p>The existing publication stays available until indexing completes.</p>
                <?php endif; ?>
                <?php if (isset($state['damaged'], $build['reuse_index'])): ?>
                    <p>Cancel this update and review the index rebuild.</p>
                <?php elseif (isset($build['metered_actor']) && usage_ledger()->indexInterrupted($build['id'])): ?>
                    <p>Indexing stopped before all results were saved. Usage is recorded in <a href="<?php echo esc_url(dashboard_url('usage')); ?>">Usage</a>.
                        Cancel this build and review it before starting a new one.</p>
                <?php else: ?>
                    <?php self::openForm('advance', '', $build['id']); ?>
                        <p><button class="button button-primary" type="submit">Continue indexing</button></p>
                    </form>
                <?php endif; ?>
                <?php self::openForm('cancel', '', $build['id']); ?>
                    <p><button class="button" type="submit">Cancel build</button></p>
                </form>
            <?php elseif ($state['retired']): ?>
                <p data-basic-index-status role="status">Finishing the publication update…</p>
                <?php self::openForm('cleanup', '', $state['retired'][0]); ?>
                    <p><button class="button" type="submit" hidden>Try cleanup again</button></p>
                </form>
            <?php elseif ($ready): ?>
                <p><a href="<?php echo esc_url(dashboard_url('research')); ?>">Open research assistant</a></p>
            <?php elseif ($state['active'] !== null): ?>
                <p>The published library needs a new index.
                    <a href="<?php echo esc_url(self::url(['review' => reset($state['documents'])['revision']])); ?>">Review the rebuild</a>.</p>
            <?php else: ?>
                <p>Review and publish a document to prepare the library for research.</p>
            <?php endif; ?>
        </section>
        <?php
    }

    private static function upload(?array $replace, Library $library): void
    {
        ?>
        <section class="tcrc-dash-panel">
        <h2><?php echo esc_html($replace ? __('Upload a new edition', 'aurora-reference-basic') : __('Upload', 'aurora-reference-basic')); ?></h2>
        <p>Choose a TXT or Markdown file, or paste text. Review the passages before publishing.</p>
        <?php self::openForm('save', $replace['revision'] ?? ''); ?>
            <table class="form-table" role="presentation">
                <tr><th><?php setting_label('document-upload-file', 'Document', 'aurora-basic-document',
                    ['Upload a UTF-8 TXT or Markdown file, or paste the original text below. Aurora prepares searchable passages for review.']); ?></th><td>
                    <input id="aurora-basic-document" type="file" name="document" accept=".txt,.md,text/plain,text/markdown">
                    <p class="description">UTF-8 TXT or Markdown. Maximum <?php echo esc_html(size_format(min(wp_max_upload_size(), TextDocument::MAX_BYTES))); ?>.</p>
                </td></tr>
                <tr><th><label for="aurora-basic-title">Title</label></th><td>
                    <input id="aurora-basic-title" name="title" type="text" class="regular-text" required maxlength="200" value="<?php echo esc_attr($replace['title'] ?? ''); ?>">
                </td></tr>
                <tr><th><label for="aurora-basic-text">Or paste text</label></th><td>
                    <textarea id="aurora-basic-text" name="text" class="large-text" rows="6"><?php
                    // Revisions can also be used as the starting point for a corrected draft.
                    if ($replace && self::adminInput('edit') === '1') {
                        echo esc_textarea($library->original($replace));
                    } ?></textarea>
                </td></tr>
            </table>
            <p><button type="submit" class="button button-primary">Upload document</button></p>
        </form>
        <?php if (!$replace): ?>
            <details><summary>Import a prepared document</summary>
            <?php self::openForm('import-prepared'); ?>
            <p><label for="aurora-prepared-document">Prepared document file</label>
                <input id="aurora-prepared-document" type="file" name="prepared_document" accept=".json,application/json" required></p>
            <?php settings_help('prepared-import', 'Prepared-document import', [
                'Import' => 'Creates a private draft with the original and reviewed passages. You can inspect it before publishing.',
            ]); ?>
            <p><button type="submit" class="button">Import for local review</button></p>
            </form></details>
        <?php endif; ?>
        </section>
        <?php
    }

    private static function listing(Library $library, array $state): void
    {
        $page = max(1, min(9999, (int) self::adminInput('document_page')));
        $rows = $library->recent($page);
        $published = array_column($state['documents'], 'revision');
        $unavailable = $page === 1 ? $library->unavailableSelections($state) : [];
        $deletion = $state['deletion'] ?? null;
        $shown = false;
        ?>
        <section class="tcrc-dash-panel">
            <h2>Documents</h2>
            <?php if (!$rows && !$unavailable && $deletion === null): ?><p>No documents on this page.</p>
            <?php else: ?>
            <table class="widefat striped"><thead><tr><th>Document</th><th>Status</th><th>Actions</th></tr></thead><tbody>
            <?php foreach (array_slice($rows, 0, 20) as $row): ?>
                <?php $removing = Library::deleting($state, $row['document_id'], $row['revision']); ?>
                <tr data-basic-document-row>
                    <td><?php if ($removing): echo esc_html($row['title']); else: ?>
                        <a href="<?php echo esc_url(self::url(['review' => $row['revision']])); ?>"><?php echo esc_html($row['title']); ?></a>
                        <?php endif; ?>
                        <br><small><?php echo esc_html(self::edition($row)); ?></small></td>
                    <td><?php echo esc_html($removing ? 'Removing…' : self::publicationStatus($row, $state)); ?></td>
                    <td><?php if ($removing && !$shown) {
                        self::deletionProgress($deletion);
                        $shown = true;
                    } elseif ($deletion === null) {
                        self::deletionButtons($row, $state);
                    } ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($page === 1): ?>
                <?php foreach ($unavailable as $selected): ?>
                    <tr><td><?php echo esc_html($selected['title']); ?></td><td>Original unavailable</td>
                        <td>
                            <?php if (in_array($selected['revision'], $published, true)): ?>
                                <a href="<?php echo esc_url(self::url(['review' => $selected['revision']])); ?>"><?php esc_html_e('Review publication', 'aurora-reference-basic'); ?></a>
                            <?php endif; ?>
                            <?php if (Library::deleting($state, $selected['document_id'], $selected['revision']) && !$shown) {
                                self::deletionProgress($deletion);
                                $shown = true;
                            } elseif ($deletion === null) {
                                self::deletionButtons($selected, $state);
                            } ?>
                        </td></tr>
                <?php endforeach; ?>
            <?php endif; ?>
            <?php if ($deletion !== null && !$shown): ?>
                <tr><td><?php echo esc_html($deletion['title'] ?? ($deletion['document'] === null ? 'Library' : 'Selected document')); ?></td>
                    <td>Removing…</td><td><?php self::deletionProgress($deletion); ?></td></tr>
            <?php endif; ?>
            </tbody></table>
            <?php endif; ?>
            <?php if ($page > 1): ?><a class="button" href="<?php echo esc_url(self::url(['document_page' => $page - 1])); ?>">Previous</a><?php endif; ?>
            <?php if (count($rows) > 20): ?><a class="button" href="<?php echo esc_url(self::url(['document_page' => $page + 1])); ?>">Next</a><?php endif; ?>
            <?php if ($deletion === null): ?>
            <details class="aurora-document-disclosure">
                <summary>Remove all library data</summary>
                <p>Permanently delete all stored documents, editions and index data. Basic keeps spending records, unresolved charges and site settings.</p>
                <?php self::deletionButton('delete-library', $state['generation'], 'Empty the library',
                    'Permanently delete all documents, editions and indexes in Aurora Reference Basic?', '', $library->storedEditionCount()); ?>
            </details>
            <?php endif; ?>
        </section>
        <?php
    }

    private static function withdrawForm(string $revision, int $generation): void
    {
        self::openForm('unpublish', $revision, '', (string) $generation);
        ?>
            <p><button class="button" type="submit">Unpublish</button>
                <?php settings_help('unpublish-delete', 'Unpublishing and deleting', ['Unpublish hides this document and its citations while keeping the source. Delete permanently removes the selected edition or document. Other publications stay available.']); ?></p>
        </form>
        <?php
    }

    private static function review(Library $library, array $state, array $row, bool $ready): void
    {
        $current = ($state['documents'][$row['document_id']]['revision'] ?? null) === $row['revision'];
        $reindex = $current && !$ready;
        $replacement = isset($state['documents'][$row['document_id']]) && !$current;
        $count = (int) $row['passages'];
        $pageSize = 12;
        $page = max(1, min((int) ceil($count / $pageSize), (int) self::adminInput('passage_page')));
        try {
            $prepared = $library->preparedPackage($row);
            $rule = $prepared['constraints'] ?? null;
            $restricted = $rule !== null && PreparedDocument::hasRestrictions($rule);
            $passages = iterator_to_array($library->passages($row, ($page - 1) * $pageSize, $pageSize));
            $requirements = [];
            foreach ($library->reviewedRequired($row) as $from => $targets) {
                $requirements[] = ($from + 1) . ': ' . implode(', ', array_map(static fn (int $part): int => $part + 1, $targets));
            }
        } catch (\RuntimeException|\InvalidArgumentException|\JsonException $error) {
            echo '<p>' . esc_html__('The exact reviewed passages are unavailable.', 'aurora-reference-basic') . '</p>';
            if ($current) {
                self::withdrawForm($row['revision'], $state['generation']);
            }
            self::deletionButtons($library->deletionReview($row['revision'], $state) ?? $row, $state);
            return;
        }
        ?>
        <section class="tcrc-dash-panel">
            <h2>Review passages · <?php echo esc_html($row['title']); ?></h2>
            <p><?php echo esc_html(self::edition($row) . ' · ' . self::publicationStatus($row, $state)); ?>
                <?php settings_help('document-editions', 'Document editions', ['An edition keeps its own original and passage citations. Publish a replacement to update the current edition.']); ?></p>
            <p><?php echo esc_html(sprintf(
                /* translators: %d: number of passages. */
                _n('%d passage', '%d passages', $count, 'aurora-reference-basic'), $count
            )); ?></p>
            <?php if ($prepared !== null): ?>
                <p>Imported preparation. This edition keeps its reviewed boundaries and relationships.</p>
                <?php if ($restricted): ?>
                    <p><strong>Retained source restrictions.</strong> Basic keeps these for prepared export. Research in Basic uses your local library access settings without applying these restrictions.</p>
                    <?php foreach ($rule['applicability'] as $condition): ?>
                        <p><?php echo esc_html($condition['dimension'] . ' · ' . implode(', ', $condition['values'])); ?></p>
                    <?php endforeach; ?>
                    <p><?php echo esc_html('Effective from ' . ($rule['effective_from'] ?? 'unspecified') .
                        ' · Through ' . ($rule['effective_to'] ?? 'unspecified')); ?></p>
                <?php endif; ?>
            <?php endif; ?>
            <div class="aurora-document-review">
            <section class="aurora-document-viewer" aria-label="Document viewer">
                <div class="aurora-document-toolbar">
                    <div class="aurora-document-actions">
                        <?php if ($prepared !== null && $row['kind'] === 'pdf'): ?>
                            <?php self::openForm('download-prepared-original', $row['revision']); ?>
                            <button type="submit" class="button">Download original PDF</button></form>
                        <?php endif; ?>
                        <?php self::openForm('export-prepared', $row['revision']); ?>
                        <button type="submit" class="button">Export prepared document<?php
                            echo esc_html($row['kind'] === 'paste' ? ' as TXT' : '');
                        ?></button>
                        <?php settings_help('prepared-export', 'Prepared-document export', [
                            'Export' => 'Downloads the original and reviewed passage structure for import into a compatible Aurora Reference edition.',
                        ]); ?></form>
                    </div>
                    <nav aria-label="Reviewed passage pages">
                        <?php if ($page > 1): ?><a class="button" href="<?php echo esc_url(self::url(['review' => $row['revision'], 'passage_page' => $page - 1])); ?>">Previous passages</a><?php endif; ?>
                        <span><?php echo esc_html(sprintf('Page %d of %d', $page, (int) ceil($count / $pageSize))); ?></span>
                        <?php if ($count > $page * $pageSize): ?><a class="button" href="<?php echo esc_url(self::url(['review' => $row['revision'], 'passage_page' => $page + 1])); ?>">More passages</a><?php endif; ?>
                    </nav>
                </div>
                <div class="aurora-document-text aurora-document-passages" tabindex="0" role="region" aria-label="Reviewed passages">
                <?php foreach ($passages as $ordinal => $passage): ?>
                    <article class="aurora-passage-card">
                        <header>
                            <strong><?php echo esc_html(sprintf(
                                /* translators: %d: passage number. */
                                __('Passage %d', 'aurora-reference-basic'), $ordinal + 1
                            )); ?></strong>
                            <span><?php echo esc_html(sprintf(
                                /* translators: 1: first line, 2: last line. */
                                __('Lines %1$d–%2$d', 'aurora-reference-basic'), $passage['line_start'], $passage['line_end']
                            )); ?></span>
                        </header>
                        <?php if ($prepared !== null): $part = $prepared['passages'][$ordinal]; ?>
                            <p><?php echo esc_html($part['locator'] . ($part['label'] === null ? '' : ' · ' . $part['label'])); ?></p>
                            <?php if ($part['references']): ?><p><?php echo esc_html('Required passages · ' . implode(', ',$part['references'])); ?></p><?php endif; ?>
                            <?php if ($part['parent'] !== null): ?><p><?php echo esc_html('Structural parent · ' . $part['parent']); ?></p><?php endif; ?>
                            <?php if ($passage['physical_pages']): ?><p><?php echo esc_html('PDF pages · ' . implode(', ', $passage['physical_pages'])); ?></p><?php endif; ?>
                            <?php foreach ($passage['reviewed_headings'] ?? [] as $heading): ?>
                                <p><?php echo esc_html($heading['text']); ?></p>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        <pre><?php
                        // HTML consumes the first newline in a pre element.
                        echo "\n";
                        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Encode existing entities too so this renders the exact source text.
                        echo htmlspecialchars($passage['excerpt'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    ?></pre>
                    </article>
                <?php endforeach; ?>
                </div>
            </section>
            <section class="aurora-document-checklist" aria-label="Publication controls">
            <?php if ($prepared === null): ?>
                <p><a class="button" href="<?php echo esc_url(self::url(['replace' => $row['revision']])); ?>">Upload a new edition</a>
                <a class="button" href="<?php echo esc_url(self::url(['replace' => $row['revision'], 'edit' => '1'])); ?>">Edit text in a new draft</a></p>
            <?php endif; ?>
            <?php if ($reindex && !$state['pending'] && !$state['retired']): ?>
                <?php self::openForm('publish', $row['revision'], '', (string) $state['generation']); ?>
                    <?php if (OpenAIProvider::selected()): ?>
                        <p>Approve sending passages from all currently published documents to OpenAI for paid indexing.</p>
                        <p><button class="button button-primary" type="submit">Approve OpenAI indexing</button></p>
                    <?php else: ?>
                        <p>Rebuild the current publication for local research. The published revisions stay in place until the replacement index completes.</p>
                        <p><button class="button button-primary" type="submit">Approve local index rebuild</button></p>
                    <?php endif; ?>
                </form>
            <?php endif; ?>
            <?php if ($current): ?>
                <?php self::withdrawForm($row['revision'], $state['generation']); ?>
            <?php elseif (isset($state['damaged'])): ?>
                <p>Rebuild the published index before publishing changes.</p>
            <?php elseif (!$state['pending'] && !$state['retired']): ?>
                <?php self::openForm('publish', $row['revision'], '', (string) $state['generation']); ?>
                    <?php if ($restricted): ?>
                        <p><label><input type="checkbox" name="acknowledge_restrictions" value="1" required>
                            I approve publication within this library's audience. Basic will preserve the original restrictions for export and will not use them to filter research.</label></p>
                    <?php endif; ?>
                    <p><button class="button button-primary" type="submit"><?php echo esc_html($replacement ? 'Publish replacement' : 'Publish'); ?></button>
                    <?php self::publicationHelp(); ?></p>
                </form>
            <?php else: ?>
                <p>Finish the current index work before approving another change.</p>
            <?php endif; ?>
            <?php if ($prepared === null): ?>
            <details>
                <summary>Review required relationships</summary>
                <?php settings_help('document-relationships', 'Required relationships',
                    ['Record a relationship when one passage needs another to be interpreted accurately. Printed references alone do not establish a required relationship.']); ?>
                <?php self::openForm('review-required', $row['revision'], '', (string) $state['generation']); ?>
                    <p>List the complete set of reviewed requirements using the passage numbers above. For example, <code>3: 1, 2</code> means passage 3 requires passages 1 and 2. Leave the list blank to remove all reviewed requirements.</p>
                    <p>Saving creates a new draft for review and approval. A heading or a printed reference alone does not establish a reviewed requirement.</p>
                    <label for="aurora-required-passages">Required relationships for this revision</label>
                    <textarea id="aurora-required-passages" name="required" rows="4"><?php echo esc_textarea(implode("\n", $requirements)); ?></textarea>
                    <p><button type="submit" class="button">Save relationships in a new draft</button></p>
                </form>
            </details>
            <?php endif; ?>
            <?php self::deletionButtons($library->deletionReview($row['revision'], $state) ?? $row, $state); ?>
            </section>
            </div>
        </section>
        <?php
    }
}

add_action('admin_post_aurora_reference_basic_documents', [DocumentAdmin::class, 'handle']);
