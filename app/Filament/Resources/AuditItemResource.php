<?php

namespace App\Filament\Resources;

use App\Enums\Applicability;
use App\Enums\Effectiveness;
use App\Enums\WorkflowStatus;
use App\Filament\Exports\AuditItemExporter;
use App\Filament\Resources\AuditItemResource\Pages\CreateAuditItem;
use App\Filament\Resources\AuditItemResource\Pages\EditAuditItem;
use App\Filament\Resources\AuditItemResource\Pages\ListAuditItems;
use App\Filament\Resources\AuditItemResource\Pages\ViewAuditItem;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\Control;
use App\Models\Implementation;
use App\Models\Program;
use App\Models\User;
use Exception;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ExportAction;
use Filament\Actions\ExportBulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AuditItemResource extends Resource
{
    protected static ?string $model = AuditItem::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-inbox-arrow-down';

    protected static string|\UnitEnum|null $navigationGroup = 'Foundations';

    protected static bool $shouldRegisterNavigation = false;

    /**
     * The form of the create page. The edit page has its own, and the view page uses the infolist.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('audit_id')
                    ->label('Audit')
                    ->options(fn (): array => self::auditsOfUser()->orderBy('title')->pluck('title', 'id')->all())
                    ->searchable()
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn (Set $set): mixed => $set('auditable_id', null)),
                Select::make('auditable_id')
                    ->label(fn (Get $get): string => self::chosenAudit($get('audit_id'))?->audit_type === 'implementations' ? 'Implementation' : 'Control')
                    ->options(function (Get $get): array {
                        $audit = self::chosenAudit($get('audit_id'));

                        return $audit === null ? [] : self::subjectsFor($audit)
                            ->orderBy('code')
                            ->get(['id', 'code', 'title'])
                            ->mapWithKeys(fn (Model $subject): array => [$subject->getKey() => self::subjectLabel($subject)])
                            ->all();
                    })
                    ->searchable()
                    ->required(),
                Select::make('user_id')
                    ->label('Assigned To')
                    ->options(fn (): array => User::activeOptions())
                    ->searchable(),
                Select::make('status')
                    ->options(WorkflowStatus::class)
                    ->default(WorkflowStatus::NOTSTARTED)
                    ->required(),
                Select::make('effectiveness')
                    ->options(Effectiveness::class)
                    ->default(Effectiveness::UNKNOWN)
                    ->required(),
                Select::make('applicability')
                    ->options(Applicability::class)
                    ->default(Applicability::APPLICABLE)
                    ->required(),
                RichEditor::make('auditor_notes')
                    ->columnSpanFull()
                    ->maxLength(65535)
                    ->disableToolbarButtons([
                        'image',
                        'attachFiles',
                    ])
                    ->label('Auditor Notes'),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('audit.title')
                    ->label('Audit'),
                TextEntry::make('subject')
                    ->label('Control or Implementation')
                    ->state(fn (AuditItem $record): ?string => $record->auditable === null ? null : self::subjectLabel($record->auditable)),
                TextEntry::make('user.name')
                    ->label('Assigned To'),
                TextEntry::make('status')
                    ->badge(),
                TextEntry::make('effectiveness')
                    ->badge(),
                TextEntry::make('applicability')
                    ->badge(),
                TextEntry::make('auditor_notes')
                    ->label('Auditor Notes')
                    ->html()
                    ->columnSpanFull(),
            ]);
    }

    /**
     * The audits the current user adds items to: those whose team they are on.
     *
     * @return Builder<Audit>
     */
    private static function auditsOfUser(): Builder
    {
        $user = auth()->user();

        return Audit::query()->unless($user->isSuperAdmin(), fn (Builder $query): Builder => $query->where(
            fn (Builder $query): Builder => $query
                ->where('manager_id', $user->id)
                ->orWhereHas('members', fn (Builder $query): Builder => $query->whereKey($user->id))
        ));
    }

    /**
     * The audit chosen in the form. The value comes from the browser, so it can be anything.
     */
    private static function chosenAudit(mixed $id): ?Audit
    {
        $id = filter_var($id, FILTER_VALIDATE_INT);

        return $id === false ? null : self::auditsOfUser()->find($id);
    }

    /**
     * What can still become an item of the audit, by the same rule as in CreateAudit: an audit of
     * implementations takes implementations, a program audit the controls of its program and any
     * other audit a control.
     *
     * @return Builder<Control>|Builder<Implementation>
     */
    public static function subjectsFor(Audit $audit): Builder
    {
        $query = $audit->audit_type === 'implementations' ? Implementation::query() : Control::query();

        if ($audit->audit_type === 'program') {
            $query->whereIntegerInRaw('id', Program::find($audit->program_id)?->getAllControls()->pluck('id') ?? []);
        }

        return $query->whereNotIn('id', $audit->auditItems()
            ->where('auditable_type', $query->getModel()->getMorphClass())
            ->whereNotNull('auditable_id')
            ->select('auditable_id'));
    }

    private static function subjectLabel(Model $subject): string
    {
        return implode(' - ', array_filter([$subject->getAttribute('code'), $subject->getAttribute('title')]));
    }

    /**
     * @throws Exception
     */
    public static function table(Table $table): Table
    {
        return $table
            ->deferLoading()
            ->columns([
                TextColumn::make('audit_id')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('user_id')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('auditable.code')
                    ->label('Code')
                    ->sortable(false)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHasMorph(
                        'auditable',
                        AuditItem::AUDITABLE_TYPES,
                        fn (Builder $query): Builder => $query->where('code', 'like', "%{$search}%")
                    )),
                TextColumn::make('status')
                    ->searchable(),
                TextColumn::make('effectiveness')
                    ->searchable(),
                TextColumn::make('applicability')
                    ->searchable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([
                ExportAction::make()
                    ->authorize('view')
                    ->exporter(AuditItemExporter::class)
                    ->icon('heroicon-o-arrow-down-tray'),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->authorizeIndividualRecords('delete'),
                    ExportBulkAction::make()
                        ->authorize('view')
                        ->exporter(AuditItemExporter::class)
                        ->icon('heroicon-o-arrow-down-tray'),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAuditItems::route('/'),
            'create' => CreateAuditItem::route('/create'),
            'view' => ViewAuditItem::route('/{record}'),
            'edit' => EditAuditItem::route('/{record}/edit'),
        ];
    }

    public static function getWidgets(): array
    {
        return [
        ];
    }
}
