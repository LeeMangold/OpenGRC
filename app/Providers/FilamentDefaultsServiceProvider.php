<?php

namespace App\Providers;

use App\Services\StoredFile;
use App\Services\StoredPath;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Tables\Columns\Column;
use Illuminate\Support\ServiceProvider;

class FilamentDefaultsServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        // Configure default behaviors for Filament table columns
        Column::configureUsing(function (Column $column): void {
            $column
                ->toggleable()
                ->searchable()
                ->sortable();
        });

        // Restore Filament 3 behavior: layout components span full width by default
        Fieldset::configureUsing(fn (Fieldset $fieldset) => $fieldset->columnSpanFull());
        Grid::configureUsing(fn (Grid $grid) => $grid->columnSpanFull());
        Section::configureUsing(fn (Section $section) => $section->columnSpanFull());

        // An upload field gives the browser a link to the file its record names,
        // presigned on S3, so nothing checks it again. Rows saved before upload
        // paths were checked can name any file: only link to the field's own
        // uploads. Without this link Filament gives no open or download link
        // either. The path itself stays in the form and is saved unchanged.
        BaseFileUpload::configureUsing(function (BaseFileUpload $field): void {
            $field->getUploadedFileUsing(static fn (BaseFileUpload $component, string $file, string|array|null $storedFileNames): ?array => StoredPath::isUploadOf($component, $file)
                ? $component->getUploadedFile($file, $storedFileNames)
                : null);

            // The page must not save the path of a file that the disk refused.
            $field->saveUploadedFileUsing(StoredFile::saveUpload(...));
        });
    }
}
