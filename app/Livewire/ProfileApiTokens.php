<?php

namespace App\Livewire;

use App\Support\ColumnRange;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Jeffgreco13\FilamentBreezy\Livewire\SanctumTokens;

/**
 * The API tokens of the user on the profile page, with a name and an expiry date limited to what their columns hold.
 */
class ProfileApiTokens extends SanctumTokens
{
    protected function getSanctumFormSchema(bool $edit = false): array
    {
        $components = parent::getSanctumFormSchema($edit);

        foreach ($components as $component) {
            if ($component instanceof TextInput) {
                $component->maxLength(255);
            }

            if ($component instanceof DatePicker) {
                $component->minDate(ColumnRange::TIMESTAMP_MIN)->maxDate(ColumnRange::TIMESTAMP_MAX);
            }
        }

        return $components;
    }
}
