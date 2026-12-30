<?php

namespace App\Filament\Resources\ChecklistResource\Pages;

use App\Filament\Concerns\WarnsThatChangesClearApproval;
use App\Filament\Resources\ChecklistResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;

class EditChecklist extends EditRecord
{
    use WarnsThatChangesClearApproval;

    protected static string $resource = ChecklistResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->approvalWarning($this->getRecord()) ?? parent::getSubheading();
    }

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
            ForceDeleteAction::make(),
            RestoreAction::make(),
        ];
    }
}
