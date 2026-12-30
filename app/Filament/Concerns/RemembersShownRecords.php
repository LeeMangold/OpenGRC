<?php

namespace App\Filament\Concerns;

use App\Filament\Forms\Components\ShownRecordsRepeater;
use Livewire\Attributes\Locked;

/**
 * Trait for pages that fill a ShownRecordsRepeater.
 */
trait RemembersShownRecords
{
    /**
     * The item keys of the records each repeater was last filled with, by state path. Only the
     * server sets it, because a save deletes the records in it that are gone from the form.
     *
     * @see ShownRecordsRepeater
     *
     * @var array<string, list<string>>
     */
    #[Locked]
    public array $shownRecords = [];
}
