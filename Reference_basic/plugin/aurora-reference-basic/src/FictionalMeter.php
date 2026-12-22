<?php

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

/** Fixed fictional contract. One token per serialized byte, with no external transport. */
final class FictionalMeter
{
    public const ANSWER_BYTES = 32_768;
    public const ANSWER_OUTPUT = 64_000;
    public const PROJECT = 'fictional-v1';
    public const RATES = [150_000, 600_000];

    public static function enabled(): bool
    {
        return defined('AURORA_REFERENCE_BASIC_B3_OFFLINE') && AURORA_REFERENCE_BASIC_B3_OFFLINE === true &&
            wp_get_environment_type() === 'local' && defined('WP_HTTP_BLOCK_EXTERNAL') && WP_HTTP_BLOCK_EXTERNAL;
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function cost(int $input, int $output, array $rates = self::RATES): int
    {
        if (min($input, $output) < 0 || max($input, $output) > 1_000_000 || count($rates) !== 2 ||
            !array_is_list($rates) || !is_int($rates[0]) || !is_int($rates[1]) ||
            min($rates) < 1 || max($rates) > 1_000_000_000 || PHP_INT_SIZE < 8) {
            throw new \InvalidArgumentException('Invalid fictional meter.');
        }
        return intdiv($input * $rates[0] + $output * $rates[1] + 999_999, 1_000_000);
    }

    public static function embedding(array $input): string
    {
        return self::json(['model' => OfflineProvider::MODEL, 'input' => $input]);
    }

    public static function answer(array $prepared): string
    {
        return self::json([
            'model' => 'aurora-basic-offline-answer-1',
            'question' => $prepared['question'], 'instructions' => $prepared['instructions'],
            'schema' => $prepared['schema'], 'max_output' => self::ANSWER_OUTPUT,
            'evidence' => array_map(static fn (array $source): string => $source['excerpt'], $prepared['evidence']),
        ]);
    }

    /** Returns metering and a product result independently. */
    public static function send(string $kind, string $body): array
    {
        if (!self::enabled()) {
            throw new \RuntimeException('Fictional accounting is unavailable.');
        }
        $packet = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        if ($kind === 'answer') {
            $handle = array_key_first($packet['evidence']);
            $result = self::json(['status' => 'answer', 'claims' => [
                ['text' => $packet['evidence'][$handle], 'citations' => [$handle]],
            ]]);
        } else {
            $result = array_map(static fn (string $input): string =>
                Vector::pack(OfflineProvider::vector($input), OfflineProvider::DIMENSIONS), $packet['input']);
        }
        return ['receipt' => wp_generate_uuid4(), 'input' => strlen($body),
            'output' => $kind === 'answer' ? strlen($result) : 0, 'result' => $result];
    }
}
