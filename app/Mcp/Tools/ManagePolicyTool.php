<?php

namespace App\Mcp\Tools;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use Illuminate\Database\Eloquent\Builder;

/**
 * Tool for managing Policy entities.
 */
class ManagePolicyTool extends BaseManageEntityTool
{
    protected string $name = 'ManagePolicy';

    protected string $description = 'Manage policies: list, get, create, update, delete. Codes auto-generate.';

    protected function entityType(): string
    {
        return 'policy';
    }

    protected function shouldAutoGenerateCode(array $data): bool
    {
        return ($data['code'] ?? null) === null;
    }

    protected function getCodePrefix(): string
    {
        return 'POL';
    }

    protected function prepareCreateData(array $data): array
    {
        // Set default status to Draft if not provided
        if (! isset($data['status_id'])) {
            $draftStatus = Taxonomy::whereHas('parent', fn (Builder $query) => $query->where('slug', 'policy-status')->whereNull('parent_id'))
                ->where('slug', 'draft')
                ->first();
            if ($draftStatus) {
                $data['status_id'] = $draftStatus->id;
            }
        }

        return $data;
    }
}
