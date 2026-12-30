<?php

namespace App\Filament\Vendor\Resources\SurveyResource\Pages;

use App\Enums\QuestionType;
use App\Enums\SurveyStatus;
use App\Filament\Concerns\SavesSurveyAnswers;
use App\Filament\Vendor\Resources\SurveyResource;
use App\Models\Survey;
use App\Models\SurveyQuestion;
use App\Notifications\DropdownNotification;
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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;

/**
 * @property-read Schema $form
 */
class RespondToSurvey extends Page implements HasForms
{
    use InteractsWithForms;
    use SavesSurveyAnswers;

    protected static string $resource = SurveyResource::class;

    protected string $view = 'filament.vendor.pages.respond-to-survey';

    #[Locked]
    public Survey|Model|int|string|null $record = null;

    public ?array $data = [];

    public function mount(int|string $record): void
    {
        // Use Filament's record resolution method instead of direct find
        $this->record = $this->resolveRecord($record);

        if (! $this->ensureCanRespond()) {
            return;
        }

        // Load existing answers
        $this->loadExistingAnswers();
    }

    /**
     * Runs on every request after the first one, so a page that is still open stops
     * showing the survey as soon as the user loses access to it.
     */
    public function hydrate(): void
    {
        $this->authorizedRecord();
    }

    /**
     * The respondent of the survey and the users of its vendor may answer it.
     */
    protected function mayRespond(Survey $survey): bool
    {
        return Auth::guard('vendor')->user()?->can('update', $survey) ?? false;
    }

    protected function openStatuses(): array
    {
        return [SurveyStatus::SENT, SurveyStatus::IN_PROGRESS];
    }

    protected function cannotModifyNotice(): Notification
    {
        return Notification::make()
            ->title(__('Survey cannot be modified'))
            ->body(__('This survey has already been completed or is not available for response.'))
            ->warning();
    }

    protected function requiredMissingNotice(): Notification
    {
        return Notification::make()
            ->title(__('Required questions not answered'))
            ->body(__('Please answer all required questions before submitting.'))
            ->danger();
    }

    protected function attachmentDirectory(): string
    {
        return 'survey-attachments';
    }

    protected function attachmentUploader(): ?int
    {
        return null;
    }

    protected function resolveRecord(int|string $key): Model
    {
        // Bypass the resource's getEloquentQuery and find directly
        // We'll verify access manually in mount()
        return Survey::findOrFail($key);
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
                    'yes' => 'Yes',
                    'no' => 'No',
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
                ->directory($this->attachmentDirectory())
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
                ->label('Additional Comments')
                ->placeholder('Add any additional context or notes...')
                ->rows(2)
                ->maxLength(2000)
                ->columnSpanFull();
        }

        return Fieldset::make("Question {$number}")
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
        if (! $this->saveDraft()) {
            return;
        }

        Notification::make()
            ->title('Progress saved')
            ->body('Your responses have been saved. You can continue later.')
            ->success()
            ->send();
    }

    public function submit(): void
    {
        if (! $this->saveSubmission()) {
            return;
        }

        $requiresManualScoring = $this->record->status === SurveyStatus::PENDING_SCORING;

        if (! $requiresManualScoring) {
            // Calculate risk score
            $scoringService = new VendorRiskScoringService;
            $scoringService->calculateSurveyScore($this->record);

            // Also update vendor's overall risk score
            if ($this->record->vendor) {
                $scoringService->calculateVendorScore($this->record->vendor);
            }
        }

        // Notify the user who created/sent the survey
        if ($this->record->createdBy) {
            $surveyTitle = $this->record->display_title;
            $respondentName = $this->record->respondent_name ?? $this->record->respondent_email ?? 'A vendor';

            // Build URL manually since we're in the vendor panel context
            $actionUrl = $requiresManualScoring
                ? url("/app/surveys/{$this->record->id}/score")
                : url("/app/surveys/{$this->record->id}");

            $this->record->createdBy->notify(new DropdownNotification(
                title: 'Survey Submitted',
                body: "{$respondentName} has submitted the survey: {$surveyTitle}",
                icon: $requiresManualScoring ? 'heroicon-o-clipboard-document-check' : 'heroicon-o-check-circle',
                color: $requiresManualScoring ? 'warning' : 'success',
                actionUrl: $actionUrl,
                actionLabel: $requiresManualScoring ? 'Score Survey' : 'View Survey'
            ));
        }

        Notification::make()
            ->title(__('Survey submitted'))
            ->body(__('Thank you! Your survey response has been submitted successfully.'))
            ->success()
            ->send();

        $this->redirect(SurveyResource::getUrl('view', ['record' => $this->record]));
    }

    public function getTitle(): string
    {
        return 'Respond to Survey';
    }

    public function getSubheading(): ?string
    {
        return $this->record->template->title ?? '';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label('Back to Surveys')
                ->icon('heroicon-o-arrow-left')
                ->color('gray')
                ->url(SurveyResource::getUrl('index')),
        ];
    }

    protected function getFormActions(): array
    {
        return [
            Action::make('save')
                ->label('Save Progress')
                ->icon('heroicon-o-bookmark')
                ->color('gray')
                ->action('save'),
            Action::make('submit')
                ->label('Submit Survey')
                ->icon('heroicon-o-paper-airplane')
                ->color('primary')
                ->action('submit')
                ->requiresConfirmation()
                ->modalHeading('Submit Survey')
                ->modalDescription('Are you sure you want to submit this survey? You will not be able to make changes after submission.')
                ->modalSubmitActionLabel('Yes, submit survey'),
        ];
    }
}
