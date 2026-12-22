<?php

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

/** The account owns reservations, dispatch claims and usage. */
final class UsageLedger
{
    private const MARKER = '@aurora_basic_usage_transaction=%s';
    private bool $mysql = false;

    private string $control;
    private string $operations;
    private string $stages;
    private string $marker = '';
    private ?string $executionLock = null;

    public function __construct(private \wpdb $db)
    {
        $prefix = $db->prefix . 'aurora_basic_usage_';
        $this->control = $prefix . 'control';
        $this->operations = $prefix . 'operations';
        $this->stages = $prefix . 'stages';
    }

    public function install(): void
    {
        $collation = $this->db->get_charset_collate();
        dbDelta("CREATE TABLE {$this->control} (
            singleton tinyint unsigned NOT NULL,
            payload text NOT NULL,
            PRIMARY KEY  (singleton)
        ) ENGINE=InnoDB $collation;");
        dbDelta("CREATE TABLE {$this->operations} (
            id char(32) NOT NULL,
            kind varchar(8) NOT NULL,
            admission_day char(10) NOT NULL,
            open tinyint unsigned NOT NULL,
            slot tinyint unsigned NOT NULL,
            payload mediumtext NOT NULL,
            PRIMARY KEY  (id),
            KEY open_work (open),
            KEY day_slots (admission_day,slot)
        ) ENGINE=InnoDB $collation;");
        dbDelta("CREATE TABLE {$this->stages} (
            operation_id char(32) NOT NULL,
            ordinal smallint unsigned NOT NULL,
            status varchar(10) NOT NULL,
            settlement_month char(7) NOT NULL,
            cost bigint unsigned NOT NULL,
            tokens bigint unsigned NOT NULL,
            receipt char(64) NOT NULL,
            payload mediumtext NOT NULL,
            PRIMARY KEY  (operation_id,ordinal),
            UNIQUE KEY receipt (receipt),
            KEY period (settlement_month)
        ) ENGINE=InnoDB $collation;");
        Library::verifyTable($this->db, $this->control, ['singleton' => 'tinyint', 'payload' => 'text'],
            ['PRIMARY' => [true, 'singleton']]);
        Library::verifyTable($this->db, $this->operations, ['id' => 'char(32)', 'kind' => 'varchar(8)',
            'admission_day' => 'char(10)', 'open' => 'tinyint', 'slot' => 'tinyint', 'payload' => 'mediumtext'],
            ['PRIMARY' => [true, 'id'], 'open_work' => [false, 'open'], 'day_slots' => [false, 'admission_day', 'slot']]);
        Library::verifyTable($this->db, $this->stages, ['operation_id' => 'char(32)', 'ordinal' => 'smallint',
            'status' => 'varchar(10)', 'settlement_month' => 'char(7)', 'cost' => 'bigint', 'tokens' => 'bigint',
            'receipt' => 'char(64)', 'payload' => 'mediumtext'], ['PRIMARY' => [true, 'operation_id', 'ordinal'],
            'receipt' => [true, 'receipt'], 'period' => [false, 'settlement_month']]);
        $this->run('INSERT INTO %i (singleton,payload) VALUES (1,%s) ON DUPLICATE KEY UPDATE singleton=singleton',
            $this->control, FictionalMeter::json(['revision' => 1, 'research' => false, 'index' => false,
                'fault' => false, 'money' => 0, 'tokens' => 0, 'index_money' => 0, 'daily' => 0,
                'zone' => 'UTC', 'seen' => 0]));
    }

    private function run(string $query, mixed ...$args): int
    {
        $changed = $this->db->query($args === [] ? $query : $this->db->prepare($query, ...$args));
        if ($changed === false) {
            throw new \RuntimeException('The accounting database rejected a statement.');
        }
        return (int) $changed;
    }

    private function rows(string $query, mixed ...$args): array
    {
        $rows = $this->db->get_results($this->db->prepare($query, ...$args), ARRAY_A);
        if ($this->db->last_error !== '') {
            throw new \RuntimeException('Could not read accounting state.');
        }
        return $rows;
    }

    private function guard(): string
    {
        return ($this->mysql ? '@@autocommit=0' : '@@autocommit=1 AND @@in_transaction=1') . ' AND ' . self::MARKER;
    }

    /** Every mutating statement checks continuity even if wpdb reconnects and reissues it. */
    private function write(string $query, mixed ...$args): int
    {
        return $this->run($query . ' AND ' . $this->guard(), ...[...$args, $this->marker]);
    }

    /**
     * Serialize Basic's provider workers and recovery on the existing writer.
     * A lost database session can release this lock while PHP is still alive.
     * Durable stage claims and the final transport check still fence that worker.
     */
    public function withExecutionOwner(callable $work, bool $required = true): mixed
    {
        if ($this->executionLock !== null || !$this->standardConnection() || $this->transactionEngine() === null) {
            throw new \RuntimeException('Basic could not verify exclusive access to its library.');
        }
        $lock = $this->db->get_var($this->db->prepare(
            "SELECT SHA2(CONCAT(DATABASE(), ':', %s), 256)", $this->control
        ));
        if (!is_string($lock) || strlen($lock) !== 64) {
            throw new \RuntimeException('Basic could not verify its database identity.');
        }
        $acquired = $this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s,0)', $lock));
        if ($acquired === '0') {
            if (!$required) {
                return null;
            }
            throw new \RuntimeException('Basic is finishing another request. Wait a moment and try again.');
        }
        if ($acquired !== '1') {
            throw new \RuntimeException('Basic could not verify exclusive access to its library.');
        }
        $this->executionLock = $lock;
        try {
            return $work();
        } finally {
            $this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            $this->executionLock = null;
        }
    }

    public function verifyExecutionOwner(): void
    {
        if ($this->executionLock === null || $this->db->get_var($this->db->prepare(
            'SELECT IS_USED_LOCK(%s)=CONNECTION_ID()', $this->executionLock
        )) !== '1') {
            throw new \RuntimeException('Basic could not verify ownership of the current request.');
        }
    }

    private function standardConnection(): bool
    {
        return get_class($this->db) === \wpdb::class && !file_exists(WP_CONTENT_DIR . '/db.php');
    }

    private function transactionEngine(): ?string
    {
        $version = $this->db->db_server_info();
        if (stripos($version, 'MariaDB') !== false) {
            return 'mariadb';
        }
        return preg_match('/\A8\.4\.[0-9]+(?:[-+].*)?\z/D', $version) ? 'mysql' : null;
    }

    private function requireIdleConnection(): void
    {
        $engine = $this->transactionEngine();
        if ($engine === null) {
            throw new \RuntimeException('MySQL accounting requires MySQL 8.4 with autocommit enabled.');
        }
        $this->mysql = $engine === 'mysql';
        if (!$this->mysql) {
            if ($this->db->get_var('SELECT @@autocommit=1 AND @@in_transaction=0') !== '1') {
                throw new \RuntimeException('Accounting requires an idle connection with autocommit enabled.');
            }
            return;
        }
        if ($this->db->get_var('SELECT @@autocommit') !== '1') {
            throw new \RuntimeException('MySQL accounting requires MySQL 8.4 with autocommit enabled.');
        }
        // Without SESSION this applies to the next transaction and fails inside a caller transaction.
        $show = $this->db->suppress_errors(true);
        try {
            $this->run('SET TRANSACTION READ WRITE');
        } finally {
            $this->db->suppress_errors($show);
        }
    }

    private function transaction(callable $work, bool $administration = false): mixed
    {
        if ((!$administration && !MeteredExecution::enabled()) || !$this->standardConnection() || $this->marker !== '') {
            throw new \RuntimeException('Accounting requires the standard WordPress database connection.');
        }
        $this->requireIdleConnection();
        $this->marker = wp_generate_uuid4();
        $started = false;
        $committed = false;
        try {
            $this->run('SET @aurora_basic_usage_transaction=%s', $this->marker);
            if ($this->mysql) {
                // The server can apply this change even when wpdb reports failure.
                $started = true;
                $this->run('SET SESSION autocommit=0');
                $this->run('SAVEPOINT %i', $this->marker);
            } else {
                $this->run('START TRANSACTION');
                $started = true;
            }
            $row = $this->rows('SELECT payload FROM %i WHERE singleton=1 AND ' . $this->guard() . ' FOR UPDATE',
                $this->control, $this->marker)[0] ?? null;
            if ($row === null) {
                throw new \RuntimeException('Could not lock accounting authority.');
            }
            $result = $work(self::decode($row['payload']));
            if ($this->db->get_var($this->db->prepare('SELECT ' . $this->guard(), $this->marker)) !== '1') {
                throw new \RuntimeException('Accounting transaction continuity was lost before commit.');
            }
            if ($this->mysql) {
                // A full rollback can keep the session marker alive. It cannot keep this savepoint.
                $this->run('RELEASE SAVEPOINT %i', $this->marker);
            }
            $this->run('COMMIT AND NO CHAIN NO RELEASE');
            $committed = true;
            $guard = $this->mysql ? $this->guard() : '@@autocommit=1 AND @@in_transaction=0 AND ' . self::MARKER;
            if ($this->db->get_var($this->db->prepare('SELECT ' . $guard, $this->marker)) !== '1') {
                throw new \RuntimeException('Accounting commit acknowledgment is uncertain. Check the operation before continuing.');
            }
            return $result;
        } finally {
            try {
                if ($this->mysql && $started) {
                    $this->restoreMysqlSession($committed);
                } else {
                    if ($started && !$committed) {
                        $this->db->query('ROLLBACK AND NO CHAIN NO RELEASE');
                    }
                    $this->db->query('SET @aurora_basic_usage_transaction=NULL');
                }
            } finally {
                $this->marker = '';
            }
        }
    }

    private function restoreMysqlSession(bool $committed): void
    {
        try {
            if (!$committed) {
                // Re-enabling autocommit would commit any work left by a failed rollback.
                $this->run('ROLLBACK AND NO CHAIN NO RELEASE');
            }
            $this->run('SET SESSION autocommit=1, @aurora_basic_usage_transaction=NULL');
            if ($this->db->get_var('SELECT @@autocommit=1 AND @aurora_basic_usage_transaction IS NULL') !== '1') {
                throw new \RuntimeException('Could not verify the restored accounting session.');
            }
        } catch (\Throwable $error) {
            // Do not let subsequent WordPress writes use a session whose cleanup is uncertain.
            $this->db->flush();
            $this->db->close();
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the original exception as the cause. The UI escapes the fixed message.
            throw new \RuntimeException('Accounting database cleanup failed. Check durable state in a new request.', 0, $error);
        }
    }

    private static function decode(string $json): array
    {
        return json_decode($json, true, 32, JSON_THROW_ON_ERROR);
    }

    private function saveControl(array $control): void
    {
        $this->write('UPDATE %i SET payload=%s WHERE singleton=1', $this->control, FictionalMeter::json($control));
    }

    private static function administrator(): int
    {
        if (!Policy::administrator()) {
            throw new \RuntimeException('Accounting administration requires an administrator.');
        }
        return get_current_user_id();
    }

    public function configure(array $settings, bool $discloseOpenAI = false, ?int $reviewedRevision = null,
        ?string $reviewNonce = null): void
    {
        $actor = self::administrator();
        foreach (['money', 'tokens', 'daily'] as $key) {
            if (!is_int($settings[$key] ?? null) || $settings[$key] < 0 || $settings[$key] > 1_000_000_000) {
                throw new \InvalidArgumentException('Invalid accounting limit.');
            }
        }
        $shared = !array_key_exists('index_money', $settings);
        if (!is_bool($settings['research'] ?? null) || !is_bool($settings['index'] ?? null) ||
            (!$shared && (!is_int($settings['index_money']) || $settings['index_money'] < 0 ||
                $settings['index_money'] > $settings['money']))) {
            throw new \InvalidArgumentException('Invalid accounting authorization.');
        }
        $this->transaction(function (array $control) use ($settings, $actor, $discloseOpenAI, $reviewedRevision, $shared, $reviewNonce): void {
            self::requireSettingsReview($control, $reviewNonce);
            if ($reviewedRevision !== null) {
                self::requireReviewedRevision($control, $reviewedRevision);
            }
            if ($this->hasOpen() || ($control['fault'] && ($settings['research'] || $settings['index']))) {
                throw new \RuntimeException('Wait for current work to finish. Contact support if spending remains paused.');
            }
            $authority = null;
            $mode = $settings['mode'] ?? $control['mode'] ?? ResearchModes::DEFAULT;
            ResearchModes::passes($mode);
            if (!FictionalMeter::enabled() && ($settings['index'] || $settings['research'])) {
                if (!$discloseOpenAI) {
                    throw new \RuntimeException('Accept the OpenAI data transfer before authorizing spending.');
                }
                $authority = OpenAIProvider::authority($control['openai_configuration'] ?? null, $mode);
            }
            // A previously approved, smaller indexing ceiling survives even if the shared limit is lowered below it.
            $ceiling = $shared ? self::indexCeiling($control) : null;
            $indexMoney = $shared ? min($settings['money'], $ceiling ?? $settings['money']) : $settings['index_money'];
            $this->saveControl([
                'revision' => $control['revision'] + 1, 'research' => $settings['research'], 'index' => $settings['index'],
                'money' => $settings['money'], 'tokens' => $settings['tokens'], 'index_money' => $indexMoney,
                'daily' => $settings['daily'], 'zone' => $control['zone_frozen'] ?? wp_timezone_string(),
                'mode' => $mode,
                'zone_frozen' => $control['zone_frozen'] ?? wp_timezone_string(),
                'fault_review' => $control['fault_review'] ?? null, 'provider_authority' => $authority,
                'openai_configuration' => $control['openai_configuration'] ?? null,
                'fault' => $control['fault'], 'seen' => $control['seen'], 'actor' => $actor, 'authorized_utc' => gmdate('c'),
            ] + ($ceiling === null ? [] : ['index_ceiling' => $ceiling]));
        }, true);
    }

    public static function indexCeiling(array $control): ?int
    {
        return $control['index_ceiling'] ?? ($control['index_money'] < $control['money'] ? $control['index_money'] : null);
    }

    private static function requireReviewedRevision(array $control, int $revision): void
    {
        if ($control['revision'] !== $revision) {
            throw new \RuntimeException('The provider or spending settings changed. Open the current settings and review them again.');
        }
    }

    private static function settingsReviewAction(array $control): string
    {
        // The saved envelope changes on each replacement, including replacement of the key for the same project.
        $connection = hash('sha256', FictionalMeter::json($control['openai_configuration'] ?? null));
        return installation_review_action('aurora_reference_basic_provider:' . $control['revision'] . ':' . $connection);
    }

    private static function requireSettingsReview(array $control, ?string $nonce): void
    {
        if ($nonce !== null && !wp_verify_nonce($nonce, self::settingsReviewAction($control))) {
            throw new \RuntimeException('The provider or spending settings changed. Open the current settings and review them again.');
        }
    }

    public function changeOpenAIConfiguration(?array $configuration, int $revision, bool $drained = false,
        ?string $reviewNonce = null): void
    {
        $actor = self::administrator();
        $this->transaction(function (array $control) use ($actor, $configuration, $revision, $drained, $reviewNonce): void {
            self::requireSettingsReview($control, $reviewNonce);
            self::requireReviewedRevision($control, $revision);
            $this->requirePaused($control);
            if ((isset($control['openai_configuration']) || isset($control['provider_authority'])) && !$drained && $this->executionLock === null) {
                throw new \RuntimeException('Confirm that all relevant requests and workers have actually stopped.');
            }
            if ($this->rows('SELECT ordinal FROM %i WHERE status=%s LIMIT 1', $this->stages, 'dispatched') !== []) {
                throw new \RuntimeException('Wait for Basic to finish checking outstanding requests before changing the connection.');
            }
            $control['openai_configuration'] = $configuration;
            $control['provider_authority'] = null;
            $this->stop($control, $actor);
        }, true);
    }

    public function openAIConfiguration(): ?array
    {
        return $this->readControl()['openai_configuration'] ?? null;
    }

    /** Exercise the same database entry and continuity checks with no usage writes. */
    public function checkHosting(): void
    {
        self::administrator();
        $tables = $this->rows('SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (%s,%s,%s)', $this->control, $this->operations, $this->stages);
        if (count($tables) !== 3 || array_column($tables, 'ENGINE') !== array_fill(0, 3, 'InnoDB')) {
            throw new \RuntimeException('Accounting requires InnoDB tables.');
        }
        $this->transaction(static function (): void {}, true);
    }

    public function pause(?string $reviewNonce = null): void
    {
        $actor = self::administrator();
        $this->transaction(function (array $control) use ($actor, $reviewNonce): void {
            self::requireSettingsReview($control, $reviewNonce);
            $this->stop($control, $actor);
        }, true);
    }

    private function stop(array $control, int $actor): void
    {
        $control['research'] = $control['index'] = false;
        $control['revision']++;
        $control['actor'] = $actor;
        $control['authorized_utc'] = gmdate('c');
        $this->saveControl($control);
    }

    private function hasOpen(): bool
    {
        return $this->rows('SELECT id FROM %i WHERE open=1 LIMIT 1', $this->operations) !== [];
    }

    /** Use the frozen accounting time zone. Persist a high-water mark on admission, claim and settlement. */
    private function period(array $control, bool $settling = false): string
    {
        $now = time();
        if (!$settling && $now < $control['seen']) {
            throw new \RuntimeException('The accounting clock moved backwards.');
        }
        $now = max($now, $control['seen']);
        $control['seen'] = $now;
        $this->saveControl($control);
        return self::day($control, $now);
    }

    private static function day(array $control, int $now): string
    {
        return (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone($control['zone']))->format('Y-m-d');
    }

    public function reviewedIndexAuthority(): array
    {
        $control = $this->readControl();
        return [$control['revision'], self::day($control, time())];
    }

    private function readControl(): array
    {
        $row = $this->rows('SELECT payload FROM %i WHERE singleton=1', $this->control)[0] ?? null;
        if ($row === null) {
            throw new \RuntimeException('Accounting authority is unavailable.');
        }
        return self::decode($row['payload']);
    }

    private function authorize(array $control, string $kind): void
    {
        if ($control['fault'] || !$control[$kind] || $control['money'] === 0 || $control['tokens'] === 0) {
            throw new \RuntimeException('The account is paused or unfunded.');
        }
        $authority = OpenAIProvider::selected()
            ? OpenAIProvider::authority($control['openai_configuration'] ?? null, $control['mode'] ?? ResearchModes::DEFAULT)
            : null;
        if (($control['provider_authority'] ?? null) !== $authority) {
            throw new \RuntimeException('Provider authority changed. Pause and explicitly authorize this configuration.');
        }
    }

    public function researchApproved(): bool
    {
        $control = $this->readControl();
        return $control['research'] && !$control['fault'];
    }

    public function researchMode(): string
    {
        return $this->readControl()['mode'] ?? ResearchModes::DEFAULT;
    }

    private static function limits(string $task): array
    {
        return match ($task) {
            'embedding' => [OpenAIProvider::EMBEDDING_INPUT, 0, OpenAIProvider::EMBEDDING_RATES, OpenAIProvider::EMBEDDING_MODEL],
            'answer' => [OpenAIProvider::ANSWER_INPUT, OpenAIProvider::ANSWER_OUTPUT, OpenAIProvider::ANSWER_RATES, OpenAIProvider::ANSWER_MODEL],
            'protection', 'refinement' => [LunaSelection::INPUT, LunaSelection::OUTPUT, LunaSelection::RATES, LunaSelection::MODEL],
            default => throw new \InvalidArgumentException('Invalid stage type.'),
        };
    }

    /** No implicit retry, including when a client supplies an existing operation ID. */
    public function reserve(string $id, string $kind, int $actor, string $binding, array $plan, array $bounds, int $generation, ?array $indexAuthority = null): void
    {
        if (!TextDocument::validId($id) || !in_array($kind, ['research', 'index'], true) || !$actor ||
            !array_is_list($bounds) || $bounds === [] || count($bounds) > WpIndex::MAX_PASSAGES) {
            throw new \InvalidArgumentException('Invalid accounting operation.');
        }
        $this->transaction(function (array $control) use ($id, $kind, $actor, $binding, $plan, $bounds, $generation, $indexAuthority): void {
            if ($this->executionLock !== null) {
                $this->verifyExecutionOwner();
            }
            if ($kind === 'research' && (!$control['research'] || $control['fault'])) {
                throw new ResearchRefusal('paused', 'Research is currently paused.');
            }
            $this->authorize($control, $kind);
            $this->requireGeneration($generation);
            if ($this->operation($id) !== null || $this->hasOpen()) {
                throw new \RuntimeException('An existing accounting operation must finish before new work can be admitted.');
            }
            $day = $this->period($control);
            if ($kind === 'index' && $indexAuthority !== [$control['revision'], $day]) {
                throw new \RuntimeException('Index spending authority changed. Cancel and review the build again.');
            }
            $month = substr($day, 0, 7);
            $provider = $control['provider_authority'] ?? null;
            $paid = $provider !== null;
            // Keep fictional totals out of the live budget. Switching OpenAI projects does not reset site limits.
            $totals = $this->monthlyTotals($month, $paid);
            $caps = [];
            $mode = $control['mode'] ?? ResearchModes::DEFAULT;
            $typed = isset($bounds[0][3]);
            if ($paid && $kind === 'research' && $mode !== ResearchModes::DEFAULT && !$typed) {
                throw new \RuntimeException('The approved semantic schedule must be used.');
            }
            if ($typed && (!$paid || ($kind === 'research'
                ? array_column($bounds, 3) !== ['embedding', ...ResearchModes::passes($mode), 'answer']
                : array_column($bounds, 3) !== array_fill(0, count($bounds), 'embedding')))) {
                throw new \RuntimeException('The stage schedule does not match the authorized mode.');
            }
            foreach ($bounds as $bound) {
                if (!is_array($bound) || !array_is_list($bound) || count($bound) !== ($typed ? 4 : 3) ||
                    !is_int($bound[0]) || !is_int($bound[1]) ||
                    ($bound[2] !== null && (!is_string($bound[2]) || !preg_match('/\A[a-f0-9]{64}\z/D', $bound[2])))) {
                    throw new \InvalidArgumentException('Invalid stage bounds.');
                }
                [$input, $output, $digest] = $bound;
                $answer = $output !== 0;
                [$maxInput, $maxOutput, $rates, $model] = self::limits($bound[3] ?? ($answer ? 'answer' : 'embedding'));
                if ($paid && ($input < 1 || $input > $maxInput || $output !== $maxOutput ||
                    ($answer && $kind !== 'research') || ($kind === 'research' && !$answer && $input > Research::QUESTION_BYTES))) {
                    throw new \RuntimeException('Invalid OpenAI reservation bounds.');
                }
                $rates = $paid ? $rates : FictionalMeter::RATES;
                $caps[] = [FictionalMeter::cost($input, $output, $rates), $input + $output, $rates, $model];
            }
            if ((int) $totals['money'] + array_sum(array_column($caps, 0)) > $control['money'] ||
                (int) $totals['tokens'] + array_sum(array_column($caps, 1)) > $control['tokens'] ||
                ($kind === 'index' && (int) $totals['index_money'] + array_sum(array_column($caps, 0)) > $control['index_money'])) {
                if ($kind === 'research') throw new ResearchRefusal('budget', 'This question exceeds the remaining monthly research allowance.');
                throw new \RuntimeException('The operation exceeds the authorized budget.');
            }
            if ($kind === 'research' && $control['daily'] > 0 && $this->dailyQuestions($day, $paid) >= $control['daily']) {
                throw new ResearchRefusal('daily', 'The daily question limit has been reached.');
            }
            $payload = FictionalMeter::json(['actor' => $actor, 'binding' => $binding, 'plan' => $plan,
                'revision' => $control['revision'], 'project' => $provider['project'] ?? FictionalMeter::PROJECT,
                'session' => $kind === 'research' ? hash('sha256', research_session()) : null]);
            if ($this->write('INSERT INTO %i (id,kind,admission_day,open,slot,payload)
                SELECT %s,%s,%s,1,%d,%s FROM DUAL WHERE 1=1',
                $this->operations, $id, $kind, $day, (int) ($kind === 'research'), $payload) !== 1) {
                throw new \RuntimeException('Could not reserve the operation.');
            }
            foreach ($bounds as $ordinal => [$input, $output, $digest]) {
                [$cost, $tokens, $rates, $model] = $caps[$ordinal];
                $stage = ['input' => $input, 'output' => $output, 'digest' => $digest, 'rates' => $rates];
                if ($typed) {
                    $stage += ['task' => $bounds[$ordinal][3], 'model' => $model];
                }
                if ($this->write('INSERT INTO %i (operation_id,ordinal,status,settlement_month,cost,tokens,receipt,payload)
                    SELECT %s,%d,%s,%s,%d,%d,%s,%s FROM DUAL WHERE 1=1',
                    $this->stages, $id, $ordinal, 'reserved', '', $cost, $tokens, hash('sha256', "reserved:$id:$ordinal"),
                    FictionalMeter::json($stage)) !== 1) {
                    throw new \RuntimeException('Could not reserve a stage.');
                }
            }
        });
    }

    private function requireGeneration(int $generation): void
    {
        $row = $this->rows('SELECT generation FROM %i WHERE singleton=1 AND ' . $this->guard() . ' FOR UPDATE',
            Library::selector($this->db), $this->marker)[0] ?? null;
        if ((int) ($row['generation'] ?? 0) !== $generation) {
            throw new \RuntimeException('The reviewed library changed.');
        }
    }

    public function operation(string $id): ?array
    {
        $row = $this->rows('SELECT id,kind,admission_day,open,slot,payload FROM %i WHERE id=%s', $this->operations, $id)[0] ?? null;
        return $row === null ? null : $row + self::decode($row['payload']);
    }

    public function stage(string $id, int $ordinal): ?array
    {
        $row = $this->rows('SELECT ordinal,status,settlement_month,cost,tokens,receipt,payload FROM %i
            WHERE operation_id=%s AND ordinal=%d', $this->stages, $id, $ordinal)[0] ?? null;
        return $row === null ? null : $row + self::decode($row['payload']);
    }

    public function nextStage(string $id): ?int
    {
        $row = $this->rows('SELECT ordinal FROM %i WHERE operation_id=%s AND status=%s ORDER BY ordinal LIMIT 1',
            $this->stages, $id, 'reserved')[0] ?? null;
        return $row === null ? null : (int) $row['ordinal'];
    }

    public function claim(string $id, int $ordinal, int $actor, string $binding, string $body, int $generation,
        ?string $task = null, ?string $sourceBinding = null, bool $deferDispatch = false): string
    {
        $owner = wp_generate_uuid4();
        $claimed = $this->transaction(function (array $control) use ($id, $ordinal, $actor, $binding, $body, $generation,
            $owner, $task, $sourceBinding, $deferDispatch): string {
            if ($this->executionLock !== null) {
                $this->verifyExecutionOwner();
            }
            $this->requireGeneration($generation);
            $op = $this->operation($id);
            $stage = $this->stage($id, $ordinal);
            if ($op === null || !(int) $op['open'] || $op['binding'] !== $binding || $op['actor'] !== $actor ||
                $op['revision'] !== $control['revision'] || $op['project'] !== ($control['provider_authority']['project'] ?? FictionalMeter::PROJECT) ||
                ($stage['task'] ?? null) !== $task ||
                $stage === null || $stage['status'] !== 'reserved' || strlen($body) > ($op['project'] === FictionalMeter::PROJECT ? $stage['input'] : OpenAIProvider::ANSWER_BYTES) ||
                ($op['project'] !== FictionalMeter::PROJECT && $stage['output'] === 0 && $stage['digest'] === null) ||
                ($stage['digest'] !== null && !hash_equals($stage['digest'], hash('sha256', $body)))) {
                throw new \RuntimeException('The stage cannot be dispatched under this authorization.');
            }
            $this->authorize($control, $op['kind']);
            $day = $this->period($control);
            if ($op['admission_day'] !== $day || ($ordinal !== 0 &&
                (($prior = $this->stage($id, $ordinal - 1)) === null ||
                    !(($prior['status'] === 'settled' && isset($prior['result'])) ||
                      ($prior['status'] === 'released' && ($prior['skipped'] ?? false) === true))))) {
                throw new \RuntimeException('The accounting period or prior stage prevents dispatch.');
            }
            $payload = self::decode($stage['payload']);
            $payload['digest'] = hash('sha256', $body);
            $payload['owner'] = $owner;
            $payload['input_used'] = strlen($body);
            if ($task !== null) {
                $request = OpenAIProvider::decode($body);
                if (($request->model ?? null) !== $stage['model'] || ($stage['output'] > 0 &&
                    (($request->max_output_tokens ?? null) !== $stage['output'] ||
                        !is_string($sourceBinding) || !preg_match('/\A[a-f0-9]{64}\z/D', $sourceBinding))) ||
                    (in_array($task, ['protection', 'refinement'], true) &&
                        !LunaSelection::matchesRequest($task, $request, $payload['digest']))) {
                    throw new \RuntimeException('The request does not match the authorized model or stage binding.');
                }
                $payload['source_binding'] = $sourceBinding;
            }
            if ($op['kind'] === 'index' && $op['project'] !== FictionalMeter::PROJECT) {
                $request = OpenAIProvider::decode($body);
                $tokenized = ($op['plan'][$ordinal][0][3] ?? null) === true;
                if ($tokenized !== is_array($request->input[0] ?? null)) {
                    throw new \RuntimeException('The reserved embedding input format changed.');
                }
                if ($tokenized) {
                    $count = OpenAIProvider::preparedEmbeddingCount($request->input);
                    if (($request->model ?? null) !== OpenAIProvider::EMBEDDING_MODEL ||
                        $count !== $stage['input'] || $stage['output'] !== 0) {
                        throw new \RuntimeException('The prepared embedding token count differs from the reservation.');
                    }
                    $payload['counted_input'] = $count;
                }
            }
            $status = $deferDispatch || ($task !== null && $stage['output'] > 0) ? 'counting' : 'dispatched';
            if ($this->write('UPDATE %i SET status=%s,payload=%s WHERE operation_id=%s AND ordinal=%d AND status=%s',
                $this->stages, $status, FictionalMeter::json($payload), $id, $ordinal, 'reserved') !== 1) {
                throw new \RuntimeException('The stage claim was refused.');
            }
            return $status;
        });
        $stage = $this->stage($id, $ordinal);
        if (($stage['status'] ?? null) !== $claimed || ($stage['owner'] ?? null) !== $owner) {
            throw new \RuntimeException('Could not verify committed dispatch ownership.');
        }
        return $owner;
    }

    public function verifyClaim(string $id, int $ordinal, string $owner, bool $counting = false): void
    {
        $op = $this->operation($id);
        $stage = $this->stage($id, $ordinal);
        $control = $this->readControl();
        $now = time();
        if ($op === null || ($stage['status'] ?? null) !== ($counting ? 'counting' : 'dispatched') || ($stage['owner'] ?? null) !== $owner ||
            $control['revision'] !== $op['revision'] || $now < $control['seen'] ||
            self::day($control, $now) !== $op['admission_day']) {
            throw new \RuntimeException('Dispatch authority changed before transport.');
        }
        $this->authorize($control, $op['kind']);
    }

    public function dispatchCounted(string $id, int $ordinal, string $owner, int $generation): void
    {
        $this->transaction(function () use ($id, $ordinal, $owner, $generation): void {
            $this->requireGeneration($generation);
            $this->verifyClaim($id, $ordinal, $owner, true);
            $stage = $this->stage($id, $ordinal);
            if (($stage['output'] > 0 && !isset($stage['counted_input'])) || $this->write(
                'UPDATE %i SET status=%s WHERE operation_id=%s AND ordinal=%d AND status=%s',
                $this->stages, 'dispatched', $id, $ordinal, 'counting') !== 1) {
                throw new \RuntimeException('Generation requires a verified counted request.');
            }
        });
        $this->verifyClaim($id, $ordinal, $owner);
    }

    /** The dispatch owner can prove transport never started, even if recovery ran in the meantime. */
    public function releaseUnsentRequest(string $id, int $ordinal, string $owner, string $digest): void
    {
        $this->transaction(function () use ($id, $ordinal, $owner, $digest): void {
            $stage = $this->stage($id, $ordinal);
            $operation = $this->operation($id);
            $paidIndexEmbedding = ($operation['kind'] ?? null) === 'index' &&
                $operation['project'] !== FictionalMeter::PROJECT && ($stage['output'] ?? null) === 0;
            if (!in_array($stage['status'] ?? null, ['counting', 'dispatched', 'estimated', 'released'], true) ||
                ($stage['owner'] ?? null) !== $owner || (!isset($stage['task']) && !$paidIndexEmbedding) ||
                $stage['digest'] !== $digest ||
                isset($stage['observed_receipt'])) {
                throw new \RuntimeException('This worker cannot release the request reservation.');
            }
            if ($stage['status'] === 'released') {
                return; // Recovery already released the pre-transport claim.
            }
            if ($this->write('UPDATE %i SET status=%s,cost=0,tokens=0 WHERE operation_id=%s AND ordinal=%d AND status=%s',
                $this->stages, 'released', $id, $ordinal, $stage['status']) !== 1) {
                throw new \RuntimeException('Could not release the unsent request.');
            }
            $this->closeIfDone($id);
        }, true);
    }

    public function skipDiagnostic(string $id, int $ordinal, string $binding, int $generation): void
    {
        $this->transaction(function (array $control) use ($id, $ordinal, $binding, $generation): void {
            $this->requireGeneration($generation);
            $op = $this->operation($id);
            $stage = $this->stage($id, $ordinal);
            $this->authorize($control, 'research');
            if ($op === null || $op['binding'] !== $binding || $op['revision'] !== $control['revision'] ||
                $op['actor'] !== research_account() || $stage === null || $stage['status'] !== 'reserved' ||
                !in_array($stage['task'] ?? null, ['protection', 'refinement'], true)) {
                throw new \RuntimeException('This unused diagnostic stage cannot be released.');
            }
            $payload = self::decode($stage['payload']) + ['skipped' => true];
            if ($this->write('UPDATE %i SET status=%s,cost=0,tokens=0,payload=%s WHERE operation_id=%s AND ordinal=%d AND status=%s',
                $this->stages, 'released', FictionalMeter::json($payload), $id, $ordinal, 'reserved') !== 1) {
                throw new \RuntimeException('The diagnostic release was refused.');
            }
        });
    }

    private static function validReceipt(mixed $id, string $project, bool $answer): bool
    {
        return $project === FictionalMeter::PROJECT
            ? is_string($id) && preg_match('/\A[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\z/D', $id) === 1
            : OpenAIProvider::validReceipt($id, $answer);
    }

    private function meter(array $receipt, array $stage, string $project): array
    {
        $id = $receipt['receipt'] ?? null;
        if (!self::validReceipt($id, $project, $stage['output'] !== 0) ||
            (isset($stage['observed_receipt']) && $id !== $stage['observed_receipt']) ||
            !is_int($receipt['input'] ?? null) || !is_int($receipt['output'] ?? null) ||
            ($project !== FictionalMeter::PROJECT && ($receipt['input'] < 1 ||
                $receipt['input'] > ($stage['output'] === 0 ? 300_000 : 272_000) ||
                ($stage['output'] === 0 && $receipt['output'] !== 0)))) {
            throw new \RuntimeException('A valid receipt and meter consistent with the stage are required.');
        }
        return [FictionalMeter::cost($receipt['input'], $receipt['output'], $stage['rates']),
            $receipt['input'] + $receipt['output'], hash('sha256', $project . ':' . $id)];
    }

    /** Keep a known identity even if the provider did not return usable metering. */
    public function noteReceipt(string $id, int $ordinal, string $owner, string $receipt): void
    {
        $this->transaction(function () use ($id, $ordinal, $owner, $receipt): void {
            $stage = $this->stage($id, $ordinal);
            $op = $this->operation($id);
            if ($op === null || !in_array($stage['status'] ?? null, ['dispatched', 'estimated'], true) || $stage['owner'] !== $owner ||
                isset($stage['observed_receipt']) || !self::validReceipt($receipt, $op['project'], $stage['output'] !== 0)) {
                throw new \RuntimeException('This worker cannot record the observed receipt.');
            }
            $payload = self::decode($stage['payload']) + ['observed_receipt' => $receipt];
            if ($this->write('UPDATE %i SET payload=%s WHERE operation_id=%s AND ordinal=%d AND status=%s',
                $this->stages, FictionalMeter::json($payload), $id, $ordinal, $stage['status']) !== 1) {
                throw new \RuntimeException('Could not record the observed receipt.');
            }
        }, true);
    }

    /** Bind the qualified count to the already claimed generation body. */
    public function noteCount(string $id, int $ordinal, string $owner, string $digest, int $count): void
    {
        $this->transaction(function () use ($id, $ordinal, $owner, $digest, $count): void {
            $stage = $this->stage($id, $ordinal);
            $op = $this->operation($id);
            if ($op === null || $op['project'] === FictionalMeter::PROJECT ||
                ($stage['status'] ?? null) !== (isset($stage['task']) ? 'counting' : 'dispatched') || $stage['owner'] !== $owner ||
                $stage['output'] === 0 || $stage['digest'] !== $digest ||
                isset($stage['counted_input']) || $count < 1 || $count > $stage['input']) {
                throw new \RuntimeException('This worker cannot record the input count.');
            }
            $payload = self::decode($stage['payload']) + ['counted_input' => $count];
            if ($this->write('UPDATE %i SET payload=%s WHERE operation_id=%s AND ordinal=%d AND status=%s',
                $this->stages, FictionalMeter::json($payload), $id, $ordinal, $stage['status']) !== 1) {
                throw new \RuntimeException('Could not record the input count.');
            }
        });
        $stage = $this->stage($id, $ordinal);
        if (($stage['status'] ?? null) !== (isset($stage['task']) ? 'counting' : 'dispatched') || $stage['owner'] !== $owner ||
            $stage['digest'] !== $digest || ($stage['counted_input'] ?? null) !== $count) {
            throw new \RuntimeException('Could not verify the recorded input count.');
        }
    }

    private static function meterFault(array $receipt, array $stage, string $project): bool
    {
        return ($project === FictionalMeter::PROJECT ? $receipt['input'] !== $stage['input_used'] :
            ($receipt['input'] > $stage['input'] || (isset($stage['counted_input']) && $receipt['input'] !== $stage['counted_input']))) ||
            $receipt['output'] > $stage['output'];
    }

    /** A durable claim can report usage even after spending or its provider connection was cleared. */
    public function settle(string $id, int $ordinal, string $owner, array $receipt, mixed $result): bool
    {
        return $this->transaction(function (array $control) use ($id, $ordinal, $owner, $receipt, $result): bool {
            $stage = $this->stage($id, $ordinal);
            $operation = $this->operation($id);
            if ($operation === null || $stage === null || !in_array($stage['status'], ['dispatched', 'estimated'], true) || ($stage['owner'] ?? null) !== $owner) {
                throw new \RuntimeException('This worker cannot settle the stage.');
            }
            $late = $stage['status'] === 'estimated';
            $project = $operation['project'];
            [$cost, $tokens, $key] = $this->meter($receipt, $stage, $project);
            $fault = self::meterFault($receipt, $stage, $project);
            $payload = self::decode($stage['payload']) + ['meter' => array_intersect_key($receipt,
                ['receipt' => true, 'input' => true, 'output' => true]), 'result' => $fault || $late ? null : $result];
            $month = $late ? $stage['settlement_month'] : substr($this->period($control, true), 0, 7);
            $this->finalizeStage($id, $ordinal, $stage['status'], $month, $cost, $tokens, $key, $payload);
            if ($fault) {
                $control['seen'] = max(time(), $control['seen']);
                $control['fault'] = true;
                $this->stop($control, 0);
            }
            $this->closeIfDone($id);
            return !$fault && !$late;
        }, true);
    }

    private function finalizeStage(string $id, int $ordinal, string $status, string $month, int $cost, int $tokens,
        string $receipt, array $payload): void
    {
        if ($this->write('UPDATE %i SET status=%s,settlement_month=%s,cost=%d,tokens=%d,receipt=%s,payload=%s
            WHERE operation_id=%s AND ordinal=%d AND status=%s', $this->stages, 'settled', $month, $cost, $tokens,
            $receipt, FictionalMeter::json($payload), $id, $ordinal, $status) !== 1) {
            throw new \RuntimeException('Stage settlement was refused.');
        }
    }

    public function release(string $id): void
    {
        $this->transaction(function (array $control) use ($id): void {
            $this->releaseReserved($id);
        });
    }

    /** Cancel only unused stages for a build detached by permanent deletion. */
    public function releaseDeletedBuild(string $id, int $generation): void
    {
        self::administrator();
        $this->transaction(function () use ($id, $generation): void {
            $this->requireGeneration($generation);
            $this->releaseReserved($id);
        }, true);
    }

    /** Remove one archived copy of a revision's indexing inputs and vectors without altering its meter. */
    public function eraseRevisionCache(?string $revision, int $generation): bool
    {
        self::administrator();
        return $this->transaction(function () use ($revision, $generation): bool {
            $this->requireGeneration($generation);
            $op = $this->rows('SELECT id,open,payload FROM %i WHERE kind=%s AND
                JSON_SEARCH(payload,%s,%s,NULL,%s) IS NOT NULL ORDER BY id LIMIT 1',
                $this->operations, 'index', 'one', $revision ?? 'R-%', '$.plan[*][*][1]')[0] ?? null;
            if ($op === null) {
                return false;
            }
            if ((int) $op['open'] !== 0) {
                throw new \RuntimeException('Waiting for the current indexing request to finish.');
            }
            $data = self::decode($op['payload']);
            foreach ($data['plan'] as $ordinal => &$batch) {
                $remove = [];
                foreach ($batch as $position => $input) {
                    if (is_string($input[1] ?? null) && ($revision === null || $input[1] === $revision)) {
                        $batch[$position] = null;
                        $remove[] = $position;
                    }
                }
                if ($remove === []) {
                    continue;
                }
                $stage = $this->stage($op['id'], $ordinal);
                $stageData = self::decode($stage['payload']);
                if (is_array($stageData['result'] ?? null)) {
                    foreach ($remove as $position) {
                        if (array_key_exists($position, $stageData['result'])) {
                            $stageData['result'][$position] = null;
                        }
                    }
                    $this->write('UPDATE %i SET payload=%s WHERE operation_id=%s AND ordinal=%d',
                        $this->stages, FictionalMeter::json($stageData), $op['id'], $ordinal);
                }
            }
            unset($batch);
            $this->write('UPDATE %i SET payload=%s WHERE id=%s', $this->operations, FictionalMeter::json($data), $op['id']);
            return true;
        }, true);
    }

    /** Use the same guarded transaction as accounting to publish staged index rows and the selector together. */
    public function publishIndex(int $generation, callable $publish): void
    {
        $this->transaction(function () use ($generation, $publish): void {
            $this->requireGeneration($generation);
            $publish($this->write(...));
        }, true);
    }

    public function supportsIndexPublication(): bool
    {
        return $this->standardConnection() && $this->transactionEngine() !== null;
    }

    private function releaseReserved(string $id): void
    {
        $this->write('UPDATE %i SET status=%s,cost=0,tokens=0 WHERE operation_id=%s AND status IN (%s,%s)',
            $this->stages, 'released', $id, 'reserved', 'counting');
        $this->closeIfDone($id);
    }

    private function closeIfDone(string $id): void
    {
        if ($this->rows('SELECT ordinal FROM %i WHERE operation_id=%s AND status IN (%s,%s,%s,%s) LIMIT 1',
            $this->stages, $id, 'dispatched', 'reserved', 'held', 'counting') === []) {
            $charged = $this->rows('SELECT ordinal FROM %i WHERE operation_id=%s AND status IN (%s,%s) AND tokens>0 LIMIT 1',
                $this->stages, $id, 'settled', 'estimated') !== [];
            $this->write('UPDATE %i SET open=0,slot=slot*%d WHERE id=%s AND (open=1 OR slot=1)',
                $this->operations, (int) $charged, $id);
        }
    }

    /** Recover one interrupted operation. Keep an idle, still-authorized index plan available to continue. */
    public function recoverInterrupted(?string $failedIndex = null): void
    {
        $this->verifyExecutionOwner();
        if (!$this->hasOpen()) {
            return;
        }
        $this->transaction(function (array $control) use ($failedIndex): void {
            $this->verifyExecutionOwner();
            $row = $this->rows('SELECT id FROM %i WHERE open=1 LIMIT 1', $this->operations)[0] ?? null;
            if ($row === null) {
                return;
            }
            $id = $row['id'];
            $op = $this->operation($id);
            $pendingIndex = (new Library($this->db))->state()['pending']['id'] ?? null;
            $ambiguous = $this->rows('SELECT ordinal FROM %i WHERE operation_id=%s AND status IN (%s,%s,%s)',
                $this->stages, $id, 'dispatched', 'held', 'counting');
            if ($op['kind'] === 'index' && $id === $pendingIndex && $id !== $failedIndex && $ambiguous === [] &&
                !$this->indexInterrupted($id) && $op['revision'] === $control['revision'] &&
                $control['index'] && $op['admission_day'] === self::day($control, time())) {
                return;
            }
            // A dispatch without a receipt remains chargeable at its full reservation.
            // Retain its owner and receipt placeholder for exact, in-place late settlement.
            if ($ambiguous !== []) {
                $month = substr($this->period($control, true), 0, 7);
                $this->write('UPDATE %i SET status=%s,settlement_month=%s WHERE operation_id=%s AND status IN (%s,%s)',
                    $this->stages, 'estimated', $month, $id, 'dispatched', 'held');
            }
            $this->releaseReserved($id);
        }, true);
    }

    public function indexInterrupted(string $id): bool
    {
        return $this->rows('SELECT ordinal FROM %i WHERE operation_id=%s AND
            (status IN (%s,%s) OR (status=%s AND JSON_EXTRACT(payload,%s) IS NULL)
             OR (status=%s AND COALESCE(JSON_TYPE(JSON_EXTRACT(payload,%s)),%s)=%s)) LIMIT 1',
            $this->stages, $id, 'estimated', 'held', 'released', '$.skipped', 'settled', '$.result', 'NULL', 'NULL') !== [];
    }

    /** Clear connection and approvals while preserving the money and receipt evidence needed after reset. */
    public function resetSettings(int $generation): void
    {
        self::administrator();
        $this->transaction(function (array $control) use ($generation): void {
            $this->verifyExecutionOwner();
            $this->requireGeneration($generation);
            if ($this->hasOpen()) {
                throw new \RuntimeException('Basic is still checking outstanding usage.');
            }
            $this->write('UPDATE %i SET payload=JSON_REMOVE(payload,%s,%s,%s,%s,%s) WHERE 1=1',
                $this->operations, '$.plan', '$.binding', '$.actor', '$.session', '$.revision');
            $this->write('UPDATE %i SET payload=JSON_REMOVE(payload,%s,%s) WHERE 1=1',
                $this->stages, '$.result', '$.source_binding');
            $this->saveControl([
                'revision' => $control['revision'] + 1, 'research' => false, 'index' => false,
                'money' => 0, 'tokens' => 0, 'index_money' => 0, 'daily' => 0, 'fault' => $control['fault'],
                'seen' => $control['seen'], 'zone' => $control['zone'],
            ] + (isset($control['zone_frozen']) ? ['zone_frozen' => $control['zone_frozen']] : []));
        }, true);
    }

    public function hasUnresolvedUsage(): bool
    {
        return $this->rows('SELECT s.ordinal FROM %i s INNER JOIN %i o ON s.operation_id=o.id
            WHERE JSON_UNQUOTE(JSON_EXTRACT(o.payload,%s))<>%s
            AND (s.status IN (%s,%s,%s) OR JSON_UNQUOTE(JSON_EXTRACT(s.payload,%s))=%s) LIMIT 1',
            $this->stages, $this->operations, '$.project', FictionalMeter::PROJECT,
            'dispatched', 'held', 'estimated', '$.decision.kind', 'estimated') !== [];
    }

    public function accountingTables(): array
    {
        return [$this->operations, $this->stages, $this->control];
    }

    public function recover(string $id, string $reference): void
    {
        $actor = self::administrator();
        self::validReference($reference);
        $this->transaction(function (array $control) use ($id, $reference, $actor): void {
            $this->requirePaused($control);
            $op = $this->operation($id);
            if ($op === null || !(int) $op['open']) {
                throw new \RuntimeException('No open operation to recover.');
            }
            $stages = $this->rows('SELECT ordinal,status,payload FROM %i WHERE operation_id=%s AND status IN (%s,%s,%s)',
                $this->stages, $id, 'dispatched', 'reserved', 'counting');
            $audit = ['actor' => $actor, 'utc' => gmdate('c'), 'reference' => $reference];
            foreach ($stages as $row) {
                $payload = self::decode($row['payload']) + ['recovery' => $audit];
                $status = $row['status'] === 'dispatched' ? 'held' : $row['status'];
                $this->write('UPDATE %i SET status=%s,payload=%s WHERE operation_id=%s AND ordinal=%d AND status=%s',
                    $this->stages, $status, FictionalMeter::json($payload), $id, (int) $row['ordinal'], $row['status']);
            }
            $this->releaseReserved($id);
        }, true);
    }

    public function decide(string $id, int $ordinal, string $decision, string $reference, ?array $meter): void
    {
        $actor = self::administrator();
        self::validReference($reference);
        if (!in_array($decision, ['confirmed', 'estimated', 'no-charge'], true) || ($meter !== null) !== ($decision === 'confirmed')) {
            throw new \InvalidArgumentException('Invalid recovery decision.');
        }
        $this->transaction(function (array $control) use ($id, $ordinal, $decision, $reference, $meter, $actor): void {
            $this->requirePaused($control);
            $stage = $this->stage($id, $ordinal);
            $estimated = $stage !== null && ($stage['status'] === 'estimated' ||
                ($stage['status'] === 'settled' && ($stage['decision']['kind'] ?? null) === 'estimated'));
            if ($stage === null || ($stage['status'] !== 'held' && !($estimated && $decision === 'confirmed'))) {
                throw new \RuntimeException('This stage has no unresolved usage for the selected decision.');
            }
            $project = $this->operation($id)['project'];
            [$cost, $tokens, $receipt] = match ($decision) {
                'confirmed' => $this->meter($meter, $stage, $project),
                'estimated' => [(int) $stage['cost'], (int) $stage['tokens'], $stage['receipt']],
                'no-charge' => [0, 0, $stage['receipt']],
            };
            if ($meter !== null && ($tokens === 0 || ($stage['output'] === 0 && $meter['output'] !== 0))) {
                throw new \InvalidArgumentException('Confirmed usage requires measured tokens consistent with the stage type.');
            }
            $payload = self::decode($stage['payload']);
            $payload['decision'] = [
                'kind' => $decision, 'actor' => $actor, 'utc' => gmdate('c'), 'reference' => $reference,
                'meter' => $meter, 'prior_fault' => $control['fault'],
            ];
            $this->finalizeStage($id, $ordinal, $stage['status'], $estimated ? $stage['settlement_month'] :
                substr($this->period($control, true), 0, 7), $cost, $tokens, $receipt, $payload);
            if ($meter !== null && self::meterFault($meter, $stage, $project)) {
                $control['seen'] = max(time(), $control['seen']);
                $control['fault'] = true;
                $this->stop($control, $actor);
            }
            $this->closeIfDone($id);
        }, true);
    }

    public function acknowledgeFault(string $reference, int $reviewedRevision): void
    {
        $actor = self::administrator();
        self::validReference($reference);
        $this->transaction(function (array $control) use ($actor, $reference, $reviewedRevision): void {
            if ($control['revision'] !== $reviewedRevision) {
                throw new \RuntimeException('The metering state changed. Open Usage and review the current fault.');
            }
            $this->requirePaused($control);
            if (!$control['fault'] || $this->hasOpen()) {
                throw new \RuntimeException('Resolve open work before acknowledging a metering fault.');
            }
            $control['fault'] = false;
            $control['fault_review'] = ['actor' => $actor, 'utc' => gmdate('c'), 'reference' => $reference];
            $this->stop($control, $actor);
        }, true);
    }

    private function requirePaused(array $control): void
    {
        if ($control['research'] || $control['index']) {
            throw new \RuntimeException('Pause spending before recovery.');
        }
    }

    private static function validReference(string $reference): void
    {
        if (!preg_match('/\A[^\p{C}]{1,200}\z/u', $reference) || !preg_match('/\S/u', $reference)) {
            throw new \InvalidArgumentException('Supply a short private audit reference.');
        }
    }

    public function monthlyOpenAIUsage(): array
    {
        self::administrator();
        $control = $this->readControl();
        $day = self::day($control, max(time(), $control['seen']));
        $month = substr($day, 0, 7);
        return ['questions' => $this->dailyQuestions($day, true), 'month' => $month, 'zone' => $control['zone'], 'totals' => $this->monthlyTotals($month, true)];
    }

    private function dailyQuestions(string $day, bool $paid): int
    {
        return (int) $this->rows(
            'SELECT COUNT(*) AS used FROM %i WHERE admission_day=%s AND slot=1
             AND (JSON_UNQUOTE(JSON_EXTRACT(payload,%s)) <> %s) = %d',
            $this->operations, $day, '$.project', FictionalMeter::PROJECT, (int) $paid
        )[0]['used'];
    }

    private function monthlyTotals(string $month, bool $paid): array
    {
        return $this->rows('SELECT COALESCE(SUM(s.cost),0) AS money, COALESCE(SUM(s.tokens),0) AS tokens,
            COALESCE(SUM(CASE WHEN o.kind=%s THEN s.cost ELSE 0 END),0) AS index_money,
            COALESCE(SUM(CASE WHEN s.status=\'settled\' AND
                COALESCE(JSON_UNQUOTE(JSON_EXTRACT(s.payload,\'$.decision.kind\')),\'\')<>\'estimated\' THEN s.cost ELSE 0 END),0) AS confirmed,
            COALESCE(SUM(CASE WHEN s.status=\'estimated\' OR
                JSON_UNQUOTE(JSON_EXTRACT(s.payload,\'$.decision.kind\'))=\'estimated\' THEN s.cost ELSE 0 END),0) AS estimated
            FROM %i s INNER JOIN %i o ON s.operation_id=o.id WHERE s.settlement_month=%s
            AND (JSON_UNQUOTE(JSON_EXTRACT(o.payload,%s)) <> %s) = %d',
            'index', $this->stages, $this->operations, $month, '$.project', FictionalMeter::PROJECT, (int) $paid)[0];
    }

    /** Status includes no stored source text or provider products. */
    public function status(?string $id = null, bool $researchReader = false, bool $includeSettingsReview = false): array
    {
        if ($id === null) {
            self::administrator();
            $authority = $this->readControl();
            $project = $authority['openai_configuration']['project'] ?? null;
            $review = $includeSettingsReview ? ['settings_review' => self::settingsReviewAction($authority)] : [];
            unset($authority['openai_configuration'], $authority['provider_authority']['revision']);
            return ['authority' => $authority, 'configured_project' => $project,
                'open' => $this->rows('SELECT id,kind,admission_day FROM %i WHERE open=1', $this->operations)] + $review;
        }
        $op = $this->operation($id);
        if ($op === null || ($researchReader && ($op['kind'] !== 'research' || ($op['actor'] ?? null) !== research_account() ||
            !hash_equals($op['session'] ?? '', hash('sha256', research_session())))) ||
            (!$researchReader && !Policy::administrator())) {
            throw new \RuntimeException('The operation is unavailable.');
        }
        $rows = $this->rows('SELECT ordinal,status,settlement_month,cost,tokens,payload FROM %i WHERE operation_id=%s ORDER BY ordinal',
            $this->stages, $id);
        foreach ($rows as &$row) {
            if (!$researchReader) {
                $row += array_intersect_key(self::decode($row['payload']), ['recovery' => true, 'decision' => true,
                    'meter' => true, 'observed_receipt' => true, 'counted_input' => true, 'task' => true, 'model' => true, 'skipped' => true]);
            }
            unset($row['payload']);
        }
        unset($row);
        $status = ['id' => $id, 'kind' => $op['kind'], 'open' => (bool) $op['open'], 'stages' => $rows];
        return $researchReader ? $status : $status + ['project' => $op['project'], 'actor' => $op['actor'] ?? null];
    }
}

function usage_ledger(): UsageLedger
{
    global $wpdb;
    return new UsageLedger($wpdb);
}
