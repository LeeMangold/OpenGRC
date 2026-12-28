<?php

namespace App\Filament\Concerns;

use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * For relation managers that attach or detach records. Filament checks no policy for that. The
 * links belong to the record whose tab is open, so changing them takes update on that record.
 */
trait AuthorizesPivotActions
{
    abstract public function getOwnerRecord(): Model;

    protected function getAttachAuthorizationResponse(): Response
    {
        return $this->getOwnerUpdateResponse();
    }

    protected function getDetachAuthorizationResponse(Model $record): Response
    {
        return $this->getOwnerUpdateResponse();
    }

    protected function getDetachAnyAuthorizationResponse(): Response
    {
        return $this->getOwnerUpdateResponse();
    }

    protected function getAssociateAuthorizationResponse(): Response
    {
        return $this->getOwnerUpdateResponse();
    }

    protected function getDissociateAuthorizationResponse(Model $record): Response
    {
        return $this->getOwnerUpdateResponse();
    }

    protected function getDissociateAnyAuthorizationResponse(): Response
    {
        return $this->getOwnerUpdateResponse();
    }

    private function getOwnerUpdateResponse(): Response
    {
        return Gate::inspect('update', $this->getOwnerRecord());
    }
}
