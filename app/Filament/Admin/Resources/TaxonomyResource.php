<?php

namespace App\Filament\Admin\Resources;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Filament\Admin\Resources\TaxonomyResource\Pages;
use App\Filament\Admin\Resources\TaxonomyResource\Pages\CreateTaxonomy;
use App\Filament\Admin\Resources\TaxonomyResource\Pages\EditTaxonomy;
use App\Filament\Admin\Resources\TaxonomyResource\Pages\ListTaxonomies;
use App\Filament\Admin\Resources\TaxonomyResource\RelationManagers\TaxonomyChildrenRelationManager;
use App\Services\TaxonomyService;
use Closure;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class TaxonomyResource extends Resource
{
    protected static ?string $model = Taxonomy::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-tag';

    protected static ?string $navigationLabel = 'Taxonomy Types';

    protected static string|\UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 30;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                self::nameInput()
                    ->unique('taxonomies', 'name', ignoreRecord: true, modifyRuleUsing: fn ($rule) => $rule->whereNull('deleted_at'))
                    ->label('Taxonomy Name')
                    ->helperText('e.g., Department, Scope, Risk Level'),
                Textarea::make('description')
                    ->maxLength(1000)
                    ->columnSpanFull()
                    ->label('Description')
                    ->helperText('Optional description of this taxonomy'),
            ]);
    }

    /**
     * The name of a taxonomy or term. Its slug is made from the name, can be longer ("ß" becomes
     * "ss") and gets a number when it is taken, and has to fit its column of 255 characters too.
     */
    public static function nameInput(): TextInput
    {
        return TextInput::make('name')
            ->required()
            ->maxLength(255)
            ->rule(fn (?Model $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                $isNew = ! $record instanceof Taxonomy || $record->name !== $value;

                if ($isNew && is_string($value) && strlen(Str::slug($value)) > 250) {
                    $fail('This name is too long.');
                }
            });
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable()
                    ->label('Taxonomy Name'),
                TextColumn::make('slug')
                    ->searchable()
                    ->sortable()
                    ->label('Slug'),
                TextColumn::make('children_count')
                    ->searchable(false)
                    ->counts('children')
                    ->label('Terms Count')
                    ->sortable(),
                TextColumn::make('description')
                    ->limit(50)
                    ->tooltip(function (TextColumn $column): ?string {
                        $state = $column->getState();

                        return strlen($state) > 50 ? $state : null;
                    })
                    ->label('Description'),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                self::deleteAction(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    self::deleteBulkAction(),
                ]),
            ]);
    }

    /**
     * Deletes a taxonomy or term with the terms below it, unless it is protected.
     */
    public static function deleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->hidden(fn (Taxonomy $record): bool => TaxonomyService::isProtected($record))
            ->using(fn (Taxonomy $record): bool => TaxonomyService::delete($record));
    }

    public static function deleteBulkAction(): DeleteBulkAction
    {
        return DeleteBulkAction::make()
            ->using(function (DeleteBulkAction $action, Collection $records): void {
                foreach ($records as $record) {
                    if ($record instanceof Taxonomy && ! TaxonomyService::delete($record)) {
                        $action->reportBulkProcessingFailure('protected', 'The application uses some of these taxonomies, so they cannot be deleted.');
                    }
                }
            });
    }

    public static function getRelations(): array
    {
        return [
            TaxonomyChildrenRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTaxonomies::route('/'),
            'create' => CreateTaxonomy::route('/create'),
            // 'view' => Pages\ViewTaxonomy::route('/{record}'),
            'edit' => EditTaxonomy::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->whereNull('parent_id'); // Only show root taxonomies
    }
}
