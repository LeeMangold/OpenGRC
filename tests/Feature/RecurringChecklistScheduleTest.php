<?php

namespace Tests\Feature;

use App\Console\Commands\GenerateRecurringChecklists;
use App\Enums\RecurrenceFrequency;
use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Models\Survey;
use App\Models\SurveyTemplate;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class RecurringChecklistScheduleTest extends TestCase
{
    use RefreshDatabase;

    private function template(array $values): SurveyTemplate
    {
        return SurveyTemplate::create([
            'title' => 'Recurring',
            'type' => SurveyType::INTERNAL_CHECKLIST,
            'status' => SurveyTemplateStatus::ACTIVE,
            'recurrence_interval' => 1,
            'created_by_id' => User::factory()->create()->id,
            ...$values,
        ]);
    }

    /**
     * Runs the daily job for a number of days, a few seconds earlier each day.
     *
     * @return list<string> the days on which a checklist was created
     */
    private function runDaily(string $from, int $days): array
    {
        for ($day = 0; $day < $days; $day++) {
            $this->travelTo(Carbon::parse($from)->addDays($day)->setTime(6, 0)->subSeconds($day));
            $this->artisan(GenerateRecurringChecklists::class)->assertSuccessful();
        }

        return Survey::orderBy('id')->get()->map(fn (Survey $survey): string => $survey->created_at->toDateString())->all();
    }

    #[Test]
    #[TestWith([['recurrence_frequency' => RecurrenceFrequency::DAILY], '2027-03-01', 4, ['2027-03-01', '2027-03-02', '2027-03-03', '2027-03-04']])]
    #[TestWith([['recurrence_frequency' => RecurrenceFrequency::DAILY, 'recurrence_interval' => 2], '2027-03-01', 5, ['2027-03-01', '2027-03-03', '2027-03-05']])]
    #[TestWith([['recurrence_frequency' => RecurrenceFrequency::WEEKLY], '2027-03-01', 15, ['2027-03-01', '2027-03-08', '2027-03-15']])]
    #[TestWith([['recurrence_frequency' => RecurrenceFrequency::WEEKLY, 'recurrence_day_of_week' => 0], '2027-03-03', 12, ['2027-03-03', '2027-03-07', '2027-03-14']])]
    #[TestWith([['recurrence_frequency' => RecurrenceFrequency::WEEKLY, 'recurrence_day_of_week' => 1], '2027-03-03', 13, ['2027-03-03', '2027-03-08', '2027-03-15']])]
    #[TestWith([['recurrence_frequency' => RecurrenceFrequency::WEEKLY, 'recurrence_day_of_week' => 6], '2027-03-03', 18, ['2027-03-03', '2027-03-13', '2027-03-20']])]
    #[TestWith([['recurrence_frequency' => RecurrenceFrequency::MONTHLY, 'recurrence_day_of_month' => 31], '2027-01-31', 60, ['2027-01-31', '2027-02-28', '2027-03-31']])]
    #[TestWith([['recurrence_frequency' => RecurrenceFrequency::MONTHLY], '2027-01-31', 57, ['2027-01-31', '2027-02-28', '2027-03-28']])]
    public function a_checklist_is_created_once_per_interval(array $recurrence, string $from, int $days, array $expected): void
    {
        $this->template($recurrence);

        $this->assertSame($expected, $this->runDaily($from, $days));
    }

    #[Test]
    #[TestWith(['2026-11-29 00:00:00', '2025-11-29 06:00:00', '2027-11-29 06:00:00'])]
    #[TestWith(['2026-02-01 00:00:00', '2025-11-29 06:00:00', '2026-02-01 00:00:00'])]
    public function an_upgrade_brings_a_postponed_checklist_forward(string $expected, string $generated, string $next): void
    {
        $template = $this->template([
            'recurrence_frequency' => RecurrenceFrequency::YEARLY,
            'last_checklist_generated_at' => $generated,
            'next_checklist_due_at' => $next,
        ]);
        $new = $this->template(['recurrence_frequency' => RecurrenceFrequency::YEARLY]);

        (require database_path('migrations/2026_12_29_000000_correct_next_recurring_checklist_dates.php'))->up();

        $this->assertSame($expected, $template->fresh()->next_checklist_due_at->toDateTimeString());
        $this->assertNull($new->fresh()->next_checklist_due_at);
    }
}
