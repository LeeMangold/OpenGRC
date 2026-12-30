<?php

namespace App\Livewire;

use Filament\Forms\Components\TextInput;
use Jeffgreco13\FilamentBreezy\Livewire\SanctumTokens;

/**
 * The API tokens of the user on the profile page, with a name limited to what its column holds.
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
        }

        return $components;
    }
}
