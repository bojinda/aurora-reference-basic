<?php

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

final class SetupWizard
{
    private const STEPS = ['welcome' => 'Welcome', 'hosting' => 'Hosting', 'provider' => 'OpenAI', 'spending' => 'Spending',
        'documents' => 'Documents', 'ready' => 'Ready'];
    private const PENDING = 'aurora_reference_basic_setup_pending';
    private const OPEN = 'aurora_reference_basic_open_setup';
    private const FINISH = 'aurora_reference_basic_finish_setup';

    public static function markFreshInstall(): void
    {
        add_option(self::PENDING, '1', '', false);
    }

    public static function clearSettings(): void
    {
        global $wpdb;
        delete_option(self::PENDING);
        // These activation notices are scoped to Basic and individual administrators.
        $prefix = '_transient_' . self::OPEN;
        $options = $wpdb->get_col($wpdb->prepare(
            'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like($prefix) . '%'
        ));
        foreach ($options as $option) {
            $user = substr($option, strlen($prefix));
            if (ctype_digit($user)) {
                delete_transient(self::OPEN . $user);
            }
        }
        delete_transient(self::OPEN . get_current_user_id());
    }

    public static function scheduleOpening(): void
    {
        // WordPress may already have cached the activating user's capabilities for this request.
        $actor = wp_get_current_user();
        if (in_array('administrator', $actor->roles, true) && user_can($actor, 'manage_options') &&
            !wp_doing_ajax() && !(defined('WP_CLI') && WP_CLI) && DocumentAdmin::adminInput('action') === 'activate') {
            set_transient(self::OPEN . get_current_user_id(), '1', MINUTE_IN_SECONDS * 5);
        }
    }

    public static function openAfterActivation(): void
    {
        $key = self::OPEN . get_current_user_id();
        if (Policy::administrator() && self::pending() && get_transient($key) === '1') {
            delete_transient($key);
            wp_safe_redirect(self::url(), 303);
            exit;
        }
    }

    public static function isRequest(string $tab): bool
    {
        return self::pending() && in_array($tab, ['', 'setup'], true);
    }

    public static function pending(): bool
    {
        return get_option(self::PENDING) === '1';
    }

    public static function finish(): void
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact HTTP method comparison.
        if (!Policy::administrator() || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die('Access denied.', '', ['response' => 403]);
        }
        $nonce = is_string($_POST['_wpnonce'] ?? null) ? wp_unslash($_POST['_wpnonce']) : '';
        try {
            usage_ledger()->withExecutionOwner(static function () use ($nonce): void {
                $review = installation_review_action(self::FINISH . ':' . library()->state()['generation']);
                if (!wp_verify_nonce($nonce, $review)) {
                    throw new \RuntimeException('Setup changed. Open the current setup page and review it again.');
                }
                delete_option(self::PENDING);
            });
        } catch (\RuntimeException $error) {
            wp_die(esc_html($error->getMessage()), '', ['response' => 409, 'back_link' => true]);
        }
        wp_safe_redirect(dashboard_url('research'), 303);
        exit;
    }

    public static function url(string $step = 'welcome'): string
    {
        return dashboard_url('setup', ['step' => $step]);
    }

    public static function render(): void
    {
        $step = DocumentAdmin::adminInput('step');
        if (!array_key_exists($step, self::STEPS)) {
            $step = 'welcome';
        }
        $steps = array_keys(self::STEPS);
        $number = array_search($step, $steps, true);
        ?>
        <div class="wrap aurora-setup-wrap">
        <article class="aurora-setup" aria-labelledby="aurora-setup-title">
            <header class="aurora-setup-header">
                <div class="aurora-setup-brand"><span class="dashicons dashicons-book-alt" aria-hidden="true"></span>
                <div><h1 id="aurora-setup-title">Aurora Reference</h1><p><?php echo esc_html(self::pending() ? 'First-time setup' : 'Setup guide'); ?></p></div></div>
                <p><?php echo esc_html(sprintf(
                    /* translators: 1: current step, 2: total steps. */
                    __('Step %1$d of %2$d', 'aurora-reference-basic'), $number + 1, count($steps)
                )); ?></p>
            </header>
            <nav aria-label="Setup progress"><ol class="aurora-setup-steps">
                <?php foreach (self::STEPS as $key => $label):
                    $i = array_search($key, $steps, true); ?>
                    <li <?php if ($key === $step): ?>aria-current="step"<?php endif; ?> class="<?php echo $i <= $number ? 'aurora-step-visited' : ''; ?>">
                    <?php if ($key !== $step): ?><a href="<?php echo esc_url(self::url($key)); ?>"><?php echo esc_html($label); ?></a>
                    <?php else: ?><span><?php echo esc_html($label); ?></span><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol></nav>
            <div class="aurora-setup-body">
            <?php if ($step === 'welcome'): ?>
                <h2>Research the documents you trust</h2>
                <p>Aurora Reference gives WordPress administrators a private document library. Search the library or choose a document and follow citations back to the source.</p>
                <p>You can connect your own OpenAI project and set a spending ceiling. You can add documents now or come back to them later.</p>
            <?php elseif ($step === 'hosting'): ?>
                <h2>Check your hosting environment</h2>
                <?php ProviderAdmin::renderHosting(usage_ledger(), OpenAIProvider::credentialProtectionAvailable()); ?>
            <?php elseif (in_array($step, ['provider', 'spending'], true)): ?>
                <?php
                try {
                    if ($step === 'provider') {
                        ProviderAdmin::renderProvider($step);
                    } else {
                        ProviderAdmin::renderUsage($step);
                    }
                } catch (\RuntimeException $error) {
                    echo '<div class="notice notice-error inline"><p>Settings are temporarily unavailable. Check Site Health and try again.</p></div>';
                }
                ?>
            <?php elseif ($step === 'documents'): ?>
                <?php DocumentAdmin::render(); ?>
            <?php else: ?>
                <?php ProviderAdmin::renderReadiness(); ?>
                <p>To add Aurora to your website, <a href="<?php echo esc_url(dashboard_url('website')); ?>">choose website placement and access</a>.</p>
            <?php endif; ?>
            </div>
            <footer class="aurora-setup-actions">
                <div><?php if ($number > 0): ?><a class="button" href="<?php echo esc_url(self::url($steps[$number - 1])); ?>">Back</a><?php endif; ?>
                <?php if ($step !== 'ready'): ?><a href="<?php echo esc_url(dashboard_url('research')); ?>">Leave setup</a><?php endif; ?></div>
                <?php if ($step === 'ready' && self::pending()): ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="<?php echo esc_attr(self::FINISH); ?>">
                        <?php wp_nonce_field(installation_review_action(self::FINISH . ':' . library()->state()['generation'])); ?>
                        <button class="button button-primary" type="submit">Finish configuration</button>
                    </form>
                <?php elseif (isset($steps[$number + 1])): ?>
                    <a class="button <?php echo in_array($step, ['provider', 'spending'], true) ? 'button-secondary' : 'button-primary'; ?>"
                        href="<?php echo esc_url(self::url($steps[$number + 1])); ?>"><?php
                        echo esc_html(in_array($step, ['provider', 'spending'], true) ? 'Continue without saving' : 'Continue');
                    ?></a>
                <?php else: ?>
                    <?php $ready = library()->activeIndexReady(library()->state()); ?>
                    <a class="button button-primary" href="<?php echo esc_url($ready ? dashboard_url('research') : DocumentAdmin::url()); ?>">
                        <?php echo esc_html($ready ? 'Open Research' : 'Open Documents'); ?></a>
                <?php endif; ?>
            </footer>
        </article>
        </div>
        <?php
    }
}

add_action('admin_post_aurora_reference_basic_finish_setup', [SetupWizard::class, 'finish']);
add_action('load-plugins.php', [SetupWizard::class, 'openAfterActivation']);
