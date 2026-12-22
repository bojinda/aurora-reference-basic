<?php

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

/** Deterministic local preview for working through the interface before B3. */
final class OfflineProvider
{
    public const MODEL = 'aurora-basic-offline-1';
    public const DIMENSIONS = 256;
    public const PROFILE = [
        'model' => self::MODEL, 'dimensions' => self::DIMENSIONS,
        'identity' => self::MODEL . ':256:excerpt-v1:unit-f32le-v1',
    ];

    public static function vector(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}]+/u', strtolower($text), $matches);
        $values = array_fill(0, self::DIMENSIONS, 0);
        foreach (array_unique($matches[0]) as $word) {
            $hash = hexdec(substr(hash('sha256', $word), 0, 4));
            $values[$hash % self::DIMENSIONS] += ($hash & 256) ? 1 : -1;
        }
        if (!array_filter($values)) {
            // Punctuation-only passages get a stable vector, too.
            $values[0] = 1;
        }
        return $values;
    }

    public static function answer(array $prepared): string
    {
        if ($prepared['evidence'] === []) {
            return '{"status":"insufficient_evidence","claims":[]}';
        }
        $handle = array_key_first($prepared['evidence']);
        $excerpt = $prepared['evidence'][$handle]['excerpt'];
        return json_encode(['status' => 'answer', 'claims' => [
            ['text' => $excerpt, 'citations' => [$handle]],
        ]], JSON_THROW_ON_ERROR);
    }
}
