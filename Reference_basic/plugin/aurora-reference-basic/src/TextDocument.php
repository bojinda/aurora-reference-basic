<?php

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

final class TextDocument
{
    public const MAX_BYTES = 262_144;

    public const LEGACY_VERSION = 1;
    public const NUMBERED_VERSION = 2;
    public const CHUNKER_VERSION = 3;
    private const NORMALIZED_VERSION = 4;
    public const VERSION = 5;
    private const TARGET = 1600;
    private const MAX_EXCERPT = 4096;
    private const MAX_LINE_BREAKS = 201;

    // Aurora Reference Lite 0.9.30, knowledge/document_intake.py, HEADING.
    private const NUMBERED_HEADING = '/\A\s*(?:\#{1,6}\s+)?(?:(?:Article|Clause|Section)\s+)?([A-Za-z]+\.\d+(?:\.\d+)*|\d+(?:\.\d+)+|\d+(?=\s+[-–—:]))(?:[ \t.:–—-]+|$)/iu';

    /** Prepare immutable source ranges. Retain Basic's plain-text path for unnumbered sources. */
    public static function prepare(string $id, string $title, string $kind, string $input, ?int $version = null): array
    {
        if (!self::validId($id) || trim($title) === '' || strlen($title) > 200 ||
            preg_match('/\A[^\p{C}]+\z/u', $title) !== 1 ||
            !in_array($kind, ['txt', 'md', 'paste'], true) || strlen($input) > self::MAX_BYTES ||
            preg_match('//u', $input) !== 1 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $input)) {
            throw new \InvalidArgumentException('Invalid UTF-8 document or format.');
        }
        $text = self::canonical($input);
        $original = hash('sha256', $input);
        if ($version !== self::LEGACY_VERSION) {
            $structured = self::canonical($input, self::VERSION);
            $structuralVersion = $version ?? self::VERSION;
            if ($version !== self::NUMBERED_VERSION &&
                ($ranges = ContractStructure::ranges($structured, $structuralVersion >= self::NORMALIZED_VERSION,
                    $version !== null && $version >= self::NORMALIZED_VERSION, $structuralVersion === self::VERSION)) !== []) {
                return self::prepared($id, $title, $kind, $original, $structured, $structuralVersion,
                    self::boundedSpans($structured, $ranges, $structuralVersion));
            }
            if (($ranges = self::numberedRanges($structured)) !== []) {
                return self::prepared($id, $title, $kind, $original, $structured, self::NUMBERED_VERSION,
                    self::boundedSpans($structured, $ranges, self::NUMBERED_VERSION));
            }
            if ($version === null && ($ranges = ContractStructure::ranges($structured, true, true)) !== []) {
                return self::prepared($id, $title, $kind, $original, $structured, self::VERSION,
                    self::boundedSpans($structured, $ranges, self::VERSION));
            }
        }
        return self::prepared($id, $title, $kind, $original, $text, self::LEGACY_VERSION, self::legacySpans($text));
    }

    private static function prepared(string $id, string $title, string $kind, string $original, string $text,
        int $version, array $spans): array
    {
        return ['version' => $version, 'revision_id' => self::revisionId($id, $title, $kind, $original, 0, $version),
            'text' => $text, 'original_sha256' => $original, 'file_sha256' => hash('sha256', $text), 'spans' => $spans];
    }

    /** The version 1 decoder is also used to materialize frozen B2 boundaries. */
    private static function legacySpans(string $text): array
    {
        $spans = [];
        $offset = 0;
        $line = 1;
        $size = strlen($text);
        while ($offset < $size) {
            // Possessive repeats avoid allocating a backtracking frame per blank line.
            $match = preg_match('/\n(?:[^\S\n]*+\n)++/u', $text, $separator, PREG_OFFSET_CAPTURE, $offset);
            if ($match === false) {
                throw new \InvalidArgumentException('The document could not be split into passages.');
            }
            $end = $match ? $separator[0][1] : $size;
            while ($offset < $end) {
                $part = self::take($text, $offset, $end);
                $length = strlen($part);
                $searchable = preg_match('/\S/u', $part);
                if ($searchable === false) {
                    throw new \InvalidArgumentException('The document could not be split into passages.');
                }
                if ($searchable) {
                    if (count($spans) >= WpIndex::MAX_PASSAGES) {
                        throw new \InvalidArgumentException('The document has too many passages.');
                    }
                    $spans[] = [$offset, $offset + $length, $line, $line + substr_count(rtrim($part, "\n"), "\n"),
                        hash('sha256', $part)];
                }
                $line += substr_count($part, "\n");
                $offset += $length;
            }
            if ($match) {
                $line += substr_count($separator[0][0], "\n");
                $offset += strlen($separator[0][0]);
            }
        }
        if ($spans === []) {
            throw new \InvalidArgumentException('Document has no searchable text.');
        }
        return $spans;
    }

    /** Port Lite's numbered ranges and unique locators. Keep Basic's byte and line limits. */
    private static function numberedRanges(string $text): array
    {
        $marks = [];
        $offset = 0;
        foreach (explode("\n", $text) as $index => $line) {
            $match = preg_match(self::NUMBERED_HEADING, $line, $found);
            if ($match === false) {
                throw new \InvalidArgumentException('The document headings could not be verified.');
            }
            if ($match === 1) {
                $marks[] = [$offset, $index + 1, $found[1]];
            }
            $offset += strlen($line) + 1;
        }
        if ($marks === []) {
            return [];
        }
        if ($marks[0][0] !== 0) {
            array_unshift($marks, [0, 1, 'preamble']);
        }
        $ranges = $occurrences = [];
        foreach ($marks as $index => [$start, $line, $label]) {
            $end = $marks[$index + 1][0] ?? strlen($text);
            $excerpt = substr($text, $start, $end - $start);
            if (!preg_match('/\S/u', $excerpt)) {
                continue;
            }
            $key = strtolower($label);
            $occurrence = ($occurrences[$key] ?? 0) + 1;
            $occurrences[$key] = $occurrence;
            $locator = $label . ($occurrence > 1 ? '-' . $occurrence : '');
            if (strlen($locator) > 96 || preg_match('/\A[A-Za-z0-9.-]+\z/D', $locator) !== 1) {
                throw new \InvalidArgumentException('The document has an invalid numbered locator.');
            }
            $ranges[] = [$start, $end, $line, $locator, $label === 'preamble' ? null : $label, []];
        }
        return $ranges;
    }

    private static function boundedSpans(string $text, array $ranges, int $version): array
    {
        $spans = [];
        foreach ($ranges as [$start, $end, $line, $locator, $label, $metadata]) {
            $firstPart = count($spans);
            while ($start < $end) {
                $endWithinLines = $end;
                $nextLine = $start;
                for ($break = 0; $break < self::MAX_LINE_BREAKS; ++$break) {
                    $newline = strpos($text, "\n", $nextLine);
                    if ($newline === false || $newline >= $end) {
                        break;
                    }
                    $nextLine = $newline + 1;
                }
                if ($break === self::MAX_LINE_BREAKS) {
                    $endWithinLines = $nextLine;
                }
                $part = $end - $start <= self::MAX_EXCERPT && $endWithinLines === $end
                    ? substr($text, $start, $end - $start)
                    : self::take($text, $start, $endWithinLines);
                $following = $start + strlen($part);
                $lineBreaks = substr_count($part, "\n");
                if (preg_match('/\S/u', $part)) {
                    if (count($spans) >= WpIndex::MAX_PASSAGES) {
                        throw new \InvalidArgumentException('The document has too many passages.');
                    }
                    $last = $line + $lineBreaks - (str_ends_with($part, "\n") ? 1 : 0);
                    $spans[] = [$start, $following, $line, $last, hash('sha256', $part)];
                }
                $line += $lineBreaks;
                $start = $following;
            }
            $parts = count($spans) - $firstPart;
            for ($part = 0; $part < $parts; ++$part) {
                $descriptor = ['version' => $version, 'locator' => $locator, 'label' => $label,
                    'part' => $part + 1, 'parts' => $parts] + $metadata;
                if (!self::validStructure($descriptor)) {
                    throw new \InvalidArgumentException('The document has invalid structural metadata.');
                }
                $spans[$firstPart + $part][] = $descriptor;
            }
        }
        return $spans;
    }

    public static function canonical(string $input, int $version = self::LEGACY_VERSION): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $input);
        $text = str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;
        return $version !== self::LEGACY_VERSION && !str_ends_with($text, "\n") ? $text . "\n" : $text;
    }

    public static function supportedVersion(mixed $version): bool
    {
        return in_array($version, [self::LEGACY_VERSION, self::NUMBERED_VERSION, self::CHUNKER_VERSION, self::NORMALIZED_VERSION, self::VERSION, PreparedDocument::VERSION], true);
    }

    public static function revisionId(string $id, string $title, string $kind, string $original, int $generation = 0,
        int $version = self::LEGACY_VERSION, array $required = [], ?string $preparedDigest = null): string
    {
        $suffix = $generation > 0 ? "\0" . $generation : '';
        if ($version !== self::LEGACY_VERSION) {
            $suffix .= "\0preparation:" . $version;
        }
        if ($required !== []) {
            $suffix .= "\0required:" . FictionalMeter::json($required);
        }
        if ($preparedDigest !== null) {
            $suffix .= "\0reviewed:" . $preparedDigest;
        }
        return 'R-' . hash('sha256', $id . "\0" . $title . "\0" . $kind . "\0" . $original . $suffix);
    }

    public static function passage(array $source, string $id, string $title, int $ordinal): array
    {
        $span = $source['spans'][$ordinal] ?? null;
        $structured = ($source['version'] ?? self::LEGACY_VERSION) !== self::LEGACY_VERSION;
        if (!is_array($span) || count($span) !== ($structured ? 6 : 5) || !array_is_list($span)) {
            throw new \RuntimeException('Stored passage boundary is unavailable.');
        }
        [$start, $end, $first, $last, $digest] = $span;
        if (!is_int($start) || !is_int($end) || $start < 0 || $end <= $start || $end > strlen($source['text']) ||
            !is_int($first) || !is_int($last) || !is_string($digest)) {
            throw new \RuntimeException('Invalid stored passage boundary.');
        }
        $passage = [
            'document_id' => $id, 'revision_id' => $source['revision_id'], 'title' => $title,
            'byte_start' => $start, 'byte_end' => $end, 'line_start' => $first, 'line_end' => $last,
            'excerpt' => substr($source['text'], $start, $end - $start), 'excerpt_sha256' => $digest,
            'original_sha256' => $source['original_sha256'], 'file_sha256' => $source['file_sha256'], 'physical_pages' => $source['pages'][$ordinal] ?? [],
        ];
        $passage['locator'] = self::locator($passage);
        $passage['citation_id'] = $source['revision_id'] . ':' . $passage['locator'];
        if ($structured) {
            $passage['structure'] = $span[5];
        }
        if (isset($source['required'][$ordinal]) || isset($source['paths'][$ordinal])) {
            $identity = static function (int $target) use ($id, $title, $source): string {
                [$start, $end, $first, $last, $digest] = $source['spans'][$target];
                $keys = ['document_id' => $id, 'revision_id' => $source['revision_id'], 'title' => $title,
                    'original_sha256' => $source['original_sha256'], 'file_sha256' => $source['file_sha256'],
                    'byte_start' => $start, 'byte_end' => $end, 'line_start' => $first,
                    'line_end' => $last, 'excerpt_sha256' => $digest];
                return $source['revision_id'] . ':' . self::locator($keys);
            };
            if (isset($source['required'][$ordinal])) {
                $passage['required'] = array_map($identity,$source['required'][$ordinal]);
            }
            foreach ($source['paths'][$ordinal] ?? [] as [$target,$left,$right,$level]) {
                $passage['reviewed_headings'][] = ['citation_id'=>$identity($target),'chars'=>[$left,$right],
                    'text'=>substr($source['text'],$left,$right-$left),'level'=>$level];
            }
        }
        if (!self::validPassage($passage)) {
            throw new \RuntimeException('Invalid stored passage.');
        }
        return $passage;
    }

    public static function validId(string $id): bool
    {
        return preg_match('/\A[a-f0-9]{32}\z/D', $id) === 1;
    }

    public static function validPassage(array $p): bool
    {
        foreach (['document_id', 'revision_id', 'title', 'excerpt', 'excerpt_sha256', 'original_sha256', 'file_sha256', 'locator', 'citation_id'] as $key) {
            if (!is_string($p[$key] ?? null)) {
                return false;
            }
        }
        foreach (['byte_start', 'byte_end', 'line_start', 'line_end'] as $key) {
            if (!is_int($p[$key] ?? null)) {
                return false;
            }
        }
        $structure = $p['structure'] ?? null;
        if (array_key_exists('structure', $p) && !self::validStructure($structure)) {
            return false;
        }
        if (array_key_exists('required', $p)) {
            if (!is_array($p['required']) || !array_is_list($p['required']) || count($p['required']) < 1 ||
                count($p['required']) > 2) {
                return false;
            }
            foreach ($p['required'] as $target) {
                if (!is_string($target) || !preg_match('/\A' . preg_quote($p['revision_id'], '/') .
                    ':p-[a-f0-9]{64}\z/D', $target) || $target === $p['citation_id']) {
                    return false;
                }
            }
            if ($p['required'] !== array_values(array_unique($p['required']))) {
                return false;
            }
        }
        $prepared = ($structure['version'] ?? null) === PreparedDocument::VERSION;
        $pages = $p['physical_pages'] ?? null;
        if (!is_array($pages) || !array_is_list($pages) || (!$prepared && $pages !== []) ||
            count($pages) > 256) {
            return false;
        }
        $previous = 0;
        foreach ($pages as $page) {
            if (!is_int($page) || $page <= $previous || $page > 256) {
                return false;
            }
            $previous = $page;
        }
        if (array_key_exists('reviewed_headings', $p)) {
            if (!$prepared || !is_array($p['reviewed_headings']) || !array_is_list($p['reviewed_headings']) ||
                count($p['reviewed_headings']) > 6) {
                return false;
            }
            foreach ($p['reviewed_headings'] as $heading) {
                if (!is_array($heading) || array_keys($heading) !== ['citation_id','chars','text','level'] ||
                    !is_string($heading['citation_id']) || !str_starts_with($heading['citation_id'], $p['revision_id'] . ':p-') ||
                    !is_array($heading['chars']) || count($heading['chars']) !== 2 || !is_string($heading['text']) ||
                    !is_int($heading['chars'][0]) || !is_int($heading['chars'][1]) ||
                    $heading['chars'][0] < 0 || $heading['chars'][1]-$heading['chars'][0] !== strlen($heading['text']) ||
                    !is_int($heading['level']) || $heading['level'] < 1 || $heading['level'] > 6) {
                    return false;
                }
            }
        }
        $lines = $structure === null
            ? substr_count(rtrim($p['excerpt'], "\n"), "\n")
            : substr_count($p['excerpt'], "\n") - (str_ends_with($p['excerpt'], "\n") ? 1 : 0);
        return self::validId($p['document_id']) &&
            preg_match('/\AR-[a-f0-9]{64}\z/D', $p['revision_id']) === 1 &&
            preg_match('/\A[a-f0-9]{64}\z/D', $p['file_sha256']) === 1 &&
            preg_match('/\A[a-f0-9]{64}\z/D', $p['original_sha256']) === 1 &&
            $p['byte_start'] >= 0 && $p['byte_end'] - $p['byte_start'] === strlen($p['excerpt']) &&
            $p['line_start'] > 0 && $p['line_end'] === $p['line_start'] + $lines &&
            strlen($p['excerpt']) <= ($prepared && $pages !== [] ? PreparedDocument::PDF_EXCERPT : self::MAX_EXCERPT) && preg_match('/\S/u', $p['excerpt']) === 1 &&
            $p['excerpt_sha256'] === hash('sha256', $p['excerpt']) &&
            $p['locator'] === self::locator($p) &&
            $p['citation_id'] === $p['revision_id'] . ':' . $p['locator'];
    }

    private static function validStructure(mixed $data): bool
    {
        if (!is_array($data) || !is_string($data['locator'] ?? null) || strlen($data['locator']) > 96 ||
            !is_int($data['part'] ?? null) || !is_int($data['parts'] ?? null) ||
            $data['part'] < 1 || $data['part'] > $data['parts'] || $data['parts'] > WpIndex::MAX_PASSAGES) {
            return false;
        }
        if (($data['version'] ?? null) === self::NUMBERED_VERSION) {
            return array_keys($data) === ['version', 'locator', 'label', 'part', 'parts'] &&
                ($data['label'] === null ? $data['locator'] === 'preamble' :
                    is_string($data['label']) && preg_match('/\A[A-Za-z0-9.]+\z/D', $data['label']) === 1 &&
                    ($data['locator'] === $data['label'] ||
                        preg_match('/\A' . preg_quote($data['label'], '/') . '-[0-9]+\z/D', $data['locator']) === 1));
        }
        if (($data['version'] ?? null) === PreparedDocument::VERSION) {
            return array_keys($data) === ['version','locator','label','part','parts','kind','article','parent'] &&
                PreparedDocument::validGroup($data['locator']) &&
                ($data['label'] === null || is_string($data['label']) && PreparedDocument::validLabel($data['label'])) &&
                $data['kind'] === explode('-', $data['locator'], 2)[0] && $data['article'] === null &&
                ($data['parent'] === null || is_string($data['parent']) && PreparedDocument::validGroup($data['parent']));
        }
        return in_array($data['version'] ?? null, [self::CHUNKER_VERSION, self::NORMALIZED_VERSION, self::VERSION], true) &&
            array_keys($data) === ['version', 'locator', 'label', 'part', 'parts', 'kind', 'article', 'parent'] &&
            is_string($data['kind']) && ContractStructure::validGroup($data['locator'], $data['kind']) &&
            ($data['label'] === null || is_string($data['label']) && ContractStructure::validLabel($data['label'])) &&
            ($data['article'] === null || is_string($data['article']) && ContractStructure::validLabel($data['article'])) &&
            ($data['parent'] === null || $data['kind'] === 'paragraph' && is_string($data['parent']) &&
                ContractStructure::validGroup($data['parent']) && !str_starts_with($data['parent'], 'paragraph-'));
    }
    private static function locator(array $p): string
    {
        return 'p-' . hash('sha256', implode("\0", [
            $p['document_id'], $p['revision_id'], $p['title'], $p['original_sha256'], $p['file_sha256'],
            $p['byte_start'], $p['byte_end'], $p['line_start'], $p['line_end'], $p['excerpt_sha256'],
        ]));
    }

    private static function take(string $text, int $offset, int $end): string
    {
        $target = min(self::TARGET, $end - $offset);
        if ($offset + $target === $end) {
            return substr($text, $offset, $target);
        }
        while ((ord($text[$offset + $target]) & 0xc0) === 0x80) {
            --$target;
        }
        $part = substr($text, $offset, $target);
        $space = preg_match('/\s(?=\S*\z)/u', $part, $match, PREG_OFFSET_CAPTURE);
        if ($space === false) {
            throw new \InvalidArgumentException('The document could not be split into passages.');
        }
        if ($space === 1 && $match[0][1] >= intdiv($target, 2)) {
            return substr($part, 0, $match[0][1] + strlen($match[0][0]));
        }
        return $part;
    }
}
