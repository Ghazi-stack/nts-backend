<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ECOMAPI-24: many controllers return `$e->getMessage()`, line numbers or
 * traces in their 5xx JSON bodies, exposing SQL, file paths and internal
 * details. With APP_DEBUG off, this strips debugging keys from every 5xx
 * JSON response of the API and replaces message/error texts that look like internal
 * errors with a generic one. The envelope (status, message, other keys)
 * and the HTTP status code are kept, so clients see the same shape.
 * Responses below 500 are untouched.
 */
class SanitizeServerErrorResponses
{
    public const GENERIC_MESSAGE = 'Something went wrong. Please try again later.';

    /** Keys that only carry debugging detail. */
    private const DEBUG_KEYS = ['exception', 'line', 'file', 'trace', 'sql', 'bindings'];

    /**
     * Keys that may carry a deliberate, user-safe message (e.g. checkout's
     * `error: "Your card was declined."`) or a raw exception message; they
     * are kept, but replaced when they look internal.
     */
    private const MESSAGE_KEYS = ['message', 'error'];

    /** Message fragments that indicate a raw exception message. */
    private const INTERNAL_PATTERNS = [
        '/SQLSTATE/i',
        '/\bSQL\b/',
        '/\.php\b/i',
        '/\bline \d+/i',
        '/[A-Za-z]:\\\\|\/(?:var|home|srv|app|usr|tmp)\//',
        '/\\\\[A-Z][A-Za-z]+\\\\/',
        '/Exception|Stack trace|Undefined (?:index|array key|variable|method|property)|Call to (?:a member|undefined)|Attempt to read property|must be of type|Too few arguments|syntax error|Connection refused|could not find driver|Access denied for user/i',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (config('app.debug')
            || !$response instanceof JsonResponse
            || $response->getStatusCode() < 500) {
            return $response;
        }

        $data = $response->getData(true);
        if (!is_array($data)) {
            return $response;
        }

        foreach (self::DEBUG_KEYS as $key) {
            unset($data[$key]);
        }

        foreach (self::MESSAGE_KEYS as $key) {
            if (isset($data[$key]) && is_string($data[$key]) && self::looksInternal($data[$key])) {
                $data[$key] = self::GENERIC_MESSAGE;
            }
        }

        $response->setData($data);

        return $response;
    }

    public static function looksInternal(string $message): bool
    {
        foreach (self::INTERNAL_PATTERNS as $pattern) {
            if (preg_match($pattern, $message)) {
                return true;
            }
        }

        return strlen($message) > 300;
    }
}
