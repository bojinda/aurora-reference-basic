<?php
namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;
const SHORTCODE = 'aurora_reference';

function asset(string $name): string {
    return plugins_url('assets/' . $name, dirname(__DIR__) . '/aurora-reference-basic.php');
}

function ui_assets(): void {
    wp_enqueue_style('aurora-reference-basic-settings-help', asset('settings-help.css'), [], VERSION);
    wp_enqueue_script('aurora-reference-basic-help', asset('settings-help.js'), [], VERSION, true);
    wp_enqueue_style('aurora-reference-basic-research', asset('research.css'), [], VERSION);
    wp_enqueue_script('aurora-reference-basic-research', asset('research.js'), [], VERSION, true);
}
function research_page_requested(): bool {
    $page = get_queried_object();
    return Policy::placement('page') && is_singular() && $page instanceof \WP_Post &&
        has_shortcode($page->post_content, SHORTCODE);
}

function research_launcher_available(): bool {
    return Policy::placement('widget') && !is_feed() && !research_page_requested();
}

add_action('template_redirect', static function (): void {
    if (!Policy::placement('widget') && !(Policy::placement('page') && is_singular())) return;
    // A rendered assistant can contain a WP REST nonce and a personal default.
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Established WordPress cache-plugin signal.
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
    nocache_headers();
    header('Cache-Control: private, no-store, max-age=0', true);
}, 0);

add_action('wp_enqueue_scripts', static function (): void {
    if (research_launcher_available() || research_page_requested()) ui_assets();
});

function website_research_message(bool $floating): void {
    $can_sign_in = !is_user_logged_in();
    $return_to = is_singular() ? get_permalink() : home_url('/');
    ?>
    <section class="tcrc-ca" <?php if ($floating): ?>id="tcrc-floating-research" data-ca-website-panel hidden<?php endif; ?> aria-label="Research assistant">
        <header class="tcrc-ca-heading">
            <h2>Research assistant</h2>
            <?php if ($floating) render_research_window_controls(); ?>
        </header>
        <div class="tcrc-ca-availability-content">
            <?php if (Policy::administrator()): echo wp_kses_post(research_availability_guidance()); else: ?>
            <p><?php echo esc_html($can_sign_in ? 'Sign in with an authorized account to use the assistant.' : 'Research is currently unavailable.'); ?></p>
            <?php if ($can_sign_in): ?><p><a href="<?php echo esc_url(wp_login_url($return_to ?: home_url('/'))); ?>">Sign in</a></p><?php endif; ?>
            <?php endif; ?>
        </div>
    </section>
    <?php
}

function research_shortcode(): string {
    static $rendered = false;
    if (!Policy::placement('page') || !is_singular() || is_feed() || $rendered) return '';
    $page = get_queried_object();
    if (!$page instanceof \WP_Post || post_password_required($page)) return '';
    $rendered = true;
    do_action('aurora_reference_basic_page_rendered');
    ui_assets();
    $allowed=research_interface_allowed();
    ob_start();
    try {
        if ($allowed) render_research_interface();
        else website_research_message(false);
        return (string)ob_get_contents();
    } finally { ob_end_clean(); }
}
add_shortcode(SHORTCODE, __NAMESPACE__ . '\research_shortcode');

add_action('wp_footer', static function (): void {
    if (!research_launcher_available() || did_action('aurora_reference_basic_page_rendered')) return;
    ?>
    <div class="tcrc-ca-floating" data-ca-floating hidden>
        <?php
        // Both placements call the same interface and research routes.
        if (research_interface_allowed()) render_research_interface(true);
        else website_research_message(true);
        ?>
        <button class="tcrc-ca-launcher" type="button" aria-expanded="false"
                aria-controls="tcrc-floating-research" data-ca-launch>Research assistant</button>
    </div>
    <?php
});

function render_research_window_controls(): void {
    ?>
    <div class="tcrc-ca-window-actions">
        <button type="button" data-ca-minimize aria-label="Close research window">×</button>
    </div>
    <?php
}

function research_interface_allowed(): bool {
    return Policy::permits() || (!is_user_logged_in() && is_ssl() && isset(Policy::website()['guest_epoch']));
}

function research_availability_guidance(): string {
    return '<p>Review and publish documents in <a href="' . esc_url(DocumentAdmin::url()) . '">Documents</a> to enable research.</p>';
}

function render_research_interface(bool $floating = false, bool $administratorWorkspace = false): void {
    $id = wp_unique_id('tcrc-ca-');
    ?>
    <section class="tcrc-ca" data-tcrc-ca aria-label="Research assistant"
        <?php if ($floating): ?>id="tcrc-floating-research" hidden<?php endif; ?>
        data-title="Research assistant"
        <?php if (!is_user_logged_in()): ?>data-guest-session="<?php echo esc_url(rest_url(ResearchRoutes::API . '/guest-session')); ?>"<?php endif; ?>
        <?php if (Policy::administrator()): ?>data-usage="<?php echo esc_url(dashboard_url('usage')); ?>"<?php endif; ?>
        data-session="<?php echo esc_url(rest_url(ResearchRoutes::API . '/session')); ?>"
        data-research="<?php echo esc_url(rest_url(ResearchRoutes::API . '/research')); ?>"
        data-library-documents="<?php echo esc_url(rest_url(ResearchRoutes::API . '/library-documents')); ?>"
        data-original="<?php echo esc_url(admin_url('admin-post.php')); ?>"
        data-citation="<?php echo esc_url(rest_url(ResearchRoutes::API . '/citation')); ?>"
        data-nonce="<?php echo esc_attr(is_user_logged_in() ? wp_create_nonce('wp_rest') : ''); ?>">
        <?php if ($floating): ?>
            <header class="tcrc-ca-heading"><h2>Research assistant</h2><?php render_research_window_controls(); ?></header>
        <?php else: ?>
            <header class="tcrc-ca-heading"><h2>Research assistant</h2></header>
        <?php endif; ?>
        <p class="tcrc-ca-status" data-status role="status" aria-live="polite">Checking research access…</p>
        <noscript><p>JavaScript is required for this research interface.</p></noscript>
            <div class="tcrc-ca-availability-content" data-ca-availability hidden></div>
        <form data-form hidden>
            <div class="tcrc-ca-research-notice" id="<?php echo esc_attr($id . 'privacy'); ?>">
                <p><span data-disclaimer>Verify cited sources against the originals.</span>
                    <?php settings_help('research-privacy', 'About research', [
                            'AI-generated answers may contain errors. Always check the cited sources.',
                        ], [
                            'Website privacy policy' => get_privacy_policy_url(),
                            'openai' => ['OpenAI API data controls', 'https://developers.openai.com/api/docs/guides/your-data'],
                        ], [
                            'transfer' => 'Your question and relevant document excerpts may be sent to the AI provider selected by this website to generate an answer.',
                            'openai' => 'OpenAI receives questions or excerpts for the research tasks assigned to it.',
                            'local' => 'This research processes questions and source text on this website.',
                        ]); ?></p>
            </div>
            <?php if ($administratorWorkspace && in_array(true,
                array_column(library()->state()['documents'], 'prepared_restrictions_unenforced'), true)): ?>
                <p>Some published editions retain applicability or effective dates for export. Basic uses the selected library without applying those restrictions.</p>
            <?php endif; ?>
            <?php if ($administratorWorkspace): ?>
                <?php
                $mode = usage_ledger()->researchMode();
                [$label, $description] = ResearchModes::options()[$mode];
                ?>
                <fieldset class="aurora-mode-group">
                    <legend>Research mode <?php ResearchModes::renderHelp(); ?></legend>
                    <p class="aurora-mode-option"><span><strong><?php echo esc_html($label); ?></strong>
                        <small><?php echo esc_html($description); ?></small></span>
                        <a href="<?php echo esc_url(dashboard_url('usage') . '#aurora-research-default'); ?>">Change default mode</a></p>
                    <?php if (!OpenAIProvider::selected()): ?><p>The default applies to OpenAI research. The local preview uses local search and answers.</p><?php endif; ?>
                </fieldset>
            <?php endif; ?>
            <div class="tcrc-ca-transcript" data-transcript role="log" aria-live="polite" aria-label="Research responses">
            </div>
            <label class="tcrc-ca-visually-hidden" for="<?php echo esc_attr($id . 'question'); ?>">Your question</label>
            <textarea id="<?php echo esc_attr($id . 'question'); ?>" aria-describedby="<?php echo esc_attr($id . 'privacy'); ?>" data-question rows="3" maxlength="4000" required placeholder="Ask a question about your document library…"></textarea>
            <div class="tcrc-ca-actions">
                <div class="tcrc-ca-gear-anchor">
                <button type="button" class="tcrc-ca-secondary tcrc-ca-icon" data-ca-settings aria-label="Research options" aria-expanded="false" aria-controls="<?php echo esc_attr($id . 'options'); ?>" title="Research options"><span aria-hidden="true">⚙</span></button>
                <div class="tcrc-ca-options" id="<?php echo esc_attr($id . 'options'); ?>" data-ca-options hidden>
            <h3>Research options</h3>
            <div class="tcrc-ca-fields">
                <div><label for="<?php echo esc_attr($id . 'agreement'); ?>">Documents</label>
                <select id="<?php echo esc_attr($id . 'agreement'); ?>" data-agreement required><option value="@relevant">All relevant documents</option></select>
                <p><button type="button" class="tcrc-ca-secondary" data-doc-previous hidden>Previous documents</button>
                <button type="button" class="tcrc-ca-secondary" data-doc-next hidden>More documents</button>
                <span data-doc-status aria-live="polite"></span></p></div>
            </div>
                </div>
                </div>
                <button type="button" data-clear class="tcrc-ca-secondary tcrc-ca-icon" title="Clear conversation" aria-label="Clear conversation"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M9 6V3h6v3m4 0-1 15H6L5 6m5 4v7m4-7v7"/></svg></button>
                <button type="button" data-save class="tcrc-ca-secondary tcrc-ca-icon" title="Save conversation" aria-label="Save conversation" disabled><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 3h13l4 4v14H3V3zm3 0v6h10V3M7 21v-8h10v8"/></svg></button>
                <button type="submit" data-send class="tcrc-ca-primary">Send</button>
            </div>
        </form>

    </section>
    <?php
}

function dashboard_url(string $tab = 'research', array $args = []): string {
    return add_query_arg(['page' => 'aurora-reference-basic', 'tab' => $tab] + $args, admin_url('admin.php'));
}

function dashboard_navigation(string $tab): void {
    $tabs = ['research' => 'Research', 'documents' => 'Documents', 'usage' => 'Usage',
        'provider' => 'Settings',
        'editions' => __('Explore Editions', 'aurora-reference-basic')];
    if (SetupWizard::pending()) $tabs['setup'] = 'Setup';
    dashboard_links($tabs, in_array($tab, ['website', 'data'], true) ? 'provider' : $tab, 'Aurora Reference');
    if (in_array($tab, ['provider', 'website', 'data'], true)) {
        dashboard_links(['provider' => 'OpenAI connection', 'website' => 'Website assistant', 'data' => 'Data and uninstall'], $tab, 'Settings sections');
    }
}

function dashboard_links(array $tabs, string $tab, string $label): void {
    ?>
    <nav class="nav-tab-wrapper tcrc-dash-tabs" aria-label="<?php echo esc_attr($label); ?>">
        <?php foreach ($tabs as $key => $label): ?>
            <a class="nav-tab <?php echo $key === $tab ? 'nav-tab-active' : ''; ?>"
               href="<?php echo esc_url($key === 'documents' ? DocumentAdmin::url() : dashboard_url($key)); ?>"
               <?php if ($key === $tab): ?>aria-current="page"<?php endif; ?>><?php echo esc_html($label); ?></a>
        <?php endforeach; ?>
    </nav>
    <?php
}

function admin_page(): void {
    if (!Policy::administrator()) {
        wp_die(esc_html__('Access denied.', 'aurora-reference-basic'), '', ['response' => 403]);
    }
    if ((int) get_option('aurora_reference_basic_schema') !== SCHEMA_VERSION) {
        wp_die(esc_html__('The library schema needs administrator attention.', 'aurora-reference-basic'), '', ['response' => 503]);
    }
    $tab = DocumentAdmin::adminInput('tab');
    if (isset(library()->state()['deletion']['reset'])) {
        $tab = 'data';
    }
    if (SetupWizard::isRequest($tab)) {
        SetupWizard::render();
        return;
    }
    if ($tab === 'setup') $tab = 'research';
    echo '<div class="wrap tcrc-ca-admin"><h1>Aurora Reference</h1>';
    dashboard_navigation($tab ?: 'research');
    try {
        match ($tab) {
            'provider' => ProviderAdmin::renderProvider(),
            'usage' => ProviderAdmin::renderUsage(),
            'website' => render_website_settings(),
            'data' => DataAdmin::render(),
            'editions' => render_editions(),
            default => render_research_interface(false, true),
        };
    } catch (\RuntimeException $error) {
        echo '<div class="notice notice-error inline"><p>Settings are temporarily unavailable. Check Site Health and try again.</p></div>';
    }
    echo '</div>';
}

function render_editions(): void {
    ?>
    <section class="tcrc-dash-panel">
        <h2><?php esc_html_e('Explore Editions', 'aurora-reference-basic'); ?></h2>
        <h3><?php esc_html_e('Aurora Reference Basic', 'aurora-reference-basic'); ?></h3>
        <p><?php esc_html_e('Use the PHP-based WordPress edition to review and research a private text library.', 'aurora-reference-basic'); ?></p>
        <h3><?php esc_html_e('Aurora Reference Lite', 'aurora-reference-basic'); ?></h3>
        <p><?php esc_html_e('The free Lite edition offers advanced document processing and research modes. Its setup wizard checks whether your host supports its Python runtime.', 'aurora-reference-basic'); ?></p>
        <p><a href="https://github.com/bojinda/aurora-reference-lite/releases/tag/v0.9.30"><?php esc_html_e('Aurora Reference Lite on GitHub', 'aurora-reference-basic'); ?></a></p>
        <p><a href="https://aurorahomesystems.ca/"><?php esc_html_e('Aurora Home Systems', 'aurora-reference-basic'); ?></a></p>
    </section>
    <?php
}

add_action('admin_init', static function (): void {
    if (!function_exists('wp_add_privacy_policy_content')) {
        return;
    }
    wp_add_privacy_policy_content(
        __('Aurora Reference Basic', 'aurora-reference-basic'),
        '<p>' . esc_html__('Basic stores originals, revisions and indexes in the WordPress database. The website assistant is disabled by default. The site administrator chooses which audiences can read the published library and reopen sources. People can download a copy of their conversation.', 'aurora-reference-basic') . '</p>' .
        '<p>' . esc_html__('Replacement retains earlier revisions and their authorized citations. Withdrawal removes access to research and citations for the document while it is unpublished and retains its originals. Permanent deletion removes the selected source and its associated application index data and disables its citations. Downloaded copies, provider records and hosting or database backups are outside this deletion process. Basic keeps financial records needed to account for charges. Choose Data and uninstall in Settings to reset Basic or opt in to data removal when deleting the plugin through WordPress.', 'aurora-reference-basic') . '</p>' .
        '<p>' . esc_html__('The local preview processes questions and passages on this site. When OpenAI is enabled, approved indexing sends passages for embeddings. Research sends the question for embedding and the question and selected excerpts for token counting and answer generation. OpenAI processes this data under its API terms and data controls.', 'aurora-reference-basic') . '</p>'
    );
});

function website_review_action(int $generation, array $settings): string {
    return installation_review_action('aurora_reference_basic_website:' . $generation . ':' .
        ($settings['revision'] ?? 'initial'));
}

function render_website_settings(): void {
    $settings = Policy::website(true);
    ?>
    <section class="tcrc-dash-panel">
        <h2>Website assistant</h2>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field(website_review_action(library()->state()['generation'], $settings)); ?>
            <input type="hidden" name="action" value="aurora_reference_basic_website">
            <p><?php setting_label('website-placement', 'Website placement', 'aurora-basic-placement', [
                'Embedded page' => 'Add a Shortcode block with [aurora_reference]. The floating assistant appears on other pages when both placements are selected.',
            ]); ?>
                <select id="aurora-basic-placement" name="placement">
                    <?php foreach (['none' => 'No website placement', 'page' => 'Dedicated assistant page', 'widget' => 'Floating assistant widget', 'both' => 'Page and floating widget'] as $value => $label): ?>
                        <option value="<?php echo esc_attr($value); ?>" <?php selected($settings['placement'], $value); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </p>
            <p><?php setting_label('website-audience', 'Who can use the website assistant?', 'aurora-basic-audience', [
                'Everyone' => 'Visitors can research the shared published library and open the cited originals. Review what is published before making the library public. Public access requires HTTPS.',
            ]); ?>
                <select id="aurora-basic-audience" name="audience">
                    <option value="administrators" <?php selected($settings['audience'], 'administrators'); ?>>Administrators only</option>
                    <option value="registered" <?php selected($settings['audience'], 'registered'); ?>>Signed-in WordPress users</option>
                    <option value="everyone" <?php selected($settings['audience'], 'everyone'); ?>>Everyone</option>
                </select>
            </p>
            <?php submit_button('Save website settings'); ?>
        </form>
    </section>
    <?php
}

add_action('admin_post_aurora_reference_basic_website', static function (): void {
    if (!Policy::administrator()) {
        wp_die(esc_html__('Access denied.', 'aurora-reference-basic'), '', ['response' => 403]);
    }
    $state = library()->state();
    $nonce = is_string($_POST['_wpnonce'] ?? null) ? wp_unslash($_POST['_wpnonce']) : '';
    $placement = sanitize_key(wp_unslash($_POST['placement'] ?? ''));
    $audience = sanitize_key(wp_unslash($_POST['audience'] ?? ''));
    if (!in_array($placement, ['none', 'page', 'widget', 'both'], true) ||
        !in_array($audience, ['administrators', 'registered', 'everyone'], true)) {
        wp_die(esc_html__('Choose a supported placement and audience.', 'aurora-reference-basic'), '', ['response' => 400]);
    }
    try {
        $ledger = usage_ledger();
        $ledger->withExecutionOwner(static function () use ($ledger, $state, $placement, $audience, $nonce): void {
            $current = library()->state();
            $previous = Policy::website(true);
            if (!wp_verify_nonce($nonce, website_review_action($current['generation'], $previous)) ||
                $current['generation'] !== $state['generation'] || isset($current['deletion']['reset'])) {
                throw new \RuntimeException('Basic’s settings changed. Refresh and review your choice again.');
            }
            $next = ['placement' => $placement, 'audience' => $placement === 'none' ? 'administrators' : $audience];
            if ($next['audience'] === 'everyone') {
                if (!is_ssl()) throw new \RuntimeException('Open Settings over HTTPS to enable public access.');
            }
            if ($next['placement'] === $previous['placement'] && $next['audience'] === $previous['audience']) {
                return;
            }
            $next['revision'] = bin2hex(random_bytes(16));
            if ($next['audience'] === 'everyone') {
                $next['guest_epoch'] = bin2hex(random_bytes(16));
            }
            $ledger->verifyExecutionOwner();
            if (!update_option(Policy::WEBSITE, $next, false)) {
                throw new \RuntimeException('Website settings could not be saved. Refresh and try again.');
            }
        });
    } catch (\RuntimeException $error) {
        wp_die(esc_html($error->getMessage()), '', ['response' => 409, 'back_link' => true]);
    }
    wp_safe_redirect(dashboard_url('website'), 303);
    exit;
});

add_action('admin_menu', static function (): void {
    add_menu_page('Aurora Reference', 'Aurora Reference', Policy::MANAGE, 'aurora-reference-basic',
        __NAMESPACE__ . '\admin_page', 'dashicons-book-alt');
    add_submenu_page('aurora-reference-basic', 'Documents', 'Documents', Policy::MANAGE, 'aurora-reference-basic-documents',
        [DocumentAdmin::class, 'page']);
});

add_action('admin_enqueue_scripts', static function (string $hook): void {
    if ($hook !== 'toplevel_page_aurora-reference-basic' && !str_ends_with($hook, '_page_aurora-reference-basic-documents')) {
        return;
    }
    ui_assets();
    foreach (['setup', 'dashboard', 'document-outline', 'settings-help'] as $style) {
        wp_enqueue_style('aurora-reference-basic-' . $style, asset($style . '.css'), [], VERSION);
    }
    wp_enqueue_script('aurora-reference-basic-index', asset('index.js'), [], VERSION, true);
    wp_enqueue_script('aurora-reference-basic-help', asset('settings-help.js'), [], VERSION, true);
    wp_enqueue_script('aurora-reference-basic-dashboard', asset('dashboard.js'), [], VERSION, true);
});
