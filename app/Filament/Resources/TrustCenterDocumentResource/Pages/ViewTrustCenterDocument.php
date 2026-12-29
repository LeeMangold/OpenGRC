<?php

namespace App\Filament\Resources\TrustCenterDocumentResource\Pages;

use App\Filament\Resources\TrustCenterDocumentResource;
use App\Models\TrustCenterDocument;
use App\Services\StoredPath;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Storage;

class ViewTrustCenterDocument extends ViewRecord
{
    protected static string $resource = TrustCenterDocumentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            Action::make('download')
                ->authorize('view')
                ->label(__('Download'))
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->action(function (TrustCenterDocument $record) {
                    abort_unless(StoredPath::isInside($record->file_path, StoredPath::TRUST_CENTER_DOCUMENTS), 404);

                    $disk = setting('storage.driver', 'private');
                    $storage = Storage::disk($disk);

                    if ($storage->exists($record->file_path)) {
                        return $storage->download(
                            $record->file_path,
                            $record->file_name
                        );
                    }
                }),
        ];
    }
}
