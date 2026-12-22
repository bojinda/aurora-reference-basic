<?php

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

/** Binds local research and approved index work to accounting stages. */
final class MeteredExecution
{
    private const BATCH = OpenAIProvider::EMBEDDING_ITEMS;
    private const HTTP_TIMEOUT_MS = 25_000;
    private const DISPATCH_WINDOW_NS = 80_000_000_000;

    private bool $openAI;
    private int $startedAt;

    public static function enabled(): bool
    {
        return FictionalMeter::enabled() || OpenAIProvider::selected();
    }

    public static function profile(): array
    {
        return OpenAIProvider::selected() ? OpenAIProvider::PROFILE : OfflineProvider::PROFILE;
    }

    public function __construct(private UsageLedger $ledger)
    {
        $this->openAI = OpenAIProvider::selected();
        $this->startedAt = hrtime(true);
    }

    public function ask(string $id, string $question, array $state, array $scope, callable $authorized): array
    {
        $profile = self::profile();
        $actor = research_account();
        $mode = $this->openAI ? $this->ledger->researchMode() : ResearchModes::DEFAULT;
        $passes = ResearchModes::passes($mode);
        $binding = hash('sha256', FictionalMeter::json([
            $actor, research_session(), $question, $state['active'], $scope, $profile, $mode,
        ]));
        $generation = $state['generation'];
        $body = $this->embedding([$question]);
        $authorized();
        if (isset($state['damaged']) || library()->index->compatible($state['active'], $profile) === null) {
            throw new \RuntimeException('Publish a compatible index before using this research configuration.');
        }
        $research = new Research(library(), $state);
        $limit = $this->openAI ? Research::OPENAI_EVIDENCE_LIMIT : 6;
        if ($this->openAI && ($direct = $research->direct($state['active'], $scope, $question, $limit)) !== null) {
            $authorized();
            return $direct + ['direct' => true, 'research_mode' => $mode];
        }
        $bounds = [[$this->openAI ? strlen($question) : strlen($body), 0, hash('sha256', $body)]];
        if ($this->openAI) {
            $bounds[0][] = 'embedding';
            foreach ($passes as $task) {
                $bounds[] = [LunaSelection::INPUT, LunaSelection::OUTPUT, null, $task];
            }
            $bounds[] = [OpenAIProvider::ANSWER_INPUT, OpenAIProvider::ANSWER_OUTPUT, null, 'answer'];
        } else {
            $bounds[] = [FictionalMeter::ANSWER_BYTES, FictionalMeter::ANSWER_OUTPUT, null];
        }
        $answer = $this->ledger->withExecutionOwner(function () use (
            $state, $id, $actor, $binding, $bounds, $generation, $body, $authorized,
            $passes, $research, $scope, $question, $limit, $profile, $mode
        ): array {
            $this->ledger->recoverInterrupted();
            library()->verifyResearchIndex($state, $profile);
            $authorized();
            $this->ledger->reserve($id, 'research', $actor, $binding, [], $bounds, $generation);
            try {
                $vectors = $this->execute($id, 0, $actor, $binding, $body, $generation, 'embedding', $authorized, false, $this->openAI);
                $query = array_values(unpack('g*', base64_decode($vectors[0], true)));
                $maxBytes = $this->openAI ? OpenAIProvider::ANSWER_BYTES : FictionalMeter::ANSWER_BYTES;
                $ordinals = array_flip($passes);
                $done = [];
                $skipBefore = function (int $ordinal) use ($id, $passes, $binding, $generation, &$done): void {
                    for ($offset = 0; $offset < $ordinal - 1; ++$offset) {
                        $task = $passes[$offset];
                        if (!isset($done[$task])) {
                            $this->ledger->skipDiagnostic($id, $offset + 1, $binding, $generation);
                            $done[$task] = true;
                        }
                    }
                };
                $diagnostics = function (string $task, string $wire, array $sources, array $aliases) use (
                    $id, $actor, $binding, $generation, $state, $scope, $authorized, $research, $ordinals, $skipBefore, &$done
                ): string {
                    $ordinal = $ordinals[$task] + 1;
                    $verify = static function () use ($authorized, $state, $research, $scope, $sources): void {
                        $authorized();
                        $research->verifyEvidence($sources + ['index_id' => $state['active']], $scope);
                    };
                    $skipBefore($ordinal);
                    $reply = $this->execute($id, $ordinal, $actor, $binding, $wire, $generation, $task, $verify, false, true,
                        self::sourceBinding($binding, $task, $wire, $sources, $aliases));
                    $done[$task] = true;
                    return $reply;
                };
                if ($this->openAI) {
                    $prepared = $research->prepare($state['active'], $scope, $profile, $query, $question, $limit, 0.14, $diagnostics, $passes);
                    $answerBody = $prepared['evidence'] === [] ? '' : OpenAIProvider::answer($prepared);
                } else {
                    do {
                        $prepared = $research->prepare($state['active'], $scope, $profile, $query,
                            $question, $limit--, 0.14);
                        $answerBody = FictionalMeter::answer($prepared);
                    } while (strlen($answerBody) > $maxBytes && $limit > 0);
                }
                if ($prepared['evidence'] === [] || strlen($answerBody) > $maxBytes) {
                    $prepared['evidence'] = [];
                    $reply = '{"status":"insufficient_evidence","claims":[]}';
                } else {
                    $beforeAnswer = static function () use ($authorized, $prepared, $scope): void {
                        $authorized();
                        (new Research(library()))->verifyEvidence($prepared, $scope);
                    };
                    $ordinal = count($passes) + 1;
                    $skipBefore($ordinal);
                    $reply = $this->execute($id, $ordinal, $actor, $binding, $answerBody, $generation, 'answer', $beforeAnswer,
                        false, $this->openAI, self::sourceBinding($binding, 'answer', $answerBody, $prepared, []));
                }
                $authorized();
                return (new Research(library()))->finish($prepared, $reply, $state['active'], $scope) +
                    ['research_mode' => $this->openAI ? $mode : 'local'];
            } finally {
                $this->ledger->recoverInterrupted();
            }
        }, false);
        if ($answer === null) throw new ResearchRefusal('busy', 'The assistant is busy. Try again in a moment.', 503);
        return $answer;
    }

    private static function sourceBinding(string $binding, string $task, string $wire, array $sources, array $aliases): string
    {
        return hash('sha256', FictionalMeter::json([LunaSelection::CONTRACT, $binding, $task, hash('sha256', $wire),
            $aliases, $sources['evidence'], $sources['heading_paths'] ?? []]));
    }

    private function execute(string $id, int $ordinal, int $actor, string $binding, string $body, int $generation,
        string $kind, callable $authorized, bool $storeVectors = false, bool $typed = false, ?string $sourceBinding = null): mixed
    {
        $authorized();
        if ($this->openAI) {
            $this->requireDispatchTime();
        }
        $owner = $this->ledger->claim($id, $ordinal, $actor, $binding, $body, $generation, $typed ? $kind : null, $sourceBinding, $this->openAI);
        $generative = $kind !== 'embedding';
        if ($this->openAI) {
            $session = $storeVectors ? wp_get_session_token() : research_session();
            $beforeSend = function (bool $counting) use ($id, $ordinal, $owner, $actor, $session, $generation, $storeVectors): void {
                if (!Policy::permitsCurrent($actor, $session, $storeVectors) ||
                    library()->state()['generation'] !== $generation) {
                    throw new \RuntimeException('Access or the library changed before the request was sent.');
                }
                $this->ledger->verifyClaim($id, $ordinal, $owner, $counting);
                $this->ledger->verifyExecutionOwner();
            };
            if ($generative) {
                $authorized();
                [$reply] = $this->postOpenAI('/responses/input_tokens', OpenAIProvider::countBody($body), 4096,
                    static fn () => $beforeSend(true));
                $count = OpenAIProvider::readCount($reply);
                $this->ledger->noteCount($id, $ordinal, $owner, hash('sha256', $body), $count);
            }
            $authorized();
            $beforeSend(true);
            $this->requireDispatchTime();
            $unsent = true;
            $markUnsent = static function () use (&$unsent): void { $unsent = true; };
            try {
                $this->ledger->dispatchCounted($id, $ordinal, $owner, $generation);
                $unsent = false;
                [$reply, $header] = $this->postOpenAI($generative ? '/responses' : '/embeddings', $body, 1_000_000,
                    static fn () => $beforeSend(false), $markUnsent);
            } finally {
                if ($unsent) {
                    $this->ledger->releaseUnsentRequest($id, $ordinal, $owner, hash('sha256', $body));
                }
            }
            $receipt = OpenAIProvider::readResult($kind, $body, $reply, $header);
            if (isset($receipt['receipt'])) {
                $this->ledger->noteReceipt($id, $ordinal, $owner, $receipt['receipt']);
            }
        } else {
            $authorized();
            $this->ledger->verifyClaim($id, $ordinal, $owner);
            $receipt = FictionalMeter::send($kind, $body);
        }
        if (!isset($receipt['input'], $receipt['output'])) {
            throw new \RuntimeException('OpenAI did not confirm the outcome.');
        }
        $result = $receipt['result'];
        if ($result === null) {
            $this->ledger->settle($id, $ordinal, $owner, $receipt, null);
            throw new \RuntimeException('Provider usage was recorded but the result is unavailable.');
        }
        if (!$generative) {
            try {
                if (!is_array($result) || !array_is_list($result) ||
                    count($result) !== count(json_decode($body, true, 8, JSON_THROW_ON_ERROR)['input'])) {
                    throw new \RuntimeException('Unexpected vector count.');
                }
                foreach ($result as $packed) {
                    Vector::validateStored($packed, self::profile()['dimensions']);
                }
            } catch (\RuntimeException|\TypeError $error) {
                $this->ledger->settle($id, $ordinal, $owner, $receipt, null);
                throw $error;
            }
        }
        // A research predecessor needs a success marker. Answers and questions do not enter the ledger.
        if (!$this->ledger->settle($id, $ordinal, $owner, $receipt, $storeVectors ? $result : true)) {
            throw new \RuntimeException('Measured usage differed from the accounting contract.');
        }
        return $result;
    }

    private function requireDispatchTime(): int
    {
        $remaining = intdiv(self::DISPATCH_WINDOW_NS - (hrtime(true) - $this->startedAt), 1_000_000);
        if ($remaining < 1) {
            throw new \RuntimeException('The research dispatch window has closed.');
        }
        return $remaining;
    }

    /** Keep every provider transfer inside the claimed execution path. */
    private function postOpenAI(string $path, string $body, int $max, callable $beforeSend, ?callable $markUnsent = null): array
    {
        $checkDispatch = function (?callable $unsent) use ($beforeSend): int {
            try {
                $beforeSend();
                return $this->requireDispatchTime();
            } catch (\RuntimeException|\JsonException $error) {
                if ($unsent !== null) {
                    $unsent();
                }
                throw $error;
            }
        };
        $checkDispatch($markUnsent);
        try {
            $credentials = OpenAIProvider::headers();
        } catch (\RuntimeException|\JsonException $error) {
            if ($markUnsent !== null) {
                $markUnsent();
            }
            throw $error;
        }
        $handle = null;
        $receipt = null;
        $configureCurl = function ($curl) use (&$handle, $checkDispatch, $markUnsent): void {
            // This hook runs before curl_exec. Only the first call can prove no earlier send.
            $unsent = $handle === null ? $markUnsent : null;
            $remaining = $checkDispatch($unsent);
            $handle = $curl;
            // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- Configure the existing WordPress Requests handle inside its transport hook.
            if (!curl_setopt_array($curl, [
                CURLOPT_TIMEOUT_MS => min(self::HTTP_TIMEOUT_MS, $remaining),
                CURLOPT_CONNECTTIMEOUT_MS => min(5_000, $remaining),
                CURLOPT_HTTP_CONTENT_DECODING => false,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_FRESH_CONNECT => true,
                CURLOPT_FORBID_REUSE => true,
                CURLOPT_PROXY => '',
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_SSL_VERIFYPEER => true,
            ])) {
                if ($unsent !== null) {
                    $unsent();
                }
                throw new \WpOrg\Requests\Exception('OpenAI transport is unavailable.', 'aurora_basic.transport');
            }
        };
        // Requests otherwise repeats curl_exec for certain write and content encoding errors.
        $noRetry = static function () use (&$handle): void {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_errno -- Inspect the existing WordPress Requests handle to prevent an ambiguous retry.
            if ($handle !== null && curl_errno($handle) !== 0) {
                throw new \WpOrg\Requests\Exception('OpenAI transport outcome is unconfirmed.', 'aurora_basic.transport');
            }
        };
        // Inspect the original header block before Requests removes transfer encoding or decompresses.
        $checkWire = static function (string $wire) use (&$receipt, $max): void {
            $parts = explode("\r\n\r\n", $wire, 2);
            $head = \WP_Http::processHeaders($parts[0]);
            $receipt = $head['headers']['x-request-id'] ?? null;
            if (($head['response']['code'] ?? null) !== 200 || !isset($parts[1]) ||
                !OpenAIProvider::validEnvelope($head['headers'], $parts[1], $max)) {
                throw new \WpOrg\Requests\Exception('OpenAI response framing is unconfirmed.', 'aurora_basic.response');
            }
        };
        $useCurl = static function ($url, $headers, $data, $type, array &$options)
            use ($body, $credentials, $configureCurl, $noRetry, $checkWire): void {
            if ($data !== $body || ($options['useragent'] ?? null) !== 'Aurora-Reference-Basic' ||
                ($headers['OpenAI-Project'] ?? null) !== $credentials['OpenAI-Project'] ||
                ($headers['Authorization'] ?? null) !== $credentials['Authorization']) {
                return;
            }
            if (!\WpOrg\Requests\Transport\Curl::test([\WpOrg\Requests\Capability::SSL => true]) ||
                empty($options['verify'])) {
                throw new \WpOrg\Requests\Exception('OpenAI requires WordPress cURL with TLS.', 'aurora_basic.transport');
            }
            $options['transport'] = \WpOrg\Requests\Transport\Curl::class;
            $options['follow_redirects'] = false;
            $options['verifyname'] = true;
            $options['hooks']->register('curl.before_send', $configureCurl, PHP_INT_MAX);
            $options['hooks']->register('curl.after_send', $noRetry);
            $options['hooks']->register('requests.before_parse', $checkWire);
        };
        add_action('requests-requests.before_request', $useCurl, PHP_INT_MAX, 5);
        try {
            $response = wp_safe_remote_post('https://api.openai.com/v1' . $path, [
                'headers' => $credentials + ['Content-Type' => 'application/json',
                    'Accept' => 'application/json', 'Accept-Encoding' => 'identity', 'Connection' => 'close'],
                'user-agent' => 'Aurora-Reference-Basic',
                'body' => $body, 'timeout' => self::HTTP_TIMEOUT_MS / 1000,
                'redirection' => 0, 'sslverify' => true, 'limit_response_size' => $max + 1, 'compress' => false,
            ]);
        } finally {
            remove_action('requests-requests.before_request', $useCurl, PHP_INT_MAX);
        }
        if (is_wp_error($response)) {
            return [null, $receipt];
        }
        $receipt = wp_remote_retrieve_header($response, 'x-request-id');
        $raw = wp_remote_retrieve_body($response);
        if (wp_remote_retrieve_response_code($response) !== 200 ||
            !OpenAIProvider::validEnvelope(wp_remote_retrieve_headers($response), $raw, $max)) {
            return [null, $receipt];
        }
        try {
            return [OpenAIProvider::decode($raw), $receipt];
        } catch (\JsonException|\UnexpectedValueException $error) {
            return [null, $receipt];
        }
    }

    private function embedding(array $inputs): string
    {
        return $this->openAI ? OpenAIProvider::embedding($inputs) : FictionalMeter::embedding($inputs);
    }

    /** Plan ordered unique missing inputs. Store references and request digests, with no document text. */
    public function planIndex(Library $library, array $state, array $pending, ?array $active): array
    {
        $references = $inputs = $batches = $bounds = $seen = [];
        $units = 0;
        $tokenBatch = false;
        $flush = function () use (&$references, &$inputs, &$batches, &$bounds, &$units, &$tokenBatch): void {
            if ($inputs !== []) {
                $body = $tokenBatch ? OpenAIProvider::preparedEmbedding($inputs) : $this->embedding($inputs);
                $bounds[] = [$this->openAI ? $units : strlen($body), 0, hash('sha256', $body)];
                $batches[] = $references;
                $inputs = $references = [];
                $units = 0;
            }
        };
        foreach (Library::indexWork($state, $pending) as $document) {
            $row = $library->revision($document['revision']);
            if ($row === null) {
                throw new \RuntimeException('An approved original is unavailable.');
            }
            $tokenized = $this->openAI && $row['kind'] === 'pdf';
            foreach ($library->passages($row, 0, (int) $row['passages']) as $ordinal => $passage) {
                $digest = $passage['excerpt_sha256'];
                if (isset($seen[$digest])) {
                    continue;
                }
                $seen[$digest] = true;
                if ($library->index->reusable($pending['id'], $active, $passage, $pending['profile']) !== null) {
                    continue;
                }
                $input = $tokenized ? EmbeddingTokenizer::encode($passage['excerpt']) : $passage['excerpt'];
                $length = $tokenized ? count($input) : strlen($input);
                if ($this->openAI && $length > OpenAIProvider::EMBEDDING_INPUT) {
                    throw new \RuntimeException('A reviewed embedding input exceeds the authorized limit.');
                }
                if ($inputs !== [] && ($tokenBatch !== $tokenized ||
                    ($this->openAI && $units + $length > OpenAIProvider::EMBEDDING_INPUT))) {
                    $flush();
                }
                $tokenBatch = $tokenized;
                $units += $length;
                $reference = [$digest, $row['revision'], $ordinal];
                if ($tokenized) {
                    $reference[] = true;
                }
                $references[] = $reference;
                $inputs[] = $input;
                if (count($inputs) === self::BATCH) {
                    $flush();
                }
            }
        }
        $flush();
        if ($this->openAI && array_sum(array_column($bounds, 0)) > 1_000_000) {
            throw new \RuntimeException('The reviewed build exceeds the OpenAI embedding work limit.');
        }
        if ($bounds !== []) {
            $this->ledger->reserve($pending['id'], 'index', $pending['metered_actor'],
                self::indexBinding($state, $pending), $batches, $bounds, $state['generation'], $pending['metered_authority']);
        }
        return $batches;
    }

    /**
     * Execute at most one stage per advance. Return the settled input map when all stages are ready.
     * A null result asks the caller to yield without moving its publication cursor.
     */
    public function advanceIndex(Library $library, array $state, array $pending, ?array $active): ?array
    {
        if (!self::enabled() || !Policy::administrator() || get_current_user_id() !== $pending['metered_actor']) {
            throw new \RuntimeException('The approving administrator must continue the metered build.');
        }
        return $this->ledger->withExecutionOwner(function () use ($library, $state, $pending, $active): ?array {
            $id = $pending['id'];
            if ($library->state()['generation'] !== $state['generation']) {
                throw new \RuntimeException('Documents changed. Refresh to see the saved index progress.');
            }
            $this->ledger->recoverInterrupted();
            if ($this->ledger->indexInterrupted($id)) {
                throw new \RuntimeException('Indexing stopped before all results were saved. Cancel this build and review it before starting a new one.');
            }
            try {
                return $this->advanceOwnedIndex($library, $state, $pending, $active);
            } catch (\Throwable $error) {
                $this->ledger->recoverInterrupted($id);
                if ($this->ledger->indexInterrupted($id)) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The fixed message is rendered by the caller. This throwable is only the previous exception.
                    throw new \RuntimeException('Indexing stopped before all results were saved. Refresh Documents to continue safely.', 0, $error);
                }
                throw $error;
            }
        });
    }

    private function advanceOwnedIndex(Library $library, array $state, array $pending, ?array $active): ?array
    {
        $id = $pending['id'];
        $op = $this->ledger->operation($id);
        if ($op === null) {
            if ($pending['written'] > 0 || $this->planIndex($library, $state, $pending, $active) === []) {
                return [];
            }
            $op = $this->ledger->operation($id);
        }
        $binding = self::indexBinding($state, $pending);
        if (($op['binding'] ?? null) !== $binding) {
            throw new \RuntimeException('The index reservation no longer matches this publication plan.');
        }
        if ((int) $op['open']) {
            $ordinal = $this->ledger->nextStage($id);
            if ($ordinal === null) {
                throw new \RuntimeException('Indexing stopped before all results were saved. Refresh Documents to see what you can do next.');
            }
            $body = $this->indexBody($op['plan'][$ordinal]);
            $token = wp_get_session_token();
            $check = function () use ($library, $state, $op, $ordinal, $body, $token): void {
                $authorized = $this->openAI ? Policy::permitsCurrent($op['actor'], $token, true)
                    : Policy::administrator() && get_current_user_id() === $op['actor'];
                if (!$authorized ||
                    $library->state()['generation'] !== $state['generation'] ||
                    $body !== $this->indexBody($op['plan'][$ordinal])) {
                    throw new \RuntimeException('The reviewed index inputs changed.');
                }
            };
            $this->execute($id, $ordinal, $op['actor'], $binding, $body, $state['generation'], 'embedding', $check, true);
            return null;
        }
        $map = [];
        foreach ($op['plan'] as $ordinal => $batch) {
            foreach ($batch as $position => [$digest]) {
                $map[$digest] = [$ordinal, $position];
            }
        }
        return $map;
    }

    private static function indexBinding(array $state, array $pending): string
    {
        $plan = [$state['active'], $pending['id'], $pending['documents'],
            $pending['profile'], $pending['preparation'], $pending['approval'], $pending['metered_actor'], $pending['metered_authority']];
        if (isset($pending['reuse_index'])) {
            $plan[] = $pending['reuse_index'];
        }
        return hash('sha256', FictionalMeter::json($plan));
    }

    private function indexBody(array $batch): string
    {
        $library = library();
        $inputs = $revisions = [];
        $tokenized = ($batch[0][3] ?? null) === true;
        foreach ($batch as $position => $reference) {
            [$digest, $revision, $ordinal] = $reference;
            if (($reference[3] ?? null) !== ($tokenized ? true : null)) {
                throw new \RuntimeException('The reviewed embedding batch mixes input formats.');
            }
            $revisions[$revision][$ordinal] = [$position, $digest];
        }
        foreach ($revisions as $revision => $ordinals) {
            $row = $library->revision($revision);
            if ($row === null || ($tokenized && (!$this->openAI || $row['kind'] !== 'pdf'))) {
                throw new \RuntimeException('An approved original is unavailable.');
            }
            foreach ($library->passagesAt($row, array_keys($ordinals)) as $ordinal => $passage) {
                [$position, $digest] = $ordinals[$ordinal];
                if (!hash_equals($digest, $passage['excerpt_sha256'])) {
                    throw new \RuntimeException('A reviewed embedding input changed.');
                }
                $inputs[$position] = $tokenized ? EmbeddingTokenizer::encode($passage['excerpt']) : $passage['excerpt'];
            }
        }
        if (count($inputs) !== count($batch)) {
            throw new \RuntimeException('The reviewed embedding input inventory changed.');
        }
        ksort($inputs, SORT_NUMERIC);
        return $tokenized ? OpenAIProvider::preparedEmbedding($inputs) : $this->embedding($inputs);
    }

    public function indexVector(string $id, array $location, array &$cache): string
    {
        [$ordinal, $position] = $location;
        $cache[$ordinal] ??= $this->ledger->stage($id, $ordinal);
        $stage = $cache[$ordinal];
        if (($stage['status'] ?? null) !== 'settled' || !is_string($stage['result'][$position] ?? null)) {
            throw new \RuntimeException('A reviewed embedding lacks a settled embedding result. Cancel and review again.');
        }
        return $stage['result'][$position];
    }
}
