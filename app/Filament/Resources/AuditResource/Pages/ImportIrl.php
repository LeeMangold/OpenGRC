<?php

namespace App\Filament\Resources\AuditResource\Pages;

use App\Filament\Resources\AuditResource;
use App\Models\AuditItem;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\User;
use App\Support\ColumnRange;
use Closure;
use Exception;
use Filament\Actions\Concerns\HasWizard;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use League\Csv\Reader;

/**
 * @property mixed $form
 */
class ImportIrl extends Page implements HasForms
{
    use HasWizard, InteractsWithForms, InteractsWithRecord;

    protected static string $resource = AuditResource::class;

    protected string $view = 'filament.resources.audit-resource.pages.import-irl';

    protected static ?string $title = 'IRL Import Wizard';

    public ?array $data = [];

    public ?array $irlData = [];

    public ?array $errorData = [];

    protected $except = ['form'];

    public $irl_file;

    public $currentDataRequests;

    public $auditItems;

    public $controlCodes;

    public $users;

    public ?array $finalData = [];

    public ?string $irl_file_path;

    public ?string $irl_file_contents;

    public bool $isIrlFileValid = false;

    public bool $isProcessing = false;

    public ?string $error_string = null;

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);

        abort_unless(auth()->user()->can('importRequests', $this->record), 403);

        $this->form->fill();
    }

    /**
     * What the rows of the file are checked against.
     */
    private function loadAuditData(): void
    {
        $this->users = User::optionsWithDeactivated();
        $this->currentDataRequests = DataRequest::query()->where('audit_id', $this->record->id)->get();
        $this->auditItems = $this->record->auditItems()->with('auditable')->get();
        $this->controlCodes = $this->auditItems->mapWithKeys(fn (AuditItem $item): array => [$item->id => $item->auditable?->getAttribute('code')])->all();
    }

    /**
     * The audit items whose control or implementation has this code. It can be more than one,
     * because two standards can use the same code. The codes are compared as text: 1.1 is not 1.10.
     *
     * @return list<int>
     */
    private function itemsWithCode(string $code): array
    {
        return array_keys($this->controlCodes, $code, true);
    }

    public function form(Schema $schema): Schema
    {
        $this->loadAuditData();
        $template_url = '/resources/irl-template.csv';

        return $schema
            ->components([
                Wizard::make([
                    Step::make('IRL File')
                        ->id('irl-file')
                        ->icon('heroicon-m-document')
                        ->completedIcon('heroicon-m-check')
                        ->schema([
                            Placeholder::make('Introduction')
                                ->columnSpanFull()
                                ->label(new HtmlString('
                                        <p><strong>Information Request List(IRL) Import Wizard</strong></p>'))
                                ->content(new HtmlString("<p>An Information Request List (IRL), sometimes called a Prepared by Client (PBC) list, is a detailed document outlining 
                                                                the specific records, evidence, and data that auditors require to conduct an effective audit. If you have received an 
                                                                IRL from your auditor, you can upload it here to create or update data requests for this audit. Make sure your IRL 
                                                                uses the template provided to ensure a successful import.</p>
                                                                <p class='mt-3'><a class='underline text-grcblue-400' href='$template_url'>IRL Template Download</a></p>")),
                            FileUpload::make('irl_file')
                                ->required()
                                ->label('IRL File')
                                ->storeFiles(false)
                                ->acceptedFileTypes(['text/csv'])
                                ->rules([])
                                ->loadingIndicatorPosition('right')
                                ->helperText(fn () => $this->isProcessing ? 'Processing file, please wait...' : ($this->isIrlFileValid ? 'File processed successfully. Click Next to continue.' : 'Upload a CSV file to begin processing.'))
                                ->afterStateUpdated(function ($state, Get $get) {
                                    if ($state) {
                                        $this->isProcessing = true;
                                        $this->isIrlFileValid = false;
                                        $this->dispatch('processing-started');

                                        // Read file contents directly - Livewire stores in livewire-tmp directory
                                        try {
                                            // $state is a TemporaryUploadedFile - read contents directly
                                            // Use the get() method on the TemporaryUploadedFile object
                                            $this->irl_file_contents = $state->get();

                                            if (empty($this->irl_file_contents)) {
                                                $this->addError('irl_file', 'The uploaded file is empty. Please choose another file.');
                                            }
                                        } catch (Exception $e) {
                                            report($e);
                                            $this->irl_file_contents = null;
                                            $this->addError('irl_file', 'The uploaded file could not be read. Please upload it again, or ask an administrator to check the file storage.');
                                        }

                                        $this->isIrlFileValid = ! empty($this->irl_file_contents) && $this->validateIrlFile() && $this->validateIrlFileData();

                                        $this->isProcessing = false;
                                        $this->dispatch('processing-completed');
                                    }
                                }),
                        ])
                        ->afterValidation(function () {
                            if ($this->isProcessing || ! $this->isIrlFileValid) {
                                throw new Halt;
                            }
                        }),
                    Step::make('Review Data')
                        ->icon('heroicon-m-document-check')
                        ->schema([
                            Placeholder::make('Changes to be made')
                                ->columnSpanFull()
                                ->label(new HtmlString('
                                        <p><strong>Changes to be made</strong></p>'))
                                ->content(new HtmlString($this->finalData))
                                ->view('filament.resources.audit-resource.pages.import-irl-table', [
                                    'data' => $this->finalData ?? [],
                                    'users' => $this->users ?? [],
                                    'currentDataRequests' => $this->currentDataRequests ?? [],
                                    'auditItems' => $this->auditItems ?? [],
                                ]),
                        ]),
                ])
                    ->submitAction(new HtmlString('<button class="fi-btn relative grid-flow-col items-center justify-center font-semibold outline-none transition duration-75 focus-visible:ring-2 rounded-lg fi-color-custom fi-btn-color-primary fi-color-primary fi-size-md fi-btn-size-md gap-1.5 px-3 py-2 text-sm inline-grid shadow-sm bg-custom-600 text-white hover:bg-custom-500 focus-visible:ring-custom-500/50 dark:bg-custom-500 dark:hover:bg-custom-400 dark:focus-visible:ring-custom-400/50 fi-ac-action fi-ac-btn-action" style="--c-400:var(--primary-400);--c-500:var(--primary-500);--c-600:var(--primary-600);" type="submit">Import IRL Requests</button>')),
            ]);
    }

    public function validateIrlFile(): bool
    {
        abort_unless(auth()->user()->can('importRequests', $this->record), 403);

        try {
            // Create CSV reader from string content instead of file path
            $reader = Reader::createFromString($this->irl_file_contents);
            $reader->setHeaderOffset(0);
            $headers = $reader->getHeader();
            $normalizedHeaders = array_map(function ($header) {
                return strtolower(trim($header));
            }, $headers);
            $requiredHeaders = [
                'audit id',
                'request id',
                'request code',
                'control code',
                'details',
                'assigned to',
                'due on',
            ];
            $missingHeaders = array_diff($requiredHeaders, $normalizedHeaders);

            if (! empty($missingHeaders)) {
                $err = new HtmlString('IRL File missing fields: '.implode(', ', $missingHeaders).'<br><br>Please use the provided template and reupload your IRL');
                $this->addError('irl_file', $err);

                return false;
            } else {
                $this->resetErrorBag('irl_file');
                $this->irlData = iterator_to_array($reader->getRecords());

                return true;
            }

        } catch (Exception $e) {
            report($e);
            $this->addError('irl_file', 'The file could not be read as CSV. Please check that it uses the provided template and that no column name appears twice, and upload it again.');

            return false;
        }
    }

    public function validateIrlFileData(): bool
    {
        abort_unless(auth()->user()->can('importRequests', $this->record), 403);

        $has_errors = false;
        $error_array = [];

        try {
            $this->finalData = [];
            foreach ($this->irlData as $index => $row) {
                // Stop processing if we already have 5 errors to prevent UI hang
                if (count($error_array) >= 5) {
                    break;
                }

                // Skip empty rows (rows with only empty values or commas)
                $nonEmptyValues = array_filter($row, function ($value) {
                    return ! empty(trim($value));
                });
                if (empty($nonEmptyValues)) {
                    continue;
                }

                $rowHasErrors = false;
                $finalRecord = [];

                // If the request exists, update it
                if ($this->currentDataRequests->where('id', $row['Request ID'])->count() > 0) {
                    $finalRecord['_ACTION'] = 'UPDATE';
                    $finalRecord['Request ID'] = $row['Request ID'];
                } // else, create it
                else {
                    $finalRecord['_ACTION'] = 'CREATE';
                    $finalRecord['Request ID'] = null;
                }
                // Add Request Code
                $finalRecord['Request Code'] = $row['Request Code'] ?? null;

                // Validate that the IRL is for this audit only
                if ($row['Audit ID'] != $this->record->id) {
                    //                    $this->addError('irl_file', "Row $index: 'audit id' must match the ID of the current audit. <br> Please correct and re-upload the IRL file.");
                    //                    $this->addError('irl_file',
                    //                        new HtmlString("Row $index: 'audit id' must match the ID of the current audit."));
                    $error_array[] = "Row $index: Audit ID must match the ID of the current audit.";
                    $rowHasErrors = true;
                    $finalRecord['Audit ID'] = 'Invalid Audit ID';
                } else {
                    $finalRecord['Audit ID'] = $row['Audit ID'];
                }

                // Validate the user is a real user
                if (! array_key_exists($row['Assigned To'], $this->users)) {
                    $error_array[] = "Row $index: no user with the id of ".$row['Assigned To'];
                    $rowHasErrors = true;
                    $finalRecord['Assigned To'] = 'Unknown User';
                } else {
                    $finalRecord['Assigned To'] = $this->users[$row['Assigned To']];
                    $finalRecord['Assigned To ID'] = (int) $row['Assigned To'];
                }

                // Validate the control exists by control code (supports comma-separated list)
                $controlCodes = array_map('trim', explode(',', $row['Control Code']));
                $invalidCodes = [];
                $ambiguousCodes = [];
                foreach ($controlCodes as $code) {
                    $matches = count($this->itemsWithCode($code));
                    if ($matches === 0) {
                        $invalidCodes[] = $code;
                    } elseif ($matches > 1) {
                        $ambiguousCodes[] = $code;
                    }
                }

                if (! empty($invalidCodes)) {
                    $rowHasErrors = true;
                    $finalRecord['Control Code'] = 'Control Code Not In Audit: '.implode(', ', $invalidCodes);
                    $error_array[] = "Row $index: no control with the code(s): ".implode(', ', $invalidCodes);
                } elseif (! empty($ambiguousCodes)) {
                    $rowHasErrors = true;
                    $finalRecord['Control Code'] = 'Control Code Not Unique In Audit: '.implode(', ', $ambiguousCodes);
                    $error_array[] = "Row $index: more than one item of this audit has the code(s): ".implode(', ', $ambiguousCodes);
                } else {
                    $finalRecord['Control Code'] = $row['Control Code'];
                }

                // If $row["Details"] is empty error
                if (empty($row['Details'])) {
                    //                    $this->addError('irl_file', "Row $index: 'details' cannot be empty.");
                    $error_array[] = "Row $index: 'details' cannot be empty.";
                    $rowHasErrors = true;
                    $finalRecord['Details'] = 'Details Cannot Be Empty';
                } else {
                    $finalRecord['Details'] = $row['Details'];
                }

                // Gracefully handle date formatting - auto-format single digit months/days
                $dueDate = trim($row['Due On']);

                // Try to auto-format dates like "1/5/2024" to "01/05/2024"
                if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $dueDate, $matches)) {
                    $month = str_pad($matches[1], 2, '0', STR_PAD_LEFT);
                    $day = str_pad($matches[2], 2, '0', STR_PAD_LEFT);
                    $year = $matches[3];
                    $formattedDate = "$month/$day/$year";

                    // Validate the formatted date
                    if (! checkdate((int) $month, (int) $day, (int) $year)) {
                        $rowHasErrors = true;
                        $finalRecord['Due On'] = 'Invalid Date Format';
                        $error_array[] = "Row $index: 'due on' must be a valid date in mm/dd/yyyy format.";
                    } elseif (! Carbon::createFromFormat('!m/d/Y', $formattedDate)->between(ColumnRange::TIMESTAMP_MIN, ColumnRange::TIMESTAMP_MAX)) {
                        $rowHasErrors = true;
                        $finalRecord['Due On'] = 'Invalid Date';
                        $error_array[] = "Row $index: 'due on' must be a date from 01/02/1970 to 01/17/2038.";
                    } else {
                        $finalRecord['Due On'] = $formattedDate;
                    }
                } else {
                    $rowHasErrors = true;
                    $finalRecord['Due On'] = 'Invalid Date Format';
                    $error_array[] = "Row $index: 'due on' must be a valid date in mm/dd/yyyy format.";
                }

                if ($rowHasErrors) {
                    $has_errors = true;
                    $finalRecord['_ACTION'] = 'ERROR';
                }

                $this->finalData[] = $finalRecord;
            }

            if ($has_errors) {
                $this->isIrlFileValid = false;

                // Show errors and indicate if processing was stopped early
                $displayErrors = $error_array;
                if (count($error_array) >= 5) {
                    $totalRows = count($this->irlData);
                    $processedRows = count($this->finalData);
                    $displayErrors[] = "Processing stopped after {$processedRows} of {$totalRows} rows due to multiple errors. Please fix the above errors and try again.";
                }

                $this->error_string = implode(' | ', $displayErrors);
                $this->addError('irl_file', $this->error_string);

                return false;
            }

            return true;

        } catch (Exception $e) {
            report($e);
            $this->addError('irl_file', 'The rows of the file could not be checked, so nothing was imported. Please check that the column names are written exactly as in the provided template, and upload it again.');

            Notification::make()
                ->title('The rows of the file could not be checked')
                ->danger()
                ->send();

            return false;
        }
    }

    public function getFormActions(): array
    {
        return [

        ];
    }

    public function save()
    {
        abort_unless(auth()->user()->can('importRequests', $this->record), 403);

        $this->loadAuditData();

        // The rows come from the browser, and the audit may have changed since the preview, so the
        // check of the preview is not enough.
        $rows = Validator::make(['rows' => $this->finalData ?? []], [
            'rows.*._ACTION' => ['required', Rule::in(['CREATE', 'UPDATE'])],
            'rows.*.Request ID' => ['required_if:rows.*._ACTION,UPDATE', 'nullable', 'integer'],
            'rows.*.Request Code' => ['nullable', 'string', 'max:255'],
            'rows.*.Control Code' => ['bail', 'required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                foreach (array_map('trim', explode(',', $value)) as $code) {
                    $matches = count($this->itemsWithCode($code));

                    if ($matches !== 1) {
                        $fail($matches === 0 ? 'A control is not part of this audit.' : "More than one item of this audit has the code {$code}.");
                    }
                }
            }],
            'rows.*.Details' => ['required', 'string'],
            'rows.*.Assigned To ID' => ['bail', 'required', 'integer', Rule::in(array_keys($this->users))],
            'rows.*.Due On' => ['required', 'string', 'regex:#^(\d{2}/\d{2}/\d{4}|\d{4}-\d{2}-\d{2})$#D', 'date', 'after_or_equal:'.ColumnRange::TIMESTAMP_MIN, 'before_or_equal:'.ColumnRange::TIMESTAMP_MAX],
        ], [
            'rows.*._ACTION' => 'A row is marked as an error.',
            'rows.*.Request ID' => 'A request ID is missing or not a number.',
            'rows.*.Request Code' => 'A request code can have at most 255 characters.',
            'rows.*.Control Code.required' => 'A control is not part of this audit.',
            'rows.*.Control Code.string' => 'A control is not part of this audit.',
            'rows.*.Details' => 'A row has no details.',
            'rows.*.Assigned To ID' => 'A person that a request is assigned to was not found.',
            'rows.*.Due On' => "Every 'due on' must be a date from 01/02/1970 to 01/17/2038.",
        ]);

        if ($rows->fails()) {
            Notification::make()
                ->title('Nothing was imported, because the file has invalid rows.')
                ->body(implode(' ', array_unique($rows->errors()->all())))
                ->danger()
                ->send();

            return;
        }

        // All rows or none: a refused row must not leave a request without its response.
        DB::transaction(function (): void {
            foreach ($this->finalData as $row) {
                if ($row['_ACTION'] == 'CREATE') {
                    // Handle multiple control codes (comma-separated)
                    $controlCodes = array_map('trim', explode(',', $row['Control Code']));

                    // Collect audit item IDs for all control codes
                    $auditItemIds = [];
                    foreach ($controlCodes as $controlCode) {
                        $auditItemIds = [...$auditItemIds, ...$this->itemsWithCode($controlCode)];
                    }

                    // Create a single data request
                    $dataRequest = new DataRequest;
                    $dataRequest->audit_id = $this->getRecord()->getKey();
                    $dataRequest->details = $row['Details'];
                    $dataRequest->assigned_to_id = (int) $row['Assigned To ID'];
                    $dataRequest->created_by_id = auth()->id();
                    $dataRequest->code = $row['Request Code'] ?? null;
                    $dataRequest->save();

                    // Attach all audit items to this data request
                    $dataRequest->auditItems()->attach(array_unique($auditItemIds));

                    // Create a Matching DataRequestResponse
                    $dataRequestResponse = new DataRequestResponse;
                    $dataRequestResponse->data_request_id = $dataRequest->id;
                    $dataRequestResponse->requester_id = auth()->id();
                    $dataRequestResponse->requestee_id = $dataRequest->assigned_to_id;
                    $dataRequestResponse->due_at = $row['Due On'];
                    $dataRequestResponse->save();

                } elseif ($row['_ACTION'] == 'UPDATE') {
                    // The rows come from the browser, so a request of another audit must not be found.
                    $dataRequest = DataRequest::where('audit_id', $this->getRecord()->getKey())->findOrFail($row['Request ID']);
                    $dataRequest->details = $row['Details'];
                    $dataRequest->assigned_to_id = (int) $row['Assigned To ID'];
                    $dataRequest->code = $row['Request Code'] ?? $dataRequest->code;
                    $dataRequest->save();

                    $dataRequestResponse = $dataRequest->responses()->first();
                    if ($dataRequestResponse) {
                        $dataRequestResponse->data_request_id = $dataRequest->id;
                        $dataRequestResponse->requestee_id = $dataRequest->assigned_to_id;
                        $dataRequestResponse->due_at = $row['Due On'];
                        $dataRequestResponse->save();
                    }

                }
            }
        });

        Notification::make()
            ->title('IRL Requests Imported Successfully')
            ->success()
            ->send();

        return redirect()->route('filament.app.resources.audits.view', $this->record->id);

    }

    protected function onValidationError(ValidationException $exception): void
    {
        Notification::make()
            ->title($exception->getMessage())
            ->danger()
            ->send();
    }
}
