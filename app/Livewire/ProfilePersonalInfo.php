<?php

namespace App\Livewire;

use Filament\Forms\Components\TextInput;
use Jeffgreco13\FilamentBreezy\Livewire\PersonalInfo;

/**
 * The name and email address of the user on the profile page, limited to what their columns hold.
 *
 * The class has a name of its own because the package names its components after the class: a second
 * PersonalInfo would load the one of the package on every request after the first.
 */
class ProfilePersonalInfo extends PersonalInfo
{
    protected function getNameComponent(): TextInput
    {
        return parent::getNameComponent()->maxLength(255);
    }

    protected function getEmailComponent(): TextInput
    {
        return parent::getEmailComponent()->maxLength(255);
    }
}
