<?php

declare(strict_types=1);

namespace PlaylogiqUtils\Tests\Unit\Integrity;

use Illuminate\Container\Container;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use PlaylogiqUtils\Integrity\ImmutableObjectStore;
use PlaylogiqUtils\Integrity\IntegrityRunStore;
use PlaylogiqUtils\Integrity\Models\AppIntegrityCheckInstance;
use PlaylogiqUtils\Integrity\VerificationReport;
use PlaylogiqUtils\Support\BuildInfo;
use RuntimeException;

/**
 * The per-run record of every file's expected and actual hash, in the write-once store.
 *
 * A bare container with config, log and a local disk standing in for the bucket: no
 * database, no S3, no Testbench. store() must not touch the row, so none is needed.
 */
class IntegrityRunStoreTest extends TestCase
{
    private const DISK = 'integrity_store';

    private const BUILD_SHORT = '1a008ece8b';

    /** @var string */
    private $root;

    /** @var array<int, array{level: string, message: string, context: array}> */
    public $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/integrity-runs-' . bin2hex(random_bytes(6));

        $container = new Container();
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        $container->instance('config', new class {
            /** @var array<string, mixed> */
            public $items = [];

            public function get($key, $default = null)
            {
                return Arr::get($this->items, $key, $default);
            }
        });

        $test = $this;
        $container->instance('log', new class ($test) {
            private $test;

            public function __construct($test)
            {
                $this->test = $test;
            }

            public function __call($method, $arguments)
            {
                $this->test->logged[] = ['level' => $method, 'message' => $arguments[0], 'context' => $arguments[1] ?? []];
            }
        });

        $filesystem = new FilesystemManager($container);
        $filesystem->set(self::DISK, $filesystem->createLocalDriver(['root' => $this->root]));
        $container->instance('filesystem', $filesystem);
    }

    protected function tearDown(): void
    {
        BuildInfo::useBasePath(null);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);

        if (is_dir($this->root)) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->root, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($items as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }

            rmdir($this->root);
        }

        parent::tearDown();
    }

    public function test_the_key_is_the_check_the_instance_row_and_the_instance_id(): void
    {
        $this->assertSame('integrity_runs/12/345-i-0abc.json', IntegrityRunStore::keyFor(12, 345, 'i-0abc'));
    }

    public function test_a_hostname_with_a_slash_or_spaces_stays_one_file_name(): void
    {
        $this->assertSame('integrity_runs/12/345-web_01_pam.local.json', IntegrityRunStore::keyFor(12, 345, 'web 01/pam.local'));
    }

    public function test_a_record_round_trips_as_canonical_json(): void
    {
        $store  = $this->store(true);
        $record = IntegrityRunStore::record($this->instance(), 'deploy', 'failed', $this->report());

        $key = $store->put($record);

        $this->assertSame('pam/integrity_runs/12/345-i-0abc.json', $key);

        $bytes = (string) file_get_contents($this->root . '/' . $key);
        $this->assertSame(IntegrityRunStore::canonicalJson($record), $bytes);
        $this->assertStringEndsWith("}\n", $bytes);
        $this->assertStringNotContainsString("\n", rtrim($bytes, "\n"));
        $this->assertStringStartsWith('{"check_id":12,"files":[{"actual":"bbb","expected":"aaa"', $bytes);

        $found = $store->find(12, 345, 'i-0abc');
        $this->assertSame(json_decode($bytes, true), $found);
        $this->assertSame('i-0abc', $found['instance_id']);
        $this->assertSame('deploy', $found['trigger']);
        $this->assertSame('failed', $found['result']);
        $this->assertSame('1.4.0', $found['inventory_version']);
        $this->assertSame('feedface', $found['manifest_sha256']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $found['verified_at']);
        $this->assertSame(VerificationReport::FILE_EXTRA, $found['files'][1]['status']);
    }

    public function test_the_release_version_is_the_build_version_not_the_manifests(): void
    {
        // The local disk created the temp root; tearDown removes it and restores BuildInfo's autodetection.
        file_put_contents($this->root . '/build-info.txt', implode("\n", [
            'commit=' . self::BUILD_SHORT . str_repeat('0', 30),
            'short=' . self::BUILD_SHORT,
            'date=2026-12-15T10:00:00+00:00',
            'ref=',
        ]));
        BuildInfo::useBasePath($this->root);

        $record = IntegrityRunStore::record($this->instance(), 'deploy', 'passed', $this->report());

        $this->assertSame(BuildInfo::version(), $record['release_version']);
        $this->assertSame(self::BUILD_SHORT . ' (2026-12-15)', $record['release_version']);
    }

    public function test_finding_a_run_that_was_never_stored_returns_null(): void
    {
        $store = $this->store(true);
        $store->put(IntegrityRunStore::record($this->instance(), 'deploy', 'passed', $this->report()));

        $this->assertNull($store->find(12, 346, 'i-0abc'));
        $this->assertNull($store->find(13, 345, 'i-0abc'));
        $this->assertNull($store->find(12, 345, 'i-0def'));
    }

    public function test_closed_rows_carry_the_inventory_version_and_manifest_digest(): void
    {
        $this->assertSame(
            ['inventory_version' => '1.4.0', 'manifest_sha256' => 'feedface'],
            IntegrityRunStore::details($this->report())
        );
    }

    public function test_a_stored_run_adds_nothing_and_leaves_the_row_alone(): void
    {
        $row = $this->instance();

        $this->assertSame([], $this->store(true)->store($row, 'manual', 'failed', $this->report()));
        $this->assertNotNull($this->store(true)->find(12, 345, 'i-0abc'));
        $this->assertRowUntouched($row);
        $this->assertSame([], $this->logged);
    }

    public function test_an_unconfigured_store_returns_the_flag_as_a_warning_without_a_write(): void
    {
        $row    = $this->instance();
        $report = $this->report();

        $additions = $this->store(false)->store($row, 'manual', 'failed', $report);

        $this->assertSame([IntegrityRunStore::RESULTS_NOT_STORED => IntegrityRunStore::NOT_CONFIGURED], $additions);
        $this->assertFalse($report->passed());
        $this->assertDirectoryDoesNotExist($this->root . '/pam');
        $this->assertRowUntouched($row);
        $this->assertSame(['warning'], array_column($this->logged, 'level'));
    }

    public function test_a_configured_store_that_fails_returns_the_flag_as_critical_without_throwing(): void
    {
        $row = $this->instance();

        $store = new IntegrityRunStore(new ImmutableObjectStore(['enabled' => true, 'disk' => 'no_such_disk']));
        $additions = $store->store($row, 'manual', 'failed', $this->report());

        $this->assertSame([IntegrityRunStore::RESULTS_NOT_STORED], array_keys($additions));
        $this->assertStringContainsString('no_such_disk', $additions[IntegrityRunStore::RESULTS_NOT_STORED]);
        $this->assertRowUntouched($row);
        $this->assertSame(['critical'], array_column($this->logged, 'level'));
        $this->assertSame(
            ['host' => 'i-0abc (10.0.0.1)', 'check_id' => 12, 'instance_row_id' => 345],
            Arr::only($this->logged[0]['context'], ['host', 'check_id', 'instance_row_id'])
        );
    }

    public function test_from_config_reads_the_run_report_store_section(): void
    {
        $this->configure([
            'store'            => ['enabled' => true, 'disk' => self::DISK, 'prefix' => 'pam'],
            'run_report_store' => ['enabled' => true, 'disk' => self::DISK, 'prefix' => 'runs'],
        ]);

        $key = IntegrityRunStore::fromConfig()->put(IntegrityRunStore::record($this->instance(), 'deploy', 'passed', $this->report()));

        $this->assertSame('runs/integrity_runs/12/345-i-0abc.json', $key);
    }

    public function test_from_config_falls_back_to_the_shared_store_without_a_run_report_section(): void
    {
        $this->configure(['store' => ['enabled' => true, 'disk' => self::DISK, 'prefix' => 'pam']]);

        $key = IntegrityRunStore::fromConfig()->put(IntegrityRunStore::record($this->instance(), 'deploy', 'passed', $this->report()));

        $this->assertSame('pam/integrity_runs/12/345-i-0abc.json', $key);
    }

    public function test_an_unconfigured_run_report_section_is_not_replaced_by_the_shared_store(): void
    {
        $this->configure([
            'store'            => ['enabled' => true, 'disk' => self::DISK, 'prefix' => 'pam'],
            'run_report_store' => ['enabled' => false, 'disk' => self::DISK, 'prefix' => 'runs'],
        ]);

        $this->assertFalse(IntegrityRunStore::fromConfig()->isConfigured());

        try {
            ImmutableObjectStore::fromConfig(IntegrityRunStore::CONFIG_SECTION)->keys(IntegrityRunStore::DIRECTORY);
            $this->fail('An unconfigured run report store must throw.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Set integrity.run_report_store.enabled to true', $e->getMessage());
            // The shared store's env variables would point the operator at the wrong section.
            $this->assertStringNotContainsString('INTEGRITY_STORE_ENABLED', $e->getMessage());
        }
    }

    public function test_a_non_utf8_file_name_does_not_stop_the_record(): void
    {
        $report = $this->report();
        $report->addFileResult("app/Critical/\xff\xfe.php", null, null, VerificationReport::FILE_EXTRA);

        $store = $this->store(true);
        $store->put(IntegrityRunStore::record($this->instance(), 'deploy', 'failed', $report));

        $this->assertSame("app/Critical/\u{FFFD}\u{FFFD}.php", $store->find(12, 345, 'i-0abc')['files'][2]['path']);
    }

    /**
     * @param array<string, mixed> $integrity the integrity config sections
     */
    private function configure(array $integrity): void
    {
        Container::getInstance()->make('config')->items = ['integrity' => $integrity];
    }

    private function store(bool $enabled): IntegrityRunStore
    {
        return new IntegrityRunStore(new ImmutableObjectStore([
            'enabled' => $enabled,
            'disk'    => self::DISK,
            'prefix'  => 'pam',
        ]));
    }

    private function assertRowUntouched(AppIntegrityCheckInstance $row): void
    {
        $this->assertSame([], $row->getDirty());
        $this->assertSame(['summary' => 'files=failed'], $row->details);
    }

    private function instance(): AppIntegrityCheckInstance
    {
        $instance = new AppIntegrityCheckInstance();
        $instance->forceFill([
            'id'                     => 345,
            'app_integrity_check_id' => 12,
            'instance_id'            => 'i-0abc',
            'details'                => ['summary' => 'files=failed'],
        ]);
        $instance->syncOriginal();

        return $instance;
    }

    private function report(): VerificationReport
    {
        $report = new VerificationReport();
        $report->meta('host', 'i-0abc (10.0.0.1)');
        $report->meta('inventory_version', '1.4.0');
        $report->meta('release_version', '2.0.0');
        $report->meta('manifest_sha256', 'feedface');
        $report->fail('files', '1 of 1 covered files do not match the manifest', ['modified' => ['app/A.php']]);
        $report->addFileResult('app/A.php', 'aaa', 'bbb', VerificationReport::FILE_MODIFIED);
        $report->addFileResult('app/B.php', null, null, VerificationReport::FILE_EXTRA);

        return $report;
    }
}
