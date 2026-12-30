<?php

namespace App\Enums;

/**
 * Why someone cannot approve a checklist, see Survey::approvalRefusal().
 */
enum ChecklistApprovalRefusal
{
    case NO_PERMISSION;
    case NOT_THE_APPROVER;
    case NOT_COMPLETED;
    case ALREADY_APPROVED;
    case CHANGED;

    /**
     * The message for the API and MCP. The web page has translated ones.
     */
    public function message(): string
    {
        return match ($this) {
            self::NO_PERMISSION => 'You do not have permission to approve checklists',
            self::NOT_THE_APPROVER => 'Only the designated approver can approve this checklist',
            self::NOT_COMPLETED => 'Checklist must be completed before approval',
            self::ALREADY_APPROVED => 'Checklist is already approved',
            self::CHANGED => 'Checklist was changed after you opened it',
        };
    }
}
