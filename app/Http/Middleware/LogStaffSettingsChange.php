<?php

namespace App\Http\Middleware;

use App\Services\StoreLogService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Writes a Staff Action Log entry after a successful settings change.
 *
 * Usage on a route / group:  ->middleware('staff.settings.log:Payments')
 *
 * Only POST/PUT/PATCH/DELETE requests that succeed (2xx and no "status": false)
 * are logged. Read-only helpers (preview, test, quote, export, progress) are skipped.
 * Only the names of the submitted fields are stored — never their values, because
 * settings payloads can contain API keys and passwords.
 */
class LogStaffSettingsChange
{
    /** Controller methods that do not change settings. */
    private const SKIP_METHODS = '/^(preview|sendTest|test|getQuote|export|bulkExport|.*Progress$|cancel)/i';

    /** Request keys that are never listed, even by name. */
    private const HIDDEN_KEYS = ['_token', '_method', 'password', 'password_confirmation'];

    public function handle(Request $request, Closure $next, string $section = 'Settings'): Response
    {
        $response = $next($request);

        try {
            if ($this->shouldLog($request, $response)) {
                $method = $request->route()?->getActionMethod() ?? '';
                $label  = Str::of($method)->snake(' ')->ucfirst()->toString();

                $params = collect($request->route()?->parameters() ?? [])
                    ->filter(fn ($v) => is_scalar($v))
                    ->map(fn ($v, $k) => $k . ': ' . $v)
                    ->implode(', ');

                $fields = collect(array_keys($request->except(self::HIDDEN_KEYS)))
                    ->take(30)
                    ->values()
                    ->all();

                $action = $section . ' settings changed'
                    . ($label !== '' ? ' | ' . $label : '')
                    . ($params !== '' ? ' (' . $params . ')' : '')
                    . (!empty($fields) ? ' | Fields: ' . implode(', ', $fields) : '');

                StoreLogService::staffAction(
                    $action,
                    'settings_update',
                    'Settings',
                    null,
                    null,
                    [
                        'section'    => $section,
                        'operation'  => $method,
                        'http'       => $request->method(),
                        'path'       => '/' . ltrim($request->path(), '/'),
                        'parameters' => $request->route()?->parameters() ?: null,
                        'fields'     => $fields,
                    ]
                );
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Settings staff log failed', ['error' => $e->getMessage()]);
        }

        return $response;
    }

    private function shouldLog(Request $request, Response $response): bool
    {
        if (!in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return false;
        }

        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            return false;
        }

        $method = $request->route()?->getActionMethod() ?? '';
        if ($method !== '' && preg_match(self::SKIP_METHODS, $method)) {
            return false;
        }

        if ($response instanceof JsonResponse) {
            $data = $response->getData(true);
            if (is_array($data) && ((isset($data['status']) && $data['status'] === false) || (isset($data['success']) && $data['success'] === false))) {
                return false;
            }
        }

        return true;
    }
}
