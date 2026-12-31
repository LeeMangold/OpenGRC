<?php

namespace App\Services;

use App\Enums\SurveyStatus;
use App\Enums\SurveyType;
use App\Filament\Resources\SurveyResource;
use App\Mail\SurveyInvitationMail;
use App\Models\Survey;
use App\Models\SurveyTemplate;
use App\Models\Vendor;
use App\Support\ColumnRange;
use Exception;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Mail;

class VendorAssessmentService
{
    /**
     * Assessing a vendor creates a survey for it. People who maintain vendors may do that as well
     * as people who create surveys: fresh installs grant the survey permissions to nobody.
     */
    public static function canAssess(Vendor $vendor): bool
    {
        $user = auth()->user();

        return $user !== null && ($user->can('update', $vendor) || $user->can('create', Survey::class));
    }

    /**
     * Get the form schema for the Assess Risk action.
     */
    public static function getAssessRiskFormSchema(): array
    {
        return [
            Radio::make('assessment_type')
                ->label(__('Assessment Type'))
                ->options([
                    'internal' => __('Internal Assessment - Complete the assessment yourself'),
                    'external' => __('Send Survey - Send to vendor contact to complete'),
                ])
                ->default('internal')
                ->required()
                ->live(),
            Select::make('survey_template_id')
                ->label(__('Survey Template'))
                ->options(SurveyTemplate::forVendorAssessment()->pluck('title', 'id'))
                ->helperText(__('Only vendor assessment survey templates are listed. Configure question weights under Vendor Management → Survey Templates.'))
                ->searchable()
                ->required(),
            TextInput::make('respondent_email')
                ->label(__('Respondent Email'))
                ->email()
                ->required(fn (Get $get) => $get('assessment_type') === 'external')
                ->visible(fn (Get $get) => $get('assessment_type') === 'external')
                ->helperText(__('The email address to send the survey to')),
            TextInput::make('respondent_name')
                ->label(__('Respondent Name'))
                ->maxLength(255)
                ->visible(fn (Get $get) => $get('assessment_type') === 'external')
                ->helperText(__('Name of the person completing the survey')),
            DatePicker::make('due_date')
                ->minDate(ColumnRange::DATE_MIN)
                ->maxDate(ColumnRange::DATE_MAX)
                ->label(__('Due Date'))
                ->native(false),
        ];
    }

    /**
     * Handle the Assess Risk action for a vendor.
     *
     * @return RedirectResponse|null
     */
    public static function handleAssessRisk(Vendor $vendor, array $data)
    {
        $isInternal = $data['assessment_type'] === 'internal';

        $survey = Survey::create([
            'survey_template_id' => $data['survey_template_id'],
            'vendor_id' => $vendor->id,
            'type' => SurveyType::VENDOR_ASSESSMENT,
            'respondent_email' => $isInternal ? null : $data['respondent_email'],
            'respondent_name' => $isInternal ? null : ($data['respondent_name'] ?? null),
            'assigned_to_id' => $isInternal ? auth()->id() : null,
            'due_date' => $data['due_date'] ?? null,
            'status' => $isInternal ? SurveyStatus::DRAFT : SurveyStatus::SENT,
            'created_by_id' => auth()->id(),
        ]);

        if ($isInternal) {
            Notification::make()
                ->title(__('Assessment Created'))
                ->body(__('Internal assessment created. Click to begin.'))
                ->success()
                ->send();

            return redirect(SurveyResource::getUrl('respond-internal', ['record' => $survey]));
        }

        try {
            Mail::send(new SurveyInvitationMail($survey));

            Notification::make()
                ->title(__('Survey Sent'))
                ->body(__('Survey invitation sent to :email', ['email' => $data['respondent_email']]))
                ->success()
                ->send();
        } catch (Exception $e) {
            Notification::make()
                ->title(__('Survey Created'))
                ->body(__('The survey was created and marked as sent.').' '.MailFailure::report($e, __('Please use "Resend Invitation" to try again, or ask an administrator to check the mail settings.')))
                ->warning()
                ->send();
        }

        return null;
    }
}
