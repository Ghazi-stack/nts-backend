<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\Admin\ProductController;
use App\Services\ProductImportLock;
use App\Services\TenantCredentialCrypt;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Maatwebsite\Excel\Jobs\QueueImport;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * IC-03: a full product import of a large file on the test tenant, measured.
 *
 * Opt-in and slow. Runs only when NTS_IMPORT_PROBE_FILE names a workbook
 * (the 4.2 MB production file, or a representative one). The upload runs
 * through ProductController::importCSV(); then every queued job is
 * unserialized from its payload and run through its own middleware, as a
 * queue worker runs it, on the nts_test_tenant database only.
 *
 *   NTS_IMPORT_PROBE_FILE=/path/products.xlsx [NTS_IMPORT_PROBE_LOG=/path/log.json]
 *   NTS_MYSQL_TEST_PORT=33307 ... php artisan test tests/Feature/Mysql/ProductImportLargeFileTest.php
 *
 * @group mysql
 */
class ProductImportLargeFileTest extends MysqlIntegrationTestCase
{
    private const HASH = 'store-aaaaaaaaaaaa';
    private const LEGACY_ID = 4;

    protected function setUp(): void
    {
        parent::setUp();
        if (!getenv('NTS_IMPORT_PROBE_FILE')) {
            $this->markTestSkipped('Set NTS_IMPORT_PROBE_FILE to run the large-file import probe.');
        }

        $root = DB::connection('central');
        $root->statement("CREATE USER IF NOT EXISTS 'nts_tenant_a'@'%' IDENTIFIED BY 'pw-a'");
        $root->statement("ALTER USER 'nts_tenant_a'@'%' IDENTIFIED BY 'pw-a'");
        $root->statement('GRANT ALL PRIVILEGES ON `' . self::TENANT_DB . "`.* TO 'nts_tenant_a'@'%'");
        $ownerId = $root->table('users')->insertGetId([
            'name' => 'Owner', 'email' => 'owner@example.test', 'password' => bcrypt('secret123'),
            'userRole' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $root->table('stores')->insert([
            'id' => 1, 'legacy_store_id' => self::LEGACY_ID, 'store_hash' => self::HASH, 'name' => 'Probe',
            'base_url' => 'https://probe.example', 'user_id' => $ownerId,
            'tenant_database' => self::TENANT_DB, 'db_host' => '127.0.0.1', 'db_port' => (int) getenv('NTS_MYSQL_TEST_PORT'),
            'db_username' => 'nts_tenant_a', 'db_password_encrypted' => app(TenantCredentialCrypt::class)->encrypt('pw-a'),
            'provisioning_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_full_import_of_a_large_file(): void
    {
        $source = getenv('NTS_IMPORT_PROBE_FILE');
        $this->assertFileExists($source);
        $copy = sys_get_temp_dir() . '/probe-' . bin2hex(random_bytes(4)) . '.' . pathinfo($source, PATHINFO_EXTENSION);
        copy($source, $copy);

        // 1. The upload request (queue faked, so only the request's own work).
        Queue::fake();
        $request = Request::create('/api/admin/products/import-csv', 'POST', [], [], [
            'file' => new UploadedFile($copy, basename($source), null, null, true),
        ]);
        $request->attributes->set('store_hash', self::HASH);
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        $this->app->instance('request', $request);

        memory_reset_peak_usage();
        $started = microtime(true);
        $response = $this->app->make(ProductController::class)->importCSV($request);
        $upload = ['seconds' => round(microtime(true) - $started, 2), 'phpPeakMB' => round(memory_get_peak_usage(true) / 1048576, 1)];

        $this->assertSame(200, $response->getStatusCode(), json_encode($response->getData(true)));
        $key = $response->getData(true)['progress_key'];
        $total = Cache::get($key . '_total');
        $upload['totalRows'] = $total;

        $queued = collect(Queue::pushedJobs()[QueueImport::class] ?? [])->first()['job'];
        $chain = $queued->chained;
        $upload['queuedJobs'] = count($chain);
        $upload['firstPayloadMB'] = round(strlen(serialize($queued)) / 1048576, 2);

        // 2. Every chained job, as a worker runs it.
        $chunks = [];
        foreach ($chain as $index => $payload) {
            $job = unserialize($payload);
            memory_reset_peak_usage();
            $started = microtime(true);
            (new Pipeline($this->app))
                ->send($job)
                ->through(method_exists($job, 'middleware') ? $job->middleware() : [])
                ->then(fn ($job) => $this->app->call([$job, 'handle']));
            $chunks[] = ['job' => $index, 'seconds' => microtime(true) - $started, 'phpPeakMB' => memory_get_peak_usage(true) / 1048576];
            unset($job);
            if ($index < count($chain) - 1) {
                $this->assertSame($key, ProductImportLock::holder(self::HASH), 'Lock held while chunks remain.');
            }
        }

        $progress = Cache::get($key);
        $seconds = array_column($chunks, 'seconds');
        $peaks = array_column($chunks, 'phpPeakMB');
        $result = [
            'file' => basename($source),
            'bytes' => filesize($source),
            'upload' => $upload,
            'chunkJobs' => count($chunks),
            'chunkSeconds' => ['total' => round(array_sum($seconds), 1), 'max' => round(max($seconds), 2), 'avg' => round(array_sum($seconds) / count($seconds), 2)],
            'chunkPhpPeakMB' => ['max' => round(max($peaks), 1)],
            'progress' => $progress,
            'productsInTenant' => DB::table(self::TENANT_DB . '.products')->where('store_id', self::LEGACY_ID)->count(),
            'processPeakMB' => self::processPeakMb(),
        ];
        fwrite(STDERR, "\n" . json_encode($result, JSON_PRETTY_PRINT) . "\n");
        if ($log = getenv('NTS_IMPORT_PROBE_LOG')) {
            file_put_contents($log, json_encode($result + ['chunks' => $chunks], JSON_PRETTY_PRINT));
        }

        $this->assertSame('completed', $progress['status'], json_encode([$progress, Cache::get($key . '_errors')]));
        $this->assertSame($total, $progress['current']);
        $this->assertSame($total, $progress['imported']);
        $this->assertNull(ProductImportLock::holder(self::HASH), 'Lock released after the last job.');
        @unlink($copy);
    }

    /** Process peak resident memory: VmHWM on Linux, peak working set on Windows. */
    private static function processPeakMb(): ?float
    {
        if (is_readable('/proc/self/status') && preg_match('/VmHWM:\s+(\d+) kB/', (string) file_get_contents('/proc/self/status'), $m)) {
            return round($m[1] / 1024, 1);
        }
        if (PHP_OS_FAMILY === 'Windows') {
            $bytes = (int) trim((string) shell_exec('powershell -NoProfile -Command "(Get-Process -Id ' . getmypid() . ').PeakWorkingSet64"'));

            return round($bytes / 1048576, 1);
        }

        return null;
    }
}
