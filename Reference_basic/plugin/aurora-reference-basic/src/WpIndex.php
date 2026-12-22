<?php

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

final class WpIndex
{
    // Experimental resource bounds for B1. Qualify them on representative hosts.
    public const MAX_PASSAGES = 8192;
    private const MAX_POSITION = 2147483647;
    private const PAGE_SIZE = 128;
    public const RESEARCH_CANDIDATES = 96;
    private const LEXICAL_STOP = 'a an and are as at be by can could does for from how i in is it me my of on or should that the their this to was what when where which who will with would you your article clause section say says';

    public function __construct(private \wpdb $db)
    {
    }

    private function indexes(): string
    {
        return $this->db->prefix . 'aurora_reference_basic_indexes';
    }

    private function passages(): string
    {
        return $this->db->prefix . 'aurora_reference_basic_passages';
    }

    public static function install(): void
    {
        global $wpdb;
        $index = new self($wpdb);
        $indexes = $index->indexes();
        $passages = $index->passages();
        $collation = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $indexes (
            index_id char(32) NOT NULL,
            model varchar(100) NOT NULL,
            profile varchar(128) NOT NULL DEFAULT '',
            dimensions smallint unsigned NOT NULL,
            passage_count int unsigned NOT NULL,
            position_ceiling int unsigned NOT NULL DEFAULT 0,
            storage_id char(32) NOT NULL DEFAULT '',
            PRIMARY KEY  (index_id)
        ) ENGINE=InnoDB $collation;");
        dbDelta("CREATE TABLE $passages (
            index_id char(32) NOT NULL,
            position int unsigned NOT NULL,
            citation_id varchar(135) NOT NULL,
            document_id char(32) NOT NULL,
            profile varchar(128) NOT NULL DEFAULT '',
            input_sha256 char(64) NOT NULL DEFAULT '',
            evidence text NOT NULL,
            vector text NOT NULL,
            PRIMARY KEY  (index_id,position),
            UNIQUE KEY citation (index_id,citation_id),
            KEY embedding_input (index_id,input_sha256),
            KEY document_citation (document_id,citation_id)
        ) ENGINE=InnoDB $collation;");
        Library::verifyTable($wpdb, $indexes, ['index_id' => 'char(32)', 'model' => 'varchar(100)',
            'profile' => 'varchar(128)', 'dimensions' => 'smallint', 'passage_count' => 'int', 'position_ceiling' => 'int', 'storage_id' => 'char(32)'],
            ['PRIMARY' => [true, 'index_id']]);
        Library::verifyTable($wpdb, $passages, ['index_id' => 'char(32)', 'position' => 'int',
            'citation_id' => 'varchar(135)', 'document_id' => 'char(32)', 'profile' => 'varchar(128)', 'input_sha256' => 'char(64)',
            'evidence' => 'text', 'vector' => 'text'], ['PRIMARY' => [true, 'index_id', 'position'],
            'citation' => [true, 'index_id', 'citation_id'], 'embedding_input' => [false, 'index_id', 'input_sha256'], 'document_citation' => [false, 'document_id', 'citation_id']]);
    }

    private static function encode(array $passage): string
    {
        $encoded = wp_json_encode($passage);
        if ($encoded === false) {
            throw new \InvalidArgumentException('Could not encode source evidence.');
        }
        return $encoded;
    }

    public function compatible(?string $index, array $profile): ?array
    {
        if ($index === null) {
            return null;
        }
        $manifest = $this->manifest($index);
        return self::matchesProfile($manifest, $profile) ? ['id' => $manifest['storage_id'] ?: $index, 'legacy' => $manifest['profile'] === ''] : null;
    }

    public function canExtend(?string $index, array $profile, int $staged): bool
    {
        if ($index === null) {
            return false;
        }
        $manifest = $this->manifest($index);
        return self::matchesProfile($manifest, $profile, false) &&
            ($manifest['position_ceiling'] ?: $manifest['passage_count']) + $staged <= self::MAX_POSITION;
    }

    /** Reuse validated vectors for the same input and frozen profile. */
    public function reusable(string $pending, ?array $active, array $passage, array $profile,
        int $beforePosition = self::MAX_PASSAGES + 1): ?string
    {
        $input = $passage['excerpt_sha256'];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Look up an exact embedding input in the selected build or publication.
        $row = $this->db->get_row($this->db->prepare(
            'SELECT evidence,profile,vector FROM %i WHERE index_id IN (%s,%s) AND input_sha256=%s AND profile=%s
             AND (index_id<>%s OR position<%d) LIMIT 1',
            $this->passages(), $pending, $active['id'] ?? $pending, $input, $profile['identity'], $pending, $beforePosition
        ), ARRAY_A);
        if ($this->db->last_error !== '') {
            throw new \RuntimeException('Could not check for an existing embedding.');
        }
        // B2 rows have no input key. The exact citation already binds their excerpt.
        if ($row === null && ($active['legacy'] ?? false)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read a compatible legacy vector by exact citation.
            $row = $this->db->get_row($this->db->prepare(
                'SELECT evidence,profile,vector FROM %i WHERE index_id=%s AND citation_id=%s',
                $this->passages(), $active['id'], $passage['citation_id']
            ), ARRAY_A);
            if ($this->db->last_error !== '') {
                throw new \RuntimeException('Could not read a legacy embedding.');
            }
        }
        if ($row === null) {
            return null;
        }
        if ($row['profile'] !== $profile['identity'] && !($row['profile'] === '' && ($active['legacy'] ?? false))) {
            throw new \RuntimeException('A reusable embedding has a different profile.');
        }
        $evidence = json_decode($row['evidence'], true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($evidence) || !TextDocument::validPassage($evidence) || $evidence['excerpt'] !== $passage['excerpt']) {
            throw new \RuntimeException('A reusable embedding has a different input.');
        }
        Vector::validateStored($row['vector'], $profile['dimensions']);
        return $row['vector'];
    }

    /** Lock the generation for each statement. Replay must match the entire staged row. */
    public function append(string $index, int $position, array $passage, string $vector, array $profile, int $generation): void
    {
        if ($position < 1 || $position > self::MAX_PASSAGES || !TextDocument::validPassage($passage)) {
            throw new \InvalidArgumentException('Invalid snapshot passage.');
        }
        Vector::validateStored($vector, $profile['dimensions']);
        $evidence = self::encode($passage);
        $row = ['citation_id' => $passage['citation_id'], 'document_id' => $passage['document_id'],
            'profile' => $profile['identity'], 'input_sha256' => $passage['excerpt_sha256'], 'evidence' => $evidence, 'vector' => $vector];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Guarded immutable snapshot write.
        $result = $this->db->query($this->db->prepare(
            'INSERT INTO %i (index_id,position,citation_id,document_id,profile,input_sha256,evidence,vector)
                SELECT %s,%d,%s,%s,%s,%s,%s,%s FROM %i WHERE singleton=1 AND generation=%d
                FOR UPDATE ON DUPLICATE KEY UPDATE position=position',
            [$this->passages(), $index, $position, ...array_values($row), Library::selector($this->db), $generation]
        ));
        // Even clients reporting a matched duplicate as one row must verify its payload.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify an exact replay.
        $existing = $this->db->get_row($this->db->prepare(
            'SELECT citation_id,document_id,profile,input_sha256,evidence,vector FROM %i WHERE index_id=%s AND position=%d',
            $this->passages(), $index, $position
        ), ARRAY_A);
        if ($result === false || $existing !== $row) {
            throw new \RuntimeException('The snapshot changed or a staged passage differs from the plan.');
        }
    }

    public function complete(string $index, int $count, array $profile, int $generation): void
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify contiguous staged positions and vector widths.
        $width = $this->db->get_row($this->db->prepare(
            'SELECT COUNT(*) AS total, MIN(position) AS first_position, MAX(position) AS last_position,
                SUM(CAST(profile AS BINARY)=CAST(%s AS BINARY) AND input_sha256<>%s) AS compatible_rows,
                MIN(OCTET_LENGTH(vector)) AS min_width, MAX(OCTET_LENGTH(vector)) AS max_width
                FROM %i WHERE index_id=%s', $profile['identity'], '', $this->passages(), $index
        ), ARRAY_A);
        $expectedWidth = 4 * intdiv(4 * $profile['dimensions'] + 2, 3);
        if (!$width || $count !== (int) $width['total'] || (int) $width['first_position'] !== 1 ||
            (int) $width['last_position'] !== $count || (int) $width['compatible_rows'] !== $count || (int) $width['min_width'] !== $expectedWidth ||
            (int) $width['max_width'] !== $expectedWidth) {
            throw new \RuntimeException('The snapshot is incomplete.');
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Commit only while this build is selected.
        $result = $this->db->query($this->db->prepare(
            'INSERT INTO %i (index_id,model,profile,dimensions,passage_count)
                SELECT %s,%s,%s,%d,%d FROM %i WHERE singleton=1 AND generation=%d
                FOR UPDATE ON DUPLICATE KEY UPDATE passage_count=passage_count',
            $this->indexes(), $index, $profile['model'], $profile['identity'], $profile['dimensions'], $count,
            Library::selector($this->db), $generation
        ));
        if ($result === false) {
            throw new \RuntimeException('The snapshot could not be completed.');
        }
        $manifest = $this->manifest($index);
        if ((int) $manifest['passage_count'] !== $count || !self::matchesProfile($manifest, $profile, false)) {
            throw new \RuntimeException('The snapshot does not match its approved profile.');
        }
    }

    private static function matchesProfile(array $manifest, array $profile, bool $legacy = true): bool
    {
        return $manifest['model'] === $profile['model'] && (int) $manifest['dimensions'] === $profile['dimensions'] &&
            ($manifest['profile'] === $profile['identity'] ||
                ($legacy && $manifest['profile'] === '' && $profile === OfflineProvider::PROFILE));
    }

    /** Install the staged rows in the current storage. The caller holds the selector transaction. */
    public function extend(string $active, string $pending, array $changed, array $retained, callable $write): void
    {
        $old = $this->manifest($active);
        $new = $this->manifest($pending);
        $storage = $old['storage_id'] ?: $active;
        $ceiling = ($old['position_ceiling'] ?: $old['passage_count']);
        $added = array_sum(array_column($changed, 'passages'));
        if ($old['profile'] === '' || $old['profile'] !== $new['profile'] || $old['model'] !== $new['model'] ||
            $old['dimensions'] !== $new['dimensions'] || (int) $new['passage_count'] !== $added ||
            $ceiling + $added > self::MAX_POSITION || $new['storage_id'] !== '' || $retained === []) {
            throw new \RuntimeException('The completed index no longer matches the incremental plan.');
        }
        $this->verifyMembership($pending, $changed, true);
        $remove = $this->verifyMembership($storage, $retained);
        $this->validateRetained($storage, $retained, $old);
        if ($remove !== []) {
            $placeholders = implode(',', array_fill(0, count($remove), '%s'));
            $write("DELETE FROM %i WHERE index_id=%s AND document_id IN ($placeholders)", $this->passages(), $storage, ...$remove);
        }
        if ($write('UPDATE %i SET index_id=%s, position=position+%d WHERE index_id=%s',
                $this->passages(), $storage, $ceiling, $pending) !== $added ||
            $write('UPDATE %i SET storage_id=%s, position_ceiling=%d, passage_count=%d WHERE index_id=%s',
                $this->indexes(), $storage, $ceiling + $added, $added + array_sum(array_column($retained, 'passages')), $pending) !== 1 ||
            $write('DELETE FROM %i WHERE index_id=%s', $this->indexes(), $active) !== 1) {
            throw new \RuntimeException('Could not publish the incremental index.');
        }
    }

    /** Verify the selected revisions and return document IDs outside the selection. */
    private function verifyMembership(string $storage, array $documents, bool $exact = false): array
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Metadata only, one group per stored revision.
        $rows = $this->db->get_results($this->db->prepare(
            'SELECT document_id, LEFT(citation_id,66) AS revision, COUNT(*) AS total FROM %i
             WHERE index_id=%s GROUP BY document_id, LEFT(citation_id,66)', $this->passages(), $storage
        ), ARRAY_A);
        $retained = $documents;
        $old = [];
        foreach ($rows as $row) {
            $id = $row['document_id'];
            if (!isset($documents[$id])) {
                $old[$id] = true;
            } elseif ($documents[$id]['revision'] === $row['revision'] &&
                $documents[$id]['passages'] === (int) $row['total']) {
                unset($retained[$id]);
            } else {
                throw new \RuntimeException('The indexed revision differs from the approved selection.');
            }
        }
        if ($this->db->last_error !== '' || $retained !== [] || ($exact && $old !== [])) {
            throw new \RuntimeException('The indexed membership is incomplete.');
        }
        return array_keys($old);
    }

    /** Recheck retained payloads in bounded pages before the selector changes. */
    private function validateRetained(string $storage, array $retained, array $manifest): void
    {
        $position = 0;
        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read bounded pages under the publication lock.
            $rows = $this->db->get_results($this->db->prepare(
                'SELECT position,document_id,citation_id,input_sha256,profile,evidence,vector FROM %i
                 WHERE index_id=%s AND position>%d ORDER BY position LIMIT %d',
                $this->passages(), $storage, $position, self::PAGE_SIZE
            ), ARRAY_A);
            if ($this->db->last_error !== '') {
                throw new \RuntimeException('Could not read the retained index.');
            }
            foreach ($rows as $row) {
                $position = (int) $row['position'];
                if (!isset($retained[$row['document_id']])) {
                    continue;
                }
                $evidence = json_decode($row['evidence'], true, 8, JSON_THROW_ON_ERROR);
                if ($row['profile'] !== $manifest['profile'] || !is_array($evidence) ||
                    !TextDocument::validPassage($evidence) || $evidence['document_id'] !== $row['document_id'] ||
                    $evidence['citation_id'] !== $row['citation_id'] || $evidence['excerpt_sha256'] !== $row['input_sha256']) {
                    throw new \RuntimeException('Invalid retained passage evidence or profile.');
                }
                Vector::validateStored($row['vector'], (int) $manifest['dimensions']);
            }
        } while (count($rows) === self::PAGE_SIZE);
    }

    /** Remove a retired snapshot in bounded steps. The selector retains its ID until done. */
    public function retire(string $index): bool
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Keep the storage pointer until bounded cleanup finishes.
        $storage = $this->db->get_var($this->db->prepare('SELECT storage_id FROM %i WHERE index_id=%s', $this->indexes(), $index));
        if ($this->db->last_error !== '') {
            throw new \RuntimeException('Could not locate the retired snapshot.');
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded cleanup, retried from the same ID.
        $deleted = $this->db->query($this->db->prepare(
            'DELETE FROM %i WHERE index_id=%s ORDER BY position LIMIT %d', $this->passages(), $storage ?: $index, self::PAGE_SIZE
        ));
        if ($deleted === false) {
            throw new \RuntimeException('Could not clear the withdrawn snapshot.');
        }
        if ($deleted >= self::PAGE_SIZE) {
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- All rows for this retired snapshot are cleared.
        if ($this->db->delete($this->indexes(), ['index_id' => $index], ['%s']) === false) {
            throw new \RuntimeException('Could not clear the withdrawn manifest.');
        }
        return true;
    }

    public function nextIndexedEdition(): ?array
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recover the identity of one remaining indexed edition.
        $row = $this->db->get_row($this->db->prepare(
            'SELECT document_id, LEFT(citation_id,66) AS revision FROM %i ORDER BY index_id,position LIMIT 1', $this->passages()
        ), ARRAY_A);
        if ($this->db->last_error !== '') {
            throw new \RuntimeException('Could not find remaining indexed editions.');
        }
        return $row;
    }

    public function nextManifest(): ?string
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Locate a remaining manifest during complete library removal.
        $index = $this->db->get_var($this->db->prepare('SELECT index_id FROM %i ORDER BY index_id LIMIT 1', $this->indexes()));
        if ($this->db->last_error !== '') {
            throw new \RuntimeException('Could not inspect remaining index manifests.');
        }
        return $index;
    }

    /** A reset may sweep an empty manifest only while its generation still owns cleanup. */
    public function eraseEmptyManifest(string $index, int $generation): void
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check reset ownership in the destructive statement.
        $deleted = $this->db->query($this->db->prepare(
            "DELETE i FROM %i i INNER JOIN %i s ON s.singleton=1 AND s.generation=%d
             WHERE i.index_id=%s AND NOT EXISTS (
                 SELECT 1 FROM %i p WHERE p.index_id=COALESCE(NULLIF(i.storage_id,''),i.index_id)
             )",
            $this->indexes(), Library::selector($this->db), $generation, $index, $this->passages()
        ));
        if ($deleted === false) {
            throw new \RuntimeException('Could not remove the empty index manifest.');
        }
    }

    /** Identify remaining source rows even if the original is missing. */
    public function nextDocumentRevision(string $document): ?string
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check all snapshots for the document's remaining rows.
        $citation = $this->db->get_var($this->db->prepare(
            'SELECT citation_id FROM %i WHERE document_id=%s ORDER BY citation_id LIMIT 1', $this->passages(), $document
        ));
        if ($this->db->last_error !== '' || ($citation !== null && !Library::validRevision(substr($citation, 0, 66)))) {
            throw new \RuntimeException('Could not identify the remaining indexed revision.');
        }
        return $citation === null ? null : substr($citation, 0, 66);
    }

    public function containsDeletion(string $index, string $document, ?string $revision): bool
    {
        $storage = $this->manifest($index)['storage_id'] ?: $index;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Identify an affected active snapshot without reading its excerpts.
        $hit = $this->db->get_var($this->db->prepare(
            'SELECT 1 FROM %i WHERE index_id=%s AND document_id=%s AND citation_id LIKE %s LIMIT 1',
            $this->passages(), $storage, $document, $revision === null ? '%' : $this->db->esc_like($revision . ':') . '%'
        ));
        if ($this->db->last_error !== '') {
            throw new \RuntimeException('Could not inspect the published index for deletion.');
        }
        return $hit !== null;
    }

    public function eraseRevision(string $document, string $revision, int $generation): bool
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Delete only rows for the selected revision across all snapshots.
        $deleted = $this->db->query($this->db->prepare(
            'DELETE FROM %i WHERE document_id=%s AND citation_id LIKE %s
             AND EXISTS (SELECT 1 FROM %i WHERE singleton=1 AND generation=%d FOR UPDATE)
             ORDER BY citation_id,index_id LIMIT %d',
            $this->passages(), $document, $this->db->esc_like($revision . ':') . '%',
            Library::selector($this->db), $generation, self::PAGE_SIZE
        ));
        if ($deleted === false) {
            throw new \RuntimeException('Could not erase the indexed revision.');
        }
        return $deleted < self::PAGE_SIZE;
    }

    /** Keep original positions in a pruned active snapshot. The tally still checks for missing rows. */
    public function finishErasure(string $index, array $documents, int $generation): void
    {
        $storage = $this->manifest($index)['storage_id'] ?: $index;
        $this->verifyMembership($storage, $documents);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reconcile the manifest against the remaining immutable rows.
        $written = $this->db->query($this->db->prepare(
            'UPDATE %i i INNER JOIN %i s ON s.singleton=1 AND s.generation=%d
             SET i.position_ceiling=GREATEST(i.position_ceiling,i.passage_count),
                 i.passage_count=(SELECT COUNT(*) FROM %i WHERE index_id=%s)
             WHERE i.index_id=%s',
            $this->indexes(), Library::selector($this->db), $generation, $this->passages(), $storage, $index
        ));
        if ($written === false) {
            throw new \RuntimeException('Could not reconcile the remaining published index.');
        }
        $this->manifest($index);
    }

    /** Rank authorized passages, optionally using Lite's existing text channels. */
    public function rank(string $index, array $scope, array $profile, array $query, int $limit, float $minimum,
        ?string $question = null, ?callable $promote = null): array
    {
        $manifest = $this->manifest($index);
        $storage = $manifest['storage_id'] ?: $index;
        if (!self::matchesProfile($manifest, $profile) || $limit < 1 || $limit > ($question === null ? 32 : self::RESEARCH_CANDIDATES) ||
            !is_finite($minimum) || $minimum < -1.0 || $minimum > 1.0) {
            throw new \InvalidArgumentException('Invalid search profile.');
        }
        $query = Vector::unit($query, (int) $manifest['dimensions']);
        if ($scope === []) {
            return [];
        }
        $cursor = $seen = 0;
        $count = (int) $manifest['passage_count'];
        $sparse = (int) $manifest['position_ceiling'];
        $hits = $matches = $frequency = [];
        $eligible = 0;
        $terms = $question === null ? [] : self::lexicalTerms($question);
        ksort($terms, SORT_STRING);
        $termIds = array_flip(array_keys($terms));
        $semanticLimit = $question === null ? $limit : self::RESEARCH_CANDIDATES;
        $compare = static fn (array $a, array $b): int =>
            ($b['score'] <=> $a['score']) ?: strcmp($a['citation_id'], $b['citation_id']);
        while ($seen < $count) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded snapshot scan, never cache the library.
            $page = $this->db->get_results($this->db->prepare(
                $terms === [] ?
                    'SELECT position,document_id,citation_id,profile,vector FROM %i WHERE index_id=%s AND position>%d ORDER BY position LIMIT %d' :
                    'SELECT position,document_id,citation_id,profile,vector,evidence FROM %i WHERE index_id=%s AND position>%d ORDER BY position LIMIT %d',
                $this->passages(), $storage, $cursor, self::PAGE_SIZE
            ), ARRAY_A);
            if (!$page || $this->db->last_error !== '') {
                throw new \RuntimeException('Incomplete index.');
            }
            foreach ($page as $row) {
                $position = (int) $row['position'];
                if (++$seen > $count || $position <= $cursor || $position > ($sparse ?: $count) ||
                    (!$sparse && $position !== $seen)) {
                    throw new \RuntimeException('Incomplete index.');
                }
                $cursor = $position;
                if (!self::allows($scope, $row['document_id'], $row['citation_id'])) {
                    continue;
                }
                if ($row['profile'] !== $manifest['profile']) {
                    throw new \RuntimeException('Stored vector profile changed.');
                }
                if ($terms !== []) {
                    ++$eligible;
                    $evidence = json_decode($row['evidence'], true, 8, JSON_THROW_ON_ERROR);
                    if (!is_array($evidence) || !TextDocument::validPassage($evidence) ||
                        $evidence['document_id'] !== $row['document_id'] || $evidence['citation_id'] !== $row['citation_id']) {
                        throw new \RuntimeException('Invalid stored lexical evidence.');
                    }
                    $overlap = array_intersect_key($termIds, self::lexicalTerms($evidence['excerpt']));
                    if ($overlap !== []) {
                        // Store only matched query term IDs. No second read or retained excerpts.
                        $matches[$row['citation_id']] = pack('n*', ...array_values($overlap));
                        foreach ($overlap as $term) {
                            $frequency[$term] = ($frequency[$term] ?? 0) + 1;
                        }
                    }
                }
                $score = Vector::score($query, $row['vector']);
                $hit = ['citation_id' => $row['citation_id'], 'score' => $score];
                if ($score < $minimum || (count($hits) === $semanticLimit && $compare($hit, $hits[$semanticLimit - 1]) >= 0)) {
                    continue;
                }
                $hits[] = $hit;
                usort($hits, $compare);
                if (count($hits) > $semanticLimit) {
                    array_pop($hits);
                }
            }
        }
        if ($manifest !== $this->manifest($index)) {
            throw new \RuntimeException('The index changed during ranking.');
        }
        if ($matches === []) {
            return array_slice($hits, 0, $limit);
        }
        $scores = self::fuseChannels(array_column($hits, 'citation_id'), $matches, $frequency, $eligible,
            $promote, $limit);
        $ranked = [];
        foreach (array_slice($scores, 0, $limit, true) as $citation => $score) {
            $ranked[] = ['citation_id' => $citation, 'score' => $score];
        }
        return $ranked;
    }

    /** Lite's qualified existing tokenizer. Match Python's four extra ASCII-case equivalents. */
    private static function lexicalTerms(string $text): array
    {
        preg_match_all('/[A-Za-zİıſK][A-Za-z0-9İıſK]+/u', $text, $found);
        $tokens = [];
        foreach ($found[0] as $word) {
            $tokens[strtolower(strtr($word, ['İ' => "i\u{0307}", 'K' => 'k']))] = true;
        }
        return array_diff_key($tokens, array_fill_keys(explode(' ', self::LEXICAL_STOP), true));
    }

    /** Lite's overlap and inverse-document-frequency channels, balanced RRF and candidate reserves. */
    private static function fuseChannels(array $semantic, array $matches, array $frequency, int $eligible,
        ?callable $promote = null, int $limit = self::RESEARCH_CANDIDATES): array
    {
        $weights = array_map(static fn (int $count): float => log1p($eligible / $count), $frequency);
        $overlap = $weighted = [];
        foreach ($matches as $citation => $packed) {
            $terms = unpack('n*', $packed);
            $overlap[$citation] = count($terms);
            $weighted[$citation] = 0.0;
            foreach ($terms as $id) {
                $weighted[$citation] += $weights[$id];
            }
        }
        $ordered = static function (array $scores): array {
            uksort($scores, static fn (string $a, string $b): int => ($scores[$b] <=> $scores[$a]) ?: strcmp($a, $b));
            return array_slice($scores, 0, self::RESEARCH_CANDIDATES, true);
        };
        $plain = array_keys($ordered($overlap));
        $rare = array_keys($ordered($weighted));
        $fused = [];
        $reserved = [];
        foreach ([[$plain, 0.5], [$rare, 0.5], [$semantic, 1.0]] as [$channel, $weight]) {
            foreach ($channel as $rank => $citation) {
                $fused[$citation] = ($fused[$citation] ?? 0.0) + $weight / (61 + $rank);
                if ($rank < 4) {
                    $reserved[$citation] = true;
                }
            }
        }
        $singleChannel = $reserved;
        uksort($fused, static fn (string $a, string $b): int => ($fused[$b] <=> $fused[$a]) ?: strcmp($a, $b));
        foreach ($fused as $citation => $score) {
            if (count($reserved) === self::RESEARCH_CANDIDATES) {
                break;
            }
            $reserved[$citation] = true;
        }
        $bounded = array_intersect_key($fused, $reserved);
        if ($promote === null) {
            return $bounded;
        }
        $result = [];
        foreach ($promote(array_keys(array_slice($bounded, 0, $limit, true)), array_keys($fused), $rare,
            array_keys($singleChannel)) as $key) {
            if (!isset($fused[$key]) || isset($result[$key]) || count($result) >= $limit) {
                throw new \RuntimeException('Article promotion exceeded the qualified candidate pool.');
            }
            $result[$key] = $fused[$key];
        }
        return $result;
    }

    /** Resolve precisely one source in the snapshot selected by the trusted caller. */
    public function reopen(string $index, array $scope, string $citation): ?array
    {
        if (preg_match('/\AR-[a-f0-9]{64}:p-[a-f0-9]{64}\z/D', $citation) !== 1) {
            return null;
        }
        $manifest = $this->manifest($index);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recheck the exact current evidence.
        $row = $this->db->get_row($this->db->prepare(
            'SELECT document_id,evidence FROM %i WHERE index_id=%s AND citation_id=%s',
            $this->passages(), $manifest['storage_id'] ?: $index, $citation
        ), ARRAY_A);
        if ($this->db->last_error !== '') {
            throw new \RuntimeException('Could not read evidence.');
        }
        if (!$row || !self::allows($scope, $row['document_id'], $citation)) {
            return null;
        }
        $passage = json_decode($row['evidence'], true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($passage) || !TextDocument::validPassage($passage) ||
            $passage['citation_id'] !== $citation || $passage['document_id'] !== $row['document_id']) {
            throw new \RuntimeException('Invalid stored evidence.');
        }
        return $passage;
    }

    public function manifest(string $index): array
    {
        if (!TextDocument::validId($index)) {
            throw new \InvalidArgumentException('Invalid index identity.');
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirm the snapshot exists.
        $manifest = $this->db->get_row($this->db->prepare(
            'SELECT model,profile,dimensions,passage_count,position_ceiling,storage_id FROM %i WHERE index_id=%s', $this->indexes(), $index
        ), ARRAY_A);
        if (!$manifest || $this->db->last_error !== '' || (int) $manifest['passage_count'] < 1 ||
            (int) $manifest['passage_count'] > self::MAX_PASSAGES ||
            (int) $manifest['position_ceiling'] > self::MAX_POSITION ||
            ($manifest['storage_id'] !== '' && !TextDocument::validId($manifest['storage_id'])) ||
            ((int) $manifest['position_ceiling'] !== 0 && (int) $manifest['position_ceiling'] < (int) $manifest['passage_count'])) {
            throw new \RuntimeException('Index unavailable.');
        }
        return $manifest;
    }

    private static function allows(array $scope, string $document, string $citation): bool
    {
        return isset($scope[$document]) && str_starts_with($citation, $scope[$document] . ':');
    }
}
