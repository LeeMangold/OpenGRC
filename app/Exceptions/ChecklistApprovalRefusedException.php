<?php

namespace App\Exceptions;

use App\Enums\ChecklistApprovalRefusal;
use RuntimeException;

class ChecklistApprovalRefusedException extends RuntimeException
{
    public function __construct(public readonly ChecklistApprovalRefusal $reason)
    {
        parent::__construct($reason->message());
    }
}
