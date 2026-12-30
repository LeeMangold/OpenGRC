<?php

namespace App\Filament\Concerns;

use App\Models\Survey;
use Illuminate\Database\Eloquent\Model;

/**
 * For the pages that change a checklist or its answers. See Survey::changeContent().
 */
trait WarnsThatChangesClearApproval
{
    protected function approvalWarning(Model|int|string|null $record): ?string
    {
        return $record instanceof Survey && $record->isChecklist() && $record->isApproved()
            ? __('checklist.checklist.notifications.changes_clear_approval')
            : null;
    }
}
