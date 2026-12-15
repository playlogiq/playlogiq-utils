<?php

declare(strict_types=1);

namespace PlaylogiqUtils\Integrity;

use Illuminate\Support\Facades\Log;
use PlaylogiqUtils\Integrity\Models\AppIntegrityCheckInstance;
use PlaylogiqUtils\Support\BuildInfo;
use RuntimeException;
use Throwable;

/**
 * Every integrity run's per-file expected and actual hashes, one object per instance row in
 * the write-once run report store. The row keeps the verdict; this keeps the evidence behind
 * it, where the database account cannot rewrite it.
 *
 * One object per row, keyed by the check, the row id, and the instance id: the row id keeps
 * the key unique and the row is all a reader needs to find it.
 */
class IntegrityRunStore
{
    public const DIRECTORY = 'integrity_runs';

    /** The config section of the run report store, a bucket of its own. */
    public const CONFIG_SECTION = 'integrity.run_report_store';

    public const EXTENSION = '.json';

    /** Separates the row id from the instance id in a record's file name. */
    public const KEY_SEPARATOR = '-';

    /** Format of a record's verified_at, always written in UTC. */
    public const VERIFIED_AT_FORMAT = 'Y-m-d\TH:i:s\Z';

    /** The details key that says why a run's results are not in the store. */
    public const RESULTS_NOT_STORED = 'results_not_stored';

    /** The log message for a run whose record did not reach the store. */
    public const LOG_RESULTS_NOT_STORED = '[integrity] integrity_run_results_not_stored';

    /** A record's trigger when the run's trigger cannot be named. */
    public const UNKNOWN_TRIGGER = 'unknown';

    /** RESULTS_NOT_STORED when there is no store to write to, as on dev and staging. */
    public const NOT_CONFIGURED = 'The integrity store is not configured, so the per-file results of this run were not stored.';

    /**
     * Compact, because a record lists every covered file. Invalid UTF-8 is substituted so
     * a file dropped in with a non-UTF-8 name cannot stop the record from being written.
     */
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    /** @var ImmutableObjectStore */
    private $store;

    public function __construct(ImmutableObjectStore $store)
    {
        $this->store = $store;
    }

    public static function fromConfig(): self
    {
        // Apps that have not added the run report section yet keep writing to the shared store.
        $section = config(self::CONFIG_SECTION) === null ? ImmutableObjectStore::CONFIG_SECTION : self::CONFIG_SECTION;

        return new self(ImmutableObjectStore::fromConfig($section));
    }

    public function isConfigured(): bool
    {
        return $this->store->isConfigured();
    }

    /** integrity_runs/<checkId>/<instanceRowId>-<instanceId>.json, relative to the store prefix. */
    public static function keyFor(int $checkId, int $instanceRowId, string $instanceId): string
    {
        // A hostname can hold any character, and a / would make a folder of the key.
        $instanceId = preg_replace('/[^A-Za-z0-9._-]/', '_', $instanceId);

        return self::DIRECTORY . '/' . $checkId . '/' . $instanceRowId . self::KEY_SEPARATOR . $instanceId . self::EXTENSION;
    }

    /**
     * Writes a record built by record() and returns its full key.
     *
     * @param array<string, mixed> $record
     */
    public function put(array $record): string
    {
        if (!isset($record['check_id'], $record['instance_row_id'], $record['instance_id'])) {
            throw new RuntimeException('An integrity run record needs check_id, instance_row_id, and instance_id.');
        }

        $bytes = self::canonicalJson($record);

        return $this->store->put(
            self::keyFor((int) $record['check_id'], (int) $record['instance_row_id'], (string) $record['instance_id']),
            $bytes,
            ['document-sha256' => hash(ManifestBuilder::HASH_ALGORITHM, $bytes)]
        );
    }

    /**
     * The stored record of one run, or null when none was written.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $checkId, int $instanceRowId, string $instanceId): ?array
    {
        $name = basename(self::keyFor($checkId, $instanceRowId, $instanceId));

        // Listed rather than probed: get() reports a missing object and a broken store alike.
        foreach ($this->store->keys(self::DIRECTORY . '/' . $checkId) as $key) {
            if (basename($key) !== $name) {
                continue;
            }

            $record = json_decode($this->store->get($key), true);

            if (!is_array($record)) {
                throw new RuntimeException('The integrity run record at ' . $key . ' is not valid JSON.');
            }

            return $record;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public static function record(
        AppIntegrityCheckInstance $instance,
        string $triggerLabel,
        string $resultLabel,
        VerificationReport $report
    ): array {
        $metadata = $report->metadata();

        return [
            'check_id'          => (int) $instance->app_integrity_check_id,
            'instance_row_id'   => (int) $instance->id,
            'instance_id'       => (string) $instance->instance_id,
            'trigger'           => $triggerLabel,
            'result'            => $resultLabel,
            'verified_at'       => gmdate(self::VERIFIED_AT_FORMAT),
            'inventory_version' => $metadata['inventory_version'] ?? null,
            // The build version of the running code, not the manifest's release_version.
            'release_version'   => BuildInfo::version(),
            'manifest_sha256'   => $metadata['manifest_sha256'] ?? null,
            'files'             => $report->fileResults(),
        ];
    }

    /**
     * What every closed row's details carry about the manifest it was checked against, so
     * the row and the stored record can be matched without opening either.
     *
     * @return array{inventory_version: mixed, manifest_sha256: mixed}
     */
    public static function details(VerificationReport $report): array
    {
        $metadata = $report->metadata();

        return [
            'inventory_version' => $metadata['inventory_version'] ?? null,
            'manifest_sha256'   => $metadata['manifest_sha256'] ?? null,
        ];
    }

    /**
     * Writes this run's record, before the caller closes the row, and returns what the
     * row's details gain: nothing, or RESULTS_NOT_STORED with the reason.
     *
     * Never throws and never touches the database: the store is evidence of the check, not
     * part of it. An unconfigured store (dev, staging) is a warning; a failing one is critical.
     *
     * @return array<string, string>
     */
    public function store(
        AppIntegrityCheckInstance $instance,
        string $triggerLabel,
        string $resultLabel,
        VerificationReport $report
    ): array {
        if (!$this->isConfigured()) {
            Log::warning(self::LOG_RESULTS_NOT_STORED, $this->context($instance, $report, self::NOT_CONFIGURED));

            return [self::RESULTS_NOT_STORED => self::NOT_CONFIGURED];
        }

        try {
            $this->put(self::record($instance, $triggerLabel, $resultLabel, $report));

            return [];
        } catch (Throwable $e) {
            Log::critical(self::LOG_RESULTS_NOT_STORED, $this->context($instance, $report, $e->getMessage()));

            return [self::RESULTS_NOT_STORED => $e->getMessage()];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function context(AppIntegrityCheckInstance $instance, VerificationReport $report, string $error): array
    {
        $metadata = $report->metadata();

        return [
            'host'            => $metadata['host'] ?? (string) $instance->instance_id,
            'check_id'        => (int) $instance->app_integrity_check_id,
            'instance_row_id' => (int) $instance->id,
            'error'           => $error,
        ];
    }

    /**
     * Recursive ksort, compact, trailing newline: the same record always yields the same
     * bytes, so its digest is reproducible. Lists keep their order.
     *
     * @param array<string, mixed> $record
     */
    public static function canonicalJson(array $record): string
    {
        $json = json_encode(self::sortKeys($record), self::JSON_FLAGS);

        if ($json === false) {
            throw new RuntimeException('The integrity run record could not be encoded: ' . json_last_error_msg());
        }

        return $json . "\n";
    }

    /**
     * @param array<mixed> $value
     * @return array<mixed>
     */
    private static function sortKeys(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::sortKeys($item);
            }
        }

        if ($value !== array_values($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }
}
