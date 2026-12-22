<?php

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

/** Ordinary cl100k_base encoding for prepared PDF embedding inputs. */
final class EmbeddingTokenizer
{
    public const SHA256 = '223921b76ee99bde995b7ff738513eef100fb51d18c93597a113bcffe865b2a7';
    public const VOCABULARY_SIZE = 100_256;
    // Same segmentation expression as Lite 0.9.30. Special spellings remain ordinary text.
    private const PATTERN = "~'(?i:[sdmt]|ll|ve|re)|[^\r\n\p{L}\p{N}]?+\p{L}++|\p{N}{1,3}+"
        . "| ?[^\s\p{L}\p{N}]++[\r\n]*+|\s++$|\s*[\r\n]|\s+(?!\S)|\s~u";

    /** Load the immutable ranks once per request. */
    private static function ranks(): array
    {
        static $ranks;
        if ($ranks !== null) {
            return $ranks;
        }
        $path = dirname(__DIR__) . '/resources/cl100k_base.tiktoken';
        $raw = is_readable($path) ? file_get_contents($path, false, null, 0, 2_000_001) : false;
        if (!is_string($raw) || hash('sha256', $raw) !== self::SHA256) {
            throw new \RuntimeException('The verified OpenAI embedding vocabulary is unavailable.');
        }
        $table = [];
        foreach (explode("\n", rtrim($raw, "\n")) as $line) {
            [$token, $rank] = explode(' ', $line, 2);
            $table[base64_decode($token, true)] = (int) $rank;
        }
        if (count($table) !== self::VOCABULARY_SIZE) {
            throw new \RuntimeException('The OpenAI embedding vocabulary is incomplete.');
        }
        return $ranks = $table;
    }

    public static function encode(string $text): array
    {
        if ($text === '' || strlen($text) > PreparedDocument::PDF_EXCERPT ||
            !preg_match_all(self::PATTERN, $text, $matches) || implode('', $matches[0]) !== $text) {
            throw new \InvalidArgumentException('A prepared passage cannot be encoded as an OpenAI embedding input.');
        }
        $ranks = self::ranks();
        $result = [];
        foreach ($matches[0] as $piece) {
            if (isset($ranks[$piece])) {
                $result[] = $ranks[$piece];
            } else {
                foreach (self::merge($piece, $ranks) as $rank) {
                    $result[] = $rank;
                }
            }
            if (count($result) > OpenAIProvider::EMBEDDING_INPUT) {
                throw new \RuntimeException('A reviewed passage exceeds the OpenAI embedding token limit.');
            }
        }
        return $result;
    }

    /** Merge adjacent bytes by vocabulary rank, breaking ties by source order. */
    private static function merge(string $piece, array $ranks): iterable
    {
        $length = strlen($piece);
        $next = $previous = [];
        $queue = new \SplPriorityQueue();
        $enqueue = static function (int $left) use (&$next, $piece, $length, $ranks, $queue): void {
            $middle = $next[$left];
            if ($middle >= $length) {
                return;
            }
            $right = $next[$middle];
            // The longest mergeable token in the pinned table is 128 bytes.
            if ($right - $left <= 128) {
                $rank = $ranks[substr($piece, $left, $right - $left)] ?? null;
                if ($rank !== null) {
                    $queue->insert([$left, $middle, $right], [-$rank, -$left]);
                }
            }
        };
        for ($i = 0; $i < $length; ++$i) {
            $next[$i] = $i + 1;
            $previous[$i] = $i - 1;
        }
        for ($i = 0; $i + 1 < $length; ++$i) {
            $enqueue($i);
        }
        while (!$queue->isEmpty()) {
            [$left, $middle, $right] = $queue->extract();
            if (($next[$left] ?? null) !== $middle || ($next[$middle] ?? null) !== $right) {
                continue;
            }
            $next[$left] = $right;
            unset($next[$middle]);
            $previous[$right] = $left;
            if ($previous[$left] >= 0) {
                $enqueue($previous[$left]);
            }
            $enqueue($left);
        }
        for ($i = 0; $i < $length; $i = $next[$i]) {
            yield $ranks[substr($piece, $i, $next[$i] - $i)];
        }
    }
}
