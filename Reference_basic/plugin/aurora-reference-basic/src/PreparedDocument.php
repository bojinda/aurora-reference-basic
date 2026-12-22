<?php

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

/** Interchange validation and projection into Basic's versioned reviewed spans. */
final class PreparedDocument
{
    public const LIMIT = 8_000_000;
    public const VERSION = 6;
    public const PDF_EXCERPT = 16_384;

    // The supported preparation lineage matches document_intake.py.
    private const CHUNKER_BASELINE = '4fd1490fe321d4c33202e638fc4aa6430d5a0e33';
    private const CHUNKER_REVISION = 'd339c019ae72dc143088722c270615d3bf34e7e7';
    private const CHUNKER_SHA256 = 'bf00222b815624d79f618426399fe2ff8beddc56b8cdb95cf774c0953d6b1ef8';
    private const CHUNKER_SOURCES = [
        '904e8d247b93e35ad091f066d5b278cc68e103845b140bb675d32522ae6a26ef',
        'f5cb887f226b995691fb15fbb0e7d3b5241fa74cb9fab409cb07327b583b475e',
        'f17ee2e2d9bdfb0bf32e9c52dae7628799cbbc70e2439540eb9480a0b15cb25a',
        self::CHUNKER_SHA256,
    ];
    private const CHUNKER_FIELDS = [
        'file_name', 'article', 'title', 'chunk_type', 'paragraph', 'source_pdf', 'text',
        'chunk_id', 'section_type', 'section_label',
    ];
    private const CHUNKER_NUMBERS = [
        'page_start', 'page_end', 'occurrence', 'part', 'part_count', 'source_start', 'source_end', 'line_start', 'line_end',
    ];
    private const SECTION_TYPES = [
        'article', 'front_matter', 'document', 'heading', 'section', 'chapter', 'part', 'title', 'contents', 'index',
        'definitions', 'appendix', 'addendum', 'supplement', 'duration', 'table',
    ];
    private const LABEL_COMPONENT = '(?:[A-Z]*[0-9]+[A-Z]*|[IVXLCDM]+|[A-Z])';

    public static function encode(mixed $value): string
    {
        if (is_array($value)) {
            if (!array_is_list($value)) {
                ksort($value, SORT_STRING);
            }
            foreach ($value as &$entry) {
                $entry = self::canonicalFields($entry);
            }
            unset($entry);
        }
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function canonicalFields(mixed $value): mixed
    {
        if (is_array($value)) {
            if (!array_is_list($value)) {
                ksort($value, SORT_STRING);
            }
            return array_map(self::canonicalFields(...), $value);
        }
        return $value;
    }

    private static function require(bool $condition, string $message): void
    {
        if (!$condition) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Literal diagnostics are escaped by the HTML handler or serialized as JSON.
            throw new \InvalidArgumentException($message);
        }
    }

    private static function identifier(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,95}\z/D', $value) === 1;
    }

    public static function validLabel(string $value): bool
    {
        return strlen($value) <= 96 &&
            preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]*(?:\([A-Za-z0-9]+\))*\z/D', $value) === 1;
    }

    public static function validGroup(string $group): bool
    {
        return self::identifier($group);
    }

    public static function isFolio(string $value): bool
    {
        return preg_match('/\A(?:[0-9]{1,8}|(?=[IVXLCDM])M{0,4}(?:CM|CD|D?C{0,3})(?:XC|XL|L?X{0,3})(?:IX|IV|V?I{0,3}))\z/iD', $value) === 1;
    }

    private static function isHeadingGroup(string $group): bool
    {
        return preg_match('/\A(?:article|section|chapter|part|title|subsection|heading|appendix|addendum|supplement)-/', $group) === 1;
    }

    private static function decodeBytes(mixed $value, mixed $digest, int $max): string
    {
        self::require(is_string($value) && strlen($value) <= 4 * intdiv($max + 2, 3), 'Invalid prepared content size.');
        $bytes = base64_decode($value, true);
        self::require(is_string($bytes) && $bytes !== '' && strlen($bytes) <= $max && base64_encode($bytes) === $value &&
            hash('sha256', $bytes) === $digest, 'Prepared content digest or length differs.');
        return $bytes;
    }

    public static function hasRestrictions(array $rule): bool
    {
        return $rule['applicability'] !== [] || $rule['effective_from'] !== null || $rule['effective_to'] !== null;
    }

    private static function constraints(mixed $rule): void
    {
        self::require(is_array($rule) && array_keys($rule) === ['applicability', 'effective_from', 'effective_to'] &&
            is_array($rule['applicability']) && array_is_list($rule['applicability']) && count($rule['applicability']) <= 6,
            'Invalid prepared constraints.');
        foreach (['effective_from', 'effective_to'] as $key) {
            $date = $rule[$key];
            self::require($date === null || is_string($date) &&
                preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $date, $p) === 1 &&
                checkdate((int) $p[2], (int) $p[3], (int) $p[1]), 'Invalid prepared effective date.');
        }
        self::require(in_array(null, [$rule['effective_from'], $rule['effective_to']], true) ||
            strcmp($rule['effective_from'], $rule['effective_to']) <= 0, 'Invalid prepared effective window.');
        $previous = '';
        foreach ($rule['applicability'] as $entry) {
            self::require(is_array($entry) && array_keys($entry) === ['dimension', 'values'] &&
                self::identifier($entry['dimension']) && strcmp($entry['dimension'], $previous) > 0 &&
                is_array($entry['values']) && array_is_list($entry['values']) &&
                count($entry['values']) >= 1 && count($entry['values']) <= 24, 'Invalid applicability descriptor.');
            $previous = $entry['dimension'];
            $last = '';
            foreach ($entry['values'] as $value) {
                self::require(self::identifier($value) && strcmp($value, $last) > 0, 'Invalid applicability value.');
                $last = $value;
            }
        }
    }

    /** Count the sorted positions strictly below a byte offset. */
    private static function before(array $offsets, int $offset): int
    {
        $left = 0;
        $right = count($offsets);
        while ($left < $right) {
            $middle = intdiv($left + $right, 2);
            if ($offsets[$middle] < $offset) {
                $left = $middle + 1;
            } else {
                $right = $middle;
            }
        }
        return $left;
    }

    public static function prepare(string $raw): array
    {
        $source = self::restore($raw);
        if ($source['document']['kind'] === 'pdf') {
            foreach ($source['document']['passages'] as $part) {
                self::require($part['chars'][1] - $part['chars'][0] <= 12_000,
                    'A prepared PDF passage exceeds the character limit.');
            }
            self::verifyPdfProof($source);
            self::verifyPdfParents($source['document']['passages']);
        }
        $source['revision_id'] = 'R-' . $source['prepared_sha256'];
        $passages = [];
        foreach ($source['spans'] as $ordinal => $span) {
            $passage = TextDocument::passage($source, str_repeat('0', 32), $source['document']['title'], $ordinal);
            $passages[$passage['citation_id']] = $passage;
        }
        self::require(StructuralEvidence::verifyPreparedHeadings($passages, $source['text']),
            'The governing heading path disagrees with the reviewed source.');
        unset($source['revision_id']);
        return $source;
    }

    /** Reconstruct stored evidence. Library verifies the wire against its immutable revision ID. */
    public static function restore(string $raw): array
    {
        self::require(strlen($raw) <= self::LIMIT, 'Prepared document exceeds the package limit.');
        $doc = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        self::require(is_array($doc) && array_keys($doc) ===
            ['constraints', 'format', 'kind', 'original', 'original_sha256', 'passages', 'pdf', 'text', 'text_sha256', 'title', 'version'] &&
            self::encode($doc) === $raw && $doc['format'] === 'aurora-prepared-document' && $doc['version'] === 1,
            'Unsupported prepared document format or fields.');
        self::constraints($doc['constraints']);
        $kind = $doc['kind'];
        self::require(in_array($kind, ['pdf', 'md', 'txt'], true), 'Unsupported prepared source format.');
        $pdf = $kind === 'pdf';
        $title = $doc['title'];
        self::require(is_string($title) && $title === trim($title) && strlen($title) >= 1 && strlen($title) <= 200 &&
            preg_match('/\A[^\p{C}]+\z/u', $title) === 1, 'Invalid prepared document title.');
        $original = self::decodeBytes($doc['original'], $doc['original_sha256'], $pdf ? 2_000_000 : TextDocument::MAX_BYTES);
        $text = self::decodeBytes($doc['text'], $doc['text_sha256'], $pdf ? 700_000 : TextDocument::MAX_BYTES + 1);
        self::require(preg_match('//u', $text) === 1 &&
            preg_match('/[\x00-\x08\x0b-\x1f\x7f\x{80}-\x{9f}\x{2028}\x{2029}]/u', $text) === 0,
            'Unsupported characters in prepared evidence text.');
        self::require($pdf === str_starts_with($original, '%PDF-'), 'Prepared original does not match its format.');
        $lines = explode("\n", $text);
        if (str_ends_with($text, "\n")) {
            array_pop($lines);
        }
        $lineStart = [0];
        foreach ($lines as $line) {
            $lineStart[] = end($lineStart) + strlen($line) + 1;
        }
        $ignored = $pageForLine = [];
        if ($pdf) {
            [$ignored, $pageForLine] = self::pdfPages($doc['pdf'], $lines);
        } else {
            $normalized = str_replace(["\r\n", "\r"], "\n", $original);
            $withoutBom = str_starts_with($normalized, "\xEF\xBB\xBF") ? substr($normalized, 3) : $normalized;
            $variants = [$normalized, $withoutBom];
            foreach ([$normalized, $withoutBom] as $candidate) {
                if (!str_ends_with($candidate, "\n")) {
                    $variants[] = $candidate . "\n";
                }
            }
            self::require($doc['pdf'] === null && in_array($text, $variants, true), 'Invalid original or edited wording.');
        }
        [$characters, $byteOffset] = self::coordinates($text);
        $byteRange = static function (mixed $range) use ($characters, $byteOffset): array {
            self::require(is_array($range) && array_is_list($range) && count($range) === 2 &&
                is_int($range[0]) && is_int($range[1]) && 0 <= $range[0] && $range[0] < $range[1] &&
                $range[1] <= $characters, 'Invalid prepared character offsets.');
            return array_map($byteOffset, $range);
        };
        $substantive = static function (int $start, int $end) use ($lineStart, $text, $ignored, $pageForLine): array {
            $pages = [];
            $hasText = false;
            for ($line = max(1, self::before($lineStart, $start + 1));
                $start < $end && isset($lineStart[$line]) && $lineStart[$line-1] < $end; ++$line) {
                if (!isset($ignored[$line])) {
                    $left = max($start, $lineStart[$line-1]);
                    $right = min($end, $lineStart[$line]);
                    if (preg_match('/\S/u', substr($text, $left, $right-$left)) === 1) {
                        $hasText = true;
                        if (isset($pageForLine[$line])) {
                            $pages[$pageForLine[$line]] = true;
                        }
                    }
                }
            }
            return [$hasText, array_keys($pages)];
        };
        $parts = $doc['passages'];
        self::require(is_array($parts) && array_is_list($parts) && count($parts) >= 1 && count($parts) <= 1000,
            'Invalid prepared passage count.');
        $ids = $groups = $spans = $pages = $used = [];
        $last = 0;
        foreach ($parts as $n => $part) {
            self::require(is_array($part) && array_keys($part) ===
                ['chars', 'group', 'headings', 'label', 'lines', 'locator', 'parent', 'references', 'sha256'] &&
                self::identifier($part['locator']) && self::identifier($part['group']) &&
                !isset($used[strtolower($part['locator'])]) &&
                ($part['label'] === null || is_string($part['label']) && self::validLabel($part['label'])),
                'Invalid passage locator, group or printed label.');
            $used[strtolower($part['locator'])] = true;
            $ids[$part['locator']] = $n;
            $groups[$part['group']][] = $n;
            [$start,$end] = $byteRange($part['chars']);
            $first = self::before($lineStart, $start+1);
            $final = self::before($lineStart, $end);
            [$hasText, $pages[$n]] = $substantive($start, $end);
            self::require($start >= $last && !$substantive($last,$start)[0] && $hasText &&
                $part['lines'] === [$first,$final] && $final-$first <= 200 &&
                $end-$start <= ($pdf ? self::PDF_EXCERPT : 4096) &&
                hash('sha256', substr($text,$start,$end-$start)) === $part['sha256'],
                'Prepared passage coverage, size, coordinates or evidence digest differs.');
            $spans[] = [$start,$end,$first,$final,$part['sha256']];
            $last = $end;
        }
        self::require(!$substantive($last, strlen($text))[0], 'Prepared passage coverage ends before the source.');
        $required = $paths = [];
        foreach ($groups as $name => $members) {
            $lead = $parts[$members[0]];
            foreach ($members as $part => $n) {
                $row = $parts[$n];
                self::require($lead['label'] === $row['label'] && $lead['parent'] === $row['parent'],
                    'Continuation group has inconsistent label or parent.');
                $target = $row['parent'];
                self::require($target === null || self::identifier($target) && isset($ids[$target]) &&
                    $spans[$ids[$target]][1] <= $spans[$n][0], 'Invalid structural parent.');
                $kindName = explode('-', (string) $name, 2)[0];
                $spans[$n][] = ['version'=>self::VERSION,'locator'=>(string) $name,'label'=>$row['label'],
                    'part'=>$part+1,'parts'=>count($members),'kind'=>$kindName,'article'=>null,
                    'parent'=>$target === null ? null : $parts[$ids[$target]]['group']];
                self::require(is_array($row['references']) && array_is_list($row['references']) &&
                    count($row['references']) <= 2, 'Invalid reviewed references.');
                foreach ($row['references'] as $ref) {
                    self::require(self::identifier($ref) && isset($ids[$ref]) && $ids[$ref] !== $n &&
                        $parts[$ids[$ref]]['references'] === [] && !in_array($ids[$ref], $required[$n] ?? [], true),
                        'Missing, duplicate or chained reviewed relationship.');
                    $required[$n][] = $ids[$ref];
                }
                self::require(is_array($row['headings']) && array_is_list($row['headings']) &&
                    count($row['headings']) <= 6, 'Invalid governing heading path.');
                foreach ($row['headings'] as $h) {
                    self::require(is_array($h) && array_keys($h) === ['carrier','chars','level'] &&
                        self::identifier($h['carrier']) && isset($ids[$h['carrier']]) && is_int($h['level']) &&
                        $h['level'] >= 1 && $h['level'] <= 6, 'Invalid heading carrier or level.');
                    $carrier = $ids[$h['carrier']];
                    [$start,$end] = $byteRange($h['chars']);
                    self::require($spans[$carrier][0] <= $start && $end <= $spans[$carrier][1] &&
                        preg_match('/\A[^\r\n]+\z/u', substr($text,$start,$end-$start)) === 1, 'Invalid heading range.');
                    $paths[$n][] = [$carrier,$start,$end,$h['level']];
                }
            }
        }
        ksort($required);
        return ['document'=>$doc,'original'=>$original,'text'=>$text,'spans'=>$spans,'pages'=>$pages,'paths'=>$paths,
            'required'=>$required,'wire'=>$raw,'original_sha256'=>$doc['original_sha256'],'file_sha256'=>$doc['text_sha256'],
            'version'=>self::VERSION,'prepared_sha256'=>hash('sha256',$raw)];
    }

    /** Use the same earlier heading-group references as Catalogue._structural_parent. */
    private static function verifyPdfParents(array $parts): void
    {
        $groups = $ids = [];
        foreach ($parts as $ordinal => $part) {
            $ids[$part['locator']] = $ordinal;
            $groups[$part['group']][] = $ordinal;
        }
        foreach ($groups as $members) {
            $parents = [];
            foreach ($members as $ordinal) {
                foreach ($parts[$ordinal]['references'] as $reference) {
                    $target = $parts[$ids[$reference]];
                    if (self::isHeadingGroup($target['group']) && $target['chars'][0] < $parts[$ordinal]['chars'][0]) {
                        $parents[$target['group']] = true;
                    }
                }
            }
            $group = count($parents) === 1 ? array_key_first($parents) : null;
            foreach ($members as $ordinal) {
                $part = $parts[$ordinal];
                $references = array_filter($part['references'],
                    static fn (string $reference): bool => $parts[$ids[$reference]]['group'] === $group);
                self::require($group === null ? $part['parent'] === null :
                    count($references) === 1 && reset($references) === $part['parent'],
                    'A structural parent disagrees with the reviewed references.');
            }
        }
    }

    public static function exportText(array $row, string $original, string $text, array $evidence): string
    {
        self::require(count($evidence) <= 1000, 'This edition exceeds the prepared document passage limit.');
        $catalogue = new StructuralEvidence($evidence, [$row['revision']=>$text]);
        preg_match_all('/[^\x00-\x7f]/u', $text, $matches, PREG_OFFSET_CAPTURE);
        $offsets = $deltas = [];
        $delta = 0;
        foreach ($matches[0] as [$character,$byte]) {
            $offsets[] = $byte;
            $delta += strlen($character)-1;
            $deltas[] = $delta;
        }
        $char = static fn (int $byte): int => $byte - ($deltas[self::before($offsets,$byte)-1] ?? 0);
        $keys = $groups = $lead = [];
        foreach ($evidence as $id => $part) {
            $keys[$id] = 'passage-' . (count($keys)+1);
            $native = $part['structure']['locator'] ?? $id;
            $kind = $part['structure']['kind'] ?? (isset($part['structure']['label']) ? 'paragraph' : 'review');
            $groups[$native] ??= $kind . '-' . count($groups);
            $lead[$native] ??= $keys[$id];
        }
        $parts = [];
        foreach ($evidence as $id => $part) {
            $shape = $part['structure'] ?? [];
            $parent = $shape['parent'] ?? null;
            self::require($parent === null || isset($lead[$parent]), 'A structural parent is missing.');
            $headings = [];
            foreach ($catalogue->headings($id) as $h) {
                $headings[] = ['carrier'=>$keys[$h['citation_id']],'chars'=>array_map($char,$h['chars']),'level'=>$h['level']];
            }
            $parts[] = ['locator'=>$keys[$id],'chars'=>[$char($part['byte_start']),$char($part['byte_end'])],
                'lines'=>[$part['line_start'],$part['line_end']],'sha256'=>$part['excerpt_sha256'],
                'group'=>$groups[$shape['locator'] ?? $id],'label'=>$shape['label'] ?? null,
                'parent'=>$parent === null ? null : $lead[$parent],
                'references'=>array_map(static fn (string $target): string => $keys[$target],$part['required'] ?? []),
                'headings'=>$headings];
        }
        $raw = self::encode(['format'=>'aurora-prepared-document','version'=>1,'title'=>$row['title'],
            'kind'=>$row['kind'] === 'paste' ? 'txt' : $row['kind'],'original'=>base64_encode($original),
            'original_sha256'=>hash('sha256',$original),'text'=>base64_encode($text),'text_sha256'=>hash('sha256',$text),
            'constraints'=>['applicability'=>[],'effective_from'=>null,'effective_to'=>null], 'pdf'=>null,'passages'=>$parts]);
        self::prepare($raw);
        return $raw;
    }

    /** Check retained span-based Chunker records against the extraction, independently of the reviewed passages. */
    private static function verifyPdfProof(array $source): void
    {
        $proof = $source['document']['pdf'];
        $chunker = $proof['chunker'];
        self::require(in_array($chunker['sha256'], self::CHUNKER_SOURCES, true) &&
            ($chunker['revision'] === self::CHUNKER_BASELINE ||
                ($chunker['revision'] === self::CHUNKER_REVISION && $chunker['sha256'] === self::CHUNKER_SHA256)) &&
            is_array($chunker['folio_lines']), 'Unsupported span-based PDF preparation source.');

        $raw = self::decodeBytes($proof['index'], $proof['index_sha256'], 1_800_000);
        // The qualified reader obtains the source name from the first LF-delimited record.
        self::require(trim(explode("\n", $raw, 2)[0], " \t\r") !== '', 'The first Chunker record is missing.');
        $records = preg_split('/\r\n|[\r\n]/', $raw);
        $records = array_filter($records, static fn (string $line): bool => trim($line) !== '');
        self::require(count($records) >= 1 && count($records) <= 5000, 'Invalid Chunker record count.');

        $text = $source['text'];
        $lines = explode("\n", $text);
        $folios = array_fill_keys($chunker['folio_lines'], true);
        $sortedFolios = $chunker['folio_lines'];
        sort($sortedFolios);
        self::require($sortedFolios === $chunker['folio_lines'], 'Invalid order of Chunker folios.');
        [$characters, $byteOffset] = self::coordinates($text);
        $charOffsets = [0];
        foreach ($lines as $line) {
            $charOffsets[] = end($charOffsets) + preg_match_all('/./us', $line) + 1;
        }
        $activeStarts = $activePages = $edges = [];
        foreach ($proof['pages'] as $page) {
            [$first, $last] = $page['lines'];
            $firstBody = $lastBody = null;
            for ($line = $first + 1; $line <= $last; ++$line) {
                if (preg_match('/\S/u', $lines[$line - 1]) !== 1) {
                    continue;
                }
                $firstBody ??= $line;
                $lastBody = $line;
                if (!isset($folios[$line])) {
                    $activeStarts[] = $charOffsets[$line - 1];
                    $activePages[] = $page['page'];
                }
            }
            if ($firstBody !== null) {
                $edges[$firstBody] = $edges[$lastBody] = true;
            }
        }
        self::require(array_diff_key($folios, $edges) === [], 'Chunker folios must occur at PDF page edges.');

        $hasEvidence = static function (int $start, int $end) use ($activeStarts, $text, $charOffsets, $byteOffset): bool {
            if ($end <= $start) {
                return false;
            }
            $first = self::before($activeStarts, $start + 1) - 1;
            $last = self::before($activeStarts, $end);
            for ($i = max(0, $first); $i < $last; ++$i) {
                $line = self::before($charOffsets, $activeStarts[$i] + 1) - 1;
                $from = max($start, $charOffsets[$line]);
                $to = min($end, $charOffsets[$line + 1]);
                if ($from < $to && preg_match('/\S/u', substr($text, $byteOffset($from),
                    $byteOffset($to) - $byteOffset($from))) === 1) {
                    return true;
                }
            }
            return false;
        };

        $sourceName = null;
        $seen = $occurrences = $base = $paragraphs = [];
        $previous = null;
        $stem = '';
        foreach ($records as $record) {
            $row = json_decode($record, true, 4, JSON_THROW_ON_ERROR);
            $fields = [...self::CHUNKER_FIELDS, ...self::CHUNKER_NUMBERS];
            // Rows are flat. Count unquoted separators to detect keys lost during decoding.
            self::require(is_array($row) && count($row) === count($fields) &&
                array_diff($fields, array_keys($row)) === [] &&
                preg_match_all('~"(?:[^"\\\\]++|\\\\.)*+"(*SKIP)(*F)|:~s', $record) === count($fields),
                'Invalid Chunker record fields.');
            foreach (self::CHUNKER_FIELDS as $field) {
                self::require(is_string($row[$field]), 'Invalid Chunker record text field.');
            }
            foreach (self::CHUNKER_NUMBERS as $field) {
                self::require(is_int($row[$field]), 'Invalid Chunker record number.');
            }
            $sourceName ??= $row['source_pdf'];
            $kind = $row['chunk_type'];
            $article = $row['article'];
            $paragraph = $row['paragraph'];
            $section = $row['section_type'];
            $id = $row['chunk_id'];
            self::require($sourceName !== '' && $row['source_pdf'] === $sourceName &&
                in_array($kind, ['article', 'paragraph', 'supplement'], true) &&
                in_array($section, self::SECTION_TYPES, true) && ($article !== '') === ($section === 'article') &&
                ($paragraph !== '') === ($kind === 'paragraph') && ($kind === 'paragraph' || ($kind === 'article') === ($article !== '')) &&
                self::chunkerLabel($article) && self::chunkerLabel($paragraph) &&
                preg_match('/\A(?:article|section)-[a-zA-Z0-9-]+\z/D', $id) === 1 &&
                $row['file_name'] === $id . '.md' && !isset($seen[$id]), 'Invalid Chunker record identity.');
            $seen[$id] = true;
            $start = $row['source_start'];
            $end = $row['source_end'];
            $first = $row['line_start'];
            $last = $row['line_end'];
            self::require($start >= 0 && $start < $end && $end <= $characters &&
                $first === self::before($charOffsets, $start + 1) && $last === self::before($charOffsets, $end),
                'Chunker coordinates disagree with the extraction.');
            $left = $byteOffset($start);
            $right = $byteOffset($end);
            $pageStart = $activePages[self::before($activeStarts, $start + 1) - 1] ?? null;
            $pageEnd = $activePages[self::before($activeStarts, $end) - 1] ?? null;
            self::require($pageStart === $row['page_start'] && $pageEnd === $row['page_end'] &&
                self::chunkerRendering($row, substr($text, $left, $right - $left)),
                'Chunker text or PDF pages disagree with the extraction.');

            $parent = [$article, $section, $row['section_label'], $row['title']];
            $identity = [$kind, $paragraph, $row['occurrence'], $row['part_count'], $parent];
            $part = $row['part'];
            self::require(1 <= $part && $part <= $row['part_count'] && $row['part_count'] <= count($records),
                'Invalid Chunker part count.');
            if ($part === 1) {
                self::require(($previous === null || $previous[0] === $previous[1]) &&
                    $charOffsets[$first - 1] === $start, 'Incomplete Chunker continuation or invalid first part.');
                $key = implode("\0", [$kind, $article !== '' ? strtoupper($article) :
                    UnicodeText::fold($row['section_label'] !== '' ? $row['section_label'] : $row['title']),
                    strtoupper($paragraph), $section]);
                $occurrences[$key] = ($occurrences[$key] ?? 0) + 1;
                self::require($row['occurrence'] === $occurrences[$key], 'Invalid Chunker occurrence.');
                self::verifyChunkerLabel($row, $lines[$first - 1]);
                $stem = $id;
            } else {
                self::require($previous !== null && $previous[0] + 1 === $part && $previous[2] === $identity &&
                    $id === $stem . '--part-' . $part && $previous[3] <= $start && !$hasEvidence($previous[3], $start),
                    'Invalid Chunker continuation.');
            }
            $previous = [$part, $row['part_count'], $identity, $end];
            if ($kind === 'paragraph') {
                $paragraphs[] = [$start, $end, $stem, $parent];
            } else {
                $base[] = [$start, $end, $stem, $parent];
            }
        }
        self::require($base !== [] && $previous[0] === $previous[1], 'Missing Chunker base record or continuation.');
        sort($base);
        sort($paragraphs);
        $cursor = 0;
        foreach ($base as [$start, $end]) {
            self::require($cursor <= $start && !$hasEvidence($cursor, $start), 'Chunker base records overlap or omit evidence.');
            $cursor = $end;
        }
        self::require(!$hasEvidence($cursor, $characters), 'Chunker base records omit evidence.');
        $cursor = $owner = 0;
        foreach ($paragraphs as [$start, $end, , $parent]) {
            while (isset($base[$owner + 1]) && $base[$owner + 1][0] <= $start) {
                ++$owner;
            }
            [$first, $covered, $group, $metadata] = $base[$owner];
            self::require($cursor <= $start && $first <= $start && $start < $covered && $metadata === $parent,
                'Chunker paragraph overlaps or is outside its parent.');
            for ($i = $owner + 1; isset($base[$i]) && $base[$i][0] < $end; ++$i) {
                [$next, $last, $nextGroup, $nextMetadata] = $base[$i];
                self::require($nextGroup === $group && $nextMetadata === $parent && !$hasEvidence($covered, $next),
                    'Chunker paragraph crosses its parent boundary.');
                $covered = $last;
            }
            self::require($covered >= $end, 'Chunker paragraph ends outside its parent.');
            $cursor = $end;
        }
    }

    /** Map Unicode code-point offsets using only the positions of multibyte characters. */
    private static function coordinates(string $text): array
    {
        preg_match_all('/[^\x00-\x7f]/u', $text, $matches, PREG_OFFSET_CAPTURE);
        $positions = $deltas = [];
        $delta = 0;
        foreach ($matches[0] as [$character, $byte]) {
            $positions[] = $byte - $delta;
            $delta += strlen($character) - 1;
            $deltas[] = $delta;
        }
        return [strlen($text) - $delta,
            static fn (int $offset): int => $offset + ($deltas[self::before($positions, $offset) - 1] ?? 0)];
    }

    private static function chunkerLabel(string $value): bool
    {
        return $value === '' || preg_match('~\A' . self::LABEL_COMPONENT . '(?:[.-]' . self::LABEL_COMPONENT . ')*\z~iD', $value) === 1;
    }

    private static function verifyChunkerLabel(array $row, string $line): void
    {
        $printedLabel = $row['paragraph'] !== '' ? $row['paragraph'] : $row['article'];
        if ($row['paragraph'] !== '') {
            $heading = trim(str_replace("\u{00AD}", '', UnicodeText::nfkc($line)));
            $heading = preg_replace('/\A#{1,6}[ \t]+/', '', $heading);
            $label = preg_quote(UnicodeText::nfkc($row['paragraph']), '~');
            self::require(preg_match('~\A(?:(?:CLAUSE|PARAGRAPH)\s+)?' . $label .
                '((?:[ \t]*\([A-Za-z0-9]+\))+)?(?=\z|[\s.,;:()–—-])~iu', $heading, $match) === 1,
                'Chunker paragraph label disagrees with the extraction.');
            $printedLabel .= str_replace([' ', "\t"], '', $match[1] ?? '');
        } elseif ($printedLabel === '' && $row['section_label'] !== '') {
            $component = self::LABEL_COMPONENT;
            self::require(preg_match('~\A(?:section|chapter|part|title) ((?:[A-Z0-9]+\.[0-9]+|' .
                $component . ')(?:[.-]' . $component . ')*)\z~iD', $row['section_label'], $match) === 1,
                'Invalid Chunker section label.');
            $printedLabel = $match[1];
        }
        self::require($printedLabel === '' || self::validLabel($printedLabel), 'Invalid Chunker printed label.');
    }

    private static function chunkerRendering(array $row, string $body): bool
    {
        $rendered = $row['text'];
        if ($rendered === $body) {
            return true;
        }
        $article = $row['article'];
        $title = $row['title'];
        $articleTitle = 'Article ' . $article . ' — ' . ($title === '' ? 'Untitled' : $title);
        $section = $row['section_label'];
        $parent = $article !== '' ? $articleTitle : $title;
        if ($article === '' && $section !== '' && UnicodeText::fold($section) !== UnicodeText::fold($title)) {
            $parent = $section . ' — ' . $title;
        }
        $prefix = match ($row['chunk_type']) {
            'article' => $row['part'] > 1 ? "# $articleTitle\n\n" : '',
            'paragraph' => "# $parent\n\n## Paragraph " . $row['paragraph'] . "\n\n",
            'supplement' => "# $title\n\n",
        };
        foreach (array_unique(['', $prefix]) as $header) {
            if (str_starts_with($rendered, $header) &&
                preg_match('/\A(~{3,})text\n/', substr($rendered, strlen($header)), $fence) === 1 &&
                $rendered === $header . $fence[0] . $body . (str_ends_with($body, "\n") ? '' : "\n") . $fence[1] . "\n") {
                return true;
            }
        }
        return false;
    }

    private static function pdfPages(mixed $proof, array $lines): array
    {
        self::require(is_array($proof) && array_keys($proof) === ['chunker','index','index_sha256','pages'] &&
            is_array($proof['chunker']) && array_keys($proof['chunker']) ===
            ['extractor','folio_lines','pypdf_version','revision','sha256'] &&
            $proof['chunker']['extractor'] === 'pypdf' && $proof['chunker']['pypdf_version'] === '7.2.0' &&
            is_string($proof['chunker']['sha256']) && preg_match('/\A[a-f0-9]{64}\z/D', $proof['chunker']['sha256']) === 1 &&
            is_string($proof['chunker']['revision']) && preg_match('/\A[a-f0-9]{40}\z/D', $proof['chunker']['revision']) === 1,
            'Missing or unsupported PDF provenance.');
        $pages = $proof['pages'];
        $folios = $proof['chunker']['folio_lines'];
        self::require(is_array($pages) && array_is_list($pages) && count($pages) >= 1 && count($pages) <= 256 &&
            ($folios === null || is_array($folios) && array_is_list($folios) && count($folios) <= 512), 'Invalid PDF page map.');
        $ignored = $pageForLine = [];
        foreach ($folios ?? [] as $n) {
            self::require(is_int($n) && $n >= 1 && isset($lines[$n-1]) && !isset($ignored[$n]) &&
                preg_match('/\A(?:[0-9]{1,8}|[IVXLCDM]+)\z/iD', trim($lines[$n-1])) === 1, 'Invalid PDF folio.');
            $ignored[$n] = true;
        }
        $start = 1;
        foreach ($pages as $i => $page) {
            $number = $i+1;
            $range = $page['lines'] ?? null;
            self::require(is_array($page) && array_keys($page) === ['blank','lines','page'] && $page['page'] === $number &&
                is_bool($page['blank']) && is_array($range) && array_is_list($range) && count($range) === 2 &&
                $range[0] === $start && is_int($range[1]) && $range[1] >= $start && $range[1] <= count($lines) &&
                $lines[$start-1] === '<!-- Page ' . $number . ' -->', 'Invalid PDF physical page boundary.');
            $ignored[$start] = true;
            $hasText = false;
            for ($line = $start; $line <= $range[1]; ++$line) {
                self::require($line === $start || preg_match('/\A\s*<!-- Page \d+ -->\s*\z/D', $lines[$line-1]) !== 1,
                    'Unexpected PDF page marker.');
                $pageForLine[$line] = $number;
                $hasText = $hasText || !isset($ignored[$line]) && preg_match('/\S/u', $lines[$line-1]) === 1;
            }
            self::require($page['blank'] === !$hasText, 'PDF blank-page evidence differs.');
            $start = $range[1]+1;
        }
        self::require($start === count($lines)+1, 'Incomplete PDF physical page map.');
        return [$ignored,$pageForLine];
    }
}
