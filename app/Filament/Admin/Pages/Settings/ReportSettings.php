<?php

namespace App\Filament\Admin\Pages\Settings;

use App\Http\Responses\StoredFileResponse;
use App\Services\StoredPath;
use Filament\Forms\Components\FileUpload;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ReportSettings extends BaseSettings
{
    protected static string|\UnitEnum|null $navigationGroup = null;

    protected static ?int $navigationSort = 6;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    public static function canAccess(): bool
    {
        if (auth()->check() && auth()->user()->can('Manage Preferences')) {
            return true;
        }

        return false;
    }

    public static function getNavigationGroup(): string
    {
        return __('navigation.groups.settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('navigation.settings.report_settings');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Report Configuration')
                    ->columnSpanFull()
                    ->schema([
                        FileUpload::make('report.logo')
                            ->label('Custom Report Logo (Optional)')
                            ->helperText('The logo to display on reports. Be sure to upload a file that is at least 512px wide.')
                            ->acceptedFileTypes(StoredFileResponse::INLINE_MIME_TYPES)
                            ->directory('report-assets')
                            ->disk(fn () => config('filesystems.default'))
                            ->visibility('private')
                            ->maxFiles(1)
                            ->imagePreviewHeight('300px')
                            // Drop a stored logo outside the upload folder, so its file is
                            // never shown here and the page can still be saved.
                            ->afterStateHydrated(function (FileUpload $component): void {
                                $component->hydrateFiles();
                                $component->rawState(array_filter(
                                    $component->getRawState(),
                                    fn (string $file): bool => StoredPath::isInside($file, StoredPath::REPORT_ASSETS),
                                ));
                            })
                            ->preventFilePathTampering(allowFilePathUsing: fn (string $file): bool => $file === StoredPath::reportLogo()),
                    ]),
            ]);
    }
}
