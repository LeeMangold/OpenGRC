<?php

namespace App\Filament\Resources\SurveyResource\Pages;

use App\Enums\QuestionType;
use App\Enums\SurveyStatus;
use App\Filament\Concerns\WarnsThatChangesClearApproval;
use App\Filament\Resources\SurveyResource;
use App\Filament\Resources\VendorResource;
use App\Models\Survey;
use App\Models\SurveyAnswer;
use App\Models\SurveyQuestion;
use App\Services\HtmlSanitizerService;
use App\Services\SurveyAttachmentSync;
use App\Services\VendorRiskScoringService;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/**
 * @property-read Schema $form
 */
class RespondToSurveyInternal extends Page implements HasForms
{
    use InteractsWithForms;
    use WarnsThatChangesClearApproval;

    protected static string $resource = SurveyResource::class;

    protected string $view = 'filament.pages.respond-to-survey-internal';

    public Survey|Model|int|string|null $record = null;

    public ?array $data = [];

    public function mount(int|string $record): void
    {
        $this->record = Survey::findOrFail($record);

        // Check if user has permission
        if (! auth()->user()->can('Update Surveys')) {
            abort(403);
        }

        // Check if survey can be responded to
        if (! in_array($this->record->status, [SurveyStatus::DRAFT, SurveyStatus::SENT, SurveyStatus::IN_PROGRESS])) {
            Notification::make()
                ->title(__('Survey cannot be modified'))
                ->body(__('This survey has already been completed or is not available for response.'))
                ->warning()
                ->send();

            $this->redirect(SurveyResource::getUrl('view', ['record' => $this->record]));

            return;
        }

        // Load existing answers
        $this->loadExistingAnswers();
    }

    protected function loadExistingAnswers(): void
    {
        $data = [];

        foreach ($this->record->template->questions as $question) {
            $answer = $this->record->answers()
                ->where('survey_question_id', $question->id)
                ->first();

            if ($answer) {
                // For file questions, load attachment paths
                if ($question->question_type === QuestionType::FILE) {
                    $data["question_{$question->id}"] = SurveyAttachmentSync::formPaths($answer);
                } else {
                    $data["question_{$question->id}"] = $answer->answer_value;
                }
                $data["comment_{$question->id}"] = $answer->comment;
            }
        }

        $this->data = $data;
        $this->form->fill($this->data);
    }

    public function form(Schema $form): Schema
    {
        $questions = $this->record->template->questions()->orderBy('sort_order')->get();

        $schema = [];

        foreach ($questions as $index => $question) {
            $schema[] = $this->buildQuestionField($question, $index + 1);
        }

        return $form
            ->components([
                Section::make($this->record->template->title)
                    ->description(new HtmlString(app(HtmlSanitizerService::class)->sanitize($this->record->template->description)))
                    ->schema($schema),
            ])
            ->statePath('data');
    }

    protected function buildQuestionField(SurveyQuestion $question, int $number): Fieldset
    {
        $fieldName = "question_{$question->id}";
        $commentName = "comment_{$question->id}";

        $fields = [];

        // Main question field based on type
        $field = match ($question->question_type) {
            QuestionType::TEXT => TextInput::make($fieldName)
                ->label("Q{$number}: {$question->question_text}")
                ->helperText($question->help_text)
                ->required($question->is_required)
                ->maxLength(1000),

            QuestionType::LONG_TEXT => Textarea::make($fieldName)
                ->label("Q{$number}: {$question->question_text}")
                ->helperText($question->help_text)
                ->required($question->is_required)
                ->rows(4)
                ->maxLength(10000),

            QuestionType::BOOLEAN => Radio::make($fieldName)
                ->label("Q{$number}: {$question->question_text}")
                ->helperText($question->help_text)
                ->required($question->is_required)
                ->options([
                    'yes' => __('Yes'),
                    'no' => __('No'),
                ])
                ->inline(),

            QuestionType::SINGLE_CHOICE => Radio::make($fieldName)
                ->label("Q{$number}: {$question->question_text}")
                ->helperText($question->help_text)
                ->required($question->is_required)
                ->options($this->getOptionsFromQuestion($question)),

            QuestionType::MULTIPLE_CHOICE => CheckboxList::make($fieldName)
                ->label("Q{$number}: {$question->question_text}")
                ->helperText($question->help_text)
                ->required($question->is_required)
                ->options($this->getOptionsFromQuestion($question)),

            QuestionType::FILE => FileUpload::make($fieldName)
                ->saveUploadedFileUsing(SurveyAttachmentSync::storeUpload(...))
                ->label("Q{$number}: {$question->question_text}")
                ->helperText($question->help_text)
                ->required($question->is_required)
                ->disk(config('filesystems.default'))
                ->directory('survey-attachments')
                ->visibility('private')
                ->preventFilePathTampering(allowFilePathUsing: fn (string $file): bool => $this->record instanceof Survey
                    && SurveyAttachmentSync::isAttached($this->record, $question, $file))
                ->maxSize(10240), // 10MB

            default => TextInput::make($fieldName)
                ->label("Q{$number}: {$question->question_text}")
                ->helperText($question->help_text)
                ->required($question->is_required),
        };

        $fields[] = $field->columnSpanFull();

        // Add comment field if allowed
        if ($question->allow_comments) {
            $fields[] = Textarea::make($commentName)
                ->label(__('Additional Comments'))
                ->placeholder(__('Add any additional context or notes...'))
                ->rows(2)
                ->maxLength(2000)
                ->columnSpanFull();
        }

        return Fieldset::make(__('Question :number', ['number' => $number]))
            ->schema($fields)
            ->columnSpanFull();
    }

    protected function getOptionsFromQuestion(SurveyQuestion $question): array
    {
        $options = $question->options ?? [];
        $result = [];

        foreach ($options as $option) {
            $label = $option['label'] ?? $option;
            $result[$label] = $label;
        }

        return $result;
    }

    public function save(): void
    {
        abort_unless(auth()->user()->can('Update Surveys'), 403);

        // Refuse a bad new upload or a comment that is too long before anything is saved or deleted.
        SurveyAttachmentSync::validateDraft($this->form);

        $data = $this->form->getRawState();

        // Update status to in progress if it was draft or sent
        if (in_array($this->record->status, [SurveyStatus::DRAFT, SurveyStatus::SENT])) {
            $this->record->update(['status' => SurveyStatus::IN_PROGRESS]);
        }

        // Save each answer
        foreach ($this->record->template->questions as $question) {
            $fieldName = "question_{$question->id}";
            $commentName = "comment_{$question->id}";

            $answerValue = $data[$fieldName] ?? null;
            $comment = $data[$commentName] ?? null;

            // Handle file uploads separately
            if ($question->question_type === QuestionType::FILE) {
                $answer = SurveyAnswer::updateOrCreate(
                    [
                        'survey_id' => $this->record->id,
                        'survey_question_id' => $question->id,
                    ],
                    [
                        'answer_value' => null, // File references stored in attachments table
                        'comment' => $comment,
                    ]
                );

                SurveyAttachmentSync::syncDraft($answer, $this->form, $fieldName, 'survey-attachments', auth()->id());
            } else {
                SurveyAnswer::updateOrCreate(
                    [
                        'survey_id' => $this->record->id,
                        'survey_question_id' => $question->id,
                    ],
                    [
                        'answer_value' => $answerValue,
                        'comment' => $comment,
                    ]
                );
            }
        }

        Notification::make()
            ->title(__('Progress saved'))
            ->body(__('Your responses have been saved. You can continue later.'))
            ->success()
            ->send();
    }

    /**
     * Sync file attachments for a survey answer.
     *
     * @param  list<string>  $freshPaths  paths this request stored from new uploads
     */
    protected function syncFileAttachments(SurveyAnswer $answer, mixed $filePaths, array $freshPaths): void
    {
        SurveyAttachmentSync::sync($answer, $filePaths, $freshPaths, 'survey-attachments', auth()->id());
    }

    public function submit(): void
    {
        abort_unless(auth()->user()->can('Update Surveys'), 403);

        // Raw form state (statePath 'data') before getState() stores new uploads,
        // to tell the stored uploads apart from paths the client submitted.
        $rawState = $this->data ?? [];
        $data = $this->form->getState();

        if (! SurveyAttachmentSync::uploadsAreStored($this->record, $this->form, $rawState)) {
            return;
        }

        // Validate required questions
        $missingRequired = [];
        foreach ($this->record->template->questions as $question) {
            if ($question->is_required) {
                $fieldName = "question_{$question->id}";
                $value = $data[$fieldName] ?? null;

                if ($value === null || $value === '' || (is_array($value) && empty($value))) {
                    $missingRequired[] = $question->question_text;
                }
            }
        }

        if (! empty($missingRequired)) {
            Notification::make()
                ->title(__('Required questions not answered'))
                ->body(__('Please answer all required questions before submitting.'))
                ->danger()
                ->send();

            return;
        }

        // Save all answers
        foreach ($this->record->template->questions as $question) {
            $fieldName = "question_{$question->id}";
            $commentName = "comment_{$question->id}";

            $answerValue = $data[$fieldName] ?? null;
            $comment = $data[$commentName] ?? null;

            // Handle file uploads separately
            if ($question->question_type === QuestionType::FILE) {
                $answer = SurveyAnswer::updateOrCreate(
                    [
                        'survey_id' => $this->record->id,
                        'survey_question_id' => $question->id,
                    ],
                    [
                        'answer_value' => null, // File references stored in attachments table
                        'comment' => $comment,
                    ]
                );

                $this->syncFileAttachments($answer, $answerValue, SurveyAttachmentSync::freshPaths($rawState[$fieldName] ?? null, $answerValue));
            } else {
                SurveyAnswer::updateOrCreate(
                    [
                        'survey_id' => $this->record->id,
                        'survey_question_id' => $question->id,
                    ],
                    [
                        'answer_value' => $answerValue,
                        'comment' => $comment,
                    ]
                );
            }
        }

        // Check if there are TEXT/LONG_TEXT questions with risk_weight > 0 that need manual scoring
        $requiresManualScoring = $this->record->template->questions()
            ->whereIn('question_type', [QuestionType::TEXT, QuestionType::LONG_TEXT])
            ->where('risk_weight', '>', 0)
            ->exists();

        if ($requiresManualScoring) {
            // Set status to pending scoring
            $this->record->update([
                'status' => SurveyStatus::PENDING_SCORING,
                'completed_at' => now(),
            ]);

            Notification::make()
                ->title(__('Assessment submitted'))
                ->body(__('The assessment has been submitted but requires manual scoring for open-ended questions.'))
                ->warning()
                ->send();

            $this->redirect(SurveyResource::getUrl('score', ['record' => $this->record]));

            return;
        }

        // No manual scoring needed - mark as completed
        $this->record->update([
            'status' => SurveyStatus::COMPLETED,
            'completed_at' => now(),
        ]);

        // Calculate risk score
        $scoringService = new VendorRiskScoringService;
        $riskScore = $scoringService->calculateSurveyScore($this->record);

        // Also update vendor's overall risk score
        if ($this->record->vendor) {
            $scoringService->calculateVendorScore($this->record->vendor);
        }

        if ($riskScore === null) {
            Notification::make()
                ->title(__('Assessment submitted'))
                ->body(__('The internal assessment has been completed, but no risk score was calculated because the survey template has no weighted questions. Set question weights under Vendor Management → Survey Templates.'))
                ->warning()
                ->send();
        } else {
            Notification::make()
                ->title(__('Assessment submitted'))
                ->body(__('The internal assessment has been completed. Risk score: :score/100', ['score' => $riskScore]))
                ->success()
                ->send();
        }

        $this->redirect(SurveyResource::getUrl('view', ['record' => $this->record]));
    }

    public function getTitle(): string
    {
        return __('Internal Assessment');
    }

    public function getSubheading(): ?string
    {
        $vendor = $this->record->vendor?->name ?? __('No vendor');

        return $this->approvalWarning($this->record) ?? $this->record->template->title.' - '.$vendor;
    }

    public function getBreadcrumbs(): array
    {
        // If this survey is associated with a vendor, navigate back to vendor
        if ($this->record->vendor_id) {
            return [
                VendorResource::getUrl() => __('Vendors'),
                VendorResource::getUrl('view', ['record' => $this->record->vendor_id]) => $this->record->vendor?->name ?? __('Vendor'),
                SurveyResource::getUrl('view', ['record' => $this->record]) => $this->record?->display_title ?? 'Survey',
                __('Respond'),
            ];
        }

        return [
            SurveyResource::getUrl() => __('Surveys'),
            SurveyResource::getUrl('view', ['record' => $this->record]) => $this->record?->display_title ?? 'Survey',
            __('Respond'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label(__('Back'))
                ->icon('heroicon-o-arrow-left')
                ->color('gray')
                ->url(SurveyResource::getUrl('view', ['record' => $this->record])),
        ];
    }

    protected function getFormActions(): array
    {
        return [
            Action::make('save')
                ->authorize(fn (): bool => auth()->user()->can('Update Surveys'))
                ->label(__('Save Progress'))
                ->icon('heroicon-o-bookmark')
                ->color('gray')
                ->action('save'),
            Action::make('submit')
                ->authorize(fn (): bool => auth()->user()->can('Update Surveys'))
                ->label(__('Submit Assessment'))
                ->icon('heroicon-o-check-circle')
                ->color('primary')
                ->action('submit')
                ->requiresConfirmation()
                ->modalHeading(__('Submit Assessment'))
                ->modalDescription(__('Are you sure you want to submit this assessment? You will not be able to make changes after submission.'))
                ->modalSubmitActionLabel(__('Yes, submit assessment')),
        ];
    }
}
