<?php

namespace App\Filament\Resources\DataRequestResponseResource\Pages;

use App\Enums\ResponseStatus;
use App\Filament\Concerns\RemembersShownRecords;
use App\Filament\Resources\DataRequestResponseResource;
use App\Models\DataRequestResponse;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;

class EditDataRequestResponse extends EditRecord
{
    use RemembersShownRecords;

    /**
     * The attachments and their files that were removed on the page stay when the rest of the save fails.
     */
    protected ?bool $hasDatabaseTransactions = true;

    protected static string $resource = DataRequestResponseResource::class;

    protected static ?string $title = 'Evidence Response';

    protected bool $shouldSubmit = false;

    /**
     * A hash of the text and status, and of each piece of evidence, as they were in the database when
     * the page was last filled. Only the server sets it, because a save overwrites what still matches.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $shownContent = [];

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function getFormActions(): array
    {
        return [
            $this->getSaveFormAction()
                ->label('Save Changes')
                ->submit(null)
                ->action(fn () => $this->save(false)),
            $this->getSubmitAction(),
            $this->getCancelFormAction(),
        ];
    }

    protected function getSubmitAction(): Action
    {
        return Action::make('submit')
            ->authorize('update')
            ->label('Submit Response')
            ->color('success')
            // Validate before the confirmation modal opens. A validation error thrown
            // from action() leaves the modal open over the form, hiding the error.
            ->mountUsing(function (): void {
                $this->refuseIfChangedByOthers(self::contentOf($this->getRecord()));
                $this->form->validate();
            })
            ->action(function () {
                $this->shouldSubmit = true;
                $this->save(false);
            })
            ->requiresConfirmation()
            ->modalHeading('Submit Response')
            ->modalDescription('Are you sure you want to submit this response? This will change the status to "Responded".')
            ->modalSubmitActionLabel('Yes, Submit');
    }

    public function getSubheading(): string|Htmlable|null
    {
        /** @var DataRequestResponse $record */
        $record = $this->getRecord();

        return $record->status === ResponseStatus::ACCEPTED
            ? 'This response has been accepted. If you change the response or its attachments, it has to be accepted again.'
            : parent::getSubheading();
    }

    public function save(bool $shouldRedirect = true, bool $shouldSendSavedNotification = true): void
    {
        parent::save($shouldRedirect, $shouldSendSavedNotification);

        // A changed attachment sets the status in the database only.
        $this->getRecord()->refresh();
    }

    protected function beforeFill(): void
    {
        $this->shownContent = self::contentOf($this->getRecord());
    }

    /**
     * Before the new uploads are stored, so a refused save leaves them waiting on the page. The lock
     * has to be the first query of the transaction. MySQL shows the later ones the data as it was at
     * the first read that takes no lock.
     */
    protected function beforeValidate(): void
    {
        $response = DataRequestResponse::query()->lockForUpdate()->findOrFail($this->getRecord()->getKey());

        $this->refuseIfChangedByOthers(self::contentOf($response, lock: true));
    }

    protected function afterSave(): void
    {
        $this->shownContent = self::contentOf($this->getRecord()->fresh());
    }

    /**
     * What is only in one of the lists was added or deleted by someone else. The repeaters leave that alone.
     * A page that was opened before an upgrade has no list, so it cannot tell what its user has seen.
     *
     * @param  array<string, string>  $content  what the database has now
     *
     * @throws Halt
     */
    private function refuseIfChangedByOthers(array $content): void
    {
        if ($this->shownContent !== [] && array_diff_assoc(array_intersect_key($this->shownContent, $content), $content) === []) {
            return;
        }

        Notification::make()
            ->title('Nothing was saved')
            ->body('Someone else changed this response after you opened this page. Copy your text, reload the page and make your change again.')
            ->danger()
            ->persistent()
            ->send();

        $this->halt();
    }

    /**
     * Hashes of the values in the database, because the editor and the sanitizer can write the same
     * text in another way.
     *
     * @return array<string, string>
     */
    private static function contentOf(Model $response, bool $lock = false): array
    {
        /** @var DataRequestResponse $response */
        $content = ['response' => [$response->getRawOriginal('response'), $response->getRawOriginal('status')]];

        foreach (['attachments' => ['description', 'file_path', 'file_name'], 'policyAttachments' => ['policy_id', 'description']] as $relation => $columns) {
            $records = $response->{$relation}()->when($lock, fn (Builder $query) => $query->lockForUpdate())->toBase()->get(['id', ...$columns]);

            foreach ($records as $record) {
                $content["{$relation}.{$record->id}"] = (array) $record;
            }
        }

        return array_map(fn (array $values): string => hash('sha256', serialize($values)), $content);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var DataRequestResponse $record */
        $record = parent::handleRecordUpdate($record, $data);

        // Only change status to RESPONDED if submitting
        if ($this->shouldSubmit) {
            $record->status = ResponseStatus::RESPONDED;
            $record->save();
        }

        return $record;
    }

    protected function getRedirectUrl(): string
    {
        // Only redirect to to-do page if submitting, otherwise stay on current page
        if ($this->shouldSubmit) {
            return route('filament.app.pages.to-do');
        }

        return $this->getResource()::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
