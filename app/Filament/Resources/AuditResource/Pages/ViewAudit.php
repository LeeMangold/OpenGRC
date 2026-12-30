<?php

namespace App\Filament\Resources\AuditResource\Pages;

use App\Enums\WorkflowStatus;
use App\Filament\Resources\AuditResource;
use App\Filament\Resources\AuditResource\Widgets\TextWidget;
use App\Models\Audit;
use App\Services\AuditWorkflow;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Enums\Size;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class ViewAudit extends ViewRecord
{
    protected static string $resource = AuditResource::class;

    protected function getHeaderWidgets(): array
    {
        $record = $this->getRecord();

        switch ($record->status) {
            case WorkflowStatus::NOTSTARTED:
                $message = 'This audit has not yet been started. The audit manager can use the workflow actions above to set the state
                of this audit.';
                $bgcolor = 'grcblue';
                $fgcolor = 'white';
                $icon = 'heroicon-m-information-circle';
                break;
            case WorkflowStatus::COMPLETED:
                $message = 'This audit has been marked as complete. An administrator will need to reopen the audit if necessary.';
                $bgcolor = 'grcblue';
                $fgcolor = 'white';
                $icon = 'heroicon-m-exclamation-circle';
                break;
            default:
                return [];
        }

        return [
            TextWidget::make([
                'message' => $message,
                'bg_color' => $bgcolor,
                'fg_color' => $fgcolor,
                'icon' => $icon,
            ]),
        ];
    }

    /**
     * The buttons go by the audit as this request has read it. Somebody else can be faster.
     */
    private function changeStatus(Audit $record, WorkflowStatus $status): void
    {
        try {
            AuditWorkflow::transition($record, $status, auth()->user());
        } catch (AuthorizationException|ValidationException $exception) {
            Notification::make()
                ->title('The status was not changed')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->redirectRoute('filament.app.resources.audits.view', $record);
    }

    protected function getHeaderActions(): array
    {
        $record = $this->record;

        return [
            EditAction::make()
                ->label('Edit')
                ->icon('heroicon-m-pencil')
                ->size(Size::Small)
                ->color('primary')
                ->button(),
            ActionGroup::make([
                Action::make('ActionsButton')
                    ->authorize('transition')
                    ->label('Transition to In Progress')
                    ->size(Size::Small)
                    ->color('primary')
                    ->requiresConfirmation()
                    ->modalHeading('Begin Audit')
                    ->modalDescription('Are you sure you want to begin this audit?')
                    ->modalSubmitActionLabel('Yes, start the audit!')
                    ->disabled(function (Audit $record, $livewire) {

                        if ($record->manager_id != auth()->id()) {
                            return true; // Disable if not the audit manager
                        }

                        if ($record->status == WorkflowStatus::INPROGRESS) {
                            return true; // Disable if already in progress
                        }

                        return AuditWorkflow::refusal($record, WorkflowStatus::INPROGRESS, auth()->user()) !== null;
                    })
                    ->action(fn (Audit $record) => $this->changeStatus($record, WorkflowStatus::INPROGRESS)),
                Action::make('complete_audit')
                    ->authorize('transition')
                    ->label('Transition to Complete')
                    ->color('primary')
                    ->requiresConfirmation()
                    ->modalHeading('Complete Audit')
                    ->modalDescription('Are you sure you want to complete this audit? Ths can only be undone by an administrator.')
                    ->modalSubmitActionLabel('Yes, complete this audit!')
                    ->modalIconColor('danger')
                    ->disabled(function (Audit $record, $livewire) {
                        if ($record->manager_id != auth()->id()) {
                            return true; // Disable if not the audit manager
                        }

                        return AuditWorkflow::refusal($record, WorkflowStatus::COMPLETED, auth()->user()) !== null;
                    })
                    ->action(function (Audit $record) {
                        try {
                            $this->changeStatus($record, WorkflowStatus::COMPLETED);
                        } catch (Throwable $exception) {
                            report($exception);

                            Notification::make()
                                ->title('The audit was not completed')
                                ->body('The final audit report could not be made or saved, so the audit is still in progress. Please try again, or ask an administrator to check the file storage.')
                                ->danger()
                                ->persistent()
                                ->send();
                        }
                    }),
                Action::make('take_ownership')
                    ->authorize(fn (): bool => auth()->user()->hasRole('Super Admin'))
                    ->label('Take Ownership')
                    ->color('primary')
                    ->requiresConfirmation()
                    ->modalHeading('Take Ownership')
                    ->modalDescription('You will become the audit manager. The current manager will remain on the audit as an additional member.')
                    ->modalSubmitActionLabel('Yes, take ownership')
                    ->visible(fn (Audit $record) => auth()->user()->hasRole('Super Admin') && $record->manager_id != auth()->id())
                    ->action(function (Audit $record, $livewire) {
                        $previousManagerId = $record->manager_id;

                        $record->update(['manager_id' => auth()->id()]);
                        $record->members()->detach(auth()->id());

                        if ($previousManagerId) {
                            $record->members()->syncWithoutDetaching([$previousManagerId]);
                        }

                        Notification::make()
                            ->title('You are now the audit manager')
                            ->success()
                            ->send();

                        $livewire->redirectRoute('filament.app.resources.audits.view', $record);
                    }),

            ])
                ->label('Workflow')
                ->icon('heroicon-m-ellipsis-vertical')
                ->size(Size::Small)
                ->color('primary')
                ->button(),
            ActionGroup::make([
                Action::make('ReportsButton')
                    ->authorize('export')
                    ->label('Download Audit Report')
                    ->size(Size::Small)
                    ->color('primary')
                    ->disabled(function (Audit $record) {
                        $record->load('members');
                        if ($record->status == WorkflowStatus::NOTSTARTED) {
                            return true;
                        } elseif ($record->manager_id != auth()->id() && $record->members->doesntContain(auth()->user())) {
                            return true;
                        } else {
                            return false;
                        }
                    })
                    ->action(function (Audit $audit, $livewire) {
                        if ($audit->status == WorkflowStatus::COMPLETED) {
                            $filepath = "audit_reports/AuditReport-{$this->record->id}.pdf";
                            $storage = Storage::disk(config('filesystems.default'));
                            if ($storage->exists($filepath)) {
                                $fileContents = $storage->get($filepath);

                                return response()->streamDownload(
                                    function () use ($fileContents) {
                                        echo $fileContents;
                                    },
                                    "AuditReport-{$audit->id}.pdf",
                                    ['Content-Type' => 'application/pdf']
                                );
                            } else {
                                return Notification::make()
                                    ->title('Error')
                                    ->body('The final audit report is not available until the audit has been completed.')
                                    ->danger()
                                    ->send();
                            }
                        } else {
                            $auditItems = $audit->auditItems;
                            $reportTemplate = 'reports.audit';
                            if ($audit->audit_type == 'implementations') {
                                $reportTemplate = 'reports.implementation-report';
                            }
                            $pdf = Pdf::loadView($reportTemplate, ['audit' => $audit, 'auditItems' => $auditItems]);

                            return response()->streamDownload(
                                function () use ($pdf) {
                                    echo $pdf->output();
                                },
                                "DRAFT-AuditReport-{$audit->id}.pdf",
                                ['Content-Type' => 'application/pdf']
                            );
                        }
                    }),
            ])
                ->label('Reports')
                ->icon('heroicon-m-ellipsis-vertical')
                ->size(Size::Small)
                ->color('primary')
                ->button(),
        ];
    }
}
