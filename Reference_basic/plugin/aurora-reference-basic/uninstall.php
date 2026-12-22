<?php

defined('WP_UNINSTALL_PLUGIN') && WP_UNINSTALL_PLUGIN === 'aurora-reference-basic/aurora-reference-basic.php' || exit;

require_once __DIR__ . '/aurora-reference-basic.php';

try {
    Aurora\Reference\Basic\DataAdmin::uninstall();
} catch (RuntimeException | JsonException $error) {
    wp_die(esc_html($error->getMessage()), '', ['response' => 409, 'back_link' => true]);
}
