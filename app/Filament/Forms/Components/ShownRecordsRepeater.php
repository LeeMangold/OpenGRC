<?php

namespace App\Filament\Forms\Components;

use App\Filament\Concerns\RemembersShownRecords;
use Filament\Forms\Components\Repeater;
use Illuminate\Database\Eloquent\Collection;
use LogicException;

/**
 * A relationship repeater that only saves the records its page has shown. Filament deletes every
 * record that is missing from the form, also one that someone else added after the page was opened,
 * and creates a record again that someone else deleted.
 *
 * A page that fills this repeater uses the RemembersShownRecords trait.
 */
class ShownRecordsRepeater extends Repeater
{
    private bool $isFilling = false;

    public function fillFromRelationship(): void
    {
        $livewire = $this->getLivewire();

        if (! property_exists($livewire, 'shownRecords')) {
            throw new LogicException(sprintf('[%s] must use the [%s] trait.', $livewire::class, RemembersShownRecords::class));
        }

        // Read every record that exists now: the form is about to show them all.
        $this->isFilling = true;
        $this->clearCachedExistingRecords();

        try {
            parent::fillFromRelationship();

            $livewire->shownRecords[$this->getStatePath()] = array_map(strval(...), $this->getCachedExistingRecords()->keys()->all());
        } finally {
            $this->isFilling = false;
        }
    }

    /**
     * A record the page has not shown does not exist for it: it is not changed and not deleted.
     * A page without a list, such as one that was opened before an upgrade, has shown nothing.
     */
    protected function modifyRelationshipRecords(Collection $records): Collection
    {
        $records = parent::modifyRelationshipRecords($records);

        if ($this->isFilling) {
            return $records;
        }

        return $records->intersectByKeys(array_flip($this->getLivewire()->shownRecords[$this->getStatePath()] ?? []));
    }

    /**
     * An item of a record that is gone would be validated and saved as a new one, so it is dropped.
     */
    public function getDefaultChildSchemas(): array
    {
        $records = $this->getCachedExistingRecords();
        $items = $this->getRawState() ?? [];
        $kept = array_filter($items, fn (int|string $key): bool => ! str_starts_with((string) $key, 'record-') || $records->has($key), ARRAY_FILTER_USE_KEY);

        if (count($kept) !== count($items)) {
            $this->rawState($kept);
        }

        return parent::getDefaultChildSchemas();
    }

    public function saveToRelationship(): void
    {
        parent::saveToRelationship();

        $this->moveOtherRecordsToTheEnd();

        // The form is filled again after this, with the records of other people too.
        $this->getModelInstance()->unsetRelation($this->getRelationshipName());
    }

    /**
     * The items were numbered from 1, so the records the page did not show can have the same numbers.
     */
    private function moveOtherRecordsToTheEnd(): void
    {
        $column = $this->getOrderColumn();

        if ($column === null || ! $this->isReorderable()) {
            return;
        }

        $saved = $this->getModelInstance()->getRelation($this->getRelationshipName());
        $others = $this->getRelationship()->whereKeyNot($saved->modelKeys())->get();

        foreach ($others->values() as $index => $record) {
            $record->update([$column => $saved->count() + $index + 1]);
        }
    }
}
