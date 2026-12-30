<?php

namespace App\Filament\Resources;

use App\Enums\ResponseStatus;
use App\Filament\Forms\Components\ShownRecordsRepeater;
use App\Filament\Resources\DataRequestResponseResource\Pages\EditDataRequestResponse;
use App\Filament\Resources\DataRequestResponseResource\Pages\ListDataRequestResponses;
use App\Filament\Resources\DataRequestResponseResource\Pages\ViewDataRequestResponse;
use App\Models\Control;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\DataRequestResponsePolicy;
use App\Models\Policy;
use App\Services\HtmlSanitizerService;
use App\Services\StoredFile;
use App\Support\ColumnRange;
use Exception;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ViewField;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class DataRequestResponseResource extends Resource
{
    /**
     * Request attribute listing the attachment paths stored from uploads in
     * the current request.
     */
    private const STORED_UPLOADS = 'data_request_response.stored_uploads';

    protected static ?string $model = DataRequestResponse::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static bool $shouldRegisterNavigation = false;

    public static function form(Schema $schema): Schema
    {

        return $schema
            ->components([
                Section::make('Evidence Requested')
                    ->columnSpanFull()
                    ->columns(2)
                    ->schema([
                        Placeholder::make('request.dataRequest.audit.name')
                            ->content(fn ($record) => $record->dataRequest->audit->title ?? 'No audit name available')
                            ->label('Audit Name'),
                        Placeholder::make('dataRequest.code')
                            ->content(fn ($record) => $record->dataRequest->code ?? 'No code')
                            ->label('Request Code'),
                        Section::make('Data Request Details')
                            ->columnSpanFull()
                            ->schema([
                                Placeholder::make('request.dataRequest.details')
                                    ->content(fn ($record) => new HtmlString($record->dataRequest->details !== null ? app(HtmlSanitizerService::class)->sanitize($record->dataRequest->details) : 'No details available'))
                                    ->label('')
                                    ->columnSpanFull(),
                            ]),
                        Section::make(function ($record) {
                            // Check if any audit items are Controls
                            $hasControl = $record->dataRequest->auditItems->contains(function ($item) {
                                return $item->auditable_type === Control::class;
                            });

                            // Fallback to single relationship
                            if (! $hasControl && $record->dataRequest->auditItem) {
                                $hasControl = $record->dataRequest->auditItem->auditable_type === Control::class;
                            }

                            return $hasControl ? 'Control Details' : 'Implementation Details';
                        })
                            ->columnSpanFull()
                            ->collapsible()
                            ->collapsed(function ($record) {
                                // Only collapse for Controls, expand for Implementations
                                $hasControl = $record->dataRequest->auditItems->contains(function ($item) {
                                    return $item->auditable_type === Control::class;
                                });

                                if (! $hasControl && $record->dataRequest->auditItem) {
                                    $hasControl = $record->dataRequest->auditItem->auditable_type === Control::class;
                                }

                                return $hasControl;
                            })
                            ->schema([
                                Placeholder::make('request.dataRequest.auditItems.info')
                                    ->content(function ($record) {
                                        // Try many-to-many relationship first
                                        $items = $record->dataRequest->auditItems->map(function ($item) {
                                            if ($item->auditable) {
                                                $code = $item->auditable->code ?? '';
                                                $title = $item->auditable->title ?? '';
                                                // Implementation uses 'details', Control uses 'description'
                                                $details = $item->auditable->details ?? $item->auditable->description ?? '';

                                                $output = '';
                                                if ($code) {
                                                    $output .= '<strong>Code:</strong> '.e($code).'<br>';
                                                }
                                                if ($title) {
                                                    $output .= '<strong>Title:</strong> '.e($title).'<br>';
                                                }
                                                if ($details) {
                                                    $output .= '<strong>Details:</strong> '.app(HtmlSanitizerService::class)->sanitize($details);
                                                }

                                                return $output;
                                            }

                                            return null;
                                        })->filter()->all();

                                        // Fallback to single relationship for backwards compatibility
                                        if (empty($items) && $record->dataRequest->auditItem?->auditable) {
                                            $auditable = $record->dataRequest->auditItem->auditable;
                                            $code = $auditable->code ?? '';
                                            $title = $auditable->title ?? '';
                                            // Implementation uses 'details', Control uses 'description'
                                            $details = $auditable->details ?? $auditable->description ?? '';

                                            $output = '';
                                            if ($code) {
                                                $output .= '<strong>Code:</strong> '.e($code).'<br>';
                                            }
                                            if ($title) {
                                                $output .= '<strong>Title:</strong> '.e($title).'<br>';
                                            }
                                            if ($details) {
                                                $output .= '<strong>Details:</strong> '.app(HtmlSanitizerService::class)->sanitize($details);
                                            }
                                            $items = [$output];
                                        }

                                        return new HtmlString(! empty($items) ? implode('<hr class="my-4">', $items) : 'No details available');
                                    })
                                    ->label('')
                                    ->columnSpanFull(),
                            ]),
                        Section::make('Current Implementations')
                            ->columnSpanFull()
                            ->collapsible()
                            ->visible(function ($record) {
                                // Check if any audit items are Controls with implementations
                                foreach ($record->dataRequest->auditItems as $item) {
                                    if ($item->auditable_type === Control::class && $item->auditable?->implementations->isNotEmpty()) {
                                        return true;
                                    }
                                }

                                // Fallback to single relationship
                                if ($record->dataRequest->auditItem) {
                                    $auditItem = $record->dataRequest->auditItem;
                                    if ($auditItem->auditable_type === Control::class && $auditItem->auditable?->implementations->isNotEmpty()) {
                                        return true;
                                    }
                                }

                                return false;
                            })
                            ->schema([
                                Placeholder::make('implementations')
                                    ->content(function ($record) {
                                        $implementations = collect();

                                        // Gather implementations from all Control audit items
                                        foreach ($record->dataRequest->auditItems as $item) {
                                            if ($item->auditable_type === Control::class && $item->auditable) {
                                                $implementations = $implementations->merge($item->auditable->implementations);
                                            }
                                        }

                                        // Fallback to single relationship
                                        if ($implementations->isEmpty() && $record->dataRequest->auditItem) {
                                            $auditItem = $record->dataRequest->auditItem;
                                            if ($auditItem->auditable_type === Control::class && $auditItem->auditable) {
                                                $implementations = $auditItem->auditable->implementations;
                                            }
                                        }

                                        $items = $implementations->unique('id')->map(function ($impl) {
                                            $output = '';
                                            if ($impl->code) {
                                                $output .= '<strong>Code:</strong> '.e($impl->code).'<br>';
                                            }
                                            if ($impl->title) {
                                                $output .= '<strong>Title:</strong> '.e($impl->title).'<br>';
                                            }
                                            if ($impl->details) {
                                                $output .= '<strong>Details:</strong> '.app(HtmlSanitizerService::class)->sanitize($impl->details);
                                            }

                                            return $output;
                                        })->filter()->all();

                                        return new HtmlString(! empty($items) ? implode('<hr class="my-4">', $items) : 'No implementations available');
                                    })
                                    ->label('')
                                    ->columnSpanFull(),
                            ]),
                    ]),
                Section::make('Response')
                    ->columnSpanFull()
                    ->schema([
                        RichEditor::make('response')
                            ->maxLength(65535)
                            ->rule(ColumnRange::textRule(...))
                            ->disableToolbarButtons([
                                'image',
                                'attachFiles',
                            ])
                            ->required(function ($get, $record) {
                                if (is_null($record)) {
                                    return false;
                                }
                                $auditManagerId = $record->manager_id ?: 0;
                                $currentUserId = auth()->id();

                                return $currentUserId !== $auditManagerId;
                            }),

                        ShownRecordsRepeater::make('attachments')
                            ->relationship('attachments')
                            // These decide who may read the file, so they never come from the browser.
                            ->mutateRelationshipDataBeforeCreateUsing(fn (array $data, DataRequestResponse $record): array => [
                                ...$data,
                                'audit_id' => DataRequest::findOrFail($record->data_request_id)->audit_id,
                                'uploaded_by' => auth()->id(),
                            ])
                            ->columnSpanFull()
                            ->columns()
                            ->schema([
                                Textarea::make('description')
                                    ->maxLength(1024)
                                    ->required(),
                                FileUpload::make('file_path')
                                    // The relationship repeater validates each item again after
                                    // its uploads are stored, so also accept a path stored by this
                                    // field earlier in the same request.
                                    ->preventFilePathTampering(allowFilePathUsing: fn (string $file): bool => in_array($file, request()->attributes->get(self::STORED_UPLOADS, []), true))
                                    ->saveUploadedFileUsing(function (FileUpload $component, TemporaryUploadedFile $file): ?string {
                                        $path = StoredFile::saveUpload($component, $file);

                                        if ($path !== null) {
                                            request()->attributes->set(self::STORED_UPLOADS, [...request()->attributes->get(self::STORED_UPLOADS, []), $path]);
                                        }

                                        return $path;
                                    })
                                    ->label('File')
                                    ->required()
                                    ->preserveFilenames()
                                    ->disk(setting('storage.driver', 'private'))
                                    ->directory('data-request-attachments')
                                    ->storeFileNamesIn('file_name')
                                    ->visibility('private')
                                    ->downloadable()
                                    ->openable()
                                    // No deleteUploadedFileUsing(): it runs on the remove click, before
                                    // Save, so leaving the page would lose evidence still on record.
                                    ->deletable()
                                    ->reorderable()
                                    ->maxSize(10240) // 2MB max (matches PHP upload_max_filesize)
                                    ->getUploadedFileNameForStorageUsing(function ($file) {
                                        $random = Str::random(8);

                                        return $random.'-'.$file->getClientOriginalName();
                                    }),
                            ]),

                        ShownRecordsRepeater::make('policyAttachments')
                            ->relationship('policyAttachments')
                            // Someone else may have attached the policy after the page was opened.
                            ->mutateRelationshipDataBeforeCreateUsing(fn (array $data, DataRequestResponse $record): ?array => $record->policyAttachments()->where('policy_id', $data['policy_id'])->exists() ? null : $data)
                            ->mutateRelationshipDataBeforeSaveUsing(fn (array $data, DataRequestResponsePolicy $record): ?array => DataRequestResponsePolicy::query()
                                ->whereKeyNot($record->getKey())
                                ->where('data_request_response_id', $record->data_request_response_id)
                                ->where('policy_id', $data['policy_id'])
                                ->exists() ? null : $data)
                            ->label('Policy Evidence')
                            ->columnSpanFull()
                            ->columns()
                            ->schema([
                                Select::make('policy_id')
                                    ->label('Policy')
                                    ->options(fn (?Model $record): array => self::policyOptions($record instanceof DataRequestResponsePolicy ? $record : null))
                                    ->searchable()
                                    ->required()
                                    ->preload(),
                                Textarea::make('description')
                                    ->label('Relevance Description')
                                    ->helperText('Explain how this policy serves as evidence')
                                    ->maxLength(1024)
                                    ->required(),
                            ])
                            ->addActionLabel('Attach Policy')
                            ->defaultItems(0)
                            ->reorderable(false),

                    ]),
                Section::make('Comments')
                    ->columnSpanFull()
                    ->collapsible()
                    ->schema([
                        ViewField::make('comments')
                            ->view('filament.forms.components.inline-comments')
                            ->dehydrated(false),
                    ]),
            ]);
    }

    /**
     * The policies that can be attached. An attachment also offers the policy it already has when
     * that one is in the trash, so that the rest of the response can still be saved.
     *
     * @return array<int, string>
     */
    private static function policyOptions(?DataRequestResponsePolicy $attachment): array
    {
        return Policy::withTrashed()
            ->select(['id', 'code', 'name', 'deleted_at'])
            ->where(fn (Builder $query) => $query->whereNull('deleted_at')->orWhere('id', $attachment?->getOriginal('policy_id')))
            ->get()
            ->mapWithKeys(fn (Policy $policy): array => [$policy->id => "({$policy->code}) {$policy->name}".($policy->trashed() ? ' (Deleted)' : '')])
            ->all();
    }

    /**
     * @throws Exception
     */
    public static function table(Table $table): Table
    {
        return $table
            ->deferLoading()
            ->columns([
                TextColumn::make('dataRequest.details')
                    ->label('Data Request Details')
                    ->wrap()
                    ->html()
                    ->limit(200),
                TextColumn::make('requester.name')
                    ->label('Requester')
                    ->formatStateUsing(fn ($record): string => $record->requester?->displayName() ?? ''),
                TextColumn::make('requestee.name')
                    ->label('Requestee')
                    ->formatStateUsing(fn ($record): string => $record->requestee?->displayName() ?? ''),
                TextColumn::make('status')
                    ->badge()
                    ->label('Status'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(ResponseStatus::class)
                    ->label('Status'),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDataRequestResponses::route('/'),
            'edit' => EditDataRequestResponse::route('/{record}/edit'),
            'view' => ViewDataRequestResponse::route('/{record}'),
        ];
    }
}
