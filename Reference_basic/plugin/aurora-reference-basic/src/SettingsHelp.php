<?php

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

/** Aurora Reference Lite's shared setting help presentation. */
function settings_help(string $setting, string $label, array $copy, array $links = [], array $conditional = []): void
{
    $id = wp_unique_id('tcrc-setting-help-');
    ?>
    <span class="tcrc-setting-help">
        <button type="button" class="tcrc-setting-help-trigger" aria-label="<?php echo esc_attr('Help for ' . $label); ?>"
            aria-controls="<?php echo esc_attr($id); ?>" aria-expanded="false" data-setting-help="<?php echo esc_attr($setting); ?>">
            <span aria-hidden="true">i</span>
        </button>
        <span id="<?php echo esc_attr($id); ?>" class="tcrc-setting-help-panel" role="region"
            aria-label="<?php echo esc_attr($label); ?>" tabindex="0" hidden>
            <?php if ($setting === 'research-privacy'): ?>
                <strong class="tcrc-setting-help-text">About research</strong>
            <?php endif; ?>
            <?php foreach (array_filter($copy) as $heading => $body): ?>
                <span class="tcrc-setting-help-text"><?php if (is_string($heading)): ?><strong><?php echo esc_html($heading); ?></strong> <?php endif; ?><?php echo esc_html($body); ?></span>
            <?php endforeach; ?>
            <?php foreach ($conditional as $service => $body): ?>
                <span data-research-disclosure="<?php echo esc_attr($service); ?>" class="tcrc-setting-help-text" hidden>
                    <?php echo esc_html($body); ?>
                    <?php if (isset($links[$service])): ?>
                        <a href="<?php echo esc_url($links[$service][1]); ?>"><?php echo esc_html($links[$service][0]); ?></a>
                    <?php endif; ?>
                </span>
            <?php endforeach; ?>
            <?php foreach (array_filter(array_diff_key($links, $conditional)) as $label => $url): ?>
                <span class="tcrc-setting-help-text"><a href="<?php echo esc_url($url); ?>"><?php echo esc_html($label); ?></a></span>
            <?php endforeach; ?>
        </span>
    </span>
    <?php
}

function setting_label(string $setting, string $label, string $inputId, array $copy): void
{
    echo '<span class="tcrc-help-label"><label for="' . esc_attr($inputId) . '">' . esc_html($label) . '</label> ';
    settings_help($setting, $label, $copy);
    echo '</span>';
}

/** Render a number and its allowance using the edition's accounting units. */
function usage_meter(string $label, int $used, ?int $limit, string $help, ?callable $format = null): void
{
    $format ??= 'number_format_i18n';
    ?>
    <div class="aurora-usage-meter">
        <p><?php echo esc_html($label); ?>
            <?php settings_help('usage-' . sanitize_title($label), $label, [$help]); ?></p>
        <p><strong><?php echo esc_html($format($used)); ?></strong>
            <?php echo esc_html($limit === null ? ' / No separate limit' : ' / ' . $format($limit)); ?></p>
        <?php if ($limit !== null && $limit > 0): ?>
            <progress aria-label="<?php echo esc_attr($label); ?>" max="<?php echo esc_attr((string) $limit); ?>"
                value="<?php echo esc_attr((string) min($used, $limit)); ?>"></progress>
        <?php endif; ?>
    </div>
    <?php
}
