<?php

namespace App\Filament\Resources\AuditResource\Pages;

use App\Filament\Resources\AuditResource;
use App\Models\Audit;
use App\Models\User;
use App\Support\ColumnRange;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

class EditAudit extends EditRecord
{
    private const TEAM_HELP = 'Only the audit manager can change this.';

    protected static string $resource = AuditResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
            ForceDeleteAction::make(),
            RestoreAction::make(),
        ];
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Edit Audit Details')
                    ->columns(2)
                    ->schema([
                        TextInput::make('title')
                            ->hint('Give the audit a distinctive title.')
                            ->required()
                            ->columns(1)
                            ->placeholder('2023 SOC 2 Type II Audit')
                            ->columnSpanFull()
                            ->maxLength(255),
                        Select::make('manager_id')
                            ->label('Audit Manager')
                            ->hint('Who will be managing this audit?')
                            ->options(User::optionsWithDeactivated())
                            ->disabled(fn (Audit $record): bool => ! self::canManageTeam($record))
                            ->helperText(fn (Audit $record): ?string => self::canManageTeam($record) ? null : self::TEAM_HELP)
                            ->columns(1)
                            ->searchable(),
                        Select::make('members')
                            ->relationship(
                                'members',
                                'name',
                                fn (Builder $query) => $query->withTrashed()->whereNotNull('name'),
                            )
                            ->getOptionLabelFromRecordUsing(fn (User $record): string => $record->trashed() ? "{$record->name} (Deactivated)" : $record->name)
                            ->label('Additional Members')
                            ->hint('Who else should have full access to the Audit?')
                            ->disabled(fn (Audit $record): bool => ! self::canManageTeam($record))
                            ->helperText(fn (Audit $record): string => self::canManageTeam($record) ? 'Note: You don\'t need to add evidence people who are only fulfilling requests here.' : self::TEAM_HELP)
                            ->preload()
                            ->columns(1)
                            ->multiple()
                            ->searchable(),
                        Textarea::make('description')
                            ->columnSpanFull(),
                        DatePicker::make('start_date')
                            ->minDate(ColumnRange::DATE_MIN)
                            ->maxDate(ColumnRange::DATE_MAX)
                            ->default(now())
                            ->required(),
                        DatePicker::make('end_date')
                            ->minDate(ColumnRange::DATE_MIN)
                            ->maxDate(ColumnRange::DATE_MAX)
                            ->default(now()->addDays(30))
                            ->required(),
                        AuditResource::taxonomySelect('Department', 'department')
                            ->nullable()
                            ->columnSpan(1),
                        AuditResource::taxonomySelect('Scope', 'scope')
                            ->nullable()
                            ->columnSpan(1),
                    ]),
            ]);
    }

    /**
     * Somebody else can become the manager while this request runs, so the form decides about the
     * team by the manager there is now, who stays until the save is done. The lock has to be the
     * first query of the transaction, or MySQL shows the audit as it was before. Only the manager is
     * taken over: a save writes what differs from the record, so it would undo other new values.
     */
    protected function beforeValidate(): void
    {
        $current = Audit::query()->lockForUpdate()->findOrFail($this->getRecord()->getKey());

        /** @var Audit $record */
        $record = $this->getRecord();
        $record->manager_id = $current->manager_id;
        $record->syncOriginalAttribute('manager_id');
    }

    private static function canManageTeam(Audit $audit): bool
    {
        return auth()->user()?->can('manageTeam', $audit) ?? false;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', [$this->record]);
    }
}
