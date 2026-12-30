<?php

namespace Tests\Feature;

use App\Models\Control;
use App\Models\Standard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * A cast or an activity log entry for a name that is not a column does nothing, and nobody notices.
 */
class ModelAttributeNamesTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function every_cast_and_every_logged_attribute_is_a_column(): void
    {
        $wrong = [];
        $checked = 0;

        foreach (File::files(app_path('Models')) as $file) {
            $class = 'App\\Models\\'.$file->getFilenameWithoutExtension();

            if (! is_subclass_of($class, Model::class) || (new ReflectionClass($class))->isAbstract()) {
                continue;
            }

            $model = new $class;
            $names = [
                'casts' => array_keys($model->getCasts()),
                'activity log' => method_exists($model, 'getActivitylogOptions') ? $model->getActivitylogOptions()->logAttributes : [],
            ];

            foreach ($names as $list => $attributes) {
                foreach (array_diff($attributes, Schema::getColumnListing($model->getTable())) as $attribute) {
                    $wrong[] = class_basename($class)." $list: $attribute";
                }
            }

            $checked++;
        }

        $this->assertGreaterThan(20, $checked);
        $this->assertSame([], $wrong, 'Not a column of the table');
    }

    #[Test]
    public function the_activity_log_holds_the_code_and_applicability_of_a_control_and_the_name_of_a_standard(): void
    {
        $control = Control::factory()->create(['code' => 'AC-1', 'applicability' => 'Unknown']);
        $control->update(['code' => 'AC-2', 'applicability' => 'Applicable']);
        $this->assertChanges($control, ['code' => 'AC-2', 'applicability' => 'Applicable'], ['code' => 'AC-1', 'applicability' => 'Unknown']);

        $standard = Standard::factory()->create(['name' => 'Old name']);
        $standard->update(['name' => 'New name']);
        $this->assertChanges($standard, ['name' => 'New name'], ['name' => 'Old name']);
    }

    /**
     * @param  array<string, string>  $new
     * @param  array<string, string>  $old
     */
    private function assertChanges(Model $record, array $new, array $old): void
    {
        $changes = Activity::forSubject($record)->where('event', 'updated')->sole()->attribute_changes?->toArray() ?? [];

        $this->assertSame([$new, $old], [
            array_intersect_key($changes['attributes'] ?? [], $new),
            array_intersect_key($changes['old'] ?? [], $old),
        ]);
    }
}
