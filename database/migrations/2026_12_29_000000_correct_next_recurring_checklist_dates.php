<?php

use App\Models\SurveyTemplate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The next checklist of a recurring template was planned one interval too late. Bring those
     * dates forward, or a yearly template would still skip a year after the upgrade.
     */
    public function up(): void
    {
        SurveyTemplate::withTrashed()
            ->whereNotNull('recurrence_frequency')
            ->whereNotNull('last_checklist_generated_at')
            ->whereNotNull('next_checklist_due_at')
            ->each(function (SurveyTemplate $template): void {
                $next = $template->nextGenerationDate($template->last_checklist_generated_at);

                if ($next?->isAfter($template->last_checklist_generated_at) && $next->isBefore($template->next_checklist_due_at)) {
                    // Only if the daily job has not created a checklist in the meantime.
                    DB::table('survey_templates')
                        ->where('id', $template->id)
                        ->where('last_checklist_generated_at', $template->getRawOriginal('last_checklist_generated_at'))
                        ->update(['next_checklist_due_at' => $next]);
                }
            });
    }

    public function down(): void
    {
        // The dates that were too late are not worth restoring.
    }
};
