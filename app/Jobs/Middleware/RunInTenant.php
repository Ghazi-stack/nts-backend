<?php

namespace App\Jobs\Middleware;

use App\Services\TenantCredentialResolver;
use Closure;

/**
 * Queue job middleware: run the job connected to one store's tenant
 * database, using that store's own registry credentials, and restore the
 * worker's connection state afterwards (TenantCredentialResolver::
 * runForStoreHash). A queue worker has no tenant connection of its own:
 * without this, tenant models fail with "No database selected" or fall back
 * to the shared database login.
 */
class RunInTenant
{
    public function __construct(private string $storeHash)
    {
    }

    public function handle(object $job, Closure $next): mixed
    {
        return app(TenantCredentialResolver::class)->runForStoreHash(
            $this->storeHash,
            fn () => $next($job)
        );
    }
}
