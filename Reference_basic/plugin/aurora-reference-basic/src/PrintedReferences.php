<?php

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

/** Source and question reference grammar from Lite 0.9.30 catalogue.py. */
final class PrintedReferences
{
    private const COMPONENT = '(?:[A-Z]*[0-9]+[A-Z]*|[IVXLCDM]+|[A-Z])';
    private const LABEL = '(?:[A-Z0-9]+\.[0-9]+|' . self::COMPONENT . ')(?:[.-]' . self::COMPONENT . ')*';
    private const BARE = self::LABEL . '(?:[ \t]*\([A-Z0-9]+\))*';
    private const TEXT_LABEL = '~\G' . self::BARE . '(?![\w/\[({]|\.[A-Z0-9])~iu';
    private const TEXT_LIST = '~\G(?:\s*,\s*(?:(?:and|or)\s+)?|\s+(?:and|or)\s+)~iu';
    private const TEXT_REFERENCE = '~\b(?:(articles?)|(?:sub[- ]?)?(?:paragraphs?|clauses?))\s+~iu';
    private const BOUNDARY = '~[.!?](?:\s+|$)|\n[ \t\r]*\n~u';
    private const LOCAL = '~\b(?:this|same|present)\s+(?:collective\s+)?(?:agreement|contract|policy|code|rules?|handbook|manual)\b~iu';
    private const FOREIGN = '~\b(?:agreements?|contracts?|memorandums?|memoranda|awards?|appendices|appendix|addend(?:a|ums?)|supplements?|schedules?|polic(?:y|ies)|codes?|rules?|handbooks?|manuals?)\b~iu';
    private const ATTRIBUTION = '~\b(?:agreements?|contracts?|memorandums?|memoranda|awards?|appendices|appendix|addend(?:a|ums?)|supplements?|schedules?|codes?|handbooks?|manuals?)\b~iu';
    private const BROAD = '~\b(?:articles?|addend(?:um|a)|appendi(?:x|ces)|supplements?)\s+(?:nos?\.\s*)?' .
        self::COMPONENT . '(?!\w|\.[0-9]|[ \t]*\()~iu';
    private const OPERATIVE_BEFORE = '~\b(?:unless|notwithstanding|except(?:\s+as\s+(?:provided|stated)(?:\s+in)?)?|subject\s+to|' .
        '(?:in accordance with|in the application of|governed by|provided by|as provided (?:by|in)|conditions? (?:in|of)))\b[^.!?]{0,90}\z~iu';
    private const OPERATIVE_AFTER = '~\G\s+(?:(?:also|still|instead|expressly)\s+)?(?:governs?|appl(?:y|ies)|' .
        'provides? (?:the |an? )?(?:conditions?|exceptions?)|(?:for|contains?) (?:the |an? )?(?:conditions?|exceptions?))\b~iu';
    private const CONNECTOR = '(?:and/or|and|or|with|against|plus|versus|vs\.?)';
    private const CONNECTOR_END = '(?=\s|$|[,.!?;:…)\]”’])';
    private const JOIN = '\s*(?:[,;]\s*(?:' . self::CONNECTOR . self::CONNECTOR_END .
        ')?|\b' . self::CONNECTOR . self::CONNECTOR_END . '|&)\s*';
    private const RANGE = '(?:[ \t]+(?:to|through)\b[ \t]*|[ \t]*[–—-][ \t]*)';
    private const TOKEN = <<<'REGEX'
[\w§][^\s()\[\]{}<>,;:!?"“”‘’]*(?::[^\s()\[\]{}<>,;:!?"“”‘’]+)*(?:\([^\n)]*(?:\)|$)|[ \t]+\((?!as[ \t]+amended\))[^\n)]*(?:\)|$)|[ \t]*\[[^\]\n]*(?:\]|$)|[ \t]*\{[^}\n]*(?:\}|$)|[ \t]*<[^>\n]*(?:>|$)|[ \t]+[./:#-][\w./:#-]+)*[^\s()\[\]{}<>,;:!?"“”‘’]*
REGEX;
    private const OPERAND = '(?:\([a-z0-9]+\)(?:[ \t]*\([a-z0-9]+\))*|' . self::TOKEN . '|[\[({][^\s,;!?]+)';
    private const EXPLICIT = '~\b((?:sub[- ]?)?(?:articles?|clauses?|sections?|paragraphs?)|chapters?|parts?|titles?)\s+(' .
        self::OPERAND . ')~iu';
    private const UNREAD = '~\G(?:[\[({]|[ \t]+(?:[0-9]+(?:\.[0-9]+)+\b|\([a-z0-9]+(?:\)|[ \t]*$)))~iu';
    private const INTERROGATIVE = '(?:what|when|where|which|who|why|how|can|could|do|does|is|are|will|would|may|should)\b';
    private const ISSUE = '~\?\s+(?:(?:separately[,]?|and)\s+)?(?=\w)|[.!]\s+separately[,]?\s+(?=\w)|' .
        '(?:,?\s+and|;)\s+(?=' . self::INTERROGATIVE . ')~iu';

    public static function label(string $value): string
    {
        return UnicodeText::fold(preg_replace('~\s+~u', '', rtrim($value, '.')));
    }

    public static function issues(string $question): array
    {
        preg_match_all(self::ISSUE, $question, $matches, PREG_OFFSET_CAPTURE);
        if ($matches[0] === []) {
            return [];
        }
        $clauses = [];
        $offset = 0;
        foreach ($matches[0] as [$separator, $start]) {
            $clauses[] = trim(substr($question, $offset, $start - $offset));
            $offset = $start + strlen($separator);
        }
        $clauses[] = trim(substr($question, $offset));
        foreach ($matches[0] as $i => [$separator]) {
            $prefix = $clauses[$i];
            $tail = $clauses[$i + 1];
            if (substr_count($prefix, '(') !== substr_count($prefix, ')') ||
                substr_count($prefix, '[') !== substr_count($prefix, ']') || substr_count($prefix, '"') % 2 ||
                substr_count($prefix, '“') !== substr_count($prefix, '”')) {
                return [];
            }
            $separate = str_contains(strtolower($separator), 'separately');
            if ((!preg_match('~' . ($separate ? '' : '\A') . self::INTERROGATIVE . '~iu', $tail) &&
                self::query($tail, 32)['roots'] === []) ||
                (preg_match_all('~[a-z][a-z0-9]+~i', $prefix) < 2 && self::query($prefix, 32)['roots'] === [])) {
                return [];
            }
            $dependent = preg_match('~\A' . self::INTERROGATIVE . '\s+(?:that|it|this|then)\b|\bdo (?:that|this|it)\s*[?.!]*\z~iu', $tail);
            $shared = preg_match('~\A(?:if|unless|provided|when|while)\b~iu', $prefix) && !str_contains($separator, '?') &&
                !preg_match('~\b(?:if|unless|when|provided|while)\b~iu', $tail);
            if (!$separate && ($dependent || $shared)) {
                return [];
            }
        }
        return $clauses;
    }

    /** Parse the complete occurrence. The resolver can prove an enclosed range in the original. */
    public static function source(string $text, ?callable $encloses = null): array
    {
        $labels = [];
        $incomplete = false;
        $unqualified = preg_replace_callback(self::LOCAL, static fn (array $m): string => str_repeat(' ', strlen($m[0])), $text);
        preg_match(self::ATTRIBUTION, $unqualified, $attribution, PREG_OFFSET_CAPTURE);
        preg_match_all(self::BOUNDARY, $text, $boundaries, PREG_OFFSET_CAPTURE);
        preg_match_all(self::BROAD, $text, $broad, PREG_OFFSET_CAPTURE);
        foreach ($broad[0] as [$expression, $offset]) {
            $before = max(0, $offset - 440);
            while ($before < $offset && (ord($text[$before]) & 0xc0) === 0x80) {
                ++$before;
            }
            if (preg_match(self::OPERATIVE_BEFORE, substr($text, $before, $offset - $before)) ||
                preg_match(self::OPERATIVE_AFTER, $text, $ignored, 0, $offset + strlen($expression))) {
                $incomplete = true;
            }
        }
        preg_match_all(self::TEXT_REFERENCE, $text, $references, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($references as $reference) {
            [$expression, $offset] = $reference[0];
            $article = ($reference[1][0] ?? '') !== '';
            if (!preg_match(self::TEXT_LABEL, $text, $match, 0, $after = $offset + strlen($expression))) {
                $incomplete = true;
                continue;
            }
            $start = 0;
            $stop = strlen($text);
            $end = $after + strlen($match[0]);
            foreach ($boundaries[0] as [$break, $at]) {
                if ($at + strlen($break) <= $offset) {
                    $start = $at + strlen($break);
                }
                if ($at >= $end) {
                    $stop = $at + strlen($break);
                    break;
                }
            }
            if (($attribution && $attribution[0][1] < $offset) || preg_match(self::FOREIGN, substr($unqualified, $start, $stop - $start))) {
                $incomplete = $incomplete || !$article || preg_match('~[A-Z0-9]+\.[0-9]~i', $match[0]);
                continue;
            }
            $sentence = substr($text, 0, $stop);
            do {
                $raw = $match[0];
                $end = $after + strlen($raw);
                $contained = preg_match('~\G[ \t]*(?:to\b|through\b|[–—-])[ \t]*(?:([a-z0-9]+(?:\.[0-9]+)*)[ \t]*)?' .
                    '\(([a-z])\)(?:[ \t]+inclusive\b)?(?![\w(])~iu', $sentence, $range, 0, $end);
                if ($contained) {
                    $end += strlen($range[0]);
                }
                if (preg_match('~\G\s*(?:[\[({/#]|(?:to|through)\b|[-–—])~iu', $sentence, $ignored, 0, $end)) {
                    $incomplete = true;
                    break;
                }
                if ($contained) {
                    if (!$article && preg_match('~\A([a-z0-9]+(?:\.[0-9]+)*)[ \t]*\(([a-z])\)\z~i', $raw, $first) &&
                        ($range[1] === '' || strcasecmp($range[1], $first[1]) === 0) && $encloses !== null &&
                        $encloses(strtolower($first[1]), strtolower($first[2]), strtolower($range[2]))) {
                        $labels[strtolower($first[1])] = true;
                    } else {
                        $incomplete = true;
                    }
                } elseif (!$article || preg_match('~[A-Z0-9]+\.[0-9]~i', $raw)) {
                    $labels[self::label($raw)] = true;
                }
                if (!preg_match(self::TEXT_LIST, $sentence, $separator, 0, $end)) {
                    break;
                }
                $after = $end + strlen($separator[0]);
                if (!preg_match(self::TEXT_LABEL, $sentence, $match, 0, $after)) {
                    $incomplete = $incomplete || preg_match('~\G\s*[\[({]~u', $sentence, $ignored, 0, $after);
                    break;
                }
                if (preg_match('~\A[a-z]\z~D', $match[0])) {
                    $incomplete = true;
                    break;
                }
            } while (true);
        }
        // Numeric-string keys are integers in PHP. Labels remain strings on the wire.
        return ['labels' => array_map('strval', array_keys($labels)), 'incomplete' => (bool) $incomplete];
    }

    /** Recognize bounded explicit operands, retaining ambiguity rather than filling gaps from ranking. */
    public static function query(string $question, int $limit): array
    {
        $question = trim(UnicodeText::nfkc($question));
        $question = preg_replace('~\A(?:(?:can|could|would) you\s+)?(?:please\s+)?(?:look up|read|quote|open|explain|show(?: me)?|what about)\s+~iu', '', $question);
        $question = preg_replace('~\Awhat (?:do|does) (.+?) (?:say|provide|require|mean)[?!. ]*\z~iu', '$1', $question);
        preg_match_all(self::EXPLICIT, $question, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        if (($bare = self::leadingOperand($question)) !== null) {
            array_unshift($matches, [[$bare, 0], ['', 0], [$bare, 0]]);
        }
        $roots = $ranges = $literals = [];
        $refused = ['roots' => [], 'ranges' => [], 'unresolved' => true];
        $add = static function (string $label, string $kind) use (&$roots): void {
            $prior = $roots[$label] ?? '';
            $kinds = array_values(array_unique(array_filter([...(array) $prior, $kind])));
            $roots[$label] = count($kinds) > 1 ? $kinds : ($kinds[0] ?? '');
        };
        $previousEnd = 0;
        foreach ($matches as $match) {
            if ($match[0][1] < $previousEnd) {
                continue;
            }
            if (!self::looksLikeLocator($match[2][0])) {
                continue;
            }
            $label = self::label($match[2][0]);
            $kind = self::kind($match[1][0]);
            $end = $match[0][1] + strlen($match[0][0]);
            $literal = null;
            if (preg_match('~\A([0-9.]+)([-–—])([0-9.]+)\z~uD', $label, $compact)) {
                $literal = $compact[2] === '-' ? $label : null;
                $end -= strlen($compact[2] . $compact[3]);
                $label = $compact[1];
            }
            if (!preg_match('~\A' . self::BARE . '\z~iu', $label)) {
                return $refused;
            }
            $add($label, $kind);
            while (preg_match('~\G(?:(' . self::RANGE . ')|' . self::JOIN . ')~iu',
                $question, $separator, 0, $end)) {
                $after = $end + strlen($separator[0]);
                $isRange = ($separator[1] ?? '') !== '';
                $nextKind = $kind;
                if (preg_match(self::EXPLICIT, $question, $next, PREG_OFFSET_CAPTURE, $after) && $next[0][1] === $after) {
                    $exact = $next[2][0];
                    $nextKind = self::kind($next[1][0]);
                    $operandEnd = $after + strlen($next[0][0]);
                } elseif (preg_match('~\G' . self::OPERAND . '~iu', $question, $operand, 0, $after) &&
                    self::looksLikeLocator($operand[0])) {
                    $exact = $operand[0];
                    $operandEnd = $after + strlen($exact);
                } else {
                    if ($isRange || preg_match('~\G[\[({]~u', $question, $ignored, 0, $after) ||
                        str_contains(strtolower($separator[0]), 'and/or')) {
                        return $refused;
                    }
                    break;
                }
                $nextLabel = self::label($exact);
                if (str_starts_with($nextLabel, '(')) {
                    $suffixes = explode('(', $label);
                    $nextLabel = implode('(', array_slice($suffixes, 0, max(1, count($suffixes) - substr_count($nextLabel, '(')))) . $nextLabel;
                }
                if (preg_match(self::UNREAD, $question, $ignored, 0, $operandEnd) ||
                    !preg_match('~\A' . self::BARE . '\z~iu', $nextLabel)) {
                    return $refused;
                }
                if ($isRange) {
                    if ($kind !== $nextKind || !preg_match('~\A((?:[0-9]+\.)*)([0-9]+)\z~D', $label, $left) ||
                        !preg_match('~\A((?:[0-9]+\.)*)([0-9]+)\z~D', $nextLabel, $right) || $left[1] !== $right[1] ||
                        $left[2] !== (string) (int) $left[2] || $right[2] !== (string) (int) $right[2] ||
                        (int) $right[2] <= (int) $left[2] || (int) $right[2] - (int) $left[2] >= $limit) {
                        return $refused;
                    }
                    $range = [];
                    for ($i = (int) $left[2]; $i <= (int) $right[2]; ++$i) {
                        $range[] = $left[1] . $i;
                        $add($left[1] . $i, $kind);
                        if ($i === PHP_INT_MAX) {
                            break;
                        }
                    }
                    $ranges[] = $range;
                    if ($literal !== null) {
                        $literals[] = ['range' => $range, 'label' => $literal, 'kind' => $kind];
                        $literal = null;
                    }
                } else {
                    $add($nextLabel, $nextKind);
                }
                $label = $nextLabel;
                $kind = $nextKind;
                $end = $operandEnd;
            }
            if (preg_match(self::UNREAD, $question, $ignored, 0, $end)) {
                return $refused;
            }
            $previousEnd = $end;
        }
        if ($roots === []) {
            $bare = rtrim($question, '.,;?!');
            if (preg_match('~\A' . self::TOKEN . '\z~iu', $bare) &&
                (preg_match('~[0-9]~', $bare) || (preg_match('~\p{Lu}~u', $bare) && !preg_match('~\p{Ll}~u', $bare)))) {
                if (!preg_match('~\A' . self::BARE . '\z~iu', $bare)) {
                    return $refused;
                }
                $add(self::label($bare), '');
            }
        }
        return ['roots' => $roots, 'ranges' => $ranges, 'literals' => $literals, 'unresolved' => false];
    }

    private static function looksLikeLocator(string $token): bool
    {
        return preg_match('~\A' . self::BARE . '\z~iu', rtrim($token, '.')) ||
            preg_match('~[0-9§/\[(\{_<]~u', $token) ||
            (preg_match('~\p{Lu}~u', $token) && !preg_match('~\p{Ll}~u', $token));
    }

    /** A leading operand can precede an explicit designator later in the same expression. */
    private static function leadingOperand(string $question): ?string
    {
        if (!preg_match('~\A' . self::OPERAND . '~iu', $question, $first) || !self::looksLikeLocator($first[0])) {
            return null;
        }
        $connector = '~\G(?:' . self::JOIN . '|' . self::RANGE . ')~iu';
        if (!preg_match($connector, $question, $join, 0, strlen($first[0]))) {
            return null;
        }
        $tail = substr($question, strlen($first[0] . $join[0]));
        $numeric = '~\A(?:[0-9]+\.)*[0-9]+\z~D';
        if (!preg_match($numeric, self::label($first[0]))) {
            return $first[0];
        }
        while (true) {
            if (preg_match(self::EXPLICIT, $tail, $explicit, PREG_OFFSET_CAPTURE) && $explicit[0][1] === 0) {
                return $first[0];
            }
            $tail = rtrim(trim($tail), '.,;?!');
            if (!preg_match('~\A' . self::OPERAND . '~iu', $tail, $operand) || !self::looksLikeLocator($operand[0])) {
                return null;
            }
            if (!preg_match('~\A' . self::BARE . '\z~iu', self::label($operand[0]))) {
                return $first[0]; // Keep the malformed operand visible to the refusal path.
            }
            $end = strlen($operand[0]);
            if (!preg_match($numeric, self::label($operand[0])) || trim(substr($tail, $end)) === '') {
                return $first[0];
            }
            if (!preg_match($connector, $tail, $join, 0, $end)) {
                return null;
            }
            $tail = substr($tail, $end + strlen($join[0]));
        }
    }

    private static function kind(string $raw): string
    {
        $kind = rtrim(str_replace(['-', ' '], '', strtolower($raw)), 's');
        return match ($kind) { 'clause', 'subclause', 'subparagraph' => 'paragraph', default => $kind };
    }
}
