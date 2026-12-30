<?php

namespace App\Filament\Exports\Concerns;

use Filament\Actions\Exports\ExportColumn;

/**
 * A spreadsheet runs a cell that starts like a formula. Every exporter uses this trait, so each of
 * its values and headings that starts that way gets an apostrophe, in the CSV and the Excel file.
 */
trait PreventsFormulas
{
    /**
     * @return array<ExportColumn>
     */
    public function getCachedColumns(): array
    {
        return array_map(
            fn (ExportColumn $column): ExportColumn => $column->preventFormulaInjection(),
            parent::getCachedColumns(),
        );
    }
}
