<?php

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

/** Immutable, scoped catalogue metadata used by the existing Basic research owner. */
final class StructuralEvidence
{
    private const LEVELS = ['title' => 1, 'part' => 2, 'chapter' => 3, 'article' => 4, 'section' => 4,
        'appendix' => 4, 'addendum' => 4, 'supplement' => 4, 'heading' => 6];
    private const ENCLOSURES = ['title' => 1, 'part' => 2, 'chapter' => 3, 'section' => 4];
    // Python str.isspace() and str.splitlines() use different sets.
    private const SPACE = '\x{09}-\x{0d}\x{1c}-\x{20}\x{85}\x{a0}\x{1680}\x{2000}-\x{200a}' .
        '\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}';
    private const LINE_END = '\r\n\x{0b}\x{0c}\x{1c}-\x{1e}\x{85}\x{2028}\x{2029}';
    // Python's case-insensitive ASCII patterns also match dotted and dotless I.
    private const SCOPE_TITLE = '\A(?:(?i:sen[iİı]or[iİı]ty)[' . self::SPACE . ']+)?' .
        '(?i:d[iİı]str[iİı]cts?|reg[iİı]ons?|jur[iİı]sd[iİı]ct[iİı]ons?)[' . self::SPACE . ']+';
    private const MARKDOWN = '~\A#{1,6}[ \t]+~';
    private const SEPARATE = ['appendix', 'addendum', 'supplement', 'front_matter', 'contents', 'index'];
    private const PREFIX = '~\A(?:art[iİı]cle|(?:sub)?sect[iİı]on|chapter|part|t[iİı]tle|append[iİı]x|addendum|supplement)[ \t]+' .
        '(?:[0-9]+[A-Zİı]?|[IVXLCDMİı]+|[A-Zİı])(?:[ \t.:–—-]+|\z)~iu';
    private const TITLE_CONNECTORS = ['a','an','and','as','at','but','by','for','from','in','into','is',
        'of','on','or','the','to','under','upon','when','with'];
    private const ORDINAL_SUFFIXES = ['st','nd','rd','th'];
    private const RULE_WORDS = ['cannot','entitled','except','may','must','payable','prohibited','required','shall','unless','will'];
    private const STOP = 'a an and are as at be by can could does for from how i in is it me my of on or should that the their this to was what when where which who will with would you your article clause section say says';
    private array $groups = [];
    private array $groupFor = [];
    private array $labelIndex = [];
    private array $paths = [];
    private array $boundaries = [];

    /** @param array<string, string> $texts Verified canonical text by revision, when available. */
    public function __construct(private array $sources, array $texts = [], ?array $preparedFurniture = null)
    {
        foreach ($sources as $id => $source) {
            if ($id !== $source['citation_id'] || !TextDocument::validPassage($source)) {
                throw new \InvalidArgumentException('Invalid scoped source.');
            }
            $group = $source['revision_id'] . ':' . ($source['structure']['locator'] ?? $source['locator']);
            $this->groups[$group][] = $id;
            $this->groupFor[$id] = $group;
        }
        uasort($this->groups, function (array $a, array $b): int {
            $first = $this->sources[$a[0]];
            $second = $this->sources[$b[0]];
            return [$first['revision_id'], $first['byte_start']] <=> [$second['revision_id'], $second['byte_start']];
        });
        foreach ($this->groups as $group => &$parts) {
            usort($parts, fn (string $a, string $b): int => $sources[$a]['byte_start'] <=> $sources[$b]['byte_start']);
            $first = $sources[$parts[0]];
            $label = $first['structure']['label'] ?? null;
            if ($label !== null && !in_array($this->kind($parts[0]), ['contents', 'index'], true)) {
                $this->labelIndex[PrintedReferences::label($label)][$group] = $parts[0];
            }
        }
        unset($parts);
        $this->buildPaths($texts, $preparedFurniture);
    }

    public function source(string $id): array
    {
        return $this->sources[$id];
    }

    private function kind(string $id): string
    {
        return $this->sources[$id]['structure']['kind'] ??
            (isset($this->sources[$id]['structure']['label']) ? 'paragraph' : '');
    }

    private function parent(string $id): ?string
    {
        $source = $this->sources[$id];
        $group = $source['structure']['parent'] ?? null;
        if ($group === null) {
            return null;
        }
        $group = $source['revision_id'] . ':' . $group;
        $carrier = $this->groups[$group][0] ?? null;
        return $carrier !== null && $this->sources[$carrier]['byte_end'] <= $source['byte_start'] ? $carrier : null;
    }

    public function parts(string $id): ?array
    {
        if (!isset($this->groupFor[$id])) {
            return null;
        }
        $parts = $this->groups[$this->groupFor[$id]];
        $first = $this->sources[$parts[0]];
        $signature = $first['structure'] ?? [];
        if (count($parts) !== ($signature['parts'] ?? 1)) {
            return null;
        }
        $end = -1;
        foreach ($parts as $offset => $key) {
            $source = $this->sources[$key];
            $shape = $source['structure'] ?? [];
            if (($shape['part'] ?? 1) !== $offset + 1 || $source['byte_start'] < $end ||
                array_diff_assoc(array_diff_key($shape, ['part' => 1]), array_diff_key($signature, ['part' => 1])) !== []) {
                return null;
            }
            $end = $source['byte_end'];
        }
        return $parts;
    }

    /** Headings always carry an exact range inside a separately verified passage. */
    public function headings(string $id): array
    {
        $source = $this->sources[$id];
        if (($source['structure']['version'] ?? null) === PreparedDocument::VERSION) {
            return $source['reviewed_headings'] ?? [];
        }
        return $this->paths[$id] ?? [];
    }

    private static function title(string $line): bool
    {
        $markdown = preg_match(self::MARKDOWN, $line, $marker) === 1;
        $title = $markdown ? substr($line, strlen($marker[0])) : $line;
        if (preg_match_all('~.~us', $title) > 160 ||
            substr_count($title, '(') !== substr_count($title, ')') || preg_match('~\([^()]*\(~u', $title)) {
            return false;
        }
        $classes = UnicodeText::headingClasses();
        $letters = $classes['letters'];
        $nondigits = $letters . $classes['numbers'];
        $alnum = $nondigits . $classes['decimal'];
        $word = $alnum . '_';
        $body = $alnum . $classes['marks'];
        $upper = '~\A[' . $classes['upper'] . ']~u';
        $shape = preg_replace('~:\z~', '', UnicodeText::nfc($title));
        if (!preg_match("~\A[$letters][$body \t’'&/–—()\-]*\z~u", $shape)) {
            return false;
        }
        $wordPattern = "~[$nondigits]+(?:[’'][$nondigits]*)?~u";
        $ordinal = implode('|', self::ORDINAL_SUFFIXES);
        // Case folding applies to the suffix only. Python's word boundaries use literal membership.
        $withoutOrdinals = preg_replace("~(?<![$word])[0-9]+(?i:$ordinal)(?![$word])~u", '', $shape);
        preg_match_all($wordPattern, $withoutOrdinals, $matches);
        $words = $matches[0];
        // The rule words and connectors are ASCII. Kelvin sign already composes to K in NFC.
        if ($words === [] || count($words) > 20 ||
            array_intersect(array_map('strtolower', $words), self::RULE_WORDS) !== []) {
            return false;
        }
        if ($markdown) {
            return true;
        }
        if (!preg_match($upper, $title)) {
            return false;
        }
        if (count($words) === 2) {
            return true;
        }
        $split = preg_split('~[' . self::SPACE . ']+[–—-][' . self::SPACE . ']+~u', $shape, 2);
        $checked = $words;
        if (isset($split[1]) && preg_match($upper, $split[0])) {
            preg_match_all($wordPattern, $split[1], $matches);
            $checked = $matches[0];
        }
        foreach ($checked as $word) {
            if (!preg_match($upper, $word) && !in_array(strtolower($word), self::TITLE_CONNECTORS, true) &&
                !in_array($word, self::ORDINAL_SUFFIXES, true)) {
                return false;
            }
        }
        return true;
    }

    private function heading(string $id, string $line, int $offset, int $level, bool $structural = false): ?array
    {
        $clean = preg_replace(self::MARKDOWN, '', $line);
        if ($structural && preg_match(self::PREFIX, $clean, $prefix)) {
            $suffix = substr($clean, strlen($prefix[0]));
            if ($suffix !== '' && !self::title($suffix)) {
                $clean = preg_replace('~[ .:\t–—-]+\z~u', '', $prefix[0]);
            }
        } elseif (!self::title($line)) {
            return null;
        }
        if ($clean === '' || preg_match_all('~.~us', $clean) > 160) {
            return null;
        }
        preg_match(self::MARKDOWN, $line, $marker);
        $start = $this->sources[$id]['byte_start'] + $offset + strlen($marker[0] ?? '');
        return ['citation_id' => $id, 'chars' => [$start, $start + strlen($clean)], 'text' => $clean, 'level' => $level];
    }

    /** Only a whole line in an eligible carrier can supply a heading. */
    private function headingLines(array $parts, ?string $text, ?array $furniture): array
    {
        $rows = [];
        $lastPart = end($parts);
        $separated = $startsLine = true;
        $previousEnd = null;
        foreach ($parts as $id) {
            $source = $this->sources[$id];
            if ($previousEnd !== null && $previousEnd < $source['byte_start']) {
                $separated = true;
            }
            $previousEnd = $source['byte_end'];
            $excerpt = $source['excerpt'];
            $lineBody = '[^' . self::LINE_END . ']';
            preg_match_all('~' . $lineBody . '*(?:\r\n|[' . self::LINE_END . '])|' . $lineBody . '+\z~u',
                $excerpt, $lines, PREG_OFFSET_CAPTURE);
            foreach ($lines[0] as [$raw, $offset]) {
                $endsLine = str_ends_with($raw, "\n") || str_ends_with($raw, "\r");
                $start = $source['byte_start'] + $offset;
                $end = $start + strlen($raw);
                $whole = $text === null
                    ? $startsLine && ($endsLine || ($id === $lastPart && $end === $source['byte_end']))
                    : ($start === 0 || str_contains("\r\n", $text[$start - 1])) &&
                        ($endsLine || $end === strlen($text) || str_contains("\r\n", $text[$end]));
                $nonspace = '[^' . self::SPACE . ']';
                if (preg_match('~' . $nonspace . '(?:.*' . $nonspace . ')?~us', $raw, $line, PREG_OFFSET_CAPTURE)) {
                    [$clean, $left] = $line[0];
                    if ($furniture !== null && (isset($furniture[$start + $left]) || self::pageMarker($clean))) {
                        $separated = true;
                        $startsLine = $endsLine;
                        continue;
                    }
                    $rows[] = [$id, $clean, $offset + $left, $separated, $whole];
                    $separated = false;
                } else {
                    $separated = true;
                }
                $startsLine = $endsLine;
            }
        }
        return $rows;
    }

    private function rowHeading(array $row, int $level, bool $structural = false): ?array
    {
        return $row[4] ? $this->heading($row[0], $row[1], $row[2], $level, $structural) : null;
    }

    private static function enclosureLevel(string $line): ?int
    {
        $clean = preg_replace(self::MARKDOWN, '', $line);
        if (!preg_match(self::PREFIX, $clean) || !self::title($clean)) {
            return null;
        }
        $kind = strtolower(strtok($clean, " \t"));
        return self::ENCLOSURES[$kind] ?? null;
    }

    private static function trimHeadingWhitespace(string $text): string
    {
        return preg_replace('~\A[' . self::SPACE . ']+|[' . self::SPACE . ']+\z~u', '', $text);
    }

    private static function belowLevel(array $path, int $level): array
    {
        return array_values(array_filter($path, static fn (array $heading): bool => $heading['level'] < $level));
    }

    private function buildPaths(array $texts, ?array $furniture): void
    {
        $levels = $furniture === null ? self::LEVELS : self::LEVELS + ['subsection' => 6];
        $path = $directTitles = $enclosures = [];
        $previous = $previousParent = null;
        foreach ($this->groups as $group => $parts) {
            $id = $parts[0];
            $source = $this->sources[$id];
            $kind = $this->kind($id);
            $text = $texts[$source['revision_id']] ?? null;
            $newRevision = $previous === null || $previous['revision_id'] !== $source['revision_id'];
            $overlap = !$newRevision && $previous['byte_end'] > $source['byte_start'];
            $gap = $newRevision || $overlap ? null : self::headingGap($text, $previous['byte_end'], $source['byte_start']);
            if ($newRevision || $overlap || in_array($kind, self::SEPARATE, true)) {
                $enclosures = [];
            } elseif ($gap !== null && $enclosures !== []) {
                foreach (preg_split('~\r\n|[' . self::LINE_END . ']~u', $gap) as $line) {
                    if (($level = self::enclosureLevel(self::trimHeadingWhitespace($line))) !== null) {
                        $enclosures = self::belowLevel($enclosures, $level);
                    }
                }
            }
            if ($gap === null || !self::headingGapIsEmpty($gap, $previous['byte_end'], $furniture)) {
                $path = [];
                $previousParent = null;
            }
            $previous = $this->sources[end($parts)];
            if ($this->parts($id) === null) {
                $path = [];
                $previousParent = null;
                continue;
            }
            $prefix = [$id];
            foreach (array_slice($parts, 1) as $part) {
                $from = $this->sources[end($prefix)]['byte_end'];
                $gap = self::headingGap($text, $from, $this->sources[$part]['byte_start']);
                if ($gap === null || !self::headingGapIsEmpty($gap, $from, $furniture)) {
                    break;
                }
                $prefix[] = $part;
            }
            $previous = $this->sources[end($prefix)];
            $rows = $this->headingLines($prefix, $text, $furniture);
            if ($rows === []) {
                continue;
            }

            $last = end($rows);
            $trailing = count($rows) > 1 && $last[3] ? $this->rowHeading($last, self::localLevel($last[1])) : null;
            $completePrefix = count($prefix) === count($parts);
            $nextEnclosure = $kind === 'paragraph' && $trailing !== null && $completePrefix
                ? self::enclosureLevel($trailing['text']) : null;

            if (isset($levels[$kind])) {
                $level = $levels[$kind];
                $path = self::belowLevel($path, $level);
                $direct = [];
                if (($heading = $this->rowHeading($rows[0], $level, true)) !== null) {
                    $direct[] = $heading;
                    $clean = preg_replace(self::MARKDOWN, '', $rows[0][1]);
                    if (isset($rows[1]) && preg_match(self::PREFIX, $clean, $designator) && $designator[0] === $clean &&
                        ($subtitle = $this->rowHeading($rows[1], $level)) !== null) {
                        $direct[] = $subtitle;
                    }
                    $path = [...$path, ...$direct];
                    if ($trailing !== null && !in_array($trailing['chars'], array_column($path, 'chars'), true)) {
                        $path = [...self::belowLevel($path, $trailing['level']), $trailing];
                    }
                }
                $directTitles[$id] = $direct;
                if (isset(self::ENCLOSURES[$kind])) {
                    $enclosures = self::belowLevel($enclosures, $level);
                    if (self::enclosureLevel($rows[0][1]) === $level) {
                        $enclosures = [...$enclosures, ...$direct];
                    }
                }
            }

            // Enclosing headings and local paragraph scope have separate levels in Lite.
            $end = count($rows) - ($nextEnclosure === null ? 0 : 1);
            for ($i = isset(self::ENCLOSURES[$kind]) ? 1 : 0; $i < $end; ++$i) {
                if ($rows[$i][4] && ($level = self::enclosureLevel($rows[$i][1])) !== null) {
                    $enclosures = self::belowLevel($enclosures, $level);
                }
            }

            $headings = $enclosures;
            if ($kind !== 'paragraph') {
                $previousParent = isset($levels[$kind]) ? $id : null;
                if ($furniture !== null && ($parent = $this->parent($id)) !== null) {
                    $headings = [...$headings, ...($directTitles[$parent] ?? [])];
                    foreach (array_slice($parts, count($prefix)) as $part) {
                        $this->paths[$part] = $directTitles[$parent] ?? [];
                    }
                }
                if ($previousParent === null) {
                    $path = [];
                }
            } else {
                $parent = $this->parent($id);
                if ($parent !== $previousParent && $parent !== null) {
                    $parentGroup = $this->groupFor[$parent];
                    $path = array_values(array_filter($path, fn (array $entry): bool =>
                        $entry['level'] <= 4 && $this->groupFor[$entry['citation_id']] === $parentGroup));
                }
                $previousParent = $parent;
                foreach (array_slice($rows, 1) as $row) {
                    if (!$row[3]) {
                        continue;
                    }
                    $level = self::localLevel($row[1]);
                    if ($level === 5 || preg_match(self::MARKDOWN, $row[1]) ||
                        $this->rowHeading($row, $level) !== null) {
                        $this->boundaries[$group] = true;
                        if ($trailing === null || $row !== $last) {
                            $path = self::belowLevel($path, $level);
                        }
                    }
                }
                if ($parent !== null) {
                    if ($furniture !== null) {
                        foreach (array_slice($parts, count($prefix)) as $part) {
                            $this->paths[$part] = $directTitles[$parent] ?? [];
                        }
                    }
                    $headings = [...$headings, ...($directTitles[$parent] ?? []), ...$path];
                }
            }
            $unique = [];
            foreach ($headings as $entry) {
                $unique[$entry['citation_id'] . ':' . implode(':', $entry['chars'])] = $entry;
            }
            foreach ($prefix as $part) {
                $this->paths[$part] = array_values($unique);
            }
            if ($kind === 'paragraph' && $trailing !== null && $completePrefix) {
                $path = [...self::belowLevel($path, $trailing['level']), $trailing];
                if ($nextEnclosure !== null) {
                    $trailing['level'] = $nextEnclosure;
                    $enclosures = [...self::belowLevel($enclosures, $nextEnclosure), $trailing];
                }
            }
        }
    }

    private static function headingGap(?string $text, int $from, int $to): ?string
    {
        return $from === $to ? '' : ($text !== null ? substr($text, $from, $to - $from) : null);
    }

    private static function pageMarker(string $line): bool
    {
        return preg_match('/\A<!--\s*Page [1-9][0-9]*\s*-->\z/u', $line) === 1;
    }

    private static function headingGapIsEmpty(string $gap, int $from, ?array $furniture): bool
    {
        if ($furniture === null) {
            return self::trimHeadingWhitespace($gap) === '';
        }
        foreach (explode("\n", $gap) as $raw) {
            $line = self::trimHeadingWhitespace($raw);
            $start = $from + self::leadingWhitespace($raw);
            if ($line !== '' && !isset($furniture[$start]) && !self::pageMarker($line)) {
                return false;
            }
            $from += strlen($raw) + 1;
        }
        return true;
    }

    private static function leadingWhitespace(string $line): int
    {
        preg_match('~\A[' . self::SPACE . ']*~u', $line, $match);
        return strlen($match[0]);
    }

    /** Mirrors SourceStructure's page furniture for the heading walk only. */
    private static function preparedFurniture(string $text): array
    {
        $furniture = [];
        $offset = 0;
        $previousMarker = false;
        $previousFolio = null;
        foreach (explode("\n", $text) as $raw) {
            $line = self::trimHeadingWhitespace($raw);
            if ($line !== '') {
                $marker = self::pageMarker($line);
                $folio = PreparedDocument::isFolio($line)
                    ? $offset + self::leadingWhitespace($raw) : null;
                if ($marker && $previousFolio !== null) {
                    $furniture[$previousFolio] = true;
                }
                if ($previousMarker && $folio !== null) {
                    $furniture[$folio] = true;
                }
                $previousMarker = $marker;
                $previousFolio = $folio;
            }
            $offset += strlen($raw) + 1;
        }
        return $furniture;
    }

    /** Derive paths from reviewed ranges independently of the carried assertions. */
    public static function verifyPreparedHeadings(array $sources, string $text): bool
    {
        $revision = reset($sources)['revision_id'];
        $catalogue = new self($sources, [$revision => $text], self::preparedFurniture($text));
        foreach ($sources as $id => $source) {
            if (($catalogue->paths[$id] ?? []) !== ($source['reviewed_headings'] ?? [])) {
                return false;
            }
        }
        return true;
    }

    private static function localLevel(string $line): int
    {
        $clean = preg_replace(self::MARKDOWN, '', $line);
        $classes = UnicodeText::headingClasses();
        $word = $classes['letters'] . $classes['numbers'] . $classes['decimal'] . '_';
        return preg_match('~' . self::SCOPE_TITLE . '(?=[' . $word . '])~u', $clean) === 1 ? 5 : 6;
    }

    private function matches(string $label, string|array $kind, ?string $revision): array
    {
        $hits = $this->labelIndex[$label] ?? [];
        if ($revision !== null) {
            $hits = array_filter($hits, fn (string $id): bool =>
                $this->sources[$id]['revision_id'] === $revision && $this->kind($id) === 'paragraph');
        }
        if ($kind !== '') {
            $typed = array_filter($hits, fn (string $id): bool => in_array($this->kind($id), (array) $kind, true));
            if ($typed !== []) {
                $hits = $typed;
            }
        }
        return array_values($hits);
    }

    private function resolve(string $label, string|array $kind = '', ?string $revision = null): array
    {
        $hits = $this->matches($label, $kind, $revision);
        if (!in_array($kind, ['', 'paragraph'], true)) {
            return count($hits) === 1 ? $hits : [];
        }
        if (preg_match('~\A(.+)\(([a-z0-9]+)\)\z~iD', $label, $nested)) {
            $base = $nested[1];
            $leaf = strtolower($nested[2]);
        } else {
            $base = $label;
            $leaf = null;
        }
        $family = [];
        if ($leaf !== null || count($hits) !== 1) {
            $variants = [];
            foreach ($this->groups as $parts) {
                $id = $parts[0];
                $shown = $this->sources[$id]['structure']['label'] ?? null;
                if ($shown !== null && $this->kind($id) === 'paragraph' &&
                    ($revision === null || $this->sources[$id]['revision_id'] === $revision) &&
                    (PrintedReferences::label($shown) === $base ||
                        preg_match('~\A' . preg_quote($base, '~') . '\([a-z0-9]+\)\z~iD', $shown))) {
                    $variants[] = $id;
                }
            }
            if (count($variants) >= 2) {
                $parent = $this->parent($variants[0]);
                $positions = array_flip(array_keys($this->groups));
                $last = $positions[$this->groupFor[$variants[0]]] - 1;
                foreach ($variants as $id) {
                    $parts = $this->parts($id);
                    if ($parent === null || $this->kind($parent) !== 'article' || $this->parent($id) !== $parent ||
                        $positions[$this->groupFor[$id]] !== ++$last || $parts === null ||
                        !preg_match('~\A\s*' . preg_quote($base, '~') . '\s*\(([a-z0-9]+)\)(?=\s|[.,;:–—-]|$)~iu',
                            UnicodeText::nfkc($this->provisionText($parts, '')), $match) || isset($family[strtolower($match[1])])) {
                        $family = [];
                        break;
                    }
                    $family[strtolower($match[1])] = $id;
                }
            }
        }
        if ($family !== []) {
            $targets = $leaf === null ? array_values($family) : (isset($family[$leaf]) ? [$family[$leaf]] : []);
            return array_diff($hits, $targets) === [] ? $targets : [];
        }
        return count($hits) === 1 ? $hits : [];
    }

    public function exact(string $question, int $limit): ?array
    {
        $parsed = PrintedReferences::query($question, $limit);
        if ($parsed['unresolved']) {
            return [];
        }
        if ($parsed['roots'] === []) {
            return $this->definition($question) ?? $this->headingLookup($question);
        }
        foreach ($parsed['literals'] as $expression) {
            $literal = $this->resolve($expression['label'], $expression['kind']);
            if ($literal === []) {
                continue;
            }
            $expanded = array_filter($expression['range'], fn (string $label): bool =>
                $this->resolve($label, $expression['kind']) !== []);
            if (count($expanded) === count($expression['range']) || count($parsed['ranges']) !== 1 ||
                array_map('strval', array_keys($parsed['roots'])) !== $expression['range']) {
                return [];
            }
            return $literal;
        }
        $roots = [];
        foreach ($parsed['roots'] as $label => $kind) {
            $targets = $this->resolve((string) $label, $kind);
            if ($targets === []) {
                return [];
            }
            $roots[$label] = $targets;
        }
        foreach ($parsed['ranges'] as $range) {
            foreach ($range as $label) {
                if (count($roots[$label]) !== 1) {
                    return [];
                }
            }
            $wanted = array_map(fn (string $label): string => $this->groupFor[$roots[$label][0]], $range);
            $siblings = [];
            $inRange = false;
            foreach ($this->groups as $group => $parts) {
                $inRange = $inRange || $group === $wanted[0];
                if ($inRange && $this->kind($parts[0]) === $this->kind($roots[$range[0]][0])) {
                    if ($this->parent($parts[0]) !== $this->parent($roots[$range[0]][0]) ||
                        $this->sources[$parts[0]]['revision_id'] !== $this->sources[$roots[$range[0]][0]]['revision_id']) {
                        return [];
                    }
                    $siblings[] = $group;
                }
                if ($group === end($wanted)) {
                    break;
                }
            }
            if ($siblings !== $wanted) {
                return [];
            }
        }
        $expanded = [];
        foreach (array_merge(...array_values($roots)) as $id) {
            $expanded[] = $id;
            if (isset(self::LEVELS[$this->kind($id)])) {
                foreach ($this->groups as $parts) {
                    if ($this->parent($parts[0]) === $id) {
                        $expanded[] = $parts[0];
                    }
                }
            }
        }
        return array_values(array_unique($expanded));
    }

    public function route(string $question, int $limit): array
    {
        $exact = $this->exact($question, $limit);
        $issues = PrintedReferences::issues($question);
        if ($issues === [] || $exact === []) {
            return ['exact' => $exact, 'mixed' => false];
        }
        $known = $ordinary = [];
        foreach ($issues as $issue) {
            $answer = $this->exact($issue, $limit);
            if ($answer === null) {
                $ordinary[] = $issue;
            } elseif ($answer === []) {
                return ['exact' => [], 'mixed' => false];
            } else {
                array_push($known, ...$answer);
            }
        }
        if ($known === []) {
            return ['exact' => $exact, 'mixed' => false];
        }
        if ($ordinary === []) {
            return ['exact' => array_values(array_unique($known)), 'mixed' => false];
        }
        $other = count($ordinary) === 1 ? $this->mixedAnchor($ordinary[0], $limit) : null;
        return $other === null ? ['exact' => [], 'mixed' => false] :
            ['exact' => array_values(array_unique([...$known, $other])), 'mixed' => true];
    }

    private static function words(string $text): array
    {
        preg_match_all('~[a-z][a-z0-9]+~i', strtolower($text), $words);
        return array_diff_key(array_fill_keys($words[0], true), array_fill_keys(explode(' ', self::STOP), true));
    }

    /** Preserve a positive independent occurrence before any optional hybrid bundle. */
    private function mixedAnchor(string $question, int $limit): ?string
    {
        $query = self::words($question);
        $scores = $frequency = [];
        foreach ($this->sources as $id => $source) {
            $overlap = array_intersect_key($query, self::words($source['excerpt']));
            foreach ($overlap as $word => $_) {
                $frequency[$word] = ($frequency[$word] ?? 0) + 1;
            }
            if ($overlap !== [] && !in_array($this->kind($id), ['contents', 'index'], true)) {
                $prose = preg_split('~\r\n|[' . self::LINE_END . ']~u', self::trimHeadingWhitespace($source['excerpt']));
                if (isset(self::LEVELS[$this->kind($id)]) && count($prose) <= 2 &&
                    $this->heading($id, $prose[0], 0, 4, true) !== null &&
                    (count($prose) === 1 || self::title(self::trimHeadingWhitespace($prose[1])))) {
                    continue;
                }
                $scores[$id] = count($overlap);
            }
        }
        if ($scores === []) {
            return null;
        }
        uksort($scores, static fn (string $a, string $b): int => ($scores[$b] <=> $scores[$a]) ?: strcmp($a, $b));
        $preferred = reset($scores) === count($query) ? array_filter($scores, static fn (int $score): bool =>
            $score === count($query)) : $scores;
        $shortlist = $limit > 1 ? [array_key_first($preferred)] : [];
        $documents = [];
        foreach ($scores as $id => $_) {
            $document = $this->sources[$id]['document_id'];
            if (!isset($documents[$document])) {
                $documents[$document] = true;
                $shortlist[] = $id;
                if (count($documents) === min(2, $limit)) {
                    break;
                }
            }
        }
        $candidates = array_slice($this->ranked([...$shortlist, ...array_keys($preferred)]), 0, $limit);
        $best = null;
        $support = -1.0;
        foreach ($candidates as $id) {
            if (($parts = $this->parts($id)) === null) {
                continue;
            }
            $terms = self::words(implode('', array_map(fn (string $key): string => $this->sources[$key]['excerpt'], $parts)));
            $matched = array_intersect_key($query, $terms);
            ksort($matched, SORT_STRING);
            $weight = 0.0;
            foreach ($matched as $term => $_) {
                if (isset($frequency[$term])) {
                    $weight += log1p(count($this->sources) / $frequency[$term]);
                }
            }
            $score = $weight / sqrt(count($query) + count($terms));
            if ($score > $support) {
                $best = $id;
                $support = $score;
            }
        }
        return $best;
    }

    private function headingLookup(string $question): ?array
    {
        $label = preg_replace('~\A(?:(?:please\s+)?(?:explain|show(?: me)?|what about|read|look up)\s+)~iu', '', trim($question));
        $label = UnicodeText::fold(UnicodeText::nfkc(rtrim($label, '?.!')));
        $matches = [];
        foreach ($this->paths as $id => $path) {
            // Enclosures on other record types are context for the answer packet.
            if ($this->kind($id) !== 'paragraph') {
                continue;
            }
            foreach ($path as $heading) {
                if (UnicodeText::fold(UnicodeText::nfkc($heading['text'])) === $label) {
                    $carrier = $heading['citation_id'];
                    $anchor = $carrier . ':' . $heading['chars'][0];
                    // A trailing heading anchors the first governed occurrence, as in Lite.
                    if ($this->kind($carrier) !== 'paragraph' || !isset($matches[$anchor])) {
                        $matches[$anchor][] = $id;
                    }
                }
            }
        }
        return $matches === [] ? null : (count($matches) === 1 ? array_values(array_unique(reset($matches))) : []);
    }

    private function definition(string $question): ?array
    {
        if (!preg_match('~\A\s*(?:define|what (?:is|does))\s+(.+?)[?.!]*\s*\z~iu', $question, $match)) {
            return null;
        }
        $term = trim(preg_replace('~\A(?:an?|the)\s+|\s+mean\z~iu', '', trim($match[1])), "\"'");
        $term = preg_replace('~\s+~u', ' ', UnicodeText::fold(UnicodeText::nfkc($term)));
        if ($term === '') {
            return null;
        }
        $pattern = '~^\s*(?:[A-Z][.)]?\s+|\([a-z0-9]+\)\s+)?' .
            str_replace(' ', '[ \t]+', preg_quote($term, '~')) . '\s*[:—–]~imu';
        $hits = [];
        foreach ($this->sources as $id => $source) {
            if (!in_array($this->kind($id), ['contents', 'index'], true) &&
                preg_match($pattern, UnicodeText::fold(UnicodeText::nfkc($source['excerpt'])))) {
                $hits[$this->groupFor[$id]] = $id;
            }
        }
        return count($hits) === 1 ? array_values($hits) : null;
    }

    /** Ordered closure for verified reviewed links, same-revision printed targets and complete occurrences. */
    public function closure(array $roots, int $limit): array
    {
        [$keys, $reason] = $this->reviewedClosure($roots, $limit);
        $visited = [];
        $unresolved = false;
        for ($offset = 0; $reason === null && $offset < count($keys); ++$offset) {
            $id = $keys[$offset];
            $group = $this->groupFor[$id];
            if ($this->kind($id) !== 'paragraph' || isset($visited[$group])) {
                continue;
            }
            $visited[$group] = true;
            $reference = $this->printed($this->parts($id));
            $unresolved = $unresolved || $reference['incomplete'];
            if (array_diff($reference['targets'], $keys) !== []) {
                [$keys, $reason] = $this->reviewedClosure([...$keys, ...$reference['targets']], $limit);
            }
        }
        return ['keys' => $reason === null ? $keys : [], 'incomplete' => $unresolved, 'reason' => $reason];
    }

    private function reviewedClosure(array $roots, int $limit): array
    {
        $selected = [];
        for ($offset = 0; $offset < count($roots); ++$offset) {
            $id = $roots[$offset];
            if (isset($selected[$id])) {
                continue;
            }
            $parts = $this->parts($id);
            if ($parts === null) {
                return [[], 'required_source_unavailable'];
            }
            foreach ($parts as $part) {
                $selected[$part] = true;
                array_push($roots, ...($this->sources[$part]['required'] ?? []));
            }
            if (count($selected) > $limit) {
                return [[], 'evidence_limit'];
            }
        }
        return [array_keys($selected), null];
    }

    private function printed(array $parts): array
    {
        $revision = $this->sources[$parts[0]]['revision_id'];
        $body = implode('', array_map(fn (string $key): string => $this->sources[$key]['excerpt'], $parts));
        $labels = PrintedReferences::source($body, function (string $label, string $first, string $last) use ($revision): bool {
            $hits = $this->matches($label, 'paragraph', $revision);
            if (count($hits) !== 1 || ($parts = $this->parts($hits[0])) === null ||
                $first >= $last || ord($last) - ord($first) > 15) {
                return false;
            }
            foreach (range($first, $last) as $suffix) {
                if ($this->matches($label . '(' . $suffix . ')', 'paragraph', $revision) !== []) {
                    return false;
                }
            }
            for ($i = 1; $i < count($parts); ++$i) {
                if ($this->sources[$parts[$i - 1]]['byte_end'] !== $this->sources[$parts[$i]]['byte_start']) {
                    return false;
                }
            }
            $text = implode('', array_map(fn (string $id): string => $this->sources[$id]['excerpt'], $parts));
            preg_match_all('~^([ \t]*)\(([a-z])\)(?=\s|$)~imu', $text, $matches, PREG_SET_ORDER);
            if ($matches === []) {
                return false;
            }
            $indent = static function (string $space): int {
                $column = 0;
                foreach (str_split($space) as $char) {
                    $column += $char === "\t" ? 8 - $column % 8 : 1;
                }
                return $column;
            };
            $min = min(array_map(static fn (array $row): int => $indent($row[1]), $matches));
            $seen = array_map(static fn (array $row): string => strtolower($row[2]),
                array_filter($matches, static fn (array $row): bool => $indent($row[1]) === $min));
            $seen = array_values($seen);
            $needed = range($first, $last);
            foreach ($needed as $letter) {
                if (count(array_keys($seen, $letter, true)) !== 1) {
                    return false;
                }
            }
            $start = array_search($first, $seen, true);
            return array_slice($seen, $start, count($needed)) === $needed;
        });
        $targets = [];
        foreach ($labels['labels'] as $label) {
            if (($ids = $this->resolve($label, 'paragraph', $revision)) !== []) {
                array_push($targets, ...$ids);
            } else {
                $labels['incomplete'] = true;
            }
        }
        return ['targets' => $targets, 'incomplete' => $labels['incomplete']];
    }

    public function ranked(array $hits): array
    {
        $distinct = [];
        foreach ($hits as $id) {
            if (isset($this->groupFor[$id]) && !in_array($this->kind($id), ['contents', 'index'], true)) {
                $distinct[$this->groupFor[$id]] ??= $id;
            }
        }
        return array_values($distinct);
    }

    /** Lite's source-backed neighboring qualifications or related references, always optional. */
    public function surrounding(string $root, bool $qualificationOnly): array
    {
        $parent = $this->parent($root);
        if ($parent === null || ($parts = $this->parts($root)) === null) {
            return [];
        }
        $groups = array_keys($this->groups);
        $position = array_search($this->groupFor[$root], $groups, true);
        $offers = [];
        foreach ([-1, 1] as $direction) {
            $neighbour = $this->groups[$groups[$position + $direction] ?? ''][0] ?? null;
            if ($neighbour === null || $this->parent($neighbour) !== $parent || ($adjacent = $this->parts($neighbour)) === null) {
                continue;
            }
            [$left, $right] = $direction < 0 ? [$adjacent, $parts] : [$parts, $adjacent];
            if ($this->sources[end($left)]['byte_end'] > $this->sources[$right[0]]['byte_start'] ||
                isset($this->boundaries[$this->groupFor[$left[0]]])) {
                continue;
            }
            $a = $this->sources[$left[0]]['structure']['label'] ?? '';
            $b = $this->sources[$right[0]]['structure']['label'] ?? '';
            if ($a === '' || $b === '') {
                continue;
            }
            $text = $this->provisionText($right, $b);
            $prior = $this->provisionText($left, $a);
            $relative = preg_match('~\A(?:(?:except|provided)(?:\s+that)?\s+|however[,\s]+)?the (?:preceding|foregoing) (?:paragraph|clause|provision)\b~iu',
                $text, $match) && !preg_match('~\G\s+(?:of|in|under)\s+(?!(?:this|the same)\s+)[^,.;:\n]{0,60}\b(?:article|chapter|section|agreement|contract|memorandum|policy|manual|addendum|appendix)\b~iu',
                $text, $ignored, 0, strlen($match[0]));
            $nested = str_starts_with(strtolower($b), strtolower($a) . '(') || str_starts_with(strtolower($b), strtolower($a) . '.');
            $exclusion = $this->kind($parent) === 'article' && (
                preg_match('~\A(?:this article (?:shall not apply|will not apply|does not apply|is inapplicable)|the provisions of this article (?:shall not apply|will not apply|do not apply))\b~iu', $text) ||
                preg_match('~\Ain the application of this article\s*:~iu', $prior) &&
                    preg_match('~\b(?:shall mean|in computing|when calculating)\b~iu', $prior));
            if ($relative || $nested || $exclusion) {
                $offers[] = $neighbour;
                continue;
            }
            if (!$qualificationOnly) {
                $leftRefs = $this->printed($left)['targets'];
                $rightRefs = $this->printed($right)['targets'];
                if (in_array($left[0], $rightRefs, true) ||
                    array_diff(array_intersect($leftRefs, $rightRefs), [$left[0], $right[0]]) !== []) {
                    $offers[] = $neighbour;
                }
            }
        }
        return $offers;
    }

    private function provisionText(array $parts, string $label): string
    {
        $text = ltrim(implode('', array_map(fn (string $id): string => $this->sources[$id]['excerpt'], $parts)));
        return preg_replace('~\A(?:(?:clause|paragraph)\s+)?' . preg_quote($label, '~') . '(?=[\s.:–—-])[\s.:–—-]*~iu',
            '', $text);
    }

    /** Apply Lite's single topical article-gap promotion in the existing bounded pool. */
    public function promote(array $pool, array $fused, array $weighted, array $reserved): array
    {
        $pool = $this->ranked($pool);
        $fused = $this->ranked($fused);
        $anchors = $positions = $fusedGroups = $reservedGroups = [];
        $articleFor = function (string $id): ?string {
            $parent = $this->parent($id);
            return $parent !== null && $this->kind($parent) === 'article' ? $parent : null;
        };
        foreach (array_slice($pool, 0, 12) as $rank => $id) {
            if (($parent = $articleFor($id)) !== null) {
                $anchors[$parent][$this->groupFor[$id]] = $rank;
            }
        }
        $leaders = array_filter($anchors, static fn (array $ranks): bool => count($ranks) >= 6 && min($ranks) < 4);
        if (count($leaders) !== 1) {
            return $pool;
        }
        $parent = array_key_first($leaders);
        $leaders = $leaders[$parent];
        foreach ($fused as $rank => $id) {
            $fusedGroups[$this->groupFor[$id]] = [$rank, $id];
        }
        foreach ($this->ranked($reserved) as $id) {
            $reservedGroups[$this->groupFor[$id]] = true;
        }
        $topical = [];
        foreach (array_slice($this->ranked($weighted), 0, 12) as $id) {
            $topical[$this->groupFor[$id]] = true;
        }
        $slots = $siblings = [];
        foreach ($pool as $rank => $id) {
            $positions[$this->groupFor[$id]] = $rank;
            if ($articleFor($id) === $parent) {
                $slots[] = $rank;
            }
        }
        foreach ($this->groups as $group => $parts) {
            if ($articleFor($parts[0]) === $parent) {
                $siblings[] = $group;
            }
        }
        $offers = [];
        for ($i = 1; $i + 1 < count($siblings); ++$i) {
            [$left, $middle, $right] = array_slice($siblings, $i - 1, 3);
            if (isset($leaders[$left], $leaders[$right], $topical[$middle], $fusedGroups[$middle]) &&
                $fusedGroups[$middle][0] >= 8) {
                $neighbour = $leaders[$left] < $leaders[$right] ? $left : $right;
                $offers[] = [$leaders[$left] + $leaders[$right], $fusedGroups[$middle][0], $neighbour, $middle];
            }
        }
        if ($offers === []) {
            return $pool;
        }
        sort($offers);
        [, , $neighbour, $gap] = $offers[0];
        $order = [$fusedGroups[$neighbour][1], $fusedGroups[$gap][1]];
        $remaining = [];
        foreach ($slots as $slot) {
            $key = $this->groupFor[$pool[$slot]];
            if ($key !== $gap && $key !== $neighbour) {
                $remaining[$key] = $pool[$slot];
            }
        }
        if (!isset($positions[$gap])) {
            $victim = array_key_first(array_diff_key(array_reverse($remaining, true), $reservedGroups));
            if ($victim === null) {
                return $pool;
            }
            unset($remaining[$victim]);
        }
        array_push($order, ...array_values($remaining));
        foreach ($slots as $i => $slot) {
            $pool[$slot] = $order[$i];
        }
        return $pool;
    }
}
