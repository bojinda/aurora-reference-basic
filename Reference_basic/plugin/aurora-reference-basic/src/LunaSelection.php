<?php

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

/** Lite's bounded semantic selection. Provider output only selects server-owned aliases. */
final class LunaSelection
{
    public const CONTRACT = 'luna-evidence-diagnostics-v2';
    public const MODEL = 'gpt-6-luna';
    public const INPUT = 16_000;
    public const OUTPUT = 4096;
    public const RATES = [100_000, 500_000];
    private const PROTECTION = ['protect', 'conditional_or_competing', 'uncertain', 'missing_evidence', 'unresolved_facts'];

    public static function promptDigest(string $task): string
    {
        return hash('sha256', self::prompt($task));
    }

    public static function protect(StructuralEvidence $catalogue, string $question, array $pool, callable $run): array
    {
        $aliases = $records = [];
        foreach (array_slice($pool, 0, 32) as $root) {
            if (($parts = $catalogue->parts($root)) === null) {
                continue;
            }
            $alias = sprintf('P%02d', count($aliases) + 1);
            $aliases[$alias] = $root;
            $records[$alias] = $parts;
        }
        if ($aliases === []) {
            throw new \RuntimeException('The protection panel is unavailable.');
        }
        $reply = self::run('protection', $question, ['candidates' => array_keys($aliases)], $catalogue, $records, $aliases, $run);
        $protected = array_values(array_intersect_key($aliases, array_flip($reply['protect'])));
        $guarded = array_map(static fn (string $id): string => $aliases[$id],
            [...$reply['conditional_or_competing'], ...$reply['uncertain']]);
        return [$protected, $guarded];
    }

    public static function refine(StructuralEvidence $catalogue, string $question, array $current,
        array $ordinary, array $roles, int $limit, callable $run): array
    {
        $fixed = array_merge(...array_values($roles));
        $eligible = array_diff($ordinary, $fixed);
        if ($eligible === []) {
            return $current;
        }
        $keys = $current['keys'];
        $lookup = $records = [];
        foreach ($keys as $i => $id) {
            $lookup[$id] = $alias = sprintf('p%02d', $i + 1);
            $records[$alias] = [$id];
        }
        $register = $permitted = $bundles = [];
        $roots = [...$roles['exact'], ...$roles['protected'], ...$ordinary, ...$roles['optional_only'],
            ...array_intersect($roles['conditional_or_uncertain'], $keys)];
        foreach (array_unique($roots) as $root) {
            $closure = $catalogue->closure([$root], $limit);
            if ($closure['reason'] !== null || array_diff($closure['keys'], $keys) !== [] || !isset($lookup[$root])) {
                throw new \RuntimeException('The refinement source binding changed.');
            }
            $bundles[$root] = $closure['keys'];
            $alias = $lookup[$root];
            $release = in_array($root, $eligible, true);
            if ($release) {
                $permitted[$alias] = $root;
            }
            $register[$alias] = ['release_candidate' => $release];
            foreach ($roles as $role => $owners) {
                $register[$alias][$role] = in_array($root, $owners, true);
            }
            $register[$alias]['required_records'] = array_map(static fn (string $id): string => $lookup[$id], $closure['keys']);
        }
        $reply = self::run('refinement', $question, ['roots' => $register], $catalogue, $records, $permitted, $run);
        if ($reply['release'] === []) {
            return $current;
        }
        foreach ($reply['release'] as $alias) {
            unset($bundles[$permitted[$alias]]);
        }
        $retained = array_values(array_unique(array_merge(...array_values($bundles))));
        $refined = $catalogue->closure($retained, $limit);
        if ($refined['reason'] !== null || $refined['keys'] === [] || array_diff($refined['keys'], $keys) !== []) {
            throw new \RuntimeException('Refined evidence is unavailable.');
        }
        $refined['keys'] = array_values(array_intersect($keys, $refined['keys']));
        return $refined;
    }

    private static function run(string $task, string $question, array $fields, StructuralEvidence $catalogue,
        array $records, array $aliases, callable $dispatch): array
    {
        $sources = $sourceIds = $headings = $headingIds = $compact = $evidence = [];
        $paths = [];
        foreach ($records as $alias => $parts) {
            $compact[$alias] = [];
            foreach ($parts as $id) {
                $row = $catalogue->source($id);
                $evidence[$id] = $row;
                $sourceKey = $row['document_id'] . ':' . $row['revision_id'];
                if (!isset($sourceIds[$sourceKey])) {
                    $sourceIds[$sourceKey] = $label = 's' . (count($sources) + 1);
                    $sources[$label] = ['title' => $row['title'], 'authority' => 'normative'];
                }
                $path = [];
                foreach ($catalogue->headings($id) as $heading) {
                    $paths[$id][] = $heading;
                    $key = $heading['citation_id'] . ':' . implode(':', $heading['chars']);
                    if (!isset($headingIds[$key])) {
                        $headingIds[$key] = $label = 'h' . (count($headings) + 1);
                        $headings[$label] = $heading['text'];
                    }
                    $path[] = $headingIds[$key];
                }
                $compact[$alias][] = ['source' => $sourceIds[$sourceKey], 'label' => $row['structure']['label'] ??
                    $row['structure']['locator'] ?? $row['locator'], 'headings' => $path, 'excerpt' => $row['excerpt']];
            }
        }
        $context = ['question' => $question, 'as_of' => gmdate('Y-m-d'), 'collection' => 'published',
            'terminology' => new \stdClass(), 'warning' => ''];
        $data = $context + $fields + ['sources' => (object) $sources, 'headings' => (object) $headings, 'records' => (object) $compact];
        $body = self::body($task, $data);
        $answer = $dispatch($task, $body, ['evidence' => $evidence, 'heading_paths' => $paths], $aliases);
        return self::read($task, $answer, $aliases);
    }

    public static function body(string $task, array $data): string
    {
        $keys = match ($task) { 'protection' => self::PROTECTION, 'refinement' => ['release'] };
        $schema = ['type' => 'object',
            'properties' => array_fill_keys($keys, ['type' => 'array', 'items' => ['type' => 'string']]),
            'required' => $keys, 'additionalProperties' => false];
        $request = OpenAIProvider::decode(OpenAIProvider::responseBody(self::MODEL, self::prompt($task), $data,
            self::OUTPUT, $task, $schema));
        $request->input[1]->content = self::canonical($data);
        $body = self::canonical($request);
        if (strlen($body) > OpenAIProvider::ANSWER_BYTES) {
            throw new \RuntimeException('The semantic input exceeds its authorized request bound.');
        }
        return $body;
    }

    /** Reuse the canonical request builder to bind the actual prompt, schema and controls. */
    public static function matchesRequest(string $task, \stdClass $request, string $digest): bool
    {
        $content = $request->input[1]->content ?? null;
        if (!is_string($content)) {
            return false;
        }
        $data = OpenAIProvider::decode($content);
        return hash_equals($digest, hash('sha256', self::body($task, get_object_vars($data))));
    }

    private static function canonical(mixed $value): string
    {
        return json_encode(self::ordered($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES |
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
    }

    /** Match Lite's recursive object sorting while retaining ordered arrays. */
    private static function ordered(mixed $value): mixed
    {
        if (is_object($value) || (is_array($value) && !array_is_list($value))) {
            $fields = (array) $value;
            ksort($fields, SORT_STRING);
            return (object) array_map([self::class, 'ordered'], $fields);
        }
        return is_array($value) ? array_map([self::class, 'ordered'], $value) : $value;
    }

    private static function prompt(string $task): string
    {
        if (!in_array($task, ['protection', 'refinement'], true)) {
            throw new \InvalidArgumentException('Unknown semantic task.');
        }
        $prompt = file_get_contents(dirname(__DIR__) . '/resources/luna-' . $task . '.txt');
        if ($prompt === false || $prompt === '') {
            throw new \RuntimeException('The approved semantic prompt is unavailable.');
        }
        return $prompt;
    }

    public static function read(string $task, string $text, array $aliases): array
    {
        $keys = match ($task) { 'protection' => self::PROTECTION, 'refinement' => ['release'] };
        if (strlen($text) > 64_000) {
            throw new \UnexpectedValueException('The semantic reply exceeds its bound.');
        }
        $result = get_object_vars(OpenAIProvider::decode($text));
        if (count($result) !== count($keys) || array_diff($keys, array_keys($result)) !== []) {
            throw new \UnexpectedValueException('Invalid semantic reply fields.');
        }
        $used = [];
        foreach ($keys as $key) {
            if (!is_array($result[$key]) || !array_is_list($result[$key])) {
                throw new \UnexpectedValueException('Invalid semantic reply array.');
            }
            $notes = in_array($key, ['missing_evidence', 'unresolved_facts'], true);
            if ($notes && count($result[$key]) > 4) {
                throw new \UnexpectedValueException('Too many semantic notes.');
            }
            foreach ($result[$key] as $value) {
                if (!is_string($value)) {
                    throw new \UnexpectedValueException('Invalid semantic reply value.');
                }
                if ($notes) {
                    if ($value === '' || preg_match_all('~.~us', $value) > 600) {
                        throw new \UnexpectedValueException('Invalid semantic note length.');
                    }
                } elseif (!isset($aliases[$value]) || isset($used[$value])) {
                    throw new \UnexpectedValueException('Unknown, duplicate or ineligible semantic record.');
                } else {
                    $used[$value] = true;
                }
            }
        }
        return $result;
    }
}
