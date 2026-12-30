<?php

namespace App\Filament\Resources\AuditResource\RelationManagers;

use App\Enums\Applicability;
use App\Enums\Effectiveness;
use App\Enums\WorkflowStatus;
use App\Models\AuditItem;
use App\Models\Control;
use App\Models\Implementation;
use App\Services\HtmlSanitizerService;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\HtmlString;

class AuditItemRelationManager extends RelationManager
{
    protected static string $relationship = 'AuditItems';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Control Information')
                    ->schema([
                        Placeholder::make('control_code')
                            ->label('Control Code')
                            ->content(fn (AuditItem $record): string => $record->control->code),
                        Placeholder::make('control_title')
                            ->label('Control Title')
                            ->content(fn (AuditItem $record): string => $record->control->title),
                        Placeholder::make('control_desc')
                            ->label('Control Description')
                            ->extraAttributes(['class' => 'control-description-text'])
                            ->content(fn (AuditItem $record): HtmlString => new HtmlString(app(HtmlSanitizerService::class)->sanitize(optional($record->control)->description)))
                            ->columnSpanFull(),
                        Placeholder::make('control_discussion')
                            ->label('Control Discussion')
                            ->content(fn (AuditItem $record): HtmlString => new HtmlString(app(HtmlSanitizerService::class)->sanitize(optional($record->control)->discussion)))
                            ->columnSpanFull(),

                    ])->columns(2)->collapsible(true),

                Section::make('Evaluation')
                    ->schema([
                        ToggleButtons::make('status')
                            ->label('Status')
                            ->options(WorkflowStatus::class)
                            ->default('Not Started')
                            ->grouped(),
                        ToggleButtons::make('effectiveness')
                            ->label('Effectiveness')
                            ->options(Effectiveness::class)
                            ->default('Not Effective')
                            ->grouped(),
                        ToggleButtons::make('applicability')
                            ->label('Applicability')
                            ->options(Applicability::class)
                            ->default('Applicable')
                            ->grouped(),
                        RichEditor::make('auditor_notes')
                            ->columnSpanFull()
                            ->disableToolbarButtons([
                                'image',
                                'attachFiles',
                            ])
                            ->label('Auditor Notes'),
                    ]),

                Section::make('Audit Evidence')
                    ->schema([

                        // Todo: This can be replaced with a Repeater component when nested relationships are
                        // supported in Filament - potentially in v4.x
                        Placeholder::make('control.implementations')
                            ->label('Documented Implementations')
                            ->content(fn (AuditItem $record): HtmlString => new HtmlString($this->implementationsTable($record)))
                            ->columnSpanFull()
                            ->hintIcon('heroicon-m-question-mark-circle', tooltip: 'Implementations that a related to this control.'),

                        Placeholder::make('data_requests')
                            ->label('Data Requests Issued')
                            ->content(fn (AuditItem $record): HtmlString => new HtmlString($this->dataRequestsTable($record)))
                            ->columnSpanFull()
                            ->hintIcon('heroicon-m-question-mark-circle', tooltip: 'Data Requests that have been issued.'),

                    ])->collapsible(true),
            ]);
    }

    protected function implementationsTable(AuditItem $record): HtmlString
    {
        // Assuming $record->dataRequests returns an array or collection of data
        $dataRequests = $record->control->implementations;

        // Start building the table HTML
        $html = '<table class="table-auto w-full border-collapse border border-gray-200">';
        $html .= '<thead>';
        $html .= '<tr>';
        $html .= '<th class="border px-4 py-2">Code</th>';
        $html .= '<th class="border px-4 py-2">Title</th>';
        $html .= '<th class="border px-4 py-2">Details</th>';
        $html .= '</tr>';
        $html .= '</thead>';
        $html .= '<tbody>';

        // Loop through dataRequests and generate table rows
        foreach ($dataRequests as $request) {
            $html .= '<tr>';
            $html .= '<td class="border px-4 py-2">'.e($request->code).'</td>';
            $html .= '<td class="border px-4 py-2">'.'<a target="_blank" href="'.
                e(route('filament.app.resources.implementations.view', $request->id)).
                '">'.e($request->title).'</a></td>';
            $html .= '<td class="border px-4 py-2">'.app(HtmlSanitizerService::class)->sanitize($request->details).'</td>';
            $html .= '</tr>';
        }

        // Close the table
        $html .= '</tbody>';
        $html .= '</table>';

        // Return the generated HTML as an HtmlString
        return new HtmlString($html);
    }

    protected function dataRequestsTable(AuditItem $record): HtmlString
    {
        // Assuming $record->dataRequests returns an array or collection of data
        $dataRequests = $record->dataRequests;

        // Start building the table HTML
        $html = '<table class="table-auto w-full border-collapse border border-gray-200">';
        $html .= '<thead>';
        $html .= '<tr>';
        $html .= '<th class="border px-4 py-2">Request</th>';
        $html .= '<th class="border px-4 py-2">Response</th>';
        $html .= '<th class="border px-4 py-2">Status</th>';
        $html .= '</tr>';
        $html .= '</thead>';
        $html .= '<tbody>';

        // Loop through dataRequests and generate table rows
        foreach ($dataRequests as $request) {
            $html .= '<tr>';
            $html .= '<td class="border px-4 py-2">'.app(HtmlSanitizerService::class)->sanitize($request->details).'</td>';
            $html .= '<td class="border px-4 py-2">';
            foreach ($request->responses as $r) {
                $html .= '<div>'.app(HtmlSanitizerService::class)->sanitize($r->response).'</div>';
                if (isset($r->attachments)) {
                    foreach ($r->attachments as $attachment) {
                        $html .= '***<a href="#">'.e($attachment->description).'</a>';
                    }
                }
            }

            $html .= '</td>';
            $html .= '<td class="border px-4 py-2">'.e($request->status).'</td>';
            $html .= '</tr>';
        }

        // Close the table
        $html .= '</tbody>';
        $html .= '</table>';

        // Return the generated HTML as an HtmlString
        return new HtmlString($html);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['auditable', 'audit']))
            ->columns([
                TextColumn::make('auditable.type')
                    ->searchable(false)
                    ->getStateUsing(function ($record) {
                        return class_basename($record->auditable);
                    })
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('auditable_type', $direction)),
                TextColumn::make('code')
                    ->getStateUsing(function ($record) {
                        return class_basename($record->auditable?->code);
                    })
                    ->label('Code')
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->whereHasMorph('auditable', ['App\Models\Control', 'App\Models\Implementation'], function (Builder $query, string $type) use ($search) {
                            $query->where('code', 'like', "%{$search}%");
                        });
                    })
                    ->sortable(query: fn (Builder $query, string $direction): Builder => self::orderBySubject($query, 'code', $direction)),
                TextColumn::make('title')
                    ->wrap()
                    ->getStateUsing(function ($record) {
                        return class_basename($record->auditable?->title);
                    })
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->whereHasMorph('auditable', ['App\Models\Control', 'App\Models\Implementation'], function (Builder $query, string $type) use ($search) {
                            $query->where('title', 'like', "%{$search}%");
                        });
                    })
                    ->sortable(query: fn (Builder $query, string $direction): Builder => self::orderBySubject($query, 'title', $direction)),
                TextColumn::make('status')->sortable()->searchable(),
                TextColumn::make('applicability')->sortable()->searchable(),
                TextColumn::make('effectiveness')->sortable()->searchable(),
            ])
            ->recordActions([
                EditAction::make()
                    ->label('Assess control')
                    ->visible(fn (AuditItem $record): bool => $record->audit->status === WorkflowStatus::INPROGRESS)
                    ->url(fn (AuditItem $record): string => route('filament.app.resources.audit-items.edit', ['record' => $record->id])),
            ])
            ->headerActions([
                CreateAction::make()
                    ->authorize(fn (): bool => auth()->user()->can('create', [AuditItem::class, $this->getOwnerRecord()]))
                    ->label('Add More Items')
                    ->modalHeading('Associate Existing Control or Implementation')
                    ->modalSubmitActionLabel('Associate')
                    ->createAnother(false)
                    ->schema([
                        Select::make('auditable_type')
                            ->label('Type')
                            ->options([
                                'control' => 'Control',
                                'implementation' => 'Implementation',
                            ])
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn (Set $set): mixed => $set('auditable_id', null))
                            ->default('control'),
                        Select::make('auditable_id')
                            ->label('Control/Implementation')
                            ->options(fn (Get $get): array => $this->associableSubjects($get('auditable_type'))
                                ?->get(['id', 'code', 'title'])
                                ->mapWithKeys(fn (Model $subject): array => [$subject->getKey() => $subject->getAttribute('code').' - '.$subject->getAttribute('title')])
                                ->all() ?? [])
                            ->searchable()
                            ->required(),
                    ])
                    ->action(function (array $data, RelationManager $livewire) {
                        $audit = $livewire->ownerRecord;

                        $auditItem = new AuditItem([
                            'status' => WorkflowStatus::NOTSTARTED,
                            'applicability' => Applicability::APPLICABLE,
                            'effectiveness' => Effectiveness::UNKNOWN,
                            'audit_id' => $audit->id,
                            'user_id' => $audit->manager_id,
                        ]);

                        $auditItem->auditable()->associate($this->associableSubjects($data['auditable_type'])->findOrFail($data['auditable_id']));
                        $auditItem->save();
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('bulk_edit_status')
                        ->authorizeIndividualRecords('update')
                        ->label('Update Status')
                        ->icon('heroicon-o-pencil-square')
                        ->form([
                            ToggleButtons::make('status')
                                ->label('Status')
                                ->options(WorkflowStatus::class)
                                ->required()
                                ->grouped(),
                        ])
                        ->action(function (Collection $records, array $data): void {
                            $records->each(function (AuditItem $record) use ($data) {
                                $record->update(['status' => $data['status']]);
                            });
                        }),
                    BulkAction::make('bulk_edit_applicability')
                        ->authorizeIndividualRecords('update')
                        ->label('Update Applicability')
                        ->icon('heroicon-o-check-circle')
                        ->form([
                            ToggleButtons::make('applicability')
                                ->label('Applicability')
                                ->options(Applicability::class)
                                ->required()
                                ->grouped(),
                        ])
                        ->action(function (Collection $records, array $data): void {
                            $records->each(function (AuditItem $record) use ($data) {
                                $record->update(['applicability' => $data['applicability']]);
                            });
                        }),
                    BulkAction::make('bulk_edit_effectiveness')
                        ->authorizeIndividualRecords('update')
                        ->label('Update Effectiveness')
                        ->icon('heroicon-o-star')
                        ->form([
                            ToggleButtons::make('effectiveness')
                                ->label('Effectiveness')
                                ->options(Effectiveness::class)
                                ->required()
                                ->grouped(),
                        ])
                        ->action(function (Collection $records, array $data): void {
                            $records->each(function (AuditItem $record) use ($data) {
                                $record->update(['effectiveness' => $data['effectiveness']]);
                            });
                        }),
                    BulkAction::make('bulk_delete')
                        ->authorizeIndividualRecords('delete')
                        ->label('Delete')
                        ->icon('heroicon-o-trash')
                        ->color('danger')
                        ->deselectRecordsAfterCompletion()
                        ->modalHeading(function (Collection $records): string {
                            $itemsWithRequests = $records->filter(fn (AuditItem $item) => $item->dataRequests()->exists());

                            if ($itemsWithRequests->isNotEmpty()) {
                                return 'Cannot Delete - Associated Data Requests Found';
                            }

                            return 'Delete Audit Items';
                        })
                        ->modalDescription(function (Collection $records): HtmlString {
                            $itemsWithRequests = $records->filter(fn (AuditItem $item) => $item->dataRequests()->exists());

                            if ($itemsWithRequests->isEmpty()) {
                                $count = $records->count();

                                return new HtmlString("Are you sure you want to delete {$count} audit item(s)? This action cannot be undone.");
                            }

                            $html = '<div class="text-sm">';
                            $html .= '<p class="text-danger-600 dark:text-danger-400 font-medium mb-3">The following audit items have associated data requests that must be handled:</p>';
                            $html .= '<div class="space-y-3 max-h-64 overflow-y-auto">';

                            foreach ($itemsWithRequests as $item) {
                                $dataRequests = $item->dataRequests;
                                $responseCount = $dataRequests->sum(fn ($dr) => $dr->responses()->count());

                                $html .= '<div class="bg-gray-50 dark:bg-gray-800 p-3 rounded-lg">';
                                $html .= '<p class="font-medium">'.e($item->auditable->code ?? 'N/A').' - '.e($item->auditable->title ?? 'Untitled').'</p>';
                                $html .= '<p class="text-gray-600 dark:text-gray-400">';
                                $html .= $dataRequests->count().' data request(s)';
                                if ($responseCount > 0) {
                                    $html .= ', '.$responseCount.' response(s)';
                                }
                                $html .= '</p>';
                                $html .= '</div>';
                            }

                            $html .= '</div>';
                            $html .= '<p class="mt-4 text-gray-600 dark:text-gray-400">Choose an action below to proceed.</p>';
                            $html .= '</div>';

                            return new HtmlString($html);
                        })
                        ->modalSubmitActionLabel(function (Collection $records): string {
                            $itemsWithRequests = $records->filter(fn (AuditItem $item) => $item->dataRequests()->exists());

                            if ($itemsWithRequests->isNotEmpty()) {
                                return 'Delete Items and All Associated Requests';
                            }

                            return 'Delete';
                        })
                        ->action(function (Collection $records): void {
                            $deletedCount = 0;

                            foreach ($records as $record) {
                                // Its data requests go with it, see AuditItem
                                $record->delete();
                                $deletedCount++;
                            }

                            Notification::make()
                                ->title('Audit items deleted')
                                ->body("{$deletedCount} audit item(s) and their associated data have been deleted.")
                                ->success()
                                ->send();
                        }),
                ]),
            ]);

    }

    /**
     * What can still become an item of this audit, or null for a type that is not offered.
     *
     * @return Builder<Control>|Builder<Implementation>|null
     */
    private function associableSubjects(mixed $type): ?Builder
    {
        $query = match ($type) {
            'control' => Control::query(),
            'implementation' => Implementation::query(),
            default => null,
        };

        return $query?->whereNotIn('id', AuditItem::query()
            ->where('audit_id', $this->getOwnerRecord()->getKey())
            ->where('auditable_type', $query->getModel()->getMorphClass())
            ->whereNotNull('auditable_id')
            ->select('auditable_id'));
    }

    /**
     * Sort audit items by a column of their control or implementation, both kinds together.
     *
     * @param  Builder<AuditItem>  $query
     * @return Builder<AuditItem>
     */
    private static function orderBySubject(Builder $query, string $column, string $direction): Builder
    {
        [$control, $implementation] = array_map(
            fn (Model $subject): QueryBuilder => $subject->newQuery()
                ->select($column)
                ->whereColumn($subject->getQualifiedKeyName(), 'audit_items.auditable_id')
                ->where('audit_items.auditable_type', $subject->getMorphClass())
                ->toBase(),
            [new Control, new Implementation],
        );

        return $query->orderByRaw(
            "coalesce(({$control->toSql()}), ({$implementation->toSql()})) ".($direction === 'desc' ? 'desc' : 'asc'),
            [...$control->getBindings(), ...$implementation->getBindings()],
        );
    }
}
