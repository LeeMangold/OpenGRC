<?php

namespace Tests\Feature;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Enums\QuestionType;
use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Models\Application;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\Control;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\Implementation;
use App\Models\Policy;
use App\Models\Risk;
use App\Models\Survey;
use App\Models\SurveyAnswer;
use App\Models\SurveyQuestion;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Models\Vendor;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Relations the REST API eager-loads (the defaults and those named in ?with=)
 * must be authorized against the caller, not only the parent record.
 */
class ApiRelationAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    protected function internalAuditor(): User
    {
        $user = User::factory()->create();
        $user->assignRole('Internal Auditor');

        return $user;
    }

    /**
     * @param  list<string>  $permissions
     */
    protected function userWithPermissions(array $permissions): User
    {
        $role = Role::create(['name' => 'API test role '.uniqid(), 'guard_name' => 'web']);
        $role->givePermissionTo($permissions);

        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /**
     * An implementation linked to one risk, vendor, policy and control.
     */
    protected function linkedImplementation(): Implementation
    {
        $implementation = Implementation::factory()->create();
        $implementation->risks()->attach(Risk::factory()->create(['name' => 'Hidden risk']));
        $implementation->vendors()->attach(Vendor::factory()->create(['name' => 'Hidden vendor']));
        $implementation->policies()->attach(Policy::factory()->create(['name' => 'Hidden policy']));
        $implementation->controls()->attach(Control::factory()->create());

        return $implementation;
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function relationsTheInternalAuditorCannotList(): array
    {
        return [
            'risks' => ['risks', 'Hidden risk'],
            'vendors' => ['vendors', 'Hidden vendor'],
            'policies' => ['policies', 'Hidden policy'],
        ];
    }

    #[Test]
    #[DataProvider('relationsTheInternalAuditorCannotList')]
    public function requesting_a_relation_the_caller_cannot_list_is_forbidden(string $relation, string $secret): void
    {
        $implementation = $this->linkedImplementation();
        Sanctum::actingAs($this->internalAuditor());

        $response = $this->getJson("/api/implementations/{$implementation->id}?with={$relation}");

        $response->assertForbidden();
        $this->assertStringNotContainsString($secret, (string) $response->getContent());
    }

    #[Test]
    public function requesting_a_relation_the_caller_can_list_returns_it(): void
    {
        $implementation = $this->linkedImplementation();
        $control = $implementation->controls()->firstOrFail();
        Sanctum::actingAs($this->internalAuditor());

        $response = $this->getJson("/api/implementations/{$implementation->id}?with=controls");

        $response->assertOk();
        $response->assertJsonPath('data.controls.0.id', $control->id);
    }

    /**
     * @return array<string, array{0: string, 1?: string}>
     */
    public static function invalidWithValues(): array
    {
        return [
            'unknown relation' => ['doesNotExist'],
            'column select' => ['controls:id,title'],
            'non-relation method' => ['delete'],
            'nested non-relation method' => ['controls.delete'],
            'truncate' => ['truncate'],
            'nested truncate' => ['controls.truncate'],
            'truncate after a valid relation' => ['controls,truncate', 'truncate'],
            'not an identifier' => ['controls;drop'],
        ];
    }

    #[Test]
    #[DataProvider('invalidWithValues')]
    public function invalid_with_values_are_rejected(string $with, ?string $rejected = null): void
    {
        $implementation = $this->linkedImplementation();
        Sanctum::actingAs($this->internalAuditor());

        $this->getJson('/api/implementations/'.$implementation->id.'?with='.urlencode($with))
            ->assertStatus(422)
            ->assertJsonPath('errors.with.0', fn (string $message) => str_contains($message, $rejected ?? explode(',', $with)[0]));

        $this->assertDatabaseHas('implementations', ['id' => $implementation->id]);
        $this->assertSame(1, $implementation->controls()->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function twoFactorRelationPaths(): array
    {
        return [
            'user' => ['/api/users/%d?with=breezySessions'],
            'audit manager' => ['/api/audits/%d?with=manager.breezySessions'],
        ];
    }

    /**
     * Two-factor secrets are never served, whatever the caller may list.
     */
    #[Test]
    #[DataProvider('twoFactorRelationPaths')]
    public function two_factor_sessions_can_not_be_requested(string $url): void
    {
        $target = User::factory()->create();
        $target->breezySessions()->create([
            'panel_id' => 'app',
            'two_factor_secret' => 'SECRETSECRETSECRET',
            'two_factor_recovery_codes' => ['recovery-code-1'],
        ]);
        $id = str_contains($url, 'audits') ? Audit::factory()->create(['manager_id' => $target->id])->id : $target->id;
        Sanctum::actingAs($this->userWithPermissions(['Read Audits', 'List Audits', 'Manage Users']));

        $response = $this->getJson(sprintf($url, $id));

        $response->assertStatus(422);
        $this->assertStringNotContainsString('SECRETSECRETSECRET', (string) $response->getContent());
    }

    #[Test]
    public function two_factor_sessions_are_left_out_when_a_user_is_serialized(): void
    {
        $user = User::factory()->create();
        $user->breezySessions()->create(['panel_id' => 'app', 'two_factor_secret' => 'SECRETSECRETSECRET']);

        $this->assertStringNotContainsString('SECRETSECRETSECRET', $user->load('breezySessions')->toJson());
    }

    #[Test]
    public function a_with_array_is_rejected(): void
    {
        $implementation = $this->linkedImplementation();
        Sanctum::actingAs($this->internalAuditor());

        $this->getJson("/api/implementations/{$implementation->id}?with[]=controls")
            ->assertStatus(422);
    }

    #[Test]
    public function default_show_relations_the_caller_cannot_list_are_dropped(): void
    {
        $implementation = $this->linkedImplementation();
        Sanctum::actingAs($this->internalAuditor());

        $response = $this->getJson("/api/implementations/{$implementation->id}");

        $response->assertOk();
        $response->assertJsonMissingPath('data.risks');
        $response->assertJsonPath('data.controls.0.id', $implementation->controls()->firstOrFail()->id);
        $this->assertStringNotContainsString('Hidden risk', (string) $response->getContent());
    }

    #[Test]
    public function update_response_drops_default_relations_the_caller_cannot_list(): void
    {
        $implementation = $this->linkedImplementation();
        Sanctum::actingAs($this->userWithPermissions(['Read Implementations', 'Update Implementations', 'List Controls']));

        $response = $this->putJson("/api/implementations/{$implementation->id}", ['title' => 'Renamed']);

        $response->assertOk();
        $response->assertJsonPath('data.title', 'Renamed');
        $response->assertJsonPath('data.controls.0.id', $implementation->controls()->firstOrFail()->id);
        $response->assertJsonMissingPath('data.risks');
        $this->assertStringNotContainsString('Hidden risk', (string) $response->getContent());
    }

    #[Test]
    public function a_caller_who_can_write_but_not_read_gets_no_relations_back(): void
    {
        $implementation = $this->linkedImplementation();
        Sanctum::actingAs($this->userWithPermissions(['Update Implementations', 'List Controls']));

        $this->putJson("/api/implementations/{$implementation->id}", ['title' => 'Renamed'])
            ->assertOk()
            ->assertJsonPath('data.title', 'Renamed')
            ->assertJsonMissingPath('data.controls');
    }

    #[Test]
    public function policy_show_drops_risks_for_a_caller_who_cannot_list_risks(): void
    {
        $policy = Policy::factory()->create();
        $policy->risks()->attach(Risk::factory()->create(['name' => 'Hidden risk']));
        $policy->controls()->attach($control = Control::factory()->create());

        Sanctum::actingAs($this->userWithPermissions(['List Policies', 'Read Policies', 'List Controls']));

        $response = $this->getJson("/api/policies/{$policy->id}");

        $response->assertOk();
        $response->assertJsonMissingPath('data.risks');
        $response->assertJsonPath('data.controls.0.id', $control->id);
        $this->assertStringNotContainsString('Hidden risk', (string) $response->getContent());
    }

    #[Test]
    public function policy_show_includes_risks_for_a_caller_who_can_list_risks(): void
    {
        $policy = Policy::factory()->create();
        $policy->risks()->attach($risk = Risk::factory()->create());

        Sanctum::actingAs($this->userWithPermissions(['List Policies', 'Read Policies', 'List Controls', 'List Risks']));

        $this->getJson("/api/policies/{$policy->id}")
            ->assertOk()
            ->assertJsonPath('data.risks.0.id', $risk->id);
    }

    #[Test]
    public function index_drops_default_relations_the_caller_cannot_list(): void
    {
        $vendor = Vendor::factory()->create(['name' => 'Hidden vendor']);
        Application::factory()->create(['vendor_id' => $vendor->id]);

        Sanctum::actingAs($this->userWithPermissions(['List Applications']));

        $response = $this->getJson('/api/applications');

        $response->assertOk();
        $response->assertJsonPath('data.0.vendor_id', $vendor->id);
        $response->assertJsonMissingPath('data.0.vendor');
        $this->assertStringNotContainsString('Hidden vendor', (string) $response->getContent());
    }

    #[Test]
    public function index_includes_default_relations_the_caller_can_list(): void
    {
        $vendor = Vendor::factory()->create();
        Application::factory()->create(['vendor_id' => $vendor->id]);

        Sanctum::actingAs($this->userWithPermissions(['List Applications', 'List Vendors']));

        $this->getJson('/api/applications')
            ->assertOk()
            ->assertJsonPath('data.0.vendor.id', $vendor->id);
    }

    /**
     * An audit with one control audit item, one data request on that item and one response.
     *
     * @return array{Audit, AuditItem, DataRequest}
     */
    protected function detailedAudit(): array
    {
        $audit = Audit::factory()->create();
        $item = AuditItem::factory()->create(['audit_id' => $audit->id]);
        $dataRequest = DataRequest::factory()->create(['audit_id' => $audit->id, 'audit_item_id' => $item->id]);
        DataRequestResponse::factory()->create(['data_request_id' => $dataRequest->id, 'response' => 'Hidden response']);

        return [$audit, $item, $dataRequest];
    }

    #[Test]
    public function audit_with_details_omits_relations_the_caller_cannot_list(): void
    {
        [$audit, $item, $dataRequest] = $this->detailedAudit();

        Sanctum::actingAs($this->userWithPermissions([
            'List Audits', 'Read Audits', 'List AuditItems', 'Read AuditItems', 'List Controls', 'List Implementations',
            'List DataRequests',
        ]));

        $response = $this->getJson("/api/audits/{$audit->id}?with_details=1");

        $response->assertOk();
        $response->assertJsonPath('data.audit_items.0.id', $item->id);
        $response->assertJsonPath('data.audit_items.0.auditable.id', $item->auditable_id);
        $response->assertJsonPath('data.audit_items.0.data_requests.0.id', $dataRequest->id);
        $response->assertJsonMissingPath('data.audit_items.0.data_requests.0.responses');
        $response->assertJsonPath('data.data_request.0.id', $dataRequest->id);
        $response->assertJsonMissingPath('data.data_request.0.responses');
        $this->assertStringNotContainsString('Hidden response', (string) $response->getContent());

        $this->getJson("/api/audit-items/{$item->id}?with=auditable")
            ->assertOk()
            ->assertJsonPath('data.auditable.id', $item->auditable_id);
    }

    #[Test]
    public function audit_with_details_includes_responses_for_a_caller_who_can_list_them(): void
    {
        [$audit] = $this->detailedAudit();

        Sanctum::actingAs($this->userWithPermissions([
            'List Audits', 'Read Audits', 'List AuditItems', 'List Controls', 'List Implementations',
            'List DataRequests', 'List DataRequestResponses',
        ]));

        $this->getJson("/api/audits/{$audit->id}?with_details=1")
            ->assertOk()
            ->assertJsonPath('data.audit_items.0.data_requests.0.responses.0.response', 'Hidden response')
            ->assertJsonPath('data.data_request.0.responses.0.response', 'Hidden response');
    }

    #[Test]
    public function audit_item_auditable_is_omitted_unless_every_morph_target_can_be_listed(): void
    {
        [$audit, $item] = $this->detailedAudit();

        // Lists controls but not implementations, so the polymorphic auditable is refused.
        Sanctum::actingAs($this->userWithPermissions([
            'List Audits', 'Read Audits', 'List AuditItems', 'Read AuditItems', 'List Controls',
        ]));

        $response = $this->getJson("/api/audits/{$audit->id}?with_details=1");

        $response->assertOk();
        $response->assertJsonPath('data.audit_items.0.id', $item->id);
        $response->assertJsonMissingPath('data.audit_items.0.auditable');

        $this->getJson("/api/audit-items/{$item->id}?with=auditable")->assertForbidden();
    }

    #[Test]
    public function audit_with_details_omits_audit_items_for_a_caller_who_cannot_list_them(): void
    {
        [$audit] = $this->detailedAudit();

        // Can list both auditable types but not audit items themselves.
        Sanctum::actingAs($this->userWithPermissions(['List Audits', 'Read Audits', 'List Controls', 'List Implementations']));

        $response = $this->getJson("/api/audits/{$audit->id}?with_details=1");

        $response->assertOk();
        $response->assertJsonMissingPath('data.audit_items');
        $response->assertJsonMissingPath('data.auditable');
    }

    #[Test]
    public function policy_show_returns_owner_and_status_to_a_reader_who_cannot_list_users_or_taxonomies(): void
    {
        $owner = User::factory()->create(['name' => 'Policy Owner', 'email' => 'owner@example.com']);
        $status = Taxonomy::create(['type' => 'policy-status', 'name' => 'Draft', 'slug' => 'draft']);
        $policy = Policy::factory()->create(['owner_id' => $owner->id, 'status_id' => $status->id]);
        $policy->risks()->attach(Risk::factory()->create(['name' => 'Hidden risk']));

        // The Internal Auditor can't read policies, so this reader holds only the policy permissions.
        Sanctum::actingAs($this->userWithPermissions(['List Policies', 'Read Policies']));

        $response = $this->getJson("/api/policies/{$policy->id}");

        $response->assertOk();
        $response->assertJsonPath('data.status.name', 'Draft');
        $response->assertJsonPath('data.owner.id', $owner->id);
        $response->assertJsonPath('data.owner.name', 'Policy Owner');
        $response->assertJsonPath('data.owner.email', 'owner@example.com');
        $response->assertJsonMissingPath('data.risks');

        $this->getJson("/api/policies/{$policy->id}?with=owner")
            ->assertOk()
            ->assertJsonPath('data.owner.id', $owner->id);
    }

    #[Test]
    public function user_display_relations_expose_only_id_name_and_email(): void
    {
        $owner = User::factory()->create();
        $implementation = Implementation::factory()->create(['implementation_owner_id' => $owner->id]);
        $implementation->risks()->attach(Risk::factory()->create(['name' => 'Hidden risk']));

        Sanctum::actingAs($this->internalAuditor());

        $response = $this->getJson("/api/implementations/{$implementation->id}");

        $response->assertOk();
        $response->assertJsonMissingPath('data.risks');
        $ownerJson = $response->json('data.implementation_owner');
        $this->assertIsArray($ownerJson);
        $this->assertEqualsCanonicalizing(['id', 'name', 'email'], array_keys($ownerJson));
        $response->assertJsonMissingPath('data.implementation_owner.password_reset_required');
        $response->assertJsonMissingPath('data.implementation_owner.created_at');

        $this->getJson("/api/implementations/{$implementation->id}?with=risks")->assertForbidden();
    }

    #[Test]
    public function checklist_show_returns_its_own_questions_and_answers(): void
    {
        $template = SurveyTemplate::create([
            'title' => 'Quarterly check',
            'status' => 'active',
            'type' => SurveyType::INTERNAL_CHECKLIST,
            'created_by_id' => User::factory()->create()->id,
        ]);
        $question = SurveyQuestion::create([
            'survey_template_id' => $template->id,
            'question_text' => 'Is the door locked?',
            'question_type' => QuestionType::BOOLEAN,
            'sort_order' => 1,
        ]);
        $checklist = Survey::create([
            'survey_template_id' => $template->id,
            'title' => 'Q1 check',
            'status' => 'in_progress',
            'type' => SurveyType::INTERNAL_CHECKLIST,
            'created_by_id' => $template->created_by_id,
        ]);
        $answer = SurveyAnswer::create([
            'survey_id' => $checklist->id,
            'survey_question_id' => $question->id,
            'answer_value' => ['yes'],
        ]);

        Sanctum::actingAs($this->userWithPermissions(['Read Checklists']));

        $this->getJson("/api/checklists/{$checklist->id}")
            ->assertOk()
            ->assertJsonPath('data.template.questions.0.id', $question->id)
            ->assertJsonPath('data.answers.0.id', $answer->id);
    }

    #[Test]
    public function application_show_loads_its_owner(): void
    {
        $application = Application::factory()->create();

        Sanctum::actingAs($this->userWithPermissions(['List Applications', 'Read Applications']));

        $this->getJson("/api/applications/{$application->id}")
            ->assertOk()
            ->assertJsonPath('data.owner.id', $application->owner_id)
            ->assertJsonMissingPath('data.vendor');
    }

    #[Test]
    public function an_audit_item_pointing_at_an_undeclared_type_never_serializes_it(): void
    {
        $audit = Audit::factory()->create();
        $risk = Risk::factory()->create(['name' => 'Hidden risk']);
        // A legacy or hand-written row whose morph type is not a declared target.
        $itemId = DB::table('audit_items')->insertGetId([
            'audit_id' => $audit->id,
            'auditable_type' => Risk::class,
            'auditable_id' => $risk->id,
            'status' => 'Not Started',
            'effectiveness' => 'Not Assessed',
            'applicability' => 'Unknown',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($this->userWithPermissions([
            'List Audits', 'Read Audits', 'List AuditItems', 'Read AuditItems', 'List Controls', 'List Implementations',
        ]));

        foreach ([
            "/api/audit-items/{$itemId}",
            "/api/audit-items/{$itemId}?with=auditable",
            '/api/audit-items',
            "/api/audits/{$audit->id}?with_details=1",
        ] as $url) {
            $response = $this->getJson($url);
            $response->assertOk();
            $this->assertStringNotContainsString('Hidden risk', (string) $response->getContent(), $url);
        }

        $this->getJson("/api/audit-items/{$itemId}")->assertJsonPath('data.auditable', null);
    }

    #[Test]
    public function an_audit_item_can_only_point_at_a_declared_type_and_an_existing_record(): void
    {
        $audit = Audit::factory()->create();
        $risk = Risk::factory()->create();
        $control = Control::factory()->create();

        $auditor = $this->userWithPermissions(['Create AuditItems', 'Update AuditItems']);
        $audit->update(['manager_id' => $auditor->id]); // AuditItemPolicy::update also requires audit manager or member
        Sanctum::actingAs($auditor);
        $valid = ['audit_id' => $audit->id, 'status' => 'Not Started', 'effectiveness' => 'Not Assessed', 'applicability' => 'Unknown'];

        $this->postJson('/api/audit-items', [
            ...$valid, 'auditable_type' => Risk::class, 'auditable_id' => $risk->id,
        ])->assertStatus(422)->assertJsonValidationErrors('auditable_type');

        $this->postJson('/api/audit-items', [
            ...$valid, 'auditable_type' => Control::class, 'auditable_id' => $control->id + 1000,
        ])->assertStatus(422)->assertJsonValidationErrors('auditable_id');

        $created = $this->postJson('/api/audit-items', [
            ...$valid, 'auditable_type' => Control::class, 'auditable_id' => $control->id,
        ])->assertCreated();
        $itemId = $created->json('data.id');

        $this->putJson("/api/audit-items/{$itemId}", ['auditable_type' => Risk::class, 'auditable_id' => $risk->id])
            ->assertStatus(422)->assertJsonValidationErrors('auditable_type');
        $this->putJson("/api/audit-items/{$itemId}", ['auditable_type' => Implementation::class])
            ->assertStatus(422)->assertJsonValidationErrors('auditable_id');
        $this->assertDatabaseHas('audit_items', ['id' => $itemId, 'auditable_type' => Control::class, 'auditable_id' => $control->id]);
    }

    /**
     * @return array{SurveyTemplate, Survey}
     */
    protected function vendorSurvey(): array
    {
        $creator = User::factory()->create();
        $template = SurveyTemplate::create([
            'title' => 'Vendor assessment',
            'status' => SurveyTemplateStatus::ACTIVE,
            'type' => SurveyType::VENDOR_ASSESSMENT,
            'created_by_id' => $creator->id,
        ]);
        $survey = Survey::create([
            'survey_template_id' => $template->id,
            'title' => 'Vendor survey',
            'status' => 'in_progress',
            'type' => SurveyType::VENDOR_ASSESSMENT,
            'created_by_id' => $creator->id,
        ]);

        return [$template, $survey];
    }

    #[Test]
    public function checklist_endpoints_do_not_reach_other_survey_types(): void
    {
        [$template, $survey] = $this->vendorSurvey();

        Sanctum::actingAs($this->userWithPermissions([
            'List Surveys', 'Read Surveys', 'Update Surveys', 'Delete Surveys',
            'List SurveyTemplates', 'Read SurveyTemplates', 'Update SurveyTemplates', 'Delete SurveyTemplates',
            'List Checklists', 'Read Checklists', 'Update Checklists', 'Delete Checklists',
            'List ChecklistTemplates', 'Read ChecklistTemplates', 'Update ChecklistTemplates', 'Delete ChecklistTemplates',
        ]));

        $this->getJson("/api/checklists/{$survey->id}")->assertNotFound();
        $this->putJson("/api/checklists/{$survey->id}", ['title' => 'Hijacked'])->assertNotFound();
        $this->deleteJson("/api/checklists/{$survey->id}")->assertNotFound();
        $this->postJson("/api/checklists/{$survey->id}/approve", ['approval_signature' => 'x'])->assertNotFound();
        $this->getJson('/api/checklists')->assertOk()->assertJsonCount(0, 'data');

        $this->getJson("/api/checklist-templates/{$template->id}")->assertNotFound();
        $this->putJson("/api/checklist-templates/{$template->id}", ['title' => 'Hijacked'])->assertNotFound();
        $this->deleteJson("/api/checklist-templates/{$template->id}")->assertNotFound();
        $this->getJson('/api/checklist-templates')->assertOk()->assertJsonCount(0, 'data');

        $this->assertDatabaseHas('surveys', ['id' => $survey->id, 'title' => 'Vendor survey', 'deleted_at' => null]);
        $this->assertDatabaseHas('survey_templates', ['id' => $template->id, 'title' => 'Vendor assessment', 'deleted_at' => null]);
    }

    #[Test]
    public function a_legacy_checklist_made_from_a_vendor_template_is_not_served(): void
    {
        [$vendorTemplate] = $this->vendorSurvey();
        $legacy = Survey::create([
            'survey_template_id' => $vendorTemplate->id,
            'title' => 'Legacy checklist',
            'status' => 'in_progress',
            'type' => SurveyType::INTERNAL_CHECKLIST,
            'created_by_id' => $vendorTemplate->created_by_id,
        ]);

        Sanctum::actingAs($this->userWithPermissions(['List Checklists', 'Read Checklists']));

        $this->getJson("/api/checklists/{$legacy->id}")->assertNotFound();
        $this->getJson('/api/checklists')->assertOk()->assertJsonCount(0, 'data');
    }

    #[Test]
    public function a_checklist_can_only_be_created_from_an_active_checklist_template(): void
    {
        [$vendorTemplate] = $this->vendorSurvey();
        $checklistTemplate = SurveyTemplate::create([
            'title' => 'Checklist template',
            'status' => SurveyTemplateStatus::ACTIVE,
            'type' => SurveyType::INTERNAL_CHECKLIST,
            'created_by_id' => $vendorTemplate->created_by_id,
        ]);

        Sanctum::actingAs($this->userWithPermissions(['Create Checklists']));

        $this->postJson('/api/checklists', ['survey_template_id' => $vendorTemplate->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('survey_template_id');

        $this->postJson('/api/checklists', ['survey_template_id' => $checklistTemplate->id])
            ->assertCreated()
            ->assertJsonPath('data.survey_template_id', $checklistTemplate->id);
    }

    #[Test]
    public function checklist_show_validates_with_like_every_other_show(): void
    {
        $creator = User::factory()->create();
        $template = SurveyTemplate::create([
            'title' => 'Checklist template', 'status' => SurveyTemplateStatus::ACTIVE,
            'type' => SurveyType::INTERNAL_CHECKLIST, 'created_by_id' => $creator->id,
        ]);
        $checklist = Survey::create([
            'survey_template_id' => $template->id, 'title' => 'Q1 check', 'status' => 'in_progress',
            'type' => SurveyType::INTERNAL_CHECKLIST, 'created_by_id' => $creator->id,
        ]);

        Sanctum::actingAs($this->userWithPermissions(['Read Checklists', 'Read ChecklistTemplates']));

        $this->getJson("/api/checklists/{$checklist->id}?with=delete")->assertStatus(422);
        $this->getJson("/api/checklists/{$checklist->id}?with=answers")->assertOk();
        $this->getJson("/api/checklist-templates/{$template->id}?with=delete")->assertStatus(422);
        $this->getJson("/api/checklist-templates/{$template->id}?with=questions")->assertOk();
    }

    #[Test]
    public function search_does_not_match_on_a_relation_the_caller_cannot_list(): void
    {
        $vendor = Vendor::factory()->create(['name' => 'Zebracorp']);
        Application::factory()->create(['name' => 'Payroll', 'description' => 'Pays people', 'vendor_id' => $vendor->id]);

        Sanctum::actingAs($this->userWithPermissions(['List Applications']));
        $this->getJson('/api/applications?search=Zebracorp')->assertOk()->assertJsonCount(0, 'data');

        Sanctum::actingAs($this->userWithPermissions(['List Applications', 'List Vendors']));
        $this->getJson('/api/applications?search=Zebracorp')->assertOk()->assertJsonCount(1, 'data');
    }

    #[Test]
    public function a_data_request_returns_every_linked_audit_item_to_a_caller_who_can_list_them(): void
    {
        [$audit, $item] = $this->detailedAudit();
        // Linked through the pivot only: the legacy audit_item_id column is empty.
        $dataRequest = DataRequest::factory()->create(['audit_id' => $audit->id, 'audit_item_id' => null]);
        $dataRequest->auditItems()->attach([$item->id, AuditItem::factory()->create(['audit_id' => $audit->id])->id]);
        $permissions = ['List DataRequests', 'Read DataRequests'];

        Sanctum::actingAs($this->userWithPermissions($permissions));
        $this->getJson("/api/data-requests/{$dataRequest->id}?with=auditItems")->assertForbidden();
        $this->getJson("/api/data-requests/{$dataRequest->id}")->assertOk()->assertJsonMissingPath('data.audit_items');

        Sanctum::actingAs($this->userWithPermissions([...$permissions, 'List AuditItems']));
        $this->getJson("/api/data-requests/{$dataRequest->id}?with=auditItems")
            ->assertOk()
            ->assertJsonCount(2, 'data.audit_items')
            ->assertJsonPath('data.audit_items.0.id', $item->id);
    }

    #[Test]
    public function show_authorizes_view_against_the_record(): void
    {
        $response = DataRequestResponse::factory()->create();
        $permissions = ['List DataRequestResponses', 'Read DataRequestResponses'];

        // Holds the permission but is not the requestee: the record-level rule refuses.
        Sanctum::actingAs($this->userWithPermissions($permissions));
        $this->getJson("/api/data-request-responses/{$response->id}")->assertForbidden();

        $requestee = User::findOrFail($response->requestee_id);
        $requestee->assignRole(Role::create(['name' => 'Requestee role', 'guard_name' => 'web'])->givePermissionTo($permissions));
        Sanctum::actingAs($requestee);
        $this->getJson("/api/data-request-responses/{$response->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $response->id);
    }

    #[Test]
    public function every_relation_a_controller_declares_exists(): void
    {
        foreach (glob(app_path('Http/Controllers/API/*Controller.php')) ?: [] as $file) {
            $class = 'App\\Http\\Controllers\\API\\'.basename($file, '.php');
            $reflection = new \ReflectionClass($class);
            if ($reflection->isAbstract()) {
                continue;
            }

            $controller = $reflection->newInstanceWithoutConstructor();
            /** @var class-string<Model> $modelClass */
            $modelClass = $reflection->getProperty('modelClass')->getValue($controller);
            /** @var array<string, list<string>> $morphTargets */
            $morphTargets = $reflection->getProperty('morphTargets')->getValue($controller);

            $paths = [];
            foreach (['indexRelations', 'showRelations', 'allowedWith', 'parentAuthorizedRelations', 'detailRelations'] as $property) {
                if ($reflection->hasProperty($property)) {
                    /** @var list<string> $declared */
                    $declared = $reflection->getProperty($property)->getValue($controller);
                    foreach ($declared as $path) {
                        $paths[] = [$property, $path];
                    }
                }
            }

            foreach ($paths as [$property, $path]) {
                $model = new $modelClass;
                $walked = [];
                foreach (explode('.', $path) as $segment) {
                    $walked[] = $segment;
                    $this->assertTrue(method_exists($model, $segment), "{$class}::\${$property}: '{$path}' is not a relation");
                    $relation = $model->{$segment}();
                    $this->assertInstanceOf(Relation::class, $relation, "{$class}::\${$property}: '{$path}'");
                    if ($relation instanceof MorphTo) {
                        $this->assertNotEmpty($morphTargets[implode('.', $walked)] ?? [], "{$class}: '{$path}' needs morph targets");

                        break;
                    }
                    $model = $relation->getRelated();
                }
            }
        }
    }
}
