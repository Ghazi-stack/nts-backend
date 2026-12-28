<?php

namespace App\Exceptions;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * The list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        // API clients always get JSON errors (401, 422, 404...), even without
        // `Accept: application/json`: no redirect to a missing `login` route
        // (500) and no HTML/redirect for validation failures.
        $this->shouldRenderJsonWhen(
            fn ($request, Throwable $e) => $request->is('api/*') || $request->expectsJson()
        );

        // The framework's own texts ("The route api/... could not be found.",
        // "No query results for model [App\\Models\\...]", the allowed
        // methods) describe the server. Messages written by our code stay.
        $this->renderable(function (NotFoundHttpException $e, $request) {
            $written = $e->getMessage() !== ''
                && !$e->getPrevious() instanceof ModelNotFoundException
                && !preg_match('/\AThe route .* could not be found\.\z/s', $e->getMessage());

            return $request->is('api/*') && !$written
                ? response()->json(['status' => false, 'message' => 'Not found.'], 404, $e->getHeaders())
                : null;
        });
        $this->renderable(fn (MethodNotAllowedHttpException $e, $request) => $request->is('api/*')
            ? response()->json(['status' => false, 'message' => 'Method not allowed.'], 405, $e->getHeaders())
            : null);

        $this->reportable(function (Throwable $e) {
            //
        });
    }
}
