<?php

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

/** Coordinates Settings and WordPress uninstall through the library's deletion owner. */
final class DataAdmin
{
    private const ACTION = 'aurora_reference_basic_data';
    public const REMOVE = 'aurora_reference_basic_remove_on_uninstall';

    public static function render(): void
    {
        $review = installation_review_action(self::ACTION);
        $library = library();
        $state = $library->state();
        ?>
        <section class="tcrc-dash-panel">
            <h2>Factory reset</h2>
            <?php if (isset($state['deletion']['reset'])): ?>
                <?php self::form('continue-reset', $review); ?>
                    <input type="hidden" name="snapshot" value="<?php echo esc_attr($state['deletion']['id']); ?>">
                    <p role="status">Removing Basic's documents and settings…</p>
                </form>
            <?php elseif (isset($state['deletion'])): ?>
                <p>Finish the current removal in <a href="<?php echo esc_url(DocumentAdmin::url()); ?>">Documents</a> before resetting Basic.</p>
            <?php else: ?>
                <p>Remove all documents, editions, indexes, the saved OpenAI connection, spending approvals and settings, then open first-time setup.</p>
                <p>Basic keeps the financial records needed to account for existing charges. Removing local data does not cancel OpenAI charges or revoke an API key. Manage billing and keys in OpenAI.</p>
                <?php self::form('reset', $review, $state['generation']); ?>
                    <input type="hidden" name="confirmed" value="0">
                    <input type="hidden" name="reviewed_count" value="<?php echo esc_attr((string) $library->storedEditionCount()); ?>">
                    <p><button type="submit" class="button button-link-delete" disabled
                        data-basic-confirm="Permanently remove Basic’s documents and settings and start first-time setup again?">Factory reset Basic</button></p>
                </form>
            <?php endif; ?>
        </section>
        <?php if (!isset($state['deletion']['reset'])): ?>
        <section class="tcrc-dash-panel">
            <h2>WordPress uninstall</h2>
            <p>WordPress normally keeps your Basic data when you deactivate, update or reinstall the plugin. To remove stored data, save the choice below and use Delete on the WordPress Plugins page after deactivating Basic.</p>
            <p>If OpenAI usage is still unconfirmed, Basic keeps the financial records needed to reconcile it. Removing local data does not cancel OpenAI charges or revoke an API key.</p>
            <?php self::form('uninstall-choice', $review, $state['generation']); ?>
                <p><label><input type="checkbox" name="remove" value="1" <?php checked(get_option(self::REMOVE), '1'); ?>> Remove Basic data when I delete the plugin through WordPress</label></p>
                <?php submit_button('Save uninstall preference', 'secondary'); ?>
            </form>
        </section>
        <?php endif;
    }

    private static function form(string $operation, string $review, ?int $generation = null): void
    {
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
            <?php if ($operation === 'continue-reset'): ?>data-basic-reset-step<?php endif; ?>>
            <?php wp_nonce_field($review); ?>
            <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
            <input type="hidden" name="operation" value="<?php echo esc_attr($operation); ?>">
            <?php if ($generation !== null): ?>
                <input type="hidden" name="generation" value="<?php echo esc_attr((string) $generation); ?>">
            <?php endif; ?>
        <?php
    }

    public static function handle(): never
    {
        if (!Policy::administrator() || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die('Data settings require a WordPress administrator.', '', ['response' => 403]);
        }
        $operation = $_POST['operation'] ?? '';
        $nonce = is_string($_POST['_wpnonce'] ?? null) ? wp_unslash($_POST['_wpnonce']) : '';
        $library = library();
        $ledger = usage_ledger();
        try {
            if ($operation === 'continue-reset') {
                $id = sanitize_text_field(wp_unslash($_POST['snapshot'] ?? ''));
                $waiting = $ledger->withExecutionOwner(static function () use ($library, $ledger, $id, $nonce): bool {
                    self::verifyReview($nonce);
                    $work = $library->state()['deletion'] ?? null;
                    if (isset($work['reset'])) {
                        if ($work['id'] !== $id) {
                            throw new \RuntimeException('Refresh Settings to continue the current reset.');
                        }
                        self::step($library, $ledger, $work);
                    }
                    return true;
                }, false) === null;
                $pending = isset($library->state()['deletion']['reset']);
                wp_send_json_success(['waiting' => $waiting, 'setup' => $pending ? null : SetupWizard::url()]);
            }
            $ledger->withExecutionOwner(static function () use ($operation, $library, $nonce): void {
                self::verifyReview($nonce);
                $state = $library->state();
                if (isset($state['deletion']['reset']) || (string) $state['generation'] !== ($_POST['generation'] ?? null)) {
                    throw new \RuntimeException('Settings changed. Refresh the page and review your choice again.');
                }
                if ($operation === 'reset') {
                    $count = filter_var($_POST['reviewed_count'] ?? '', FILTER_VALIDATE_INT);
                    if ($count === false) {
                        throw new \RuntimeException('Refresh Settings and confirm the reset again.');
                    }
                    $library->beginLibraryDeletion($state['generation'], $count, ($_POST['confirmed'] ?? '') === '1', true);
                    return;
                }
                if ($operation !== 'uninstall-choice') {
                    throw new \RuntimeException('Choose a supported data setting.');
                }
                if (($_POST['remove'] ?? '') === '1') {
                    update_option(self::REMOVE, '1', false);
                } else {
                    delete_option(self::REMOVE);
                }
            });
        } catch (\RuntimeException|\JsonException $error) {
            if ($operation === 'continue-reset') {
                wp_send_json_error(['message' => $error->getMessage()], 409);
            }
            wp_die(esc_html($error->getMessage()), '', ['response' => 409, 'back_link' => true]);
        }
        wp_safe_redirect(dashboard_url('data'), 303);
        exit;
    }

    private static function verifyReview(string $nonce): void
    {
        if (!wp_verify_nonce($nonce, installation_review_action(self::ACTION))) {
            throw new \RuntimeException('Settings changed. Refresh the page and review your choice again.');
        }
    }

    private static function step(Library $library, UsageLedger $ledger, array $work, bool $uninstall = false): void
    {
        $ledger->recoverInterrupted();
        $library->continueDeletion($work['id'], $ledger, static function (int $generation) use ($ledger, $uninstall): void {
            $ledger->resetSettings($generation);
            delete_option(Policy::WEBSITE);
            delete_option(DocumentAdmin::COMPLETION);
            global $wpdb;
            if ($wpdb->delete($wpdb->options, ['option_name' => GuestResearch::COUNTERS]) === false) {
                throw new \RuntimeException('Basic could not clear visitor limits. Refresh to continue.');
            }
            SetupWizard::clearSettings();
            if (get_option(Policy::WEBSITE, false) !== false || SetupWizard::pending()) {
                throw new \RuntimeException('Basic could not clear its settings. Refresh to continue.');
            }
            if (!$uninstall) {
                delete_option(self::REMOVE);
                SetupWizard::markFreshInstall();
                if (!SetupWizard::pending() || get_option(self::REMOVE, false) !== false) {
                    throw new \RuntimeException('Basic could not save first-time setup. Refresh to continue.');
                }
            }
        });
    }

    public static function uninstall(): void
    {
        if (is_multisite() || !in_array(get_option(self::REMOVE), ['1', 'drop-all', 'retain-usage'], true)) {
            return;
        }
        if (!Policy::administrator() || !current_user_can('delete_plugins')) {
            throw new \RuntimeException('A WordPress administrator must delete Basic to remove its data.');
        }
        $library = library();
        $ledger = usage_ledger();
        $ledger->withExecutionOwner(static function () use ($library, $ledger): void {
            global $wpdb;
            if (get_option(self::REMOVE) === '1') {
                $deadline = hrtime(true) + 8_000_000_000;
                do {
                    $state = $library->state();
                    $work = $state['deletion'] ?? null;
                    if ($work === null) {
                        $library->beginLibraryDeletion($state['generation'], $library->storedEditionCount(), true, true);
                    } else {
                        self::step($library, $ledger, $work, true);
                        if (isset($work['reset']) && !isset($library->state()['deletion'])) {
                            $finish = $ledger->hasUnresolvedUsage() ? 'retain-usage' : 'drop-all';
                            update_option(self::REMOVE, $finish, false);
                            if (get_option(self::REMOVE) !== $finish) {
                                throw new \RuntimeException('Basic could not save the uninstall progress.');
                            }
                            break;
                        }
                    }
                } while (hrtime(true) < $deadline);
                if (get_option(self::REMOVE) === '1') {
                    throw new \RuntimeException('Basic is still removing its data. Select Delete again to continue.');
                }
            }
            $tables = array_map(static fn (string $name): string => $wpdb->prefix . 'aurora_reference_basic_' . $name,
                ['documents', 'indexes', 'passages', 'selector']);
            if (get_option(self::REMOVE) === 'drop-all') {
                $tables = array_merge($tables, $ledger->accountingTables());
            }
            $sql = 'DROP TABLE IF EXISTS ' . implode(', ', array_fill(0, count($tables), '%i'));
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The template varies only in the number of %i placeholders. Each plugin-owned table name is bound as an identifier.
            if ($wpdb->query($wpdb->prepare($sql, ...$tables)) === false) {
                throw new \RuntimeException('Basic could not finish removing its data. Select Delete again to continue.');
            }
            delete_option('aurora_reference_basic_schema');
            delete_option('aurora_reference_basic_library');
            SetupWizard::clearSettings();
            // Accounting tables can outlive this installation. Its review identity cannot.
            if ($wpdb->delete($wpdb->options, ['option_name' => INSTALLATION_OPTION]) === false || installation_identity() !== null) {
                throw new \RuntimeException('Basic could not finish removing its data. Select Delete again to continue.');
            }
            delete_option(self::REMOVE);
            get_role('administrator')?->remove_cap(Policy::MANAGE);
        });
    }
}

add_action('admin_post_aurora_reference_basic_data', [DataAdmin::class, 'handle']);
