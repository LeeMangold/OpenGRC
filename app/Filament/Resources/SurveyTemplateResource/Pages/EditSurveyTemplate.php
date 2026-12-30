<?php

namespace App\Filament\Resources\SurveyTemplateResource\Pages;

use App\Filament\Concerns\RemembersShownRecords;
use App\Filament\Resources\SurveyTemplateResource;
use App\Models\SurveyTemplate;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditSurveyTemplate extends EditRecord
{
    use RemembersShownRecords;

    /**
     * The questions that were removed on the page stay when the rest of the save fails.
     */
    protected ?bool $hasDatabaseTransactions = true;

    protected static string $resource = SurveyTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make()
                ->hidden(fn (SurveyTemplate $record): bool => $record->isLocked()),
            ForceDeleteAction::make()
                ->hidden(fn (SurveyTemplate $record): bool => $record->isLocked()),
            RestoreAction::make(),
        ];
    }

    public function getRelationManagers(): array
    {
        return [];
    }
}
