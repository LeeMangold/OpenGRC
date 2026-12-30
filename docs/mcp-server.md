# OpenGRC MCP Server

OpenGRC provides a Model Context Protocol (MCP) server over HTTP that allows AI clients (like Claude Code) to interact with OpenGRC programmatically.

## Features

The MCP server has **14 tools**, one per kind of record, and **5 prompts**.

| Tool | Records | Permissions |
|------|---------|-------------|
| `ManageApplication` | Applications and systems | `… Applications` |
| `ManageAsset` | IT assets | `… Assets` |
| `ManageAudit` | Audits and assessments | `… Audits` |
| `ManageAuditItem` | The items of an audit | `… AuditItems` |
| `ManageChecklist` | Checklists | `… Checklists` and `… Surveys` |
| `ManageChecklistTemplate` | Checklist templates | `… ChecklistTemplates` and `… SurveyTemplates` |
| `ManageControl` | Controls of a standard | `… Controls` |
| `ManageImplementation` | How controls are implemented | `… Implementations` |
| `ManagePolicy` | Policies (the code is made up if you give none) | `… Policies` |
| `ManageProgram` | Security programs | `… Programs` |
| `ManageRisk` | Risks | `… Risks` |
| `ManageStandard` | Compliance frameworks | `… Standards` |
| `ManageTaxonomy` | Taxonomy types and terms, such as departments | `… Taxonomy` |
| `ManageVendor` | Vendors | `… Vendors` |

The prompts `gap-analysis`, `risk-assessment`, `policy-draft`, `audit-preparation` and
`compliance-summary` are instructions for the AI client. They hold no data from OpenGRC.

## Who can do what

A client acts as the user who authorized it, and can do what that user can do in OpenGRC. Every
action needs its own permission:

| Action | Permission | Example |
|--------|------------|---------|
| `list`, `list_types`, `list_terms` | `List …` | `List Risks` |
| `get` | `Read …` | `Read Risks` |
| `create` | `Create …` | `Create Risks` |
| `update` | `Update …` | `Update Risks` |
| `delete` | `Delete …` | `Delete Risks` |
| `approve` (checklists) | `Update Checklists` | |

Checklists and their templates need both permissions in the table above, because a checklist is
stored as a survey. The other rules of the REST API apply too:

- Only the manager and the members of an audit add, change or delete its items.
- Only the manager of an audit hands it to another manager. An audit without a manager can get one
  from anyone who may update audits.
- Only the manager of an audit changes its status. An audit has to be in progress before it can be
  completed, and only a Super Admin reopens a completed one. Completing an audit also completes its
  items, updates the controls and implementations, and stores the final report.
- Only the designated approver approves a checklist, once it is completed.
- Related records are only shown to a user who may list them.

An action without its permission is refused, and the answer names the permission:

```json
{
    "success": false,
    "error": "You do not have permission to list this entity.",
    "required_permission": "List Risks"
}
```

Administrators give permissions to roles, and roles to users, in the admin panel. There is nothing
to grant for MCP separately.

### Upgrading from a version that needed permissions for the `api` guard

Before, only a Super Admin could use the tools, unless roles or permissions had been created for the
`api` guard. Now the roles and permissions of the web interface count, and only those. Roles and
permissions for the `api` guard stay in the database but have no effect. To see them, run:

```bash
php artisan permission:show api
```

Give the users who need MCP a role in the admin panel with the same permissions.

## Endpoint

```
POST /mcp/opengrc
```

The endpoint requires OAuth 2.1 authentication via Bearer token (Laravel Passport).

---

## Prerequisites

Before enabling the MCP server, you must have Passport encryption keys configured. These are required for OAuth token generation.

### Option 1: Generate Key Files (Recommended for Development)

```bash
php artisan passport:keys
```

This creates `storage/oauth-private.key` and `storage/oauth-public.key`.

### Option 2: Environment Variables (Recommended for Production)

Set the keys directly in your `.env` file:

```env
PASSPORT_PRIVATE_KEY="-----BEGIN RSA PRIVATE KEY-----
...your private key...
-----END RSA PRIVATE KEY-----"

PASSPORT_PUBLIC_KEY="-----BEGIN PUBLIC KEY-----
...your public key...
-----END PUBLIC KEY-----"
```

**Important:** If Passport keys are not configured, you will not be able to enable the MCP server.

---

## Setup for Claude Code

### 1. Ensure Passport Keys Exist

Verify keys are configured:

```bash
# Check for key files
ls -la storage/oauth-*.key

# Or check if environment variables are set
php artisan tinker --execute="echo config('passport.private_key') ? 'Keys configured' : 'Keys missing';"
```

If missing, generate them:

```bash
php artisan passport:keys
```

### 2. Enable the MCP Server

1. Log in to OpenGRC as an administrator
2. Navigate to **Admin** > **Settings** > **AI Settings**
3. Toggle **Enable MCP Server** to on
4. Click **Save**

### 3. Start the Development Server

```bash
php artisan serve
```

This starts the server at `http://127.0.0.1:8000`

### 4. Configure Claude Code with OAuth

Claude Code supports OAuth 2.1 authentication natively. Add the following to your Claude Code MCP settings:

**For local development:**
```json
{
  "mcpServers": {
    "opengrc": {
      "type": "http",
      "url": "http://127.0.0.1:8000/mcp/opengrc"
    }
  }
}
```

**For remote/production:**
```json
{
  "mcpServers": {
    "opengrc": {
      "type": "http",
      "url": "https://your-opengrc-domain.com/mcp/opengrc"
    }
  }
}
```

When you first connect, Claude Code will:
1. Discover OAuth endpoints via `/.well-known/oauth-authorization-server`
2. Dynamically register as a client via `/oauth/register`
3. Redirect you to authorize the connection
4. Obtain access and refresh tokens automatically

### 5. Test the Connection

In Claude Code, try commands like:
- "List all policies in OpenGRC"
- "Show me the available compliance standards"
- "Create a Security Awareness Policy"
- "List all vendors"
- "Get details for audit ID 1"

---

## OAuth 2.1 Endpoints

The MCP server exposes these OAuth 2.1 endpoints:

| Endpoint | Description |
|----------|-------------|
| `GET /.well-known/oauth-authorization-server` | OAuth server metadata discovery |
| `GET /.well-known/oauth-protected-resource/{path?}` | Protected resource metadata |
| `POST /oauth/register` | Dynamic client registration |
| `GET /oauth/authorize` | Authorization endpoint |
| `POST /oauth/token` | Token endpoint |

### OAuth Scopes

| Scope | Description |
|-------|-------------|
| `mcp:use` | Access to the MCP server |

### Token Expiration

| Token Type | Expiration |
|------------|------------|
| Access Token | 60 minutes |
| Refresh Token | 7 days |
| Personal Access Token | 6 months |

---

## Testing with cURL

### 1. Register an OAuth Client (Optional)

If you need to test manually without Claude's automatic registration:

```bash
curl -X POST http://127.0.0.1:8000/oauth/register \
  -H "Content-Type: application/json" \
  -d '{
    "redirect_uris": ["http://localhost:8080/callback"],
    "client_name": "Test MCP Client"
  }'
```

### 2. Test MCP Endpoint (with Bearer Token)

Once you have a token:

```bash
# Initialize the connection
curl -X POST http://127.0.0.1:8000/mcp/opengrc \
  -H "Authorization: Bearer YOUR_ACCESS_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"jsonrpc": "2.0", "method": "initialize", "id": 1, "params": {"protocolVersion": "2024-11-05", "capabilities": {}, "clientInfo": {"name": "test", "version": "1.0"}}}'

# List available tools
curl -X POST http://127.0.0.1:8000/mcp/opengrc \
  -H "Authorization: Bearer YOUR_ACCESS_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"jsonrpc": "2.0", "method": "tools/list", "id": 2}'

# List policies
curl -X POST http://127.0.0.1:8000/mcp/opengrc \
  -H "Authorization: Bearer YOUR_ACCESS_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"jsonrpc": "2.0", "method": "tools/call", "id": 3, "params": {"name": "ManagePolicy", "arguments": {"action": "list"}}}'

# Get a specific standard
curl -X POST http://127.0.0.1:8000/mcp/opengrc \
  -H "Authorization: Bearer YOUR_ACCESS_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"jsonrpc": "2.0", "method": "tools/call", "id": 4, "params": {"name": "ManageStandard", "arguments": {"action": "get", "id": 1}}}'
```

---

## Tool Reference

All tools except `ManageTaxonomy` take the same parameters:

| Parameter | Type | Description |
|-----------|------|-------------|
| action | string | `list`, `get`, `create`, `update` or `delete`; `ManageChecklist` also has `approve` |
| id | integer | The record, for every action except `list` and `create` |
| page | integer | The page of a list, 50 records each (default: 1) |
| data | object | The fields to write, for `create`, `update` and `approve` |
| confirm | boolean | Must be `true` to delete |

**List controls:**
```json
{"name": "ManageControl", "arguments": {"action": "list", "page": 2}}
```

**Get a policy:**
```json
{"name": "ManagePolicy", "arguments": {"action": "get", "id": 1}}
```

**Create a policy:**
```json
{
  "name": "ManagePolicy",
  "arguments": {
    "action": "create",
    "data": {
      "name": "Security Awareness Policy",
      "purpose": "<p>Establish guidelines for security training.</p>",
      "policy_scope": "<p>All employees and contractors.</p>",
      "body": "<h2>1.0 Training</h2><p>Annual security training required.</p>",
      "effective_date": "2025-01-01"
    }
  }
}
```

**Create a risk:**
```json
{
  "name": "ManageRisk",
  "arguments": {
    "action": "create",
    "data": {
      "code": "RISK-001",
      "name": "Data breach",
      "inherent_likelihood": 3,
      "inherent_impact": 5
    }
  }
}
```

**Change a policy.** Only the fields you send are changed:
```json
{"name": "ManagePolicy", "arguments": {"action": "update", "id": 1, "data": {"effective_date": "2025-06-01"}}}
```

**Delete a risk:**
```json
{"name": "ManageRisk", "arguments": {"action": "delete", "id": 5, "confirm": true}}
```

### What a tool accepts

The tools check values by the rules of the REST API. `tools/list` names the fields of each tool.

- Empty text counts as no value, so it clears an optional field. A required field can't be cleared.
- What the server sets, such as the scores of a risk and the paths of uploaded files, is ignored.
- A code or asset tag stays taken while its record is in the trash.

A value that is refused changes nothing, and the answer names the field:

```json
{
    "success": false,
    "error": "Validation failed",
    "validation_errors": {
        "data.inherent_impact": ["The inherent impact field must be an integer."]
    }
}
```

### ManageTaxonomy

| Action | Parameters |
|--------|------------|
| `list_types` | |
| `list_terms` | `type` |
| `get` | `id`, or `type` and `name` |
| `create` | `type`, `data` (`name`, and optionally `slug`, `description`, `sort_order`) |
| `update` | `id`, `data` (`name`, `description`, `sort_order`) |
| `delete` | `id`, `confirm` |

`type` is the slug of a taxonomy type, for example `department`:

```json
{"name": "ManageTaxonomy", "arguments": {"action": "list_terms", "type": "department"}}
```

---

## Common Workflows

### Creating a Complete Policy

1. Check existing policies:
   ```json
   {"name": "ManagePolicy", "arguments": {"action": "list"}}
   ```

2. Look up the ID of a department:
   ```json
   {"name": "ManageTaxonomy", "arguments": {"action": "get", "type": "department", "name": "Security"}}
   ```

3. Create the policy with it:
   ```json
   {
     "name": "ManagePolicy",
     "arguments": {
       "action": "create",
       "data": {
         "name": "Access Control Policy",
         "department_id": 12,
         "purpose": "<p>Define access control requirements.</p>",
         "body": "<h2>1.0 Requirements</h2><ul><li>MFA required</li></ul>"
       }
     }
   }
   ```

### Reviewing Compliance Posture

1. List all standards:
   ```json
   {"name": "ManageStandard", "arguments": {"action": "list"}}
   ```

2. Get a standard with its controls:
   ```json
   {"name": "ManageStandard", "arguments": {"action": "get", "id": 1}}
   ```

3. Check how a control is implemented:
   ```json
   {"name": "ManageControl", "arguments": {"action": "get", "id": 42}}
   ```

---

## Production Deployment

For production use:

1. **Passport Keys**: Set `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY` environment variables instead of using key files
2. **HTTPS**: Ensure HTTPS is enabled (required for OAuth 2.1)
3. **Redirect Domains**: Configure `mcp.redirect_domains` in config to restrict allowed OAuth redirect URIs
4. **Rate Limiting**: The MCP endpoint is rate-limited to 120 requests per minute

---

## Troubleshooting

### MCP Server Cannot Be Enabled

**Passport keys not configured:**
- Run `php artisan passport:keys` to generate key files
- Or set `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY` in your `.env`

### 401 Unauthorized
- Your OAuth access token may have expired (tokens expire after 60 minutes)
- The client should automatically refresh using the refresh token
- Ensure the `Authorization` header is correctly formatted as `Bearer YOUR_TOKEN`

### 503 Service Unavailable
- The MCP server is disabled
- Enable it in Admin > Settings > AI Settings
- If you can't enable it, check that Passport keys are configured

### 404 Not Found
- Verify the server is running and accessible
- Check that routes are registered: `php artisan route:list --path=mcp`

### 429 Too Many Requests
- The MCP endpoint is rate-limited to 120 requests per minute
- Wait a moment and try again

### "You do not have permission"
- The answer names the missing permission. Add it to a role of the user in the admin panel
- Roles and permissions for the `api` guard don't count, see "Who can do what"

### "The error was logged for an administrator"
- Something unexpected failed. The log of the application has the details

### OAuth Client Registration Fails
- Check that the redirect URI is a valid URL
- Verify the domain is in the allowed list (see `config/mcp.php` `redirect_domains`)

### CORS Issues (Browser-based clients)
- Configure CORS in `config/cors.php` to allow your client domain
