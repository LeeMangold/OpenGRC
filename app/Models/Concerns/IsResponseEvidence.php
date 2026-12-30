<?php

namespace App\Models\Concerns;

use App\Models\DataRequestResponse;

/**
 * Trait for records attached to a data request response as evidence. Adding, changing or removing
 * one takes the acceptance of the response back.
 *
 * Models using this trait should have a `data_request_response_id` column.
 *
 * @property int|null $data_request_response_id
 */
trait IsResponseEvidence
{
    protected static function bootIsResponseEvidence(): void
    {
        static::created(fn (self $evidence) => DataRequestResponse::takeBackAcceptance($evidence->data_request_response_id));

        static::updated(function (self $evidence): void {
            if ($evidence->wasChanged(['data_request_response_id', ...$evidence->evidenceColumns()])) {
                DataRequestResponse::takeBackAcceptance($evidence->getOriginal('data_request_response_id'));
                DataRequestResponse::takeBackAcceptance($evidence->data_request_response_id);
            }
        });

        static::deleted(fn (self $evidence) => DataRequestResponse::takeBackAcceptance($evidence->getOriginal('data_request_response_id')));
    }

    /**
     * The columns that hold what the reviewer accepted.
     *
     * @return list<string>
     */
    abstract protected function evidenceColumns(): array;
}
