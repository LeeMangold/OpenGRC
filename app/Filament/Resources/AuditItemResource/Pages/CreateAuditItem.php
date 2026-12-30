<?php

namespace App\Filament\Resources\AuditItemResource\Pages;

use App\Filament\Resources\AuditItemResource;
use App\Models\Audit;
use App\Models\AuditItem;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Gate;

class CreateAuditItem extends CreateRecord
{
    protected static string $resource = AuditItemResource::class;

    /**
     * The audit says what kind of record the item is about, never the browser.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $audit = Audit::findOrFail($data['audit_id']);

        Gate::authorize('create', [AuditItem::class, $audit]);

        $subject = AuditItemResource::subjectsFor($audit)->findOrFail($data['auditable_id']);

        return [
            ...$data,
            'audit_id' => $audit->id,
            'auditable_type' => $subject->getMorphClass(),
            'auditable_id' => $subject->getKey(),
        ];
    }
}
