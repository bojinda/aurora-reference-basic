<?php

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

/** Administrative controls for metered work. Use WP-CLI with --user. */
final class UsageCommand
{
    public function __invoke(array $args, array $options): void
    {
        if (!Policy::administrator()) {
            \WP_CLI::error('Metered accounting requires a WordPress administrator.');
        }
        $ledger = usage_ledger();
        try {
            switch ($args[0] ?? 'status') {
                case 'configure':
                    $ledger->configure([
                        'money' => self::number($options, 'monthly-micro'),
                        'tokens' => self::number($options, 'monthly-tokens'),
                        'index_money' => self::number($options, 'index-micro'),
                        'daily' => self::number($options, 'daily-asks'),
                        'research' => ($options['research'] ?? false) === true,
                        'index' => ($options['index'] ?? false) === true,
                    ], ($options['disclose-openai'] ?? false) === true);
                    break;
                case 'pause':
                    $ledger->pause();
                    break;
                case 'recover':
                    if (($options['workers-stopped'] ?? false) !== true) {
                        throw new \RuntimeException('Confirm all workers for this operation have stopped.');
                    }
                    $ledger->recover($args[1] ?? '', $options['reference'] ?? '');
                    break;
                case 'resolve':
                    $decision = $args[3] ?? '';
                    $meterOptions = array_intersect_key($options, ['receipt' => true, 'input' => true, 'output' => true]);
                    if (count($meterOptions) !== ($decision === 'confirmed' ? 3 : 0)) {
                        throw new \InvalidArgumentException('Supply --receipt, --input and --output only for confirmed usage.');
                    }
                    $meter = $decision === 'confirmed' ? [
                        'receipt' => $options['receipt'],
                        'input' => self::number($options, 'input'),
                        'output' => self::number($options, 'output'),
                    ] : null;
                    $ledger->decide($args[1] ?? '', self::number(['stage' => $args[2] ?? ''], 'stage'),
                        $decision, $options['reference'] ?? '', $meter);
                    break;
                case 'acknowledge-fault':
                    $ledger->acknowledgeFault($options['reference'] ?? '', self::number($options, 'revision', PHP_INT_MAX));
                    break;
                case 'status':
                    \WP_CLI::line(FictionalMeter::json($ledger->status($args[1] ?? null)));
                    return;
                default:
                    throw new \InvalidArgumentException('Unknown accounting command.');
            }
            \WP_CLI::success('Accounting updated.');
        } catch (\Throwable $error) {
            \WP_CLI::error($error->getMessage());
        }
    }

    private static function number(array $options, string $key, int $max = 1_000_000_000): int
    {
        $raw = array_key_exists($key, $options) ? $options[$key] : '0';
        if (!is_string($raw) || (string) (int) $raw !== $raw || (int) $raw < 0 || (int) $raw > $max) {
            throw new \InvalidArgumentException('Invalid numeric accounting option.');
        }
        return (int) $raw;
    }
}

if (defined('WP_CLI') && WP_CLI) {
    \WP_CLI::add_command('aurora-basic usage', new UsageCommand(), [
        'shortdesc' => 'Inspect and authorize metered accounting.',
        'synopsis' => '[<action>] [<operation>] [<stage>] [<decision>] [--monthly-micro=<n>] [--monthly-tokens=<n>] ' .
            '[--index-micro=<n>] [--daily-asks=<n>] [--research] [--index] [--disclose-openai] [--reference=<id>] [--workers-stopped] ' .
            '[--receipt=<id>] [--input=<n>] [--output=<n>] [--revision=<n>]',
    ]);
}
