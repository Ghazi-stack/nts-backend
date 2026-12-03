<?php

namespace Tests\Feature;

use App\Imports\ProductImport;
use App\Jobs\BulkCreateCategoryRedirects;
use App\Jobs\BulkCreateProductRedirects;
use App\Jobs\BulkCreateWebpageRedirects;
use App\Jobs\DeleteStoreMediaObject;
use Tests\TestCase;

class QueueConfigurationTest extends TestCase
{
    public function test_database_queue_and_failure_tracking_use_the_central_connection(): void
    {
        $this->assertSame('central', config('queue.connections.database.connection'));
        $this->assertSame('central', config('queue.batching.database'));
        $this->assertSame('central', config('queue.failed.database'));
        $this->assertGreaterThan(3300, config('queue.connections.database.retry_after'));
        foreach ([ProductImport::class, BulkCreateProductRedirects::class, BulkCreateCategoryRedirects::class, BulkCreateWebpageRedirects::class, DeleteStoreMediaObject::class] as $jobClass) {
            $job = new \ReflectionClass($jobClass);
            $this->assertLessThan(config('queue.connections.redis.retry_after'), $job->getDefaultProperties()['timeout']);
            $this->assertGreaterThanOrEqual(2, $job->getDefaultProperties()['tries']);
        }
        $this->assertSame(5, (new \ReflectionClass(DeleteStoreMediaObject::class))->getDefaultProperties()['tries']);
    }
}
