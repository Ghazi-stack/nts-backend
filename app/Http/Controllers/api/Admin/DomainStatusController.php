<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Services\DomainStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/** Settings > Domain. */
class DomainStatusController extends Controller
{
    /** GET /api/dashboard/settings/domain: the lookups are kept for 5 minutes. */
    public function show(DomainStatus $domains): JsonResponse
    {
        $baseUrl = current_store_registry()?->base_url;
        $host = DomainStatus::host($baseUrl);
        $status = $host === null ? ['dnsRecords' => [], 'ssl' => null, 'checkedAt' => null] : Cache::remember("domain-status:{$host}", 300, fn () => [
            'dnsRecords' => $domains->records($host),
            'ssl'        => $domains->certificate($host),
            'checkedAt'  => now()->toIso8601String(),
        ]);

        return response()->json(['status' => true, 'data' => ['domain' => $host, 'url' => $baseUrl] + $status]);
    }
}
