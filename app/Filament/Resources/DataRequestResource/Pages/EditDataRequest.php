<?php

namespace App\Filament\Resources\DataRequestResource\Pages;

use App\Filament\Resources\DataRequestResource;
use App\Models\DataRequest;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;

class EditDataRequest extends EditRecord
{
    protected static string $resource = DataRequestResource::class;

    protected static ?string $title = 'View Data Request';

    protected function getHeaderActions(): array
    {
        /** @var DataRequest $record */
        $record = $this->record;

        $actions = [];

        // Add the reassign action from the resource
        $actions = array_merge($actions, DataRequestResource::getViewFormActions());

        $actions[] = DataRequestResource::getBackAction($record);

        return $actions;
    }

    public function form(Schema $schema): Schema
    {
        return DataRequestResource::getEditForm($schema);
    }
}
