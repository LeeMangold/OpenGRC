<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;
use Throwable;

/**
 * An audit was not completed, because its final report could not be made or stored. What went wrong
 * has been reported by then; this message is safe to show.
 */
class AuditReportException extends RuntimeException implements ShouldntReport
{
    public function __construct(Throwable $previous)
    {
        parent::__construct('The final audit report could not be made or saved, so the audit was not changed. Please try again, or ask an administrator to check the file storage.', previous: $previous);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], JsonResponse::HTTP_INTERNAL_SERVER_ERROR);
    }
}
