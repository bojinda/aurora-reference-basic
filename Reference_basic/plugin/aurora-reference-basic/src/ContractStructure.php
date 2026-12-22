<?php

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

/**
 * Single-text-source projection of Contract Chunker d339c019 and Lite's span_proposals.
 * Detection keys are separate from the source bytes. Physical pages and export markup are omitted.
 */
final class ContractStructure
{
    private const COMPONENT = '(?:[A-Z]*[0-9]+[A-Z]*|[IVXLCDM]+|[A-Z])';
    private const DOTTED = self::COMPONENT . '(?:[.-]' . self::COMPONENT . ')+';
    private const LABEL = '(?:' . self::DOTTED . '|' . self::COMPONENT . ')';
    private const HEADING_END = '(?:(?:\s*[-–—:]|\s+)\s*(.+))?';
    private const ARTICLE = '/\AARTICLE\s+(' . self::LABEL . ')' . self::HEADING_END . '\z/iu';
    private const DIVISION = '/\A(SECTION|CHAPTER|PART|TITLE)\s+(' . self::LABEL . ')' . self::HEADING_END . '\z/iu';
    private const CLAUSES = [
        '/\A(?:CLAUSE|PARAGRAPH)\s+(' . self::LABEL . ')(?![.-][A-Z0-9])(?=$|\s|[.:)–—-])/iu',
        '/\A(' . self::DOTTED . ')(?=$|\s|[.,;:()–—])/iu',
        '/\A(' . self::COMPONENT . ')(?=[.)]\s+|\s+[-–—:]\s*)/iu',
    ];
    private const NAMED = [
        'contents' => '(?:TABLE OF )?CONTENTS',
        'index' => '(?:(?:ALPHABETIC(?:AL)?|SUBJECT|GENERAL|ADDENDA|ADDENDUM) )?INDEX',
        'definitions' => '(?:GENERAL )?DEFINITIONS(?: AND INTERPRETATION)?',
        'appendix' => '(?:APPENDI(?:X|CES)|ANNEX(?:ES)?|EXHIBITS?)(?:\s+' . self::LABEL . ')?(?:\s*[-–—:]\s*.*)?',
        'addendum' => 'ADDEND(?:UM|A)(?:\s+(?:NO\.?\s+)?[0-9]+[A-Z]*|\s+[A-Z])?(?:\s*[-–—:]\s*.*)?',
        'supplement' => '(?:(?:SUPPLEMENT(?:(?:ARY|AL) (?:AGREEMENT|PROVISIONS|SECTION))?|SCHEDULE)(?:\s+' . self::LABEL .
            ')?|(?:LETTER OF (?:UNDERSTANDING|AGREEMENT)|MEMORANDUM OF (?:UNDERSTANDING|AGREEMENT)))(?:\s*[-–—:]\s*.*)?',
        'duration' => 'DURATION(?: OF (?:THE )?AGREEMENT)?',
        'table' => 'OVERTIME RATE(?: TABLES?)?|SPEED TABLE(?: BASED ON .+)?',
    ];
    private const NUMBER = '/\A[$€£]?[+-]?[0-9.,:\/]+%?\z/u';
    private const MARKDOWN = '/\A#{1,6}[ \t]+/u';
    private const FOLIO = '/\A(?:[0-9]{1,8}|(?=[IVXLCDM])M{0,4}(?:CM|CD|D?C{0,3})(?:XC|XL|L?X{0,3})(?:IX|IV|V?I{0,3}))\z/i';
    private const CITATION_LABEL = self::LABEL . '(?:\s*\([A-Z0-9]+\))*';
    private const CITATION_JOIN = '(?:,\s*(?:(?:and|or)\b\s*)?|\s+(?:and/or|and|or|to|through)\b\s*)';
    private const CITATION_END = '~\b(?:sub[\s\-–—]*)?(?:paragraphs?|paras?\.|clauses?|articles?|sections?|chapters?)' .
        '(?:\s+nos?\.?)?(?:\s+' . self::CITATION_LABEL . '(?:' . self::CITATION_JOIN . self::CITATION_LABEL .
        ')*' . self::CITATION_JOIN . ')?$~iu';

    public static function validGroup(string $group, ?string $kind = null): bool
    {
        return preg_match('/\A([a-z_]+)-[0-9]{1,6}\z/D', $group, $match) === 1 &&
            ($kind === null || $match[1] === $kind) &&
            (isset(self::NAMED[$match[1]]) ||
                in_array($match[1], ['article', 'chapter', 'section', 'part', 'title', 'front_matter', 'document', 'paragraph', 'heading'], true));
    }

    public static function validLabel(string $label): bool
    {
        return strlen($label) <= 96 &&
            preg_match('/\A' . self::LABEL . '(?:\([A-Za-z0-9]+\))*\z/iD', $label) === 1;
    }

    /** Use the Chunker path only for its named or structurally labelled sections. */
    public static function ranges(string $text, bool $normalize = true, bool $unnumbered = false,
        bool $normalizeSublabel = true): array
    {
        $lines = self::lines($text, $normalize);
        $sections = self::sections($lines);
        if (count($sections) === 1) {
            if (!$unnumbered) {
                return [];
            }
            foreach ($lines as $i => $line) {
                if (self::unnumbered($lines, $i)) {
                    $sections[] = ['first' => $i, 'kind' => 'heading', 'label' => null, 'article' => ''];
                }
            }
            if (count($sections) === 1) {
                return [];
            }
        }
        $ranges = [];
        foreach ($sections as $index => $section) {
            $first = $section['first'];
            $stop = $sections[$index + 1]['first'] ?? count($lines);
            if ($first >= $stop) {
                continue;
            }
            $article = $section['article'];
            $group = $section['kind'] . '-' . $lines[$first]['start'];
            $contents = in_array($section['kind'], ['contents', 'index', 'definitions', 'table', 'front_matter'], true);
            $clauses = [];
            if (!$contents) {
                $prefix = strtoupper($article) . '.';
                $dotted = false;
                for ($i = $first + 1; $article !== '' && $i < $stop; ++$i) {
                    if (str_starts_with(strtoupper($lines[$i]['key']), $prefix)) {
                        $dotted = true;
                        break;
                    }
                }
                for ($i = $first + ($section['kind'] === 'document' ? 0 : 1); $i < $stop; ++$i) {
                    $label = self::clause($lines, $i, $article, !$dotted);
                    if ($label !== '') {
                        $clauses[$i] = self::printedClause($lines[$i], $label, $normalizeSublabel);
                    }
                }
            }
            // The base contributes exact heading and uncovered text. More specific paragraphs own their text.
            $end = $lines[$stop - 1]['end'];
            $metadata = ['kind' => $section['kind'], 'article' => $article === '' ? null : $article, 'parent' => null];
            $partStart = $first === 0 ? 0 : $lines[$first]['start'];
            $headerEnd = $clauses === [] ? $end : $lines[array_key_first($clauses)]['start'];
            if ($partStart < $headerEnd) {
                $ranges[] = [$partStart, $headerEnd, $partStart === 0 ? 1 : $lines[$first]['line'],
                    $group, $section['label'], $metadata];
            }
            $positions = array_keys($clauses);
            foreach ($positions as $j => $position) {
                $clauseEnd = isset($positions[$j + 1]) ? $lines[$positions[$j + 1]]['start'] : $end;
                $start = $lines[$position]['start'];
                $ranges[] = [$start, $clauseEnd, $lines[$position]['line'], 'paragraph-' . $start, $clauses[$position],
                    ['kind' => 'paragraph', 'article' => $metadata['article'],
                        'parent' => $partStart < $headerEnd ? $group : null]];
            }
        }
        return $ranges;
    }

    private static function lines(string $text, bool $normalize): array
    {
        $offset = 0;
        $lines = [];
        $inTable = false;
        foreach (explode("\n", $text) as $index => $raw) {
            $end = $offset + strlen($raw) + 1;
            $trimmed = preg_replace('/\A\s+|\s+\z/u', '', $normalize ? UnicodeText::nfkc($raw) : $raw);
            if ($trimmed !== '') {
                $key = preg_replace('/\s+/u', ' ', preg_replace(self::MARKDOWN, '', str_replace("\u{00ad}", '', $trimmed)));
                $fence = in_array($key, ['```text', '```'], true);
                $lines[] = ['raw' => $raw, 'key' => $key, 'line' => $index + 1, 'start' => $offset,
                    'end' => $end, 'in_table' => $inTable || $fence];
                if ($fence) {
                    $inTable = $key === '```text';
                }
            }
            $offset = $end;
        }
        return $lines;
    }

    private static function navigation(string $key): bool
    {
        return preg_match('/(?:\.{3,}|…{2,})\s*[0-9A-Z .]*$|\b(?:ART\.?\s+PARA\.?|ADDENDUM)\s+PAGE$/iu', $key) === 1;
    }

    private static function named(string $key): string
    {
        foreach (self::NAMED as $kind => $expression) {
            if (preg_match('/\A(?:' . $expression . ')\z/iu', $key)) {
                return $kind;
            }
        }
        return '';
    }

    private static function structural(string $key): bool
    {
        return preg_match(self::ARTICLE, $key) || preg_match(self::DIVISION, $key);
    }

    private static function title(string $key): bool
    {
        return $key !== '' && preg_match('/\A\p{Lu}.{0,119}\z/u', $key) &&
            !preg_match('/[;,?!]\z/u', $key) &&
            (!str_ends_with($key, '.') || preg_match('/\b(?:etc|no|inc|ltd|co|jr|sr)\.\z/i', $key)) &&
            !self::navigation($key) && !self::structural($key) &&
            !preg_match('/\b(?:shall|must|may not|will be|applies to)\b/iu', $key);
    }

    private static function blankBefore(array $lines, int $index): bool
    {
        return $index === 0 || $lines[$index - 1]['line'] + 1 < $lines[$index]['line'];
    }

    private static function unnumbered(array $lines, int $i): bool
    {
        $line = $lines[$i];
        $key = $line['key'];
        if ($line['in_table'] || self::navigation($key)) {
            return false;
        }
        return preg_match('/\A\s*#{1,6}[ \t]+/u', $line['raw']) ||
            (self::title($key) && !preg_match('/\p{Ll}/u', $key) && substr_count($key, ' ') < 10 &&
                !preg_match(self::FOLIO, $key) && self::blankBefore($lines, $i) &&
                isset($lines[$i + 1]) && self::blankBefore($lines, $i + 1));
    }

    private static function sections(array $lines): array
    {
        $sections = [['first' => 0, 'kind' => 'front_matter', 'label' => null, 'article' => '']];
        $lastEntry = -1;
        foreach ($lines as $i => $line) {
            if (self::navigation($line['key'])) {
                $lastEntry = $i;
            }
        }
        $nextHeading = 0;
        foreach ($lines as $i => $line) {
            $key = $line['key'];
            if ($i < $nextHeading || $line['in_table'] || self::navigation($key)) {
                continue;
            }
            $previous = $sections[array_key_last($sections)]['kind'];
            $navigation = in_array($previous, ['contents', 'index'], true);
            $entriesAhead = $i < $lastEntry;
            if ($navigation && !$entriesAhead) {
                $sections[] = ['first' => $i, 'kind' => 'document', 'label' => null, 'article' => ''];
            }
            $following = $lines[$i + 1]['key'] ?? '';
            $article = '';
            $label = null;
            if (preg_match(self::ARTICLE, $key, $match)) {
                $article = $match[1];
                $title = $match[2] ?? '';
                $adjacent = preg_match(self::ARTICLE, $lines[$i - 1]['key'] ?? '') || preg_match(self::ARTICLE, $following);
                $independent = self::blankBefore($lines, $i) && !$adjacent;
                $nearby = false;
                for ($next = $i + 1; $next < min($i + 9, count($lines)); ++$next) {
                    if (self::structural($lines[$next]['key'])) {
                        break;
                    }
                    $clause = self::clause($lines, $next, $article);
                    if ($clause !== '' && ($independent || str_starts_with(strtoupper($clause), strtoupper($article) . '.'))) {
                        $nearby = true;
                        break;
                    }
                }
                $explicit = str_starts_with($key, 'ARTICLE ') || preg_match('/\A\s*#/u', $line['raw']);
                if (($navigation && $entriesAhead && !$nearby) ||
                    ($title !== '' ? !self::title($title) || !($explicit || $nearby || ($i <= 1 && $independent)) :
                        !($nearby || ($explicit && ($following === '' || self::title($following) || preg_match(self::ARTICLE, $following)))))) {
                    continue;
                }
                $kind = 'article';
                $label = $article;
            } elseif ($i <= 1 && $entriesAhead && self::named($key) === 'addendum' &&
                ($navigation || self::navigation($following))) {
                $kind = 'index';
            } elseif (preg_match(self::DIVISION, $key, $match)) {
                $title = $match[3] ?? '';
                if (($navigation && $entriesAhead && ($following === '' || self::clause($lines, $i + 1, '') === '')) ||
                    (!self::blankBefore($lines, $i) && strtoupper($match[1]) !== $match[1]) ||
                    ($title !== '' && !self::title($title))) {
                    continue;
                }
                if ($title === '' && self::title($following)) {
                    $title = $following;
                    $nextHeading = $i + 2;
                }
                $kind = self::named($title) ?: strtolower($match[1]);
                $label = $match[2];
            } else {
                $kind = self::named($key);
                if ($kind === 'duration' && $previous === $kind && $i - $sections[array_key_last($sections)]['first'] <= 2) {
                    continue;
                }
                if ($kind === 'table' && strtoupper($key) === 'OVERTIME RATE' && strtoupper($following) === 'TABLES') {
                    $nextHeading = $i + 2;
                }
            }
            if ($kind !== '') {
                $sections[] = ['first' => $i, 'kind' => $kind, 'label' => $label, 'article' => $article];
            }
        }
        return $sections;
    }

    private static function clause(array $lines, int $i, string $article, bool $allowSimple = true): string
    {
        $line = $lines[$i];
        $key = $line['key'];
        $cells = preg_split('/[ \t]{3,}/u', trim($line['raw']));
        if ($line['in_table'] || self::navigation($key) ||
            (count($cells) >= 3 && count(preg_grep(self::NUMBER, array_slice($cells, 1))) >= 2)) {
            return '';
        }
        foreach (self::CLAUSES as $shape => $pattern) {
            if ($shape === 2 && !$allowSimple) {
                return '';
            }
            if (preg_match($pattern, $key, $match)) {
                $tail = ltrim(substr($key, strlen($match[0])));
                $previous = $lines[$i - 1] ?? null;
                if ($previous !== null && self::wrapsCitation($previous, $tail)) {
                    return '';
                }
                if ($tail !== '' && count(preg_grep(self::NUMBER, explode(' ', $tail), PREG_GREP_INVERT)) === 0) {
                    return '';
                }
                $parent = $article !== '' && str_starts_with(strtoupper($match[1]), strtoupper($article) . '.');
                if ($shape === 0) {
                    if ($tail !== '' && !preg_match('/\A[.:)\-–—]/u', $tail) && !self::title($tail)) {
                        return '';
                    }
                } elseif (!$parent) {
                    $previousHeading = $i > 0 && (self::unnumbered($lines, $i - 1) || self::structural($previous['key']) ||
                        ($i > 1 && self::title($previous['key']) && self::structural($lines[$i - 2]['key'])));
                    if (!self::blankBefore($lines, $i) && !$previousHeading && !preg_match('/[.!?;]\z/', $previous['key'])) {
                        return '';
                    }
                    if ($shape === 1 && !self::dottedTail($tail, $match[1], $lines[$i + 1]['key'] ?? '')) {
                        return '';
                    }
                }
                return preg_match($pattern, ltrim($line['raw']), $printed) ? $printed[1] : $match[1];
            }
        }
        return '';
    }

    private static function dottedTail(string $tail, string $label, string $following): bool
    {
        if ($tail === '') {
            return preg_match('/\A\([A-Z0-9]+\)\s/iu', $following) === 1;
        }
        $marked = preg_match('/\A[.:)\-–—]/u', $tail);
        $body = preg_replace('/\A[.:)\-–— ]+/u', '', $tail);
        return $body !== '' && ($marked || (preg_match('/\A\p{Lu}/u', $body) &&
            !(preg_match('/\A[0-9]+\.[0-9]+\z/', $label) && preg_match('/\A[A-Z]{1,4}\z/', $body))));
    }

    private static function wrapsCitation(array $previous, string $tail): bool
    {
        return !$previous['in_table'] &&
            preg_match(self::CITATION_END, $previous['key'], $match, PREG_OFFSET_CAPTURE) &&
            preg_match('/\A\s*(?:\([A-Za-z0-9]+\)\s*)*(?:$|[a-z.,;)]|(?i:hereof|herein|above|below)\b)/u', $tail) &&
            !preg_match('/\b(?:this|that|each|same|preceding|previous|following)\s+$/iu', substr($previous['key'], 0, $match[0][1]));
    }

    private static function printedClause(array $line, string $label, bool $normalizeSublabel): string
    {
        $clean = $normalizeSublabel ? $line['key'] : preg_replace(self::MARKDOWN, '', ltrim($line['raw']));
        $key = $normalizeSublabel ? UnicodeText::nfkc($label) : $label;
        $boundary = $normalizeSublabel ? '(?=$|\s|[.,;:()–—-])' : '';
        $pattern = '/\A(?:(?:CLAUSE|PARAGRAPH)\s+)?' . preg_quote($key, '/') .
            '((?:[ \t]*\([A-Za-z0-9]+\))+)' . $boundary . '/iu';
        return preg_match($pattern, $clean, $match) ? $label . preg_replace('/\s+/u', '', $match[1]) : $label;
    }
}
