<?php

namespace App\Filament\Resources\AuditResource\Pages;

use App\Enums\WorkflowStatus;
use App\Filament\Resources\AuditResource;
use App\Filament\Resources\AuditResource\Widgets\TextWidget;
use App\Models\Audit;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Enums\Size;
use Illuminate\Support\Facades\Storage;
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

                        if (auth()->user()->hasRole('Super Admin')) {
                            return false; // Enable for Super Admin
                        }

                        if ($record->manager_id == auth()->id() && $record->status != WorkflowStatus::COMPLETED) {
                            return false; // Enable for Audit Manager
                        }

                        if ($record->status == WorkflowStatus::COMPLETED && auth()->user()->hasRole('Super Admin')) {
                            return false; // Enable for super admin when status is COMPLETED
                        }

                        return true; // Disable for everyone else

                    })
                    ->action(function (Audit $record, $livewire) {
                        $record->update(['status' => WorkflowStatus::INPROGRESS]);
                        $livewire->redirectRoute('filament.app.resources.audits.view', $record);
                    }),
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

                        if (auth()->user()->hasRole('Super Admin')) {
                            return false; // Enable for Super Admin
                        }

                        if ($record->manager_id != auth()->id()) {
                            return true; // Disable if not the audit manager
                        }

                        if ($record->status == WorkflowStatus::INPROGRESS) {
                            return false; // Disable if already in progress
                        }

                        return true;
                    })
                    ->action(function (Audit $record, $livewire) {
                        try {
                            AuditResource::completeAudit($record);
                        } catch (Throwable $exception) {
                            report($exception);

                            Notification::make()
                                ->title('The audit was not completed')
                                ->body('The final audit report could not be made or saved, so the audit is still in progress. Please try again, or ask an administrator to check the file storage.')
                                ->danger()
                                ->persistent()
                                ->send();

                            return;
                        }

                        $livewire->redirectRoute('filament.app.resources.audits.view', $record);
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
