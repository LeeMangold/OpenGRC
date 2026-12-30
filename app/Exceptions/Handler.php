<?php

namespace App\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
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
        $this->reportable(function (Throwable $e) {
            //
        });

        // Return JSON responses for survey routes when Accept header is JSON
        $this->renderable(function (Throwable $e, Request $request) {
            if ($request->is('survey/*') && $request->expectsJson()) {
                $status = method_exists($e, 'getStatusCode') ? $e->getStatusCode() : 500;

                // The text of any other exception can hold a query or a path.
                $message = $e instanceof HttpExceptionInterface || config('app.debug') ? $e->getMessage() : '';

                return response()->json([
                    'error' => $message ?: 'An error occurred',
                ], $status);
            }
        });
    }
}
