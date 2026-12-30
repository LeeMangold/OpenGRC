<?php

namespace App\Mcp\Tools;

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
class ManageAuditTool extends BaseManageEntityTool
{
    protected function refusal(string $action, array $data, array $config): string
    {
        $message = parent::refusal($action, $data, $config);

        return array_key_exists('status', $data) ? "{$message} Only the manager of an audit changes its status." : $message;
    }
}
class ManageAuditItemTool extends BaseManageEntityTool
{
    protected function refusal(string $action, array $data, array $config): string
    {
        return $action === 'create'
            ? 'You do not have permission to add an item to this audit.'
            : parent::refusal($action, $data, $config);
    }
}
class ManageControlTool extends BaseManageEntityTool {}
class ManageImplementationTool extends BaseManageEntityTool {}
class ManageProgramTool extends BaseManageEntityTool {}
class ManageRiskTool extends BaseManageEntityTool {}
class ManageStandardTool extends BaseManageEntityTool {}
class ManageVendorTool extends BaseManageEntityTool {}
