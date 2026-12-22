<?php

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

/** Private originals and the single pointer for pending, active and retired snapshots. */
final class Library
{
    private const LEGACY_STATE = 'aurora_reference_basic_library';
    private const STEP = 24;

    public readonly WpIndex $index;
    private array $sources = [];

    public function __construct(private \wpdb $db)
    {
        $this->index = new WpIndex($db);
    }

    private function documents(): string
    {
        return $this->db->prefix . 'aurora_reference_basic_documents';
    }

    public static function selector(\wpdb $db): string
    {
        return $db->prefix . 'aurora_reference_basic_selector';
    }

    public static function install(): void
    {
        global $wpdb;
        $library = new self($wpdb);
        $table = $library->documents();
        $selector = self::selector($wpdb);
        $collation = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $table (
            revision char(66) NOT NULL,
            document_id char(32) NOT NULL,
            title varchar(200) NOT NULL,
            kind varchar(5) NOT NULL,
            original mediumtext NOT NULL,
            passages int unsigned NOT NULL,
            boundaries mediumtext DEFAULT NULL,
            saved_at datetime NOT NULL,
            was_published tinyint unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (revision),
            KEY document (document_id)
        ) ENGINE=InnoDB $collation;");
        dbDelta("CREATE TABLE $selector (
            singleton tinyint unsigned NOT NULL,
            generation bigint unsigned NOT NULL,
            payload longtext NOT NULL,
            PRIMARY KEY  (singleton)
        ) ENGINE=InnoDB $collation;");
        self::verifyTable($wpdb, $table, ['revision' => 'char(66)', 'document_id' => 'char(32)',
            'title' => 'varchar(200)', 'kind' => 'varchar(5)', 'original' => 'mediumtext', 'passages' => 'int',
            'boundaries' => 'mediumtext', 'saved_at' => 'datetime', 'was_published' => 'tinyint'],
            ['PRIMARY' => [true, 'revision'], 'document' => [false, 'document_id']], ['title']);
        self::verifyTable($wpdb, $selector, ['singleton' => 'tinyint', 'generation' => 'bigint', 'payload' => 'longtext'],
            ['PRIMARY' => [true, 'singleton']], ['payload']);

        $library->migrateSelector();
    }

    private function migrateSelector(): void
    {
        $installed = $this->readSelector();
        $version = (int) get_option('aurora_reference_basic_schema');
        $repair = false;
        if ($installed !== null) {
            try {
                $this->readState();
            } catch (\RuntimeException|\JsonException $error) {
                if ($version !== 2 || (int) $installed['generation'] !== 1) {
                    throw $error;
                }
                // An earlier 0.2.1 attempt could insert an invalid row before validating it.
                $repair = true;
            }
            if ($version >= 3) {
                return;
            }
        }

        $legacy = $this->db->get_var($this->db->prepare(
            'SELECT option_value FROM %i WHERE option_name=%s', $this->db->options, self::LEGACY_STATE
        ));
        if ($this->db->last_error !== '') {
            throw new \RuntimeException('Could not read the B2 library selector.');
        }
        // A previous run may have verified the selector and removed the option before recording the schema.
        if ($installed !== null && !$repair && $legacy === null) {
            return;
        }
        $state = ['active' => null, 'documents' => [], 'pending' => null, 'retired' => []];
        if ($legacy !== null) {
            $old = json_decode($legacy, true, 12, JSON_THROW_ON_ERROR);
            if (!is_array($old) || array_keys($old) !== ['active', 'documents', 'pending', 'retired'] ||
                ($old['pending'] !== null && (!is_string($old['pending']['id'] ?? null) ||
                    !TextDocument::validId($old['pending']['id']))) ||
                ($old['retired'] !== null && (!is_string($old['retired']) || !TextDocument::validId($old['retired'])))) {
                throw new \RuntimeException('The B2 library selector needs repair before upgrade.');
            }
            $state['active'] = $old['active'];
            $state['documents'] = $old['documents'];
            $state['retired'] = array_values(array_filter([$old['retired'], $old['pending']['id'] ?? null]));
        } elseif ($version >= 2) {
            throw new \RuntimeException('The existing library selector is missing.');
        }
        self::validateState($state);
        $payload = self::encode($state);
        if ($repair) {
            if ($this->db->query($this->db->prepare(
                'UPDATE %i s INNER JOIN %i o ON o.option_name=%s SET s.payload=%s
                WHERE s.singleton=1 AND s.generation=1 AND CAST(s.payload AS BINARY)=CAST(%s AS BINARY)
                AND CAST(o.option_value AS BINARY)=CAST(%s AS BINARY)',
                self::selector($this->db), $this->db->options, self::LEGACY_STATE, $payload, $installed['payload'], $legacy
            )) === false) {
                throw new \RuntimeException('Could not repair the incomplete B2 migration.');
            }
        } elseif ($installed === null) {
            // Copy only the bytes inspected above. B2 must be quiesced during the upgrade.
            if ($legacy !== null) {
                $query = $this->db->prepare(
                    'INSERT INTO %i (singleton,generation,payload)
                    SELECT 1,1,%s FROM %i WHERE option_name=%s AND CAST(option_value AS BINARY)=CAST(%s AS BINARY)
                    ON DUPLICATE KEY UPDATE singleton=singleton',
                    self::selector($this->db), $payload, $this->db->options, self::LEGACY_STATE, $legacy
                );
            } else {
                $query = $this->db->prepare(
                    'INSERT INTO %i (singleton,generation,payload) VALUES (1,1,%s)
                    ON DUPLICATE KEY UPDATE singleton=singleton', self::selector($this->db), $payload
                );
            }
            if ($this->db->query($query) === false) {
                throw new \RuntimeException('Could not initialize the library selector.');
            }
        }
        $current = $this->readSelector();
        if ((int) ($current['generation'] ?? 0) !== 1 || $current['payload'] !== $payload) {
            throw new \RuntimeException('The selector changed during migration. Check the backup before retrying.');
        }
        if ($legacy !== null) {
            $deleted = $this->db->query($this->db->prepare(
                'DELETE FROM %i WHERE option_name=%s AND CAST(option_value AS BINARY)=CAST(%s AS BINARY)',
                $this->db->options, self::LEGACY_STATE, $legacy
            ));
            if ($deleted === false || ($deleted !== 1 && $this->db->get_var($this->db->prepare(
                'SELECT option_id FROM %i WHERE option_name=%s', $this->db->options, self::LEGACY_STATE
            )) !== null) || $this->db->last_error !== '') {
                throw new \RuntimeException('Could not retire the B2 library selector.');
            }
            wp_cache_delete(self::LEGACY_STATE, 'options');
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete('notoptions', 'options');
        }
    }

    /** dbDelta does not guarantee the resulting engine, column widths or keys. */
    public static function verifyTable(\wpdb $db, string $table, array $columns, array $keys, array $utf8 = []): void
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Inspect actual storage after dbDelta.
        $engine = $db->get_var($db->prepare(
            'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table
        ));
        if ($engine !== 'InnoDB') {
            throw new \RuntimeException('Basic requires InnoDB for its private tables.');
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify physical columns and collation.
        $actual = array_column($db->get_results($db->prepare('SHOW FULL COLUMNS FROM %i', $table), ARRAY_A), null, 'Field');
        foreach ($columns as $name => $type) {
            $column = $actual[$name] ?? [];
            if (!preg_match('/\A' . preg_quote($type, '/') .
                    (in_array($type, ['tinyint', 'smallint', 'int', 'bigint'], true) ? '(?:\(\d+\))? unsigned' : '') .
                    '\z/i', $column['Type'] ?? '') || ($column['Null'] ?? '') !== ($name === 'boundaries' ? 'YES' : 'NO') ||
                (in_array($name, $utf8, true) && !str_starts_with($column['Collation'] ?? '', 'utf8mb4_'))) {
                throw new \RuntimeException('Basic database columns or encoding do not match the required schema.');
            }
        }
        $actual = [];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify exact unique and paging keys.
        foreach ($db->get_results($db->prepare('SHOW INDEX FROM %i', $table), ARRAY_A) as $row) {
            $actual[$row['Key_name']][0] = (int) $row['Non_unique'] === 0;
            $actual[$row['Key_name']][(int) $row['Seq_in_index']] = $row['Sub_part'] === null ? $row['Column_name'] : null;
        }
        foreach ($keys as $name => $definition) {
            $key = $actual[$name] ?? [];
            ksort($key);
            if ($key !== $definition) {
                throw new \RuntimeException('Basic database indexes do not match the required schema.');
            }
        }
    }

    private static function encode(array $state): string
    {
        return json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function readSelector(): ?array
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the single authoritative selector.
        $row = $this->db->get_row($this->db->prepare(
            'SELECT generation,payload FROM %i WHERE singleton=1', self::selector($this->db)
        ), ARRAY_A);
        if ($this->db->last_error !== '') {
            throw new \RuntimeException('Could not read the library selector.');
        }
        return $row;
    }

    public function state(): array
    {
        $this->requireSchema();
        return $this->readState();
    }

    private function requireSchema(): void
    {
        if ((int) get_option('aurora_reference_basic_schema') !== SCHEMA_VERSION) {
            throw new \RuntimeException('The library schema needs administrator attention.');
        }
    }

    private function readState(): array
    {
        $row = $this->readSelector();
        if ($row === null || (int) $row['generation'] < 1 || (int) $row['generation'] === PHP_INT_MAX) {
            throw new \RuntimeException('Library state is unavailable.');
        }
        $state = json_decode($row['payload'], true, 12, JSON_THROW_ON_ERROR);
        self::validateState($state);
        return $state + ['generation' => (int) $row['generation']];
    }

    private static function validateState(mixed $state): void
    {
        if (!is_array($state) || !in_array(array_keys(array_diff_key($state, ['damaged' => true])), [
                ['active', 'documents', 'pending', 'retired'],
                ['active', 'documents', 'pending', 'retired', 'deletion'],
            ], true) ||
            (array_key_exists('damaged', $state) && (!is_string($state['damaged']) || $state['damaged'] !== $state['active'])) ||
            !is_array($state['documents']) || !is_array($state['retired']) || !array_is_list($state['retired']) ||
            ($state['active'] === null) !== ($state['documents'] === []) ||
            ($state['active'] !== null && (!is_string($state['active']) || !TextDocument::validId($state['active']))) ||
            ($state['pending'] !== null && !is_array($state['pending']))) {
            throw new \RuntimeException('Invalid stored library state.');
        }
        if (array_key_exists('deletion', $state)) {
            $d = $state['deletion'];
            if (!is_array($d) || array_keys(array_diff_key($d, ['title' => true, 'reset' => true])) !==
                    ['id', 'document', 'revision', 'known', 'canceled', 'prune'] ||
                (isset($d['title']) && !is_string($d['title'])) ||
                (isset($d['reset']) && ($d['reset'] !== true || $d['document'] !== null)) ||
                !is_string($d['id']) || !TextDocument::validId($d['id']) ||
                ($d['document'] !== null && (!is_string($d['document']) || !TextDocument::validId($d['document']))) ||
                ($d['document'] === null && ($state['active'] !== null || $state['pending'] !== null ||
                    $d['revision'] !== null || $d['known'] !== [] || $d['prune'] !== null)) ||
                ($d['revision'] !== null && (!is_string($d['revision']) || !self::validRevision($d['revision']))) ||
                !is_array($d['known']) || !array_is_list($d['known']) || count($d['known']) > 2 ||
                ($d['canceled'] !== null && !in_array($d['canceled'], $state['retired'], true)) ||
                ($d['prune'] !== null && (!is_string($d['prune']) || $state['active'] !== $d['prune']))) {
                throw new \RuntimeException('Invalid stored deletion state.');
            }
            foreach ($d['known'] as $revision) {
                if (!is_string($revision) || !self::validRevision($revision)) {
                    throw new \RuntimeException('Invalid stored deletion revision.');
                }
            }
        }
        $snapshots = $state['retired'];
        if ($state['active'] !== null) {
            $snapshots[] = $state['active'];
        }
        self::validateDocuments($state['documents']);
        if ($state['pending'] !== null) {
            $pending = $state['pending'];
            if (!is_array($pending['documents'] ?? null) || $pending['documents'] === [] ||
                !is_array($pending['profile'] ?? null) || !is_int($pending['preparation'] ?? null) ||
                !is_string($pending['approval'] ?? null) ||
                !is_int($pending['document'] ?? null) || !is_int($pending['passage'] ?? null) ||
                !is_int($pending['written'] ?? null) || min($pending['document'], $pending['passage'], $pending['written']) < 0 ||
                (isset($pending['reused']) && (!is_int($pending['reused']) || $pending['reused'] < 0 ||
                    $pending['reused'] > $pending['written'])) ||
                (isset($pending['reuse_index']) && $pending['reuse_index'] !== $state['active'])) {
                throw new \RuntimeException('Invalid stored build state.');
            }
            self::validateDocuments($pending['documents']);
            $documents = array_values(self::indexWork($state, $pending));
            if (!isset($documents[$pending['document']])) {
                throw new \RuntimeException('Invalid stored build document.');
            }
            $previous = array_sum(array_column(array_slice($documents, 0, $pending['document']), 'passages'));
            if ($pending['passage'] >= $documents[$pending['document']]['passages'] ||
                $pending['written'] !== $previous + $pending['passage']) {
                throw new \RuntimeException('Invalid stored build cursor.');
            }
            $snapshots[] = $pending['id'] ?? null;
        }
        foreach ($snapshots as $id) {
            if (!is_string($id) || !TextDocument::validId($id)) {
                throw new \RuntimeException('Invalid stored snapshot identity.');
            }
        }
        if (count($snapshots) !== count(array_unique($snapshots)) || count($state['retired']) > 2) {
            throw new \RuntimeException('Invalid stored snapshot lifecycle.');
        }
    }

    private static function validateDocuments(array $documents): void
    {
        foreach ($documents as $id => $item) {
            if (!is_string($id) || !TextDocument::validId($id) || !is_string($item['revision'] ?? null) ||
                !self::validRevision($item['revision']) || !is_string($item['title'] ?? null) ||
                !is_int($item['passages'] ?? null) || $item['passages'] < 1) {
                throw new \RuntimeException('Invalid stored library membership.');
            }
        }
        if (array_sum(array_column($documents, 'passages')) > WpIndex::MAX_PASSAGES) {
            throw new \RuntimeException('The stored library exceeds the passage limit.');
        }
    }

    private function choose(array $before, array $after, ?array $reviewedHistory = null, ?callable $write = null): void
    {
        unset($after['generation']);
        if ($before['active'] !== $after['active']) {
            unset($after['damaged']);
        }
        $generation = $before['generation'];
        $encoded = self::encode($after);
        $old = array_column($before['documents'], 'revision');
        $new = array_column($after['documents'], 'revision');
        $witnesses = array_merge(array_diff($old, $new), array_diff($new, $old));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The selector is the durable publication pointer.
        $write ??= fn (string $sql, mixed ...$args) => $this->db->query($this->db->prepare($sql, ...$args));
        if ($witnesses && !isset($after['deletion'])) {
            // Remember published editions in the same statement that changes the selector.
            // Legacy unselected rows cannot be classified from the current selector.
            $placeholders = implode(',', array_fill(0, count($witnesses), '%s'));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Each placeholder binds a verified revision.
            $changed = $write(
                "UPDATE %i s LEFT JOIN %i d ON d.revision IN ($placeholders)
                 SET s.generation=s.generation+1, s.payload=%s, d.was_published=1
                 WHERE s.singleton=1 AND s.generation=%d",
                self::selector($this->db), $this->documents(), ...[...$witnesses, $encoded, $generation]
            );
        } else {
            $sql = 'UPDATE %i SET generation=generation+1, payload=%s WHERE singleton=1 AND generation=%d';
            $args = [self::selector($this->db), $encoded, $generation];
            if ($reviewedHistory !== null) {
                [$document, $count] = $reviewedHistory;
                $sql .= ' AND (SELECT COUNT(*) FROM %i';
                $args[] = $this->documents();
                if ($document !== null) {
                    $sql .= ' WHERE document_id=%s';
                    $args[] = $document;
                }
                $sql .= ')=%d';
                $args[] = $count;
            }
            $changed = $write($sql, ...$args);
        }
        if (!$changed) {
            $current = $this->readSelector();
            if ((int) ($current['generation'] ?? 0) !== $generation + 1 || $current['payload'] !== $encoded) {
                throw new \RuntimeException('Library state changed. Refresh before continuing.');
            }
        }
    }

    public static function validRevision(string $revision): bool
    {
        return preg_match('/\AR-[a-f0-9]{64}\z/D', $revision) === 1;
    }

    public function save(string $title, string $kind, string $original, ?string $previous = null): string
    {
        return $this->saveRevision($title, $kind, $original, $previous);
    }

    public function importPrepared(string $bytes): string
    {
        if (!Policy::administrator()) {
            throw new \RuntimeException('Document administration requires a WordPress administrator.');
        }
        $prepared = PreparedDocument::prepare($bytes);
        return $this->saveRevision($prepared['document']['title'],$prepared['document']['kind'],$prepared['original'],
            null,prepared:$prepared);
    }

    public function preparedPackage(array $row): ?array
    {
        $source = $this->source($row);
        return $source['version'] === PreparedDocument::VERSION ? $source['document'] : null;
    }

    public function exportPrepared(array $row): string
    {
        $verified = $this->source($row);
        if ($verified['version'] === PreparedDocument::VERSION) {
            return $verified['wire'];
        }
        $parts = [];
        foreach ($verified['spans'] as $i => $span) {
            $part = TextDocument::passage($verified, $row['document_id'], $row['title'], $i);
            $parts[$part['citation_id']] = $part;
        }
        return PreparedDocument::exportText($row, $this->original($row), $verified['text'], $parts);
    }

    public function evidenceText(array $row): string
    {
        return $this->source($row)['text'];
    }

    /** A reviewed relationship change creates a separately reviewable, immutable revision. */
    public function reviewRequired(string $revision, int $generation, array $required): string
    {
        if (!Policy::administrator() || ($row = $this->revision($revision)) === null) {
            throw new \RuntimeException('The revision to review is unavailable.');
        }
        $source = $this->source($row);
        if ($source['version'] === PreparedDocument::VERSION) {
            throw new \RuntimeException('Prepared relationships are bound to the imported review.');
        }
        $required = self::required($required, count($source['spans']));
        if ($required === ($source['required'] ?? [])) {
            throw new \InvalidArgumentException('The reviewed relationships did not change.');
        }
        return $this->saveRevision($row['title'], $row['kind'], $this->original($row), $revision, $generation,
            $source['version'], $required);
    }

    private static function required(array $edges, int $count): array
    {
        foreach ($edges as $from => $targets) {
            if (!is_int($from) || $from < 0 || $from >= $count || !is_array($targets) ||
                !array_is_list($targets) || count($targets) < 1 || count($targets) > 2) {
                throw new \InvalidArgumentException('A reviewed passage can require up to two passages.');
            }
            foreach ($targets as $target) {
                if (!is_int($target) || $target < 0 || $target >= $count || $target === $from || isset($edges[$target])) {
                    throw new \InvalidArgumentException('A required passage must be local and cannot itself declare requirements.');
                }
            }
            sort($targets, SORT_NUMERIC);
            if (count(array_unique($targets)) !== count($targets)) {
                throw new \InvalidArgumentException('A required passage must be listed only once.');
            }
            $edges[$from] = $targets;
        }
        ksort($edges, SORT_NUMERIC);
        return $edges;
    }

    private function saveRevision(string $title, string $kind, string $original, ?string $previous,
        ?int $generation = null, ?int $version = null, array $required = [], ?array $prepared = null): string
    {
        $before = $this->state();
        self::requireNoDeletion($before);
        if ($generation !== null && $generation !== $before['generation']) {
            throw new \RuntimeException('The library changed. Refresh the relationship review.');
        }
        $prior = $previous === null ? null : $this->revision($previous);
        if ($previous !== null && $prior === null) {
            throw new \InvalidArgumentException('The revision to replace is unavailable.');
        }
        $id = $prior['document_id'] ?? str_replace('-', '', wp_generate_uuid4());
        $prepared ??= TextDocument::prepare($id, $title, $kind, $original, $version);
        // A later upload after permanent deletion must not revive a deleted citation.
        $revision = TextDocument::revisionId($id, $title, $kind, $prepared['original_sha256'], $before['generation'],
            $prepared['version'], $required, $prepared['prepared_sha256'] ?? null);
        $boundaries = self::encode(isset($prepared['wire']) ?
            ['version' => PreparedDocument::VERSION, 'generation' => $before['generation'], 'wire' => $prepared['wire']] :
            ['version' => $prepared['version'], 'file_sha256' => $prepared['file_sha256'],
             'generation' => $before['generation'], 'spans' => $prepared['spans']] +
                ($required === [] ? [] : ['required' => $required]));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Preserve the exact original bytes and never overwrite a revision.
        $saved = $this->db->query($this->db->prepare(
            'INSERT INTO %i (revision,document_id,title,kind,original,passages,boundaries,saved_at) SELECT %s,%s,%s,%s,%s,%d,%s,%s FROM %i WHERE singleton=1 AND generation=%d FOR UPDATE
                ON DUPLICATE KEY UPDATE revision=revision',
            $this->documents(), $revision, $id, $title, $kind, base64_encode($original),
            count($prepared['spans']), $boundaries, current_time('mysql', true), self::selector($this->db), $before['generation']
        ));
        if ($saved === false) {
            throw new \RuntimeException('The document could not be saved.');
        }
        $stored = $this->revision($revision);
        if ($stored === null || $stored['title'] !== $title || $stored['kind'] !== $kind ||
            $stored['document_id'] !== $id || $this->original($stored) !== $original) {
            throw new \RuntimeException('The original did not round-trip through the database.');
        }
        return $revision;
    }

    public function revision(string $id): ?array
    {
        if (!self::validRevision($id)) {
            return null;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The caller has already established source access.
        $row = $this->db->get_row($this->db->prepare(
            'SELECT * FROM %i WHERE revision=%s', $this->documents(), $id
        ), ARRAY_A);
        if ($this->db->last_error !== '') {
            throw new \RuntimeException('The original could not be read.');
        }
        return $row ?: null;
    }

    public function revisionExists(string $id): bool
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check identity alone without loading an original.
        $found = $this->db->get_var($this->db->prepare('SELECT 1 FROM %i WHERE revision=%s', $this->documents(), $id));
        if ($this->db->last_error !== '') {
            throw new \RuntimeException('Could not read the revision identity.');
        }
        return $found !== null;
    }

    public function unavailableSelections(array $state): array
    {
        $selected = [];
        foreach (array_merge(array_values($state['documents']), array_values($state['pending']['documents'] ?? [])) as $item) {
            $selected[$item['revision']] = $item;
        }
        foreach (array_chunk(array_keys($selected), 256) as $ids) {
            $placeholders = implode(',', array_fill(0, count($ids), '%s'));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Inspect only selected revision identities in bounded groups.
            $available = $this->db->get_col($this->db->prepare("SELECT revision FROM %i WHERE revision IN ($placeholders)",
                $this->documents(), ...$ids));
            if ($this->db->last_error !== '') {
                throw new \RuntimeException('Could not check the selected originals.');
            }
            foreach ($available as $revision) {
                unset($selected[$revision]);
            }
        }
        return $selected;
    }

    public function original(array $row): string
    {
        $bytes = base64_decode($row['original'], true);
        if ($bytes === false) {
            throw new \RuntimeException('The original could not be decoded.');
        }
        return $bytes;
    }

    private function source(array $row): array
    {
        $bytes = $this->original($row);
        $original = hash('sha256', $bytes);
        $boundaries = $row['boundaries'] === null ? null : json_decode($row['boundaries'], true, 8, JSON_THROW_ON_ERROR);
        $version = $row['boundaries'] === null ? TextDocument::LEGACY_VERSION : ($boundaries['version'] ?? null);
        $generation = $boundaries['generation'] ?? 0;
        if ($version === PreparedDocument::VERSION) {
            $prepared = PreparedDocument::restore($boundaries['wire']);
            if (!is_int($generation) || $generation < 0 || $prepared['original'] !== $bytes ||
                $prepared['document']['title'] !== $row['title'] || $prepared['document']['kind'] !== $row['kind'] ||
                count($prepared['spans']) !== (int) $row['passages'] ||
                TextDocument::revisionId($row['document_id'],$row['title'],$row['kind'],$original,$generation,
                    $version,[],$prepared['prepared_sha256']) !== $row['revision']) {
                throw new \RuntimeException('The prepared source revision could not be verified.');
            }
            return $prepared + ['revision_id'=>$row['revision']];
        }
        $required = $boundaries['required'] ?? [];
        if (!is_array($required) || self::required($required, (int) $row['passages']) !== $required) {
            throw new \RuntimeException('The stored required relationships are unavailable.');
        }
        if (!TextDocument::supportedVersion($version) || !is_int($generation) || $generation < 0 ||
            TextDocument::revisionId($row['document_id'], $row['title'], $row['kind'], $original, $generation, $version,
                $required) !== $row['revision']) {
            throw new \RuntimeException('The stored source revision could not be verified.');
        }
        $text = TextDocument::canonical($bytes, $version);
        $canonical = hash('sha256', $text);
        if ($row['boundaries'] === null) {
            $legacy = TextDocument::prepare($row['document_id'], $row['title'], $row['kind'], $bytes,
                TextDocument::LEGACY_VERSION);
            $boundaries = ['version' => $legacy['version'], 'file_sha256' => $legacy['file_sha256'], 'spans' => $legacy['spans']];
            if (count($boundaries['spans']) !== (int) $row['passages']) {
                throw new \RuntimeException('The legacy passage boundaries could not be verified.');
            }
            $encoded = self::encode($boundaries);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Materialize frozen B2 boundaries once.
            $saved = $this->db->query($this->db->prepare(
                'UPDATE %i SET boundaries=%s WHERE revision=%s AND boundaries IS NULL',
                $this->documents(), $encoded, $row['revision']
            ));
            if ($saved !== 1 && ($this->revision($row['revision'])['boundaries'] ?? null) !== $encoded) {
                throw new \RuntimeException('Could not preserve the legacy boundaries.');
            }
        }
        if (($boundaries['file_sha256'] ?? null) !== $canonical ||
            !is_array($boundaries['spans'] ?? null) || !array_is_list($boundaries['spans']) ||
            count($boundaries['spans']) !== (int) $row['passages'] || count($boundaries['spans']) < 1 ||
            count($boundaries['spans']) > WpIndex::MAX_PASSAGES) {
            throw new \RuntimeException('The stored passage boundaries could not be verified.');
        }
        if ($version !== TextDocument::LEGACY_VERSION &&
            TextDocument::prepare($row['document_id'], $row['title'], $row['kind'], $bytes, $version)['spans'] !== $boundaries['spans']) {
            throw new \RuntimeException('The stored structural ranges could not be verified against their source.');
        }
        return $boundaries + ['revision_id' => $row['revision'], 'text' => $text, 'original_sha256' => $original];
    }

    public function passages(array $row, int $start, int $limit): iterable
    {
        $source = $this->source($row);
        for ($i = $start, $end = min(count($source['spans']), $start + $limit); $i < $end; ++$i) {
            yield $i => TextDocument::passage($source, $row['document_id'], $row['title'], $i);
        }
    }

    /** Revalidate a referenced revision once for a batch of embedding ordinals. */
    public function passagesAt(array $row, array $ordinals): iterable
    {
        $source = $this->source($row);
        foreach ($ordinals as $ordinal) {
            yield $ordinal => TextDocument::passage($source, $row['document_id'], $row['title'], $ordinal);
        }
    }

    public function reviewedRequired(array $row): array
    {
        return $this->source($row)['required'] ?? [];
    }

    public function refreshSources(): void
    {
        $this->sources = [];
    }

    /** Resolve a reviewed passage against its immutable original and saved boundaries. */
    public function evidence(string $revision, string $citation, ?int $start = null): ?array
    {
        if (!array_key_exists($revision, $this->sources)) {
            $row = $this->revision($revision);
            $this->sources[$revision] = $row === null ? null : [$row['document_id'], $row['title'], $this->source($row)];
        }
        if ($this->sources[$revision] === null) {
            return null;
        }
        [$document, $title, $source] = $this->sources[$revision];
        // Use a byte-offset hint for a ranked hit. Historical requests have only the locator.
        foreach ($source['spans'] as $ordinal => $span) {
            if ($start !== null && ($span[0] ?? null) !== $start) {
                continue;
            }
            $passage = TextDocument::passage($source, $document, $title, $ordinal);
            if ($passage['citation_id'] === $citation) {
                return $passage;
            }
        }
        return null;
    }

    public function recent(int $page): array
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin-only page. Originals stay out of the list.
        $rows = $this->db->get_results($this->db->prepare(
            'SELECT revision,document_id,title,kind,passages,saved_at,was_published FROM %i ORDER BY saved_at DESC, revision LIMIT 21 OFFSET %d',
            $this->documents(), ($page - 1) * 20
        ), ARRAY_A);
        if ($this->db->last_error !== '') {
            throw new \RuntimeException('The document list is unavailable.');
        }
        return $rows;
    }

    /** Freeze one reviewed build without altering the published selection. */
    public function approve(string $revision, int $generation, bool $acknowledgeRestrictions = false): string
    {
        $before = $this->state();
        self::requireNoDeletion($before);
        $approval = hash('sha256', $generation . ':' . $revision);
        if (($before['pending']['approval'] ?? null) === $approval) {
            return $before['pending']['id'];
        }
        if ($before['generation'] !== $generation || $before['pending'] !== null || $before['retired'] !== []) {
            throw new \RuntimeException('Finish the current snapshot work and refresh the review.');
        }
        $row = $this->revision($revision);
        if ($row === null) {
            throw new \InvalidArgumentException('The reviewed revision is unavailable.');
        }
        $source = $this->source($row);
        $unenforced = false;
        if ($source['version'] === PreparedDocument::VERSION) {
            $rule = $source['document']['constraints'];
            $unenforced = PreparedDocument::hasRestrictions($rule);
            if ($unenforced && !$acknowledgeRestrictions && ($before['documents'][$row['document_id']]['revision'] ?? null) !== $revision) {
                throw new \RuntimeException('Acknowledge that Basic will publish this edition without applying the retained applicability or effective dates.');
            }
        }
        $id = $row['document_id'];
        $documents = $before['documents'];
        $profile = MeteredExecution::profile();
        if (($documents[$id]['revision'] ?? null) === $revision && $this->activeIndexReady($before)) {
            throw new \RuntimeException('This revision is already published.');
        }
        if (isset($before['damaged']) && ($documents[$id]['revision'] ?? null) !== $revision) {
            throw new \RuntimeException('Review and rebuild the damaged published index before publishing changes.');
        }
        $documents[$id] = ['revision' => $revision, 'title' => $row['title'], 'passages' => (int) $row['passages']] +
            ($unenforced ? ['prepared_restrictions_unenforced' => true] : []);
        self::validateDocuments($documents);
        ksort($documents, SORT_STRING);
        $index = str_replace('-', '', wp_generate_uuid4());
        $after = $before;
        $after['pending'] = ['id' => $index, 'documents' => $documents, 'profile' => $profile,
            'preparation' => TextDocument::VERSION, 'approval' => $approval, 'document' => 0, 'passage' => 0, 'written' => 0, 'reused' => 0];
        $unchanged = array_intersect(array_column($documents, 'revision'), array_column($before['documents'], 'revision'));
        if (!isset($before['damaged']) && $unchanged !== [] && usage_ledger()->supportsIndexPublication() &&
            $this->index->canExtend($before['active'], $profile, (int) $row['passages'])) {
            $after['pending']['reuse_index'] = $before['active'];
        }
        if (MeteredExecution::enabled()) {
            if (!Policy::administrator()) {
                throw new \RuntimeException('Metered index approval requires an administrator.');
            }
            $after['pending']['metered_actor'] = get_current_user_id();
            $after['pending']['metered_authority'] = usage_ledger()->reviewedIndexAuthority();
        }
        try {
            $this->choose($before, $after);
        } catch (\RuntimeException $error) {
            $current = $this->state()['pending'];
            if (($current['approval'] ?? null) !== $approval) {
                throw $error;
            }
            return $current['id'];
        }
        return $index;
    }

    /** The old full-build cursor remains valid for already approved operations. */
    public static function indexWork(array $state, array $pending): array
    {
        if (!isset($pending['reuse_index'])) {
            return $pending['documents'];
        }
        return array_filter($pending['documents'], static fn (array $document, string $id): bool =>
            $document['revision'] !== ($state['documents'][$id]['revision'] ?? null), ARRAY_FILTER_USE_BOTH);
    }

    public static function indexProgress(array $state): array
    {
        $pending = $state['pending'];
        $total = array_sum(array_column($pending === null ? [] : self::indexWork($state, $pending), 'passages'));
        return ['written' => $pending['written'] ?? 0, 'total' => $total, 'reused' => $pending['reused'] ?? null,
            'retained' => array_sum(array_column($pending['documents'] ?? [], 'passages')) - $total];
    }

    public function activeIndexReady(array $state): bool
    {
        return !isset($state['damaged']) && empty($state['deletion']['prune']) &&
            $this->index->compatible($state['active'], MeteredExecution::profile()) !== null;
    }

    /** Generation-guarded so a stale reader cannot disable a replacement publication. */
    public function recordIndexDamage(array $state): void
    {
        if ($state['active'] !== null && !isset($state['damaged'])) {
            $this->choose($state, $state + ['damaged' => $state['active']]);
        }
    }

    /** Called by the execution owner before reservation, never by session or page rendering. */
    public function verifyResearchIndex(array $state, array $profile): void
    {
        if (isset($state['damaged']) || !empty($state['deletion']['prune']) ||
            $this->state()['generation'] !== $state['generation']) {
            throw new \RuntimeException('The published index is unavailable.');
        }
        try {
            $this->index->verifyActive($state['active'], $state['documents'], $profile);
        } catch (IndexDamage|InvalidStoredVector $error) {
            $this->recordIndexDamage($state);
            throw $error;
        }
    }

    /** Withdraw access immediately. Surviving documents remain searchable without rebuilding. */
    public function withdraw(string $revision, int $generation): void
    {
        $before = $this->state();
        self::requireNoDeletion($before);
        $document = array_search($revision, array_map(static fn (array $item): string => $item['revision'], $before['documents']), true);
        if ($before['generation'] !== $generation || $document === false) {
            throw new \RuntimeException('Only the currently reviewed publication can be withdrawn.');
        }
        $after = $before;
        unset($after['documents'][$document]);
        if ($before['pending'] !== null) {
            $after['retired'][] = $before['pending']['id'];
            $after['pending'] = null;
        }
        if ($after['documents'] === []) {
            $after['retired'][] = $before['active'];
            $after['active'] = null;
        }
        $this->choose($before, $after);
        $this->releaseCanceledIndex($before['pending']);
    }

    /** Advance the frozen build and return its final counts only after successful publication. */
    public function advance(string $id): ?array
    {
        $before = $this->state();
        self::requireNoDeletion($before);
        $pending = $before['pending'];
        if (($pending['id'] ?? null) !== $id || $pending['profile'] !== MeteredExecution::profile() ||
            !TextDocument::supportedVersion($pending['preparation'])) {
            throw new \RuntimeException('This build is no longer pending or its profile changed. Cancel and review a new build.');
        }
        $work = self::indexWork($before, $pending);
        $documents = array_values($work);
        $documentIds = array_keys($work);
        $profile = $pending['profile'];
        if (isset($before['damaged'], $pending['reuse_index'])) {
            throw new \RuntimeException('Cancel the pending update and review the damaged index rebuild.');
        }
        $active = isset($before['damaged']) ? null : $this->index->compatible($before['active'], $profile);
        $metered = isset($pending['metered_actor']);
        $locations = $cachedStages = [];
        if ($metered) {
            $execution = new MeteredExecution(usage_ledger());
            $locations = $execution->advanceIndex($this, $before, $pending, $active);
            if ($locations === null) {
                return null;
            }
        }
        $left = self::STEP;
        while ($left > 0 && isset($documents[$pending['document']])) {
            $document = $documents[$pending['document']];
            $row = $this->revision($document['revision']);
            if (!$row || $row['document_id'] !== $documentIds[$pending['document']] || $row['title'] !== $document['title'] || (int) $row['passages'] !== $document['passages']) {
                throw new \RuntimeException('An approved revision is missing or changed.');
            }
            foreach ($this->passages($row, $pending['passage'], $left) as $passage) {
                $location = $locations[$passage['excerpt_sha256']] ?? null;
                $vector = $this->index->reusable($id, $active, $passage, $profile, $pending['written'] + 1);
                if ($vector !== null && isset($pending['reused'])) {
                    ++$pending['reused'];
                }
                if ($vector === null && $location !== null) {
                    $vector = $execution->indexVector($id, $location, $cachedStages);
                }
                if ($vector === null && $metered) {
                    throw new \RuntimeException('A compatible vector or settled result is unavailable.');
                }
                $vector ??= Vector::pack(OfflineProvider::vector($passage['excerpt']), $profile['dimensions']);
                $this->index->append($id, $pending['written'] + 1, $passage, $vector, $profile, $before['generation']);
                ++$pending['written'];
                ++$pending['passage'];
                --$left;
            }
            if ($pending['passage'] === $document['passages']) {
                ++$pending['document'];
                $pending['passage'] = 0;
            }
        }
        $after = $before;
        $after['pending'] = $pending;
        if (!isset($documents[$pending['document']])) {
            $progress = self::indexProgress($after);
            $count = array_sum(array_column($documents, 'passages'));
            if ($pending['written'] !== $count) {
                throw new \RuntimeException('The staged passage count differs from the approved plan.');
            }
            $this->index->complete($id, $count, $profile, $before['generation'], $work);
            $after['active'] = $id;
            $after['documents'] = $pending['documents'];
            $after['pending'] = null;
            if (isset($pending['reuse_index'])) {
                try {
                    usage_ledger()->publishIndex($before['generation'], function (callable $write) use ($before, $after, $id, $work): void {
                        if ($this->unavailableSelections($after) !== []) {
                            throw new \RuntimeException('An approved original is unavailable.');
                        }
                        $this->index->extend($before['active'], $id, $work, array_diff_key($after['documents'], $work), $write);
                        $this->choose($before, $after, write:$write);
                    });
                } catch (IndexDamage|InvalidStoredVector $error) {
                    // The retained-row check has rolled back. Staging failures never mark the publication.
                    $this->recordIndexDamage($before);
                    throw $error;
                }
                return $progress;
            }
            if ($before['active'] !== null) {
                $after['retired'][] = $before['active'];
            }
        }
        $this->choose($before, $after);
        return $progress ?? null;
    }

    public function cancel(string $id): void
    {
        $before = $this->state();
        self::requireNoDeletion($before);
        if (($before['pending']['id'] ?? null) !== $id) {
            throw new \RuntimeException('This build is no longer pending.');
        }
        $after = $before;
        $after['pending'] = null;
        $after['retired'][] = $id;
        $this->choose($before, $after);
        $this->releaseCanceledIndex($before['pending']);
    }

    private function releaseCanceledIndex(?array $pending): void
    {
        if (!isset($pending['metered_actor']) || !MeteredExecution::enabled()) {
            return;
        }
        try {
            usage_ledger()->release($pending['id']);
        } catch (\RuntimeException $error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The original exception is the cause. The UI escapes the fixed message.
            throw new \RuntimeException('The library change was saved. Refresh Documents to see the status of the interrupted indexing request.', 0, $error);
        }
    }

    private static function requireNoDeletion(array $state): void
    {
        if (isset($state['deletion'])) {
            throw new \RuntimeException('Finish permanent deletion before making other library changes.');
        }
    }

    public static function deleting(array $state, string $document, string $revision): bool
    {
        $deletion = $state['deletion'] ?? null;
        return $deletion !== null && ($deletion['document'] === null || $deletion['document'] === $document) &&
            ($deletion['revision'] === null || $deletion['revision'] === $revision);
    }

    public function storedEditionCount(): int
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Count durable editions without loading their originals.
        $count = $this->db->get_var($this->db->prepare('SELECT COUNT(*) FROM %i', $this->documents()));
        if ($count === null || $this->db->last_error !== '') {
            throw new \RuntimeException('Could not inspect the stored editions.');
        }
        return (int) $count;
    }

    public function beginLibraryDeletion(int $generation, int $reviewedCount, bool $confirmed, bool $reset = false): void
    {
        $before = $this->state();
        self::requireNoDeletion($before);
        if (!$confirmed || $before['generation'] !== $generation || $this->storedEditionCount() !== $reviewedCount) {
            throw new \RuntimeException('Refresh Documents and confirm deletion again.');
        }
        $after = $before;
        $canceled = $before['pending']['id'] ?? null;
        foreach (array_filter([$canceled, $before['active']]) as $index) {
            $after['retired'][] = $index;
        }
        $after['active'] = $after['pending'] = null;
        $after['documents'] = [];
        $after['deletion'] = ['id' => str_replace('-', '', wp_generate_uuid4()), 'document' => null,
            'revision' => null, 'known' => [], 'canceled' => $canceled, 'prune' => null] + ($reset ? ['reset' => true] : []);
        $this->choose($before, $after, [null, $reviewedCount]);
    }

    /** Read only identity and title so damaged originals can still be removed. */
    public function deletionReview(string $revision, array $state): ?array
    {
        if (!self::validRevision($revision)) {
            return null;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Do not decode the original during deletion review.
        $row = $this->db->get_row($this->db->prepare(
            'SELECT revision,document_id,title,saved_at,was_published FROM %i WHERE revision=%s', $this->documents(), $revision
        ), ARRAY_A);
        if ($this->db->last_error !== '') {
            throw new \RuntimeException('Could not read the revision identity.');
        }
        if (!$row) {
            foreach ([$state['documents'], $state['pending']['documents'] ?? []] as $documents) {
                foreach ($documents as $id => $item) {
                    if ($item['revision'] === $revision) {
                        $row = ['revision' => $revision, 'document_id' => $id, 'title' => $item['title']];
                        break 2;
                    }
                }
            }
        }
        if (!$row) {
            return null;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bind whole-document deletion to the reviewed history.
        $total = $this->db->get_var($this->db->prepare(
            'SELECT COUNT(*) FROM %i WHERE document_id=%s', $this->documents(), $row['document_id']
        ));
        if ($total === null || $this->db->last_error !== '') {
            throw new \RuntimeException('Could not inspect the document history.');
        }
        return $row + ['total' => (int) $total];
    }

    public function beginDeletion(string $revision, bool $whole, int $generation, int $reviewedCount, bool $confirmed): void
    {
        $before = $this->state();
        self::requireNoDeletion($before);
        $row = $this->deletionReview($revision, $before);
        if ($before['generation'] !== $generation || $row === null || ($whole && $row['total'] !== $reviewedCount)) {
            throw new \RuntimeException('The library changed. Review the deletion again.');
        }
        if (!$confirmed) {
            throw new \InvalidArgumentException('Confirm permanent deletion from Documents.');
        }
        $document = $row['document_id'];
        $current = $before['documents'][$document]['revision'] ?? null;
        $planned = $before['pending']['documents'][$document]['revision'] ?? null;
        $after = $before;
        if ($whole || $current === $revision) {
            unset($after['documents'][$document]);
        }
        // A pruned active snapshot cannot be a source of reusable vectors for a frozen metered build.
        $active = $before['active'];
        $prune = $active !== null && $this->index->containsDeletion($active, $document, $whole ? null : $revision)
            ? $active : null;
        $canceled = null;
        if ($before['pending'] !== null && (($planned !== null && ($whole || $planned === $revision)) ||
            (($prune !== null || ($active !== null && $after['documents'] === [])) &&
                (isset($before['pending']['metered_actor']) || isset($before['pending']['reuse_index']))))) {
            $canceled = $before['pending']['id'];
            $after['retired'][] = $canceled;
            $after['pending'] = null;
        }
        if ($after['documents'] === [] && $after['active'] !== null) {
            $after['retired'][] = $after['active'];
            $prune = $after['active'] = null;
        }
        $after['deletion'] = ['id' => str_replace('-', '', wp_generate_uuid4()), 'document' => $document,
            'revision' => $whole ? null : $revision,
            'known' => $whole ? array_values(array_unique(array_filter([$current, $planned]))) : [$revision],
            'canceled' => $canceled, 'prune' => $prune, 'title' => $row['title']];
        $this->choose($before, $after, $whole ? [$document, $reviewedCount] : null);
    }

    /** Resume one bounded unit of cleanup from the existing selector. */
    public function continueDeletion(string $id, ?UsageLedger $ledger = null, ?callable $finishReset = null): void
    {
        $before = $this->state();
        $work = $before['deletion'] ?? null;
        if (($work['id'] ?? null) !== $id) {
            throw new \RuntimeException('This deletion is no longer pending. Refresh Documents.');
        }
        if (isset($work['reset']) && $finishReset === null) {
            throw new \RuntimeException('Resume the factory reset from Settings.');
        }
        $ledger ??= usage_ledger();
        $after = $before;
        $generation = $before['generation'];
        if ($work['canceled'] !== null) {
            $ledger->releaseDeletedBuild($work['canceled'], $generation);
        }
        $document = $work['document'];
        $revision = $work['known'][0] ?? null;
        if ($document === null) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read a bounded identity when clearing the library.
            $row = $this->db->get_row($this->db->prepare(
                'SELECT document_id,revision FROM %i ORDER BY revision LIMIT 1', $this->documents()
            ), ARRAY_A);
            if ($this->db->last_error !== '') {
                throw new \RuntimeException('Could not find the remaining stored editions.');
            }
            $row ??= $this->index->nextIndexedEdition();
            $document = $row['document_id'] ?? null;
            $revision = $row['revision'] ?? null;
        } elseif ($revision === null && $work['revision'] === null) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read one remaining original, including damaged rows.
            $revision = $this->db->get_var($this->db->prepare(
                'SELECT revision FROM %i WHERE document_id=%s ORDER BY revision LIMIT 1', $this->documents(), $document
            ));
            if ($this->db->last_error !== '') {
                throw new \RuntimeException('Could not find the remaining document revisions.');
            }
            $revision ??= $this->index->nextDocumentRevision($document);
        }
        if ($revision !== null) {
            if (!self::validRevision($revision) || !TextDocument::validId($document)) {
                throw new \RuntimeException('The stored revision identity needs repair.');
            }
            if ($ledger->eraseRevisionCache($revision, $generation) ||
                !$this->index->eraseRevision($document, $revision, $generation)) {
                return;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Erase the original and boundaries only while this deletion is selected.
            if ($this->db->query($this->db->prepare(
                'DELETE d FROM %i d INNER JOIN %i s ON s.singleton=1 AND s.generation=%d
                 WHERE d.document_id=%s AND d.revision=%s',
                $this->documents(), self::selector($this->db), $generation, $document, $revision
            )) === false) {
                throw new \RuntimeException('Could not erase the original and its passage boundaries.');
            }
            $this->refreshSources();
            if ($work['known'] !== []) {
                array_shift($after['deletion']['known']);
                $this->choose($before, $after);
            }
            return;
        }
        if ($before['retired'] !== []) {
            $retired = $before['retired'][0];
            if ($this->index->retire($retired)) {
                array_shift($after['retired']);
                if ($retired === $work['canceled']) {
                    $after['deletion']['canceled'] = null;
                }
                $this->choose($before, $after);
            }
            return;
        }
        if ($work['prune'] !== null) {
            $this->index->finishErasure($work['prune'], $before['documents'], $generation);
        }
        if ($work['document'] === null) {
            if ($ledger->eraseRevisionCache(null, $generation)) {
                return;
            }
            $index = $this->index->nextManifest();
            if ($index !== null) {
                $this->index->eraseEmptyManifest($index, $generation);
                return;
            }
        }
        if (isset($work['reset'])) {
            $finishReset($generation);
        }
        unset($after['deletion']);
        $this->choose($before, $after);
    }

    public function cleanup(string $id): void
    {
        $before = $this->state();
        self::requireNoDeletion($before);
        if (!in_array($id, $before['retired'], true)) {
            return;
        }
        if ($this->index->retire($id)) {
            $after = $before;
            $after['retired'] = array_values(array_diff($before['retired'], [$id]));
            $this->choose($before, $after);
        }
    }
}

function library(): Library
{
    global $wpdb;
    return new Library($wpdb);
}
