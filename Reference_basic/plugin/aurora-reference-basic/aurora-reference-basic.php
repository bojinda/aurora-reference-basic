<?php
/**
 * Plugin Name: Aurora Reference Basic
 * Description: Private document research with verifiable citations.
 * Version: 0.5.15
 * Requires at least: 6.5
 * Requires PHP: 8.2
 * Author: Aurora Home Systems
 * Author URI: https://aurorahomesystems.ca/
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: aurora-reference-basic
 *
 * Bundled resource licenses:
 * resources/cl100k_base.tiktoken — MIT License
 * See resources/cl100k_base-LICENSE.txt.
 * resources/unicode-16.json — Unicode License V3
 * See resources/unicode-LICENSE.txt.
 */

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

const VERSION = '0.5.15';

const OTHER_EDITIONS = [
    'aurora-reference/aurora-reference.php',
    'aurora-reference-pro/aurora-reference-pro.php',
    'tcrc-contract-assistant/tcrc-contract-assistant.php',
];

function edition_conflict(): bool
{
    $active = (array) get_option('active_plugins', []);
    $network = is_multisite() ? (array) get_site_option('active_sitewide_plugins', []) : [];
    return (bool) array_intersect(OTHER_EDITIONS, array_merge($active, array_keys($network)));
}

function conflict_message(): string
{
    return __('Only one Aurora Reference edition can be active. Deactivate the current edition before switching.', 'aurora-reference-basic');
}

register_activation_hook(__FILE__, static function (): void {
    if (edition_conflict()) {
        wp_die(esc_html(conflict_message()), '', ['response' => 409, 'back_link' => true]);
    }
    if (is_multisite()) {
        wp_die(esc_html__('Aurora Reference Basic currently supports single-site WordPress.', 'aurora-reference-basic'));
    }
    $fresh = get_option('aurora_reference_basic_schema', false) === false;
    try {
        install_schema();
    } catch (\RuntimeException|\JsonException $error) {
        wp_die(esc_html($error->getMessage()), '', ['response' => 500, 'back_link' => true]);
    }
    if ($fresh) {
        SetupWizard::markFreshInstall();
        SetupWizard::scheduleOpening();
    }
});

if (!defined('WP_UNINSTALL_PLUGIN') && (edition_conflict() || is_multisite())) {
    add_action('admin_notices', static function (): void {
        if (current_user_can('activate_plugins')) {
            echo '<div class="notice notice-error"><p>';
            echo esc_html(edition_conflict() ? conflict_message() :
                __('Aurora Reference Basic currently supports single-site WordPress.', 'aurora-reference-basic'));
            echo '</p></div>';
        }
    });
    return;
}

// Match Professional's activation guard for the published plugin basenames.
add_action('activate_plugin', static function (string $plugin): void {
    if (in_array($plugin, OTHER_EDITIONS, true) &&
        in_array(plugin_basename(__FILE__), (array) get_option('active_plugins', []), true)) {
        wp_die(esc_html(conflict_message()), '', ['response' => 409, 'back_link' => true]);
    }
});

require_once __DIR__ . '/src/UnicodeText.php';
require_once __DIR__ . '/src/PrintedReferences.php';
require_once __DIR__ . '/src/StructuralEvidence.php';
require_once __DIR__ . '/src/LunaSelection.php';
require_once __DIR__ . '/src/ResearchModes.php';
require_once __DIR__ . '/src/ContractStructure.php';
require_once __DIR__ . '/src/TextDocument.php';
require_once __DIR__ . '/src/PreparedDocument.php';
require_once __DIR__ . '/src/Vector.php';
require_once __DIR__ . '/src/WpIndex.php';
require_once __DIR__ . '/src/Research.php';
require_once __DIR__ . '/src/OfflineProvider.php';
require_once __DIR__ . '/src/Library.php';
require_once __DIR__ . '/src/Policy.php';
require_once __DIR__ . '/src/GuestResearch.php';
require_once __DIR__ . '/src/ResearchRoutes.php';
require_once __DIR__ . '/src/DocumentAdmin.php';
require_once __DIR__ . '/src/SetupWizard.php';
require_once __DIR__ . '/src/SettingsHelp.php';
require_once __DIR__ . '/src/Interface.php';

require_once __DIR__ . '/src/FictionalMeter.php';
require_once __DIR__ . '/src/OpenAIProvider.php';
require_once __DIR__ . '/src/EmbeddingTokenizer.php';
require_once __DIR__ . '/src/UsageLedger.php';
require_once __DIR__ . '/src/MeteredExecution.php';
require_once __DIR__ . '/src/ProviderAdmin.php';
require_once __DIR__ . '/src/UsageCommand.php';
require_once __DIR__ . '/src/DataAdmin.php';

const SCHEMA_VERSION = 8;
const INSTALLATION_OPTION = 'aurora_reference_basic_installation';

function installation_identity(): ?string
{
    global $wpdb;
    // Read the current installation even if this request has a warm option cache.
    $id = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s',
        $wpdb->options, INSTALLATION_OPTION));
    if ($wpdb->last_error !== '' || ($id !== null && !wp_is_uuid($id, 4))) {
        throw new \RuntimeException('Basic could not verify the current installation.');
    }
    return $id;
}

function initialize_installation_identity(): void
{
    if (installation_identity() !== null) {
        return;
    }
    global $wpdb;
    // Concurrent upgrade requests must keep the first identity stored.
    if ($wpdb->query($wpdb->prepare(
        'INSERT INTO %i (option_name,option_value,autoload) VALUES (%s,%s,%s)
         ON DUPLICATE KEY UPDATE option_name=option_name',
        $wpdb->options, INSTALLATION_OPTION, wp_generate_uuid4(), 'no'
    )) === false || installation_identity() === null) {
        throw new \RuntimeException('Basic could not record the current installation.');
    }
}

function installation_review_action(string $action): string
{
    $id = installation_identity();
    if ($id === null) {
        throw new \RuntimeException('Basic could not verify the current installation. Refresh and review your choice again.');
    }
    return $action . ':' . $id;
}

function install_schema(): void
{
    if ((int) get_option('aurora_reference_basic_schema') > SCHEMA_VERSION) {
        throw new \RuntimeException('This library requires a newer version of Aurora Reference Basic.');
    }
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    WpIndex::install();
    Library::install();
    usage_ledger()->install();
    initialize_installation_identity();
    get_role('administrator')?->add_cap(Policy::MANAGE);
    update_option('aurora_reference_basic_schema', SCHEMA_VERSION, false);
    if ((int) get_option('aurora_reference_basic_schema') !== SCHEMA_VERSION) {
        throw new \RuntimeException('Could not record the installed library schema.');
    }
}

add_action('admin_init', static function (): void {
    if (current_user_can('manage_options')) {
        try {
            $schema = (int) get_option('aurora_reference_basic_schema');
            if ($schema < SCHEMA_VERSION) {
                install_schema();
            } elseif ($schema === SCHEMA_VERSION) {
                initialize_installation_identity();
            }
        } catch (\RuntimeException|\JsonException $error) {
            add_action('admin_notices', static function () use ($error): void {
                echo '<div class="notice notice-error"><p>' . esc_html($error->getMessage()) . '</p></div>';
            });
        }
    }

});
