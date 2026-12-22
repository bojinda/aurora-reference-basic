<?php

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

final class InvalidStoredVector extends \RuntimeException {}

final class Vector
{
    public const MAX_DIMENSIONS = 1536;

    public static function unit(array $values, int $dimensions): array
    {
        if ($dimensions < 1 || $dimensions > self::MAX_DIMENSIONS ||
            count($values) !== $dimensions || !array_is_list($values)) {
            throw new \InvalidArgumentException('Invalid vector dimensions.');
        }
        $sum = 0.0;
        foreach ($values as $value) {
            if ((!is_float($value) && !is_int($value)) || !is_finite($value)) {
                throw new \InvalidArgumentException('Invalid vector component.');
            }
            $sum += $value * $value;
        }
        if ($sum <= 0.0 || !is_finite($sum)) {
            throw new \InvalidArgumentException('Invalid vector norm.');
        }
        $norm = sqrt($sum);
        return array_map(static fn ($value): float => $value / $norm, $values);
    }

    public static function pack(array $values, int $dimensions): string
    {
        return base64_encode(pack('g*', ...self::unit($values, $dimensions)));
    }

    public static function validateStored(string $stored, int $dimensions): void
    {
        $sum = 0.0;
        foreach (self::decode($stored, $dimensions) as $value) {
            $sum += $value * $value;
        }
        self::checkNorm($sum);
    }

    private static function decode(string $stored, int $dimensions): array
    {
        $binary = base64_decode($stored, true);
        if ($dimensions < 1 || $dimensions > self::MAX_DIMENSIONS ||
            $binary === false || strlen($binary) !== 4 * $dimensions || base64_encode($binary) !== $stored) {
            throw new InvalidStoredVector('Invalid stored vector.');
        }
        return unpack('g*', $binary);
    }

    private static function checkNorm(float $sum): void
    {
        // NaN and infinity also propagate into the squared norm.
        if (!is_finite($sum) || abs($sum - 1.0) > 0.000001) {
            throw new InvalidStoredVector('Invalid stored vector norm.');
        }
    }

    public static function score(array $zeroBasedQuery, string $stored): float
    {
        $sum = $score = 0.0;
        foreach (self::decode($stored, count($zeroBasedQuery)) as $index => $value) {
            $sum += $value * $value;
            $score += $zeroBasedQuery[$index - 1] * $value;
        }
        self::checkNorm($sum);
        if (!is_finite($score) || abs($score) > 1.000001) {
            throw new \RuntimeException('Invalid similarity.');
        }
        return min(1.0, max(-1.0, $score));
    }
}
