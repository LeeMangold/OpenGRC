<?php

namespace App\Mcp\Traits;

use Laravel\Mcp\Response;
use Throwable;

trait ReportsFailures
{
    /**
     * Answer an unexpected failure. The message of the exception goes to the log only, because it
     * can hold a query with its values.
     */
    protected function failed(string $message, Throwable $exception): Response
    {
        report($exception);

        return Response::text((string) json_encode([
            'success' => false,
            'error' => "{$message}. The error was logged for an administrator.",
        ], JSON_PRETTY_PRINT));
    }
}
