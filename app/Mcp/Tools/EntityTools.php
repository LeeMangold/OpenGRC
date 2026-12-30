<?php

namespace App\Mcp\Tools;

use App\Models\Audit;
use App\Models\AuditItem;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * Entity Management Tools
 *
 * All entity management tools are defined here as minimal shell classes.
 * The base class automatically derives name, description, and entity type
 * from the class name using convention over configuration.
 *
 * Tools with custom behavior (like ManagePolicyTool with auto-code generation)
 * are defined in their own files.
 */
class ManageApplicationTool extends BaseManageEntityTool {}
class ManageAssetTool extends BaseManageEntityTool {}
class ManageAuditTool extends BaseManageEntityTool {}
class ManageAuditItemTool extends BaseManageEntityTool
{
    /**
     * An item belongs to its audit: only the team of that audit adds one.
     */
    protected function authorize(Request $request, string $action): ?Response
    {
        if (($error = parent::authorize($request, $action)) !== null || $action !== 'Create') {
            return $error;
        }

        $id = filter_var($request->get('data')['audit_id'] ?? null, FILTER_VALIDATE_INT);
        $audit = $id === false ? null : Audit::find($id);

        if ($audit !== null && $request->user()->can('create', [AuditItem::class, $audit])) {
            return null;
        }

        return Response::text(json_encode([
            'success' => false,
            'error' => $audit === null
                ? 'The audit_id must be the ID of an existing audit.'
                : 'You do not have permission to add an item to this audit.',
        ], JSON_PRETTY_PRINT));
    }

    /**
     * A data request and its items are of the same audit, so an item that is linked to one stays.
     */
    protected function authorizeRecord(Request $request, string $ability, array $validated, array $config): ?Response
    {
        if (($error = parent::authorizeRecord($request, $ability, $validated, $config)) !== null || ! array_key_exists('audit_id', $validated['data'] ?? [])) {
            return $error;
        }

        $item = AuditItem::find($validated['id'] ?? null);

        if ($ability !== 'update' || $item === null || $item->audit_id === (int) $validated['data']['audit_id'] || ! $item->hasDataRequests()) {
            return null;
        }

        return Response::text(json_encode([
            'success' => false,
            'error' => 'The audit item is linked to a data request of its audit.',
        ], JSON_PRETTY_PRINT));
    }
}
class ManageControlTool extends BaseManageEntityTool {}
class ManageImplementationTool extends BaseManageEntityTool {}
class ManageProgramTool extends BaseManageEntityTool {}
class ManageRiskTool extends BaseManageEntityTool {}
class ManageStandardTool extends BaseManageEntityTool {}
class ManageVendorTool extends BaseManageEntityTool {}
