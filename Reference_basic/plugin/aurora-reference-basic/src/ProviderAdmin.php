<?php

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

/** WordPress forms for the provider configuration and the existing accounting owner. */
final class ProviderAdmin
{
    private const ACTION = 'aurora_reference_basic_provider';

    private static function posted(string $name): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The ledger verifies review before applying changes. Each consumer validates its exact input.
        return is_string($_POST[$name] ?? null) ? wp_unslash($_POST[$name]) : '';
    }

    private static function number(string $name, int $max = 1_000_000_000): int
    {
        $value = self::posted($name);
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => $max]]);
        if ($number === false || (string) $number !== $value) {
            throw new \InvalidArgumentException('Enter whole numbers within the indicated limits.');
        }
        return $number;
    }

    public static function handle(): void
    {
        if (!Policy::administrator()) {
            wp_die('Provider administration requires a WordPress administrator.', '', ['response' => 403]);
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict comparison of the server-supplied method.
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die('Submit this action from the administration form.', '', ['response' => 405]);
        }
        $nonce = self::posted('_wpnonce');
        $ledger = usage_ledger();
        try {
            $state = library()->state();
            if (isset($state['deletion']['reset'])) {
                throw new \RuntimeException('Wait for the factory reset to finish before changing settings.');
            }
            switch (self::posted('operation')) {
                case 'save-credential':
                case 'remove-credential':
                    $configuration = null;
                    if (self::posted('operation') === 'save-credential') {
                        if (!is_ssl()) {
                            throw new \RuntimeException('Open this administration page over HTTPS before entering a project key.');
                        }
                        $configuration = OpenAIProvider::protect(trim(self::posted('project')), trim(self::posted('project_key')));
                    }
                    $ledger->withExecutionOwner(static function () use ($ledger, $configuration, $nonce): void {
                        if (isset(library()->state()['deletion']['reset'])) {
                            throw new \RuntimeException('Wait for the factory reset to finish before changing settings.');
                        }
                        $ledger->recoverInterrupted();
                        $ledger->changeOpenAIConfiguration($configuration, self::number('revision', PHP_INT_MAX), reviewNonce: $nonce);
                    });
                    break;
                case 'configure':
                    $spending = self::posted('spending');
                    if (!in_array($spending, ['approve', 'save'], true)) {
                        throw new \InvalidArgumentException('Choose how to save the spending settings.');
                    }
                    $approve = $spending === 'approve';
                    if ($approve && self::posted('consent') !== '1') {
                        throw new \RuntimeException('Confirm the OpenAI data transfer and spending approval.');
                    }
                    $limits = [
                        'money' => self::money(self::posted('monthly_usd')),
                        'tokens' => self::number('tokens'),
                        'daily' => self::number('daily'),
                        'mode' => self::posted('research_mode'),
                        'index' => $approve,
                        'research' => $approve,
                    ];
                    if ($approve && ($limits['money'] === 0 || $limits['tokens'] === 0)) {
                        throw new \InvalidArgumentException('Enter monthly spending and token ceilings above zero to approve paid work.');
                    }
                    $ledger->withExecutionOwner(static function () use ($ledger, $limits, $approve, $nonce): void {
                        if (isset(library()->state()['deletion']['reset'])) {
                            throw new \RuntimeException('Wait for the factory reset to finish before changing settings.');
                        }
                        $ledger->recoverInterrupted();
                        $ledger->configure($limits, $approve, self::number('revision', PHP_INT_MAX), $nonce);
                    });
                    break;
                case 'pause':
                    $ledger->pause($nonce);
                    break;
                default:
                    throw new \InvalidArgumentException('Choose a supported provider action.');
            }
        } catch (\InvalidArgumentException|\RuntimeException $error) {
            wp_die(esc_html($error->getMessage()), '', ['response' => 400, 'back_link' => true]);
        } catch (\Throwable $error) {
            wp_die('Provider settings could not be updated. Inspect the current state before trying again.',
                '', ['response' => 503, 'back_link' => true]);
        }
        $step = self::posted('setup_step');
        $tab = in_array(self::posted('operation'), ['save-credential', 'remove-credential'], true) ? 'provider' : 'usage';
        $url = in_array($step, ['provider', 'spending'], true) ? SetupWizard::url($step) : dashboard_url($tab);
        if ($step === 'provider' && self::posted('operation') === 'save-credential') {
            $url = SetupWizard::url('spending');
        } elseif ($step === 'spending' && self::posted('operation') === 'configure') {
            $url = SetupWizard::url('documents');
        }
        wp_safe_redirect(add_query_arg('saved', '1', $url), 303);
        exit;
    }

    private static function form(string $operation, string $step, string $review, array $fields = []): void
    {
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field($review); ?>
            <?php foreach (['action' => self::ACTION, 'operation' => $operation, 'setup_step' => $step] + $fields as $name => $value): ?>
                <input type="hidden" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr((string) $value); ?>">
            <?php endforeach; ?>
        <?php
    }

    private static function notice(): void
    {
        if (DocumentAdmin::adminInput('saved') === '1') {
            echo '<div class="notice notice-success inline"><p>Settings updated.</p></div>';
        }
    }

    public static function renderProvider(string $step = ''): void
    {
        self::notice();
        $ledger = usage_ledger();
        $status = self::currentStatus($ledger);
        $project = $status['configured_project'];
        $authority = $status['authority'];
        $paused = !$authority['index'] && !$authority['research'];
        $protected = OpenAIProvider::credentialProtectionAvailable();
        $readable = false;
        if ($project !== null && $protected) {
            try {
                OpenAIProvider::authority($ledger->openAIConfiguration());
                $readable = true;
            } catch (\RuntimeException $error) {
                // A restored site can have different WordPress secret keys.
            }
        }
        $hasCredential = $project !== null || isset($authority['provider_authority']);
        $editable = is_ssl() && $protected;
        ?>
        <section class="tcrc-dash-panel">
            <h2>Connect your OpenAI account</h2>
            <?php if ($project !== null): ?>
                <p>OpenAI connection · <strong><?php echo esc_html($project); ?></strong> ·
                    <?php echo esc_html($readable ? 'API key saved' : 'Stored key unavailable'); ?></p>
            <?php else: ?>
                <ol>
                    <li>Create or choose a project in the OpenAI API platform and copy its project ID.
                        <a href="https://help.openai.com/en/articles/9186755-managing-projects-in-the-api-platform">OpenAI project setup guide</a></li>
                    <li>Create an API key for that project and enter it below.
                        <a href="https://platform.openai.com/api-keys">OpenAI API keys</a></li>
                </ol>
                <p>OpenAI bills your project directly. Save your connection before approving spending.</p>
            <?php endif; ?>
            <?php if (!OpenAIProvider::liveEnabled()): ?>
                <p>Live OpenAI execution is disabled in this installer. The connection is saved locally without contacting OpenAI.</p>
            <?php endif; ?>
            <?php if (OpenAIProvider::liveEnabled()): ?>
                <p>Basic can contact OpenAI after spending approval and a separate indexing or research action. Saving the connection does not contact OpenAI.</p>
            <?php endif; ?>
            <?php if (!$protected): ?>
                <p>Ask your host or site owner to enable PHP Sodium and check the WordPress secret keys.</p>
            <?php endif; ?>
            <?php if (!is_ssl()): ?><p>Open this page over HTTPS to enter or change an API key.</p><?php endif; ?>
            <?php if (!$hasCredential && $editable && $paused): ?>
                <?php self::credentialForm($step, $status['settings_review'], $authority['revision'], '', false); ?>
            <?php elseif ($hasCredential): ?>
                <details>
                    <summary>Manage saved connection</summary>
                    <?php if (!$paused): ?>
                        <p><a href="<?php echo esc_url(dashboard_url('usage')); ?>">Pause spending</a> before changing the project or key.</p>
                    <?php elseif ($status['open'] !== []): ?>
                        <p>Basic is checking outstanding requests. Wait a moment and refresh before changing the connection.</p>
                    <?php else: ?>
                        <?php if ($editable) { self::credentialForm($step, $status['settings_review'], $authority['revision'], $project ?? '', true); } ?>
                        <?php self::form('remove-credential', $step, $status['settings_review'], ['revision' => $authority['revision']]); ?>
                            <p>Remove the key from Aurora. Revoke it in OpenAI to invalidate it there.</p>
                            <?php submit_button('Remove OpenAI key', 'secondary'); ?>
                        </form>
                    <?php endif; ?>
                </details>
            <?php endif; ?>
        </section>
        <?php
    }

    private static function credentialForm(string $step, string $review, int $revision, string $project, bool $replace): void
    {
        ?>
        <fieldset class="aurora-connection">
            <legend>Project and API key</legend>
            <?php self::form('save-credential', $step, $review, ['revision' => $revision]); ?>
                <p><?php setting_label('project', 'OpenAI project ID', 'tcrc-hosted-project',
                    ['The OpenAI project to use for embedding and research requests.']); ?>
                    <input type="text" id="tcrc-hosted-project" name="project" value="<?php echo esc_attr($project); ?>"
                        required maxlength="105" placeholder="proj_…" autocapitalize="off" spellcheck="false"></p>
                <p><?php setting_label('credential', 'OpenAI API key', 'tcrc-hosted-credential',
                    ['Save the OpenAI project key privately. Treat it like a password. OpenAI bills the associated project directly.']); ?>
                    <input type="password" id="tcrc-hosted-credential" name="project_key"
                        required maxlength="520" autocomplete="new-password"></p>
                <?php submit_button($replace ? 'Replace OpenAI key' : ($step === '' ? 'Save OpenAI connection' : 'Save connection and continue'), 'secondary'); ?>
            </form>
        </fieldset>
        <?php
    }

    private static function money(string $value): int
    {
        if (!preg_match('/\A(0|[1-9][0-9]{0,3})(?:\.([0-9]{1,6}))?\z/D', $value, $parts)) {
            throw new \InvalidArgumentException('Enter a USD amount with up to six decimal places.');
        }
        $micro = (int) $parts[1] * 1_000_000 + (int) str_pad($parts[2] ?? '', 6, '0');
        if ($micro > 1_000_000_000) {
            throw new \InvalidArgumentException('The monthly spending ceiling can be at most $1,000 USD.');
        }
        return $micro;
    }

    private static function moneyInput(int $micro): string
    {
        $fraction = rtrim(str_pad((string) ($micro % 1_000_000), 6, '0', STR_PAD_LEFT), '0');
        return intdiv($micro, 1_000_000) . '.' . str_pad($fraction, 2, '0');
    }

    private static function usd(int $micro): string
    {
        $amount = self::moneyInput($micro);
        return '$' . preg_replace('/\B(?=(\d{3})+\.)/', ',', $amount);
    }

    public static function renderHosting(UsageLedger $ledger, bool $protected): void
    {
        try {
            $ledger->checkHosting();
            $database = true;
        } catch (\RuntimeException $error) {
            $database = false;
        }
        $checks = [
            'Secure WordPress administration (HTTPS)' => [is_ssl(), 'Open WordPress administration over HTTPS.'],
            'Private credential storage' => [$protected, 'Check PHP Sodium and the WordPress secret keys before saving a key.'],
            'OpenAI connection support' => [OpenAIProvider::localTransportAvailable(), 'Check PHP cURL with TLS and the WordPress outbound HTTP policy.'],
            'Database' => [$database, 'Use a supported MySQL or MariaDB database with InnoDB tables.'],
        ];
        ?>
        <dl class="aurora-hosting-checks">
            <?php foreach ($checks as $label => [$passed, $detail]): ?>
                <div><dt><?php echo esc_html($label); ?></dt><dd>
                     <?php if ($passed): ?><strong class="aurora-setup-verified">Passed locally</strong>
                     <?php else: ?><?php echo esc_html($detail); ?><?php endif; ?>
                </dd></div>
            <?php endforeach; ?>
        </dl>
        <p>These checks run in WordPress and make no request to OpenAI.</p>
        <?php
    }

    private static function currentStatus(UsageLedger $ledger): array
    {
        if ($ledger->supportsIndexPublication()) {
            $ledger->withExecutionOwner(static fn () => $ledger->recoverInterrupted(), false);
        }
        return $ledger->status(includeSettingsReview: true);
    }

    public static function renderUsage(string $step = ''): void
    {
        self::notice();
        $ledger = usage_ledger();
        $status = self::currentStatus($ledger);
        $authority = $status['authority'];
        $paused = !$authority['index'] && !$authority['research'];
        $usage = $ledger->monthlyOpenAIUsage();
        $default = $authority['mode'] ?? ResearchModes::DEFAULT;
        $options = ResearchModes::options();
        $hasKey = $status['configured_project'] !== null;
        ?>
        <section class="tcrc-dash-panel">
            <h2><?php echo $step === '' ? 'Spending and query limits' : 'Control your spending'; ?></h2>
            <?php if ($step === ''): ?>
                <div class="aurora-usage-summary">
                    <h3>Usage this month</h3>
                    <p><strong><?php echo $paused ? 'Spending paused' : 'Spending approved'; ?></strong>
                        · <?php echo esc_html($usage['month'] . ' · ' . $usage['zone']); ?></p>
                    <?php usage_meter('Monthly spending', (int) $usage['totals']['money'], $authority['money'],
                        'Confirmed charges and estimates for indexing and research count. The allowance resets at the start of the month in ' . $usage['zone'] . '.',
                        static fn (int $value): string => self::usd($value) . ' USD'); ?>
                    <?php usage_meter('Monthly tokens', (int) $usage['totals']['tokens'], $authority['tokens'],
                        'Input and output tokens recorded for indexing and research across this site. Resets monthly in ' . $usage['zone'] . '.'); ?>
                    <?php usage_meter('Questions today', $usage['questions'], $authority['daily'] ?: null,
                        'Metered research requests with confirmed or estimated usage count. Local lookups and released reservations do not count. Resets at midnight in ' . $usage['zone'] . '.'); ?>
                    <p>Confirmed OpenAI usage <?php echo esc_html(self::usd((int) $usage['totals']['confirmed'])); ?> USD.
                        Estimated usage <?php echo esc_html(self::usd((int) $usage['totals']['estimated'])); ?> USD.</p>
                </div>
                <?php if ($authority['fault']): ?>
                    <p>Basic paused spending after an unexpected provider usage report. Contact support before approving more spending.</p>
                <?php endif; ?>
            <?php endif; ?>
            <?php if (!OpenAIProvider::liveEnabled()): ?>
                <p>Live OpenAI execution is disabled in this installer. Approval is saved for the current project and settings. It can apply in a live-enabled installer using the same configuration. Use Pause spending to end approval.</p>
            <?php else: ?>
                <p>Paid OpenAI actions require saved approval and available allowance.</p>
            <?php endif; ?>
            <?php if (!$paused): ?>
                <p><?php echo esc_html($authority['index'] && $authority['research'] ? 'Spending approved for indexing and research.' :
                    ($authority['index'] ? 'Spending approved for indexing.' : 'Spending approved for research.')); ?></p>
                <?php self::form('pause', $step, $status['settings_review']); submit_button('Pause spending', 'secondary'); ?></form>
            <?php elseif ($step === '' || $hasKey): ?><p>Spending is paused.</p><?php endif; ?>
            <?php if (!$hasKey): ?>
                <p><a href="<?php echo esc_url($step === '' ? dashboard_url('provider') : SetupWizard::url('provider')); ?>">Connect OpenAI</a> to approve API spending.</p>
            <?php endif; ?>
            <?php self::form('configure', $step, $status['settings_review'], ['revision' => $authority['revision']]); ?>
                <p><?php setting_label('monthly-spending', 'Monthly spending ceiling (USD)', 'aurora-limit-money',
                        ['The most Aurora can set aside each month across indexing and research. A zero dollar ceiling blocks paid work.']); ?><br>
                    <input type="text" inputmode="decimal" id="aurora-limit-money" name="monthly_usd"
                        required maxlength="11" value="<?php echo esc_attr(self::moneyInput($authority['money'])); ?>"></p>
                <?php $ceiling = UsageLedger::indexCeiling($authority);
                if ($ceiling !== null): ?>
                    <p>Your previously approved ceiling for indexing of <?php echo esc_html(self::usd($ceiling)); ?> USD still applies within this overall limit.</p>
                <?php endif; ?>
                <p><?php setting_label('monthly-tokens', 'Monthly token ceiling', 'aurora-limit-tokens',
                        ['Limits the total input and output tokens Aurora can reserve each month. A zero token ceiling blocks paid work.']); ?><br>
                    <input type="number" id="aurora-limit-tokens" name="tokens" required min="0" max="1000000000"
                        step="1" value="<?php echo esc_attr((string) $authority['tokens']); ?>"></p>
                <p><?php setting_label('daily-questions', 'Daily question limit', 'aurora-limit-daily',
                        ['Set this to zero for no separate daily limit. Monthly limits still apply.']); ?><br>
                    <input type="number" id="aurora-limit-daily" name="daily" required min="0" max="1000000000"
                        step="1" value="<?php echo esc_attr((string) $authority['daily']); ?>"></p>
                <p><label for="aurora-research-default">Default research mode</label>
                    <select id="aurora-research-default" name="research_mode" aria-describedby="aurora-research-default-description">
                        <?php foreach ($options as $key => [$label, $description]): ?>
                            <option value="<?php echo esc_attr($key); ?>" data-description="<?php echo esc_attr($description); ?>"
                                <?php selected($default, $key); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php ResearchModes::renderHelp(); ?>
                </p>
                <p id="aurora-research-default-description" aria-live="polite"><?php echo esc_html($options[$default][1]); ?></p>
                <p>OpenAI rates <?php settings_help('openai-rates', 'OpenAI rates', [
                    'Embeddings' => self::usd(OpenAIProvider::EMBEDDING_RATES[0]) . ' USD per million input tokens.',
                    'Evidence selection' => self::usd(LunaSelection::RATES[0]) . ' USD per million input tokens and ' .
                        self::usd(LunaSelection::RATES[1]) . ' USD per million output tokens.',
                    'Answers' => self::usd(OpenAIProvider::ANSWER_RATES[0]) . ' USD per million input tokens and ' .
                        self::usd(OpenAIProvider::ANSWER_RATES[1]) . ' USD per million output tokens.',
                ]); ?></p>
                <?php if ($hasKey): ?>
                    <p>OpenAI bills project <strong><?php echo esc_html($status['configured_project']); ?></strong> directly. Approved indexing sends passages from selected documents that need embeddings. OpenAI research sends your question for embedding, then your question and selected excerpts with citation context for token counting, Luna evidence selection when applicable, and answer generation. Generation requests disable response storage and tools. OpenAI processes the data under its API terms and data controls.</p>
                    <p><label><input type="checkbox" name="consent" value="1"> I consent to these data transfers and approve OpenAI charges for indexing and research within these limits.</label></p>
                    <p><button class="button button-primary" type="submit" name="spending" value="approve"><?php echo esc_html($step === '' ? 'Approve OpenAI spending' : 'Approve spending and continue'); ?></button></p>
                <?php endif; ?>
                <?php if ($paused): ?>
                    <p><button class="button" type="submit" name="spending" value="save"><?php echo esc_html($step === '' ? 'Save settings without approving spending' : 'Save settings and continue without approval'); ?></button></p>
                <?php endif; ?>
            </form>
        </section>
        <?php
    }

    public static function renderReadiness(): void
    {
        $library = library();
        $state = $library->state();
        $ready = $library->activeIndexReady($state);
        $ledger = usage_ledger();
        $status = $ledger->status();
        $authority = $status['authority'];
        $totals = $ledger->monthlyOpenAIUsage()['totals'];
        ?>
        <h2><?php echo esc_html(SetupWizard::pending() ? 'Review your setup' : 'Your workspace is configured'); ?></h2>
        <p><?php echo $ready ? 'Your published documents are indexed.' :
            ($state['active'] === null ? 'To start researching, upload a document, review it and build its index in Documents.' :
                'Review and build the required index in Documents.'); ?>
            <a href="<?php echo esc_url(SetupWizard::url('documents')); ?>">Open Documents</a>.</p>
        <?php if ($state['pending'] !== null): ?><p>An index build is pending. Open Documents to inspect it.</p><?php endif; ?>
        <?php if (!OpenAIProvider::liveEnabled()): ?>
            <p>Research uses the local preview in this version.</p>
        <?php elseif (OpenAIProvider::outboundHttpBlocked()): ?>
            <p>WordPress blocks outbound HTTP to OpenAI. <a href="<?php echo esc_url(SetupWizard::url('provider')); ?>">Review hosting checks</a>.</p>
        <?php elseif (!OpenAIProvider::credentialProtectionAvailable()): ?>
            <p>Credential protection is unavailable. <a href="<?php echo esc_url(SetupWizard::url('hosting')); ?>">Review the hosting checks</a> before entering a key.</p>
        <?php elseif ($status['configured_project'] === null): ?>
            <p><a href="<?php echo esc_url(SetupWizard::url('provider')); ?>">Set up an OpenAI project</a> to prepare for paid indexing and research.</p>
        <?php elseif ($authority['money'] <= (int) $totals['money'] || $authority['tokens'] <= (int) $totals['tokens']): ?>
            <p>There is no remaining monthly spending or token allowance for OpenAI. <a href="<?php echo esc_url(dashboard_url('usage')); ?>">Review monthly limits</a>.</p>
        <?php elseif ($authority['index_money'] <= (int) $totals['index_money']): ?>
            <p>There is no spending available for OpenAI indexing. <a href="<?php echo esc_url(dashboard_url('usage')); ?>">Review spending</a>.</p>
        <?php elseif (!$authority['index'] || !$authority['research']): ?>
            <p><a href="<?php echo esc_url(dashboard_url('usage')); ?>">Review spending authorization</a> for the workflows you intend to use.</p>
        <?php endif; ?>
        <?php
    }
}

add_action('admin_post_aurora_reference_basic_provider', [ProviderAdmin::class, 'handle']);
