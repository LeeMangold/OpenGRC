# OpenGRC API Documentation

## Overview

The OpenGRC API provides RESTful endpoints for managing all resources in the GRC system. All endpoints require authentication via Laravel Sanctum tokens and respect the permission system based on user roles.

## Authentication

### Generate API Token

Users can generate API tokens from the Filament admin panel using the built-in Sanctum token management (Filament Breezy).

1. Log in to the OpenGRC web interface
2. Navigate to your profile settings
3. Generate a new API token
4. Copy the token (it will only be shown once)

### Using the Token

Include the token in all API requests using the `Authorization` header:

```bash
Authorization: Bearer YOUR_TOKEN_HERE
```

## Rate Limiting

API requests are rate-limited to **60 requests per minute** per user (or IP address for unauthenticated requests).

Rate limit headers are included in all responses:
- `X-RateLimit-Limit`: Maximum requests allowed
- `X-RateLimit-Remaining`: Remaining requests in current window
- `Retry-After`: Seconds to wait before retrying (when rate limited)

## Permissions

All endpoints use Laravel policies for authorization, which check permissions via the Spatie Permission system. The API uses the same policies as the Filament web interface, ensuring consistent authorization across both.

Required permissions follow this pattern:

- `GET /api/resources` → `List {Resources}` permission (via `viewAny` policy)
- `POST /api/resources` → `Create {Resources}` permission (via `create` policy)
- `GET /api/resources/{id}` → `Read {Resources}` permission (via `view` policy)
- `PUT/PATCH /api/resources/{id}` → `Update {Resources}` permission (via `update` policy)
- `DELETE /api/resources/{id}` → `Delete {Resources}` permission (via `delete` policy)
- `POST /api/resources/{id}/restore` → `Update {Resources}` permission (via `restore` policy), only for the types that [can be restored](#deleting-and-restoring)

Users have other permissions, see [Users](#users).

If a user lacks the required permission, the API returns a `403 Forbidden` response.

## Common Query Parameters

### Pagination

All index endpoints support pagination:

- `per_page` - Number of results per page (default: 15, max: 100)
- `page` - Page number (default: 1)
- `no_pagination` - Set to `true` to disable pagination and return all results

Example:
```bash
GET /api/standards?per_page=25&page=2
```

### Searching

Search across the searchable fields of the resource:

- `search` - Search term to filter results

A field of a related record, such as `standard.name`, only counts for a caller who may list that type of record. The template of a checklist is part of the checklist, so its `template.title` counts for everyone who may list checklists.

Example:
```bash
GET /api/controls?search=encryption
```

### Sorting

Sort results by one of the sortable fields of the resource. Any other name is ignored.

- `sort` - Field name to sort by
- `direction` - Sort direction (`asc` or `desc`)

Example:
```bash
GET /api/audits?sort=created_at&direction=desc
```

### Eager Loading

Load relationships using the `with` parameter:

```bash
GET /api/controls/1?with=standard,implementations
```

### Deleting and Restoring

A deleted user, standard, control, implementation, policy, vendor, application or asset is only marked as deleted and can be restored.

Deleting an audit, audit item, program, risk, data request, data request response or file attachment is permanent. It cannot be restored.

Deleting an audit also deletes its items and data requests, and deleting an audit item deletes the data requests that name it in `audit_item_id`. A request that is only linked to the item, such as one that was created on the page of an audit, stays with its evidence. Deleting an audit, a data request or a response also deletes the responses under it and all their attachments, with the stored files. Two kinds of files are kept: a file that another record still names, and a file that was uploaded on the page of an audit in the web interface.

## Available Endpoints

### Users

**Base URL:** `/api/users`

- `GET /api/users` - List all users
- `POST /api/users` - Create a new user
- `GET /api/users/{id}` - Get a specific user
- `PUT /api/users/{id}` - Update a user
- `DELETE /api/users/{id}` - Delete a user (soft delete)
- `POST /api/users/{id}/restore` - Restore a soft-deleted user

**Searchable Fields:** `name`, `email`

**Sortable Fields:** `id`, `name`, `email`, `created_at`, `updated_at`, `last_activity`

**Relations:** `roles`, `permissions`, `managedPrograms`

**Required Permissions:**
- Listing, reading, deleting and restoring users takes the `Manage Users` permission
- Creating a user takes the `Create Users` permission, and updating one takes `Update Users`. `Manage Users` is not enough. OpenGRC does not create these two permissions itself, so by default only a Super Admin can create and update users with the API
- Password must meet security requirements: minimum 12 characters, mixed case, not previously compromised

**Create User Request:**
```json
{
  "name": "John Doe",
  "email": "john@example.com",
  "password": "SecurePassword123!",
  "password_confirmation": "SecurePassword123!",
  "roles": ["Regular User"]
}
```

**Update User Request:**
```json
{
  "name": "Jane Doe",
  "email": "jane@example.com",
  "roles": ["Security Admin", "Internal Auditor"]
}
```

**Notes:**
- Passwords are hashed automatically using Laravel's secure hashing
- Password confirmation is required when creating or updating passwords
- Roles can be assigned/updated via the `roles` array
- Sensitive fields (password, remember_token) are hidden in responses
- Users are soft-deleted by default

### Standards

**Base URL:** `/api/standards`

- `GET /api/standards` - List all standards
- `POST /api/standards` - Create a new standard
- `GET /api/standards/{id}` - Get a specific standard
- `PUT /api/standards/{id}` - Update a standard
- `DELETE /api/standards/{id}` - Delete a standard
- `POST /api/standards/{id}/restore` - Restore a soft-deleted standard

**Searchable Fields:** `code`, `name`, `description`

**Sortable Fields:** `id`, `code`, `name`, `status`, `created_at`, `updated_at`

**Relations:** `controls`, `programs`

### Controls

**Base URL:** `/api/controls`

- `GET /api/controls` - List all controls
- `POST /api/controls` - Create a new control
- `GET /api/controls/{id}` - Get a specific control
- `PUT /api/controls/{id}` - Update a control
- `DELETE /api/controls/{id}` - Delete a control
- `POST /api/controls/{id}/restore` - Restore a soft-deleted control

**Searchable Fields:** `code`, `title`, `description`, `standard.code`, `standard.name`

**Sortable Fields:** `id`, `code`, `title`, `effectiveness`, `created_at`, `updated_at`

**Relations:** `standard`, `implementations`, `controlOwner`

### Implementations

**Base URL:** `/api/implementations`

- `GET /api/implementations` - List all implementations
- `POST /api/implementations` - Create a new implementation
- `GET /api/implementations/{id}` - Get a specific implementation
- `PUT /api/implementations/{id}` - Update an implementation
- `DELETE /api/implementations/{id}` - Delete an implementation
- `POST /api/implementations/{id}/restore` - Restore a soft-deleted implementation

**Searchable Fields:** `title`, `details`, `notes`

**Sortable Fields:** `id`, `title`, `status`, `effectiveness`, `created_at`, `updated_at`

**Relations:** `controls`, `risks`, `assets`, `implementationOwner`

### Audits

**Base URL:** `/api/audits`

- `GET /api/audits` - List all audits
- `POST /api/audits` - Create a new audit
- `GET /api/audits/{id}` - Get a specific audit
- `PUT /api/audits/{id}` - Update an audit
- `DELETE /api/audits/{id}` - Delete an audit permanently, with its items, data requests, responses and attachments

**Searchable Fields:** `title`, `description`, `audit_type`

**Sortable Fields:** `id`, `title`, `audit_type`, `status`, `start_date`, `end_date`, `created_at`, `updated_at`

**Relations:** `manager`, `standard`, `auditItems`

`start_date` and `end_date` are required, and are returned as `YYYY-MM-DD`. The end date cannot be before the start date, also when an update sends only one of them.

**Special Parameters:**
- `with_details=true` - Load all related audit items with full details

### Audit Items

**Base URL:** `/api/audit-items`

- `GET /api/audit-items` - List all audit items
- `POST /api/audit-items` - Create a new audit item
- `GET /api/audit-items/{id}` - Get a specific audit item
- `PUT /api/audit-items/{id}` - Update an audit item
- `DELETE /api/audit-items/{id}` - Delete an audit item permanently, with the data requests that name it in `audit_item_id`, their responses and attachments

**Searchable Fields:** `auditor_notes`

**Sortable Fields:** `id`, `status`, `effectiveness`, `created_at`, `updated_at`

**Writable Fields:** `audit_id`, `auditable_type`, `auditable_id`, `user_id`, `status`, `effectiveness`, `applicability`, `auditor_notes`

- `audit_id`, `auditable_type` and `auditable_id` are required to create an item. `auditable_type` is `App\Models\Control` or `App\Models\Implementation`.
- `status`: `Not Started`, `In Progress`, `Completed` or `Unknown`. The default is `Not Started`.
- `effectiveness`: `Effective`, `Partially Effective`, `Not Effective` or `Not Assessed`. The default is `Not Assessed`.
- `applicability`: `Applicable`, `Not Applicable`, `Partially Applicable` or `Unknown`. The default is `Unknown`.

Besides the permission, creating, changing or deleting an item takes a place on the audit team: the manager or a member of the audit. Moving an item to another audit takes a place on both teams.

**Relations:** `audit`, `auditable`, `dataRequests`

### Programs

**Base URL:** `/api/programs`

- `GET /api/programs` - List all programs
- `POST /api/programs` - Create a new program
- `GET /api/programs/{id}` - Get a specific program
- `PUT /api/programs/{id}` - Update a program
- `DELETE /api/programs/{id}` - Delete a program permanently

**Searchable Fields:** `name`, `description`

**Sortable Fields:** `id`, `name`, `created_at`, `updated_at`

**Relations:** `programManager`, `standards`, `controls`

### Risks

**Base URL:** `/api/risks`

- `GET /api/risks` - List all risks
- `POST /api/risks` - Create a new risk
- `GET /api/risks/{id}` - Get a specific risk
- `PUT /api/risks/{id}` - Update a risk
- `DELETE /api/risks/{id}` - Delete a risk permanently

**Searchable Fields:** `code`, `name`, `description`

**Sortable Fields:** `id`, `code`, `name`, `status`, `inherent_likelihood`, `inherent_impact`, `inherent_risk`, `residual_likelihood`, `residual_impact`, `residual_risk`, `created_at`, `updated_at`

**Relations:** `implementations`

### Vendors

**Base URL:** `/api/vendors`

- `GET /api/vendors` - List all vendors
- `POST /api/vendors` - Create a new vendor
- `GET /api/vendors/{id}` - Get a specific vendor
- `PUT /api/vendors/{id}` - Update a vendor
- `DELETE /api/vendors/{id}` - Delete a vendor
- `POST /api/vendors/{id}/restore` - Restore a soft-deleted vendor

**Searchable Fields:** `name`, `description`, `contact_name`, `contact_email`

**Sortable Fields:** `id`, `name`, `risk_rating`, `risk_score`, `created_at`, `updated_at`

### Applications

**Base URL:** `/api/applications`

- `GET /api/applications` - List all applications
- `POST /api/applications` - Create a new application
- `GET /api/applications/{id}` - Get a specific application
- `PUT /api/applications/{id}` - Update an application
- `DELETE /api/applications/{id}` - Delete an application
- `POST /api/applications/{id}/restore` - Restore a soft-deleted application

**Searchable Fields:** `name`, `description`, `vendor.name`

**Sortable Fields:** `id`, `name`, `created_at`, `updated_at`

**Relations:** `vendor`, `owner`

### Assets

**Base URL:** `/api/assets`

- `GET /api/assets` - List all assets
- `POST /api/assets` - Create a new asset
- `GET /api/assets/{id}` - Get a specific asset
- `PUT /api/assets/{id}` - Update an asset
- `DELETE /api/assets/{id}` - Delete an asset
- `POST /api/assets/{id}/restore` - Restore a soft-deleted asset

**Searchable Fields:** `name`, `asset_tag`, `serial_number`, `notes`

**Sortable Fields:** `id`, `name`, `asset_type_id`, `created_at`, `updated_at`

**Relations:** `assignedToUser`, `implementations`

### Checklists

**Base URL:** `/api/checklists`

- `GET /api/checklists` - List all checklists
- `POST /api/checklists` - Create a new checklist
- `GET /api/checklists/{id}` - Get a specific checklist
- `PUT /api/checklists/{id}` - Update a checklist
- `DELETE /api/checklists/{id}` - Delete a checklist
- `POST /api/checklists/{id}/approve` - Approve a completed checklist

A checklist is a kind of survey, so these endpoints check the permissions for surveys, such as `List Surveys`. Approving takes `Update Checklists` instead.

**Searchable Fields:** `title`, `description`, `template.title`

**Sortable Fields:** `id`, `title`, `status`, `due_date`, `completed_at`, `created_at`, `updated_at`

**Writable Fields:**
- `survey_template_id` - required, an active checklist template (on creation only)
- `title` - optional, at most 255 characters
- `description` - optional
- `assigned_to_id` - optional, an active user
- `due_date` - optional
- `status` - `draft`, `sent`, `in_progress`, `pending_scoring`, `completed` or `expired` (on update only). A new checklist is a `draft`.

**Approving a checklist:**
- `approval_signature` - required, the name of the approver as a signature, at most 255 characters
- `approval_notes` - optional, at most 2000 characters

Only the designated approver of the checklist can approve it, and only with the `Update Checklists` permission. That also holds for a Super Admin. The approver is chosen in the web interface, and a checklist without one cannot be approved. Anyone else gets a `403 Forbidden` response. A checklist that is not `completed` or is already approved gives a `400 Bad Request` response.

The approval is in `latest_approval`, with its `signature`, `notes`, `approved_at` and the `approver_id`, `approver_name` and `approver_email` of the approver. It is `null` as long as nobody has approved the checklist. A change to the checklist or its answers clears the approval, so `latest_approval` is `null` again and the approver has to approve the checklist once more.

**Relations:** `template`, `template.questions`, `answers`, `assignedTo`, `createdBy`, `approver`, `latestApproval`

### Checklist Templates

**Base URL:** `/api/checklist-templates`

- `GET /api/checklist-templates` - List all checklist templates
- `POST /api/checklist-templates` - Create a new checklist template
- `GET /api/checklist-templates/{id}` - Get a specific checklist template
- `PUT /api/checklist-templates/{id}` - Update a checklist template
- `DELETE /api/checklist-templates/{id}` - Delete a checklist template

These endpoints check the permissions for survey templates, such as `List SurveyTemplates`.

**Searchable Fields:** `title`, `description`

**Sortable Fields:** `id`, `title`, `status`, `recurrence_frequency`, `next_checklist_due_at`, `created_at`, `updated_at`

**Writable Fields:**
- `title` - required, at most 255 characters
- `description` - optional
- `status` - `draft` (default), `active` or `archived`
- `default_assignee_id` - optional, an active user
- `recurrence_frequency` - optional: `daily`, `weekly`, `monthly`, `quarterly` or `yearly`
- `recurrence_interval` - optional, 1 to 3650
- `recurrence_day_of_week` - optional, 0 (Sunday) to 6
- `recurrence_day_of_month` - optional, 1 to 31

**Relations:** `questions`, `defaultAssignee`, `createdBy`

### Data Requests

**Base URL:** `/api/data-requests`

- `GET /api/data-requests` - List all data requests
- `POST /api/data-requests` - Create a new data request
- `GET /api/data-requests/{id}` - Get a specific data request
- `PUT /api/data-requests/{id}` - Update a data request
- `DELETE /api/data-requests/{id}` - Delete a data request permanently, with its responses and attachments

**Searchable Fields:** `details`, `code`

**Sortable Fields:** `id`, `code`, `status`, `created_at`, `updated_at`

**Writable Fields:**
- `audit_id` - required, unless `audit_item_id` is given
- `audit_item_id` - optional, an item of the same audit
- `assigned_to_id` - required, an active user
- `details` - required
- `code` - optional, `Request-{id}` by default
- `status` - `Pending` (default), `Responded`, `Accepted` or `Rejected`

`created_by_id` is always the caller. Creating, updating or deleting a request takes the permission and a place on the audit team (the audit's manager or a member). A request can only be moved to an audit where the caller is on the team too.

Creating a request does not ask anyone for a response. Create a data request response for that.

**Relations:** `audit`, `auditItem`, `responses`

`auditItems` lists every audit item the request is linked to and is only returned when named in `with`.

### Data Request Responses

**Base URL:** `/api/data-request-responses`

- `GET /api/data-request-responses` - List all data request responses
- `POST /api/data-request-responses` - Create a new data request response
- `GET /api/data-request-responses/{id}` - Get a specific data request response
- `PUT /api/data-request-responses/{id}` - Update a data request response
- `DELETE /api/data-request-responses/{id}` - Delete a data request response permanently, with its attachments

**Searchable Fields:** `response`

**Sortable Fields:** `id`, `status`, `due_at`, `created_at`, `updated_at`

**Writable Fields:** `data_request_id` (on creation only), `requestee_id` (an active user), `response`, `status`, `due_at`

Creating a response takes the right to update the data request. Who may change a response:
- The requestee changes `response`, and sets `status` to `Pending` or `Responded`.
- A reviewer, who may update the data request, changes `status`, `due_at` and `requestee_id`, but not the `response` of someone else. A new requestee sets the status to `Pending`, unless the call names another one.

An acceptance is for what was accepted. When the text, an attachment or a linked policy of an `Accepted` response changes, its status becomes `Responded`, even if the call says `Accepted`.

**Relations:** `dataRequest`, `requestee`

### File Attachments

**Base URL:** `/api/file-attachments`

- `GET /api/file-attachments` - List all file attachments
- `POST /api/file-attachments` - Create a new file attachment
- `GET /api/file-attachments/{id}` - Get a specific file attachment
- `PUT /api/file-attachments/{id}` - Update a file attachment
- `DELETE /api/file-attachments/{id}` - Delete a file attachment and its file permanently

**Searchable Fields:** `file_name`, `description`

**Sortable Fields:** `id`, `file_name`, `created_at`, `updated_at`

**Writable Fields:**
- `file` - required, the upload itself, at most 10 MB
- `description` - required, at most 1024 characters
- `data_request_response_id` or `audit_id` - exactly one of them

Create an attachment with a `multipart/form-data` request. The server sets `file_path`, `file_name`, `file_size` and `uploaded_by`, and refuses a request that contains them. Only `description` can be changed later.

Besides the permission to create attachments, a file for a response takes the right to answer or review that response, and a file for an audit takes a place on its team. Changing the attachments of an accepted response takes the acceptance back.

## Response Formats

### Success Responses

**Index (List) Response:**
```json
{
  "current_page": 1,
  "data": [...],
  "first_page_url": "http://example.com/api/resources?page=1",
  "from": 1,
  "last_page": 5,
  "last_page_url": "http://example.com/api/resources?page=5",
  "next_page_url": "http://example.com/api/resources?page=2",
  "path": "http://example.com/api/resources",
  "per_page": 15,
  "prev_page_url": null,
  "to": 15,
  "total": 75
}
```

**Show/Create/Update Response:**
```json
{
  "data": {
    "id": 1,
    "title": "Example Resource",
    ...
  }
}
```

**Delete Response:**
- Status: `204 No Content`
- Body: Empty

### Error Responses

**401 Unauthorized:**
```json
{
  "message": "Unauthenticated."
}
```

**403 Forbidden:**
```json
{
  "message": "This action is unauthorized."
}
```

**404 Not Found:**
```json
{
  "message": "No query results for model..."
}
```

**422 Validation Error:**
```json
{
  "message": "The given data was invalid.",
  "errors": {
    "field_name": [
      "The field name is required."
    ]
  }
}
```

**429 Rate Limit Exceeded:**
```json
{
  "message": "Too Many Attempts."
}
```

## Example Usage

### Create a New User

```bash
curl -X POST "https://your-domain.com/api/users" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{
    "name": "Alice Johnson",
    "email": "alice@example.com",
    "password": "SecurePassword123!",
    "password_confirmation": "SecurePassword123!",
    "roles": ["Security Admin"]
  }'
```

### List Users with Roles

```bash
curl -X GET "https://your-domain.com/api/users?with=roles" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Accept: application/json"
```

### List Controls with Search and Pagination

```bash
curl -X GET "https://your-domain.com/api/controls?search=encryption&per_page=10&page=1" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Accept: application/json"
```

### Create a New Asset

```bash
curl -X POST "https://your-domain.com/api/assets" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{
    "name": "Finance laptop",
    "asset_tag": "LT-0042"
  }'
```

### Get Audit with Full Details

```bash
curl -X GET "https://your-domain.com/api/audits/1?with_details=true" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Accept: application/json"
```

### Update an Implementation

```bash
curl -X PUT "https://your-domain.com/api/implementations/5" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{
    "status": "Implemented",
    "effectiveness": "Effective"
  }'
```

### Delete a Risk

```bash
curl -X DELETE "https://your-domain.com/api/risks/3" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Accept: application/json"
```

### Restore a Deleted Control

```bash
curl -X POST "https://your-domain.com/api/controls/7/restore" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Accept: application/json"
```

### Attach a File to a Data Request Response

```bash
curl -X POST "https://your-domain.com/api/file-attachments" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Accept: application/json" \
  -F "file=@firewall-rules.pdf" \
  -F "description=Firewall rules, exported today" \
  -F "data_request_response_id=12"
```

## Security Best Practices

1. **Always use HTTPS** in production
2. **Keep tokens secure** - never commit them to version control
3. **Rotate tokens regularly** - generate new tokens periodically
4. **Use appropriate permissions** - follow the principle of least privilege
5. **Monitor API usage** - watch for unusual patterns or rate limit hits
6. **Validate all input** - the API performs server-side validation
7. **Handle errors gracefully** - check response status codes

## Support

For issues or questions about the API, please create an issue on the OpenGRC GitHub repository.
