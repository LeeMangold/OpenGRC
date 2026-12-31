<?php

namespace App\Filament\Resources\TrustCenterAccessRequestResource\Pages;

use App\Filament\Resources\TrustCenterAccessRequestResource;
use App\Mail\TrustCenterAccessApprovedMail;
use App\Mail\TrustCenterAccessRejectedMail;
use App\Services\MailFailure;
use App\Support\ColumnRange;
use Exception;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Mail;

class ViewTrustCenterAccessRequest extends ViewRecord
{
    protected static string $resource = TrustCenterAccessRequestResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('approve')
                ->authorize('update')
                ->label(__('Approve'))
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->requiresConfirmation()
                ->schema([
                    Textarea::make('review_notes')
                        ->rule(ColumnRange::textRule(...))
                        ->label(__('Notes (Optional)'))
                        ->rows(3),
                ])
                ->action(function (array $data) {
                    $this->record->approve(auth()->user(), $data['review_notes'] ?? null);

                    try {
                        Mail::to($this->record->requester_email)->send(new TrustCenterAccessApprovedMail($this->record));

                        Notification::make()
                            ->title(__('Access Approved'))
                            ->body(__('Access approved and email sent to :email', ['email' => $this->record->requester_email]))
                            ->success()
                            ->send();
                    } catch (Exception $e) {
                        Notification::make()
                            ->title(__('Access Approved'))
                            ->body(__('The access was approved.').' '.MailFailure::report($e, __('Please copy the access link from the request and send it yourself, or ask an administrator to check the mail settings.')))
                            ->warning()
                            ->send();
                    }

                    return redirect(TrustCenterAccessRequestResource::getUrl('view', ['record' => $this->record]));
                })
                ->visible(fn () => $this->record->isPending()),
            Action::make('reject')
                ->authorize('update')
                ->label(__('Reject'))
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->requiresConfirmation()
                ->schema([
                    Textarea::make('review_notes')
                        ->rule(ColumnRange::textRule(...))
                        ->label(__('Reason for Rejection'))
                        ->rows(3),
                ])
                ->action(function (array $data) {
                    $this->record->reject(auth()->user(), $data['review_notes'] ?? null);

                    try {
                        Mail::to($this->record->requester_email)->send(new TrustCenterAccessRejectedMail($this->record));

                        Notification::make()
                            ->title(__('Access Rejected'))
                            ->body(__('Request rejected and email sent to :email', ['email' => $this->record->requester_email]))
                            ->success()
                            ->send();
                    } catch (Exception $e) {
                        Notification::make()
                            ->title(__('Access Rejected'))
                            ->body(__('The request was rejected.').' '.MailFailure::report($e, __('Please inform the requester yourself, or ask an administrator to check the mail settings.')))
                            ->warning()
                            ->send();
                    }

                    return redirect(TrustCenterAccessRequestResource::getUrl('view', ['record' => $this->record]));
                })
                ->visible(fn () => $this->record->isPending()),
            Action::make('revoke')
                ->authorize('update')
                ->label(__('Revoke Access'))
                ->icon('heroicon-o-no-symbol')
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading(__('Revoke Access'))
                ->modalDescription(__('Are you sure you want to revoke this user\'s access? Their magic link will be invalidated immediately.'))
                ->schema([
                    Textarea::make('review_notes')
                        ->rule(ColumnRange::textRule(...))
                        ->label(__('Reason for Revocation (Optional)'))
                        ->rows(3),
                ])
                ->action(function (array $data) {
                    $this->record->revoke(auth()->user(), $data['review_notes'] ?? null);

                    Notification::make()
                        ->title(__('Access Revoked'))
                        ->body(__('Access has been revoked for :name', ['name' => $this->record->requester_name]))
                        ->success()
                        ->send();

                    return redirect(TrustCenterAccessRequestResource::getUrl('view', ['record' => $this->record]));
                })
                ->visible(fn () => $this->record->isApproved()),
            DeleteAction::make(),
        ];
    }
}
