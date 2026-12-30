<?php

namespace Tests\Feature;

use App\Models\Control;
use App\Models\Implementation;
use App\Models\Program;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A column that an exporter reads from a name the model does not have is empty in every row of
 * the file, without an error.
 */
class ExporterColumnsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function every_export_column_reads_something_that_exists(): void
    {
        $problems = [];
        $checked = 0;

        foreach (File::files(app_path('Filament/Exports')) as $file) {
            /** @var class-string<Exporter> $exporter */
            $exporter = 'App\\Filament\\Exports\\'.$file->getBasename('.php');

            foreach ($exporter::getColumns() as $column) {
                $checked++;

                if (! $this->hasOwnState($column) && ! $this->resolves(new ($exporter::getModel()), $column->getName())) {
                    $problems[] = class_basename($exporter).': '.$column->getName();
                }
            }
        }

        $this->assertGreaterThan(100, $checked);
        $this->assertSame([], $problems);
    }

    #[Test]
    public function the_report_of_a_program_shows_the_applicability_of_its_controls(): void
    {
        $control = Control::factory()->create(['applicability' => 'Partially Applicable']);

        $this->view('reports.ssp', ['program' => Program::factory()->create(), 'controls' => Control::with(['implementations', 'standard'])->whereKey($control)->get()])
            ->assertSee('Partially Applicable');
    }

    private function hasOwnState(ExportColumn $column): bool
    {
        return (new \ReflectionProperty($column, 'getStateUsing'))->getValue($column) !== null;
    }

    private function resolves(Model $model, string $name): bool
    {
        [$first, $rest] = [...explode('.', $name, 2), null];

        if ($rest !== null) {
            if (! $model->isRelation($first)) {
                return false;
            }

            /** @var Relation<Model, Model, mixed> $relation */
            $relation = $model->{$first}();

            // An audit item is about a control or an implementation.
            if ($relation instanceof MorphTo) {
                return $this->resolves(new Control, $rest) && $this->resolves(new Implementation, $rest);
            }

            if ($relation instanceof BelongsTo && ! Schema::hasColumn($model->getTable(), $relation->getForeignKeyName())) {
                return false;
            }

            return $this->resolves($relation->getRelated(), $rest);
        }

        $attribute = $first;

        return Schema::hasColumn($model->getTable(), $attribute) || $model->hasAttributeMutator($attribute) || $model->hasGetMutator($attribute);
    }
}
