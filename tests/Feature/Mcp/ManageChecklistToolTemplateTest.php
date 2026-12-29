<?php

namespace Tests\Feature\Mcp;

use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Models\Survey;
use App\Models\SurveyTemplate;
use App\Models\User;
use Database\Seeders\ChecklistPermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Tests\TestCase;

class ManageChecklistToolTemplateTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(ChecklistPermissionSeeder::class);
        setting(['mcp.enabled' => true]);

        // These tests are about which template a checklist may be created from,
        // not about permissions. Permission checks behind the MCP route resolve
        // to the Passport guard while permissions are seeded under `web`, so a
        // non-admin role is refused before validation runs; a Super Admin gets
        // through to the validation under test.
        $this->user = User::factory()->create(['password_reset_required' => false]);
        $this->user->assignRole('Super Admin');
    }

    private function template(SurveyType $type): SurveyTemplate
    {
        return SurveyTemplate::create([
            'title' => $type->value.' template',
            'status' => SurveyTemplateStatus::ACTIVE,
            'type' => $type,
            'created_by_id' => $this->user->id,
        ]);
    }

    private function createChecklist(int $templateId): TestResponse
    {
        Passport::actingAs($this->user, ['mcp:use']);

        return $this->postJson('/mcp/opengrc', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'ManageChecklist',
                'arguments' => [
                    'action' => 'create',
                    'data' => ['survey_template_id' => $templateId, 'title' => 'From MCP'],
                ],
            ],
        ]);
    }

    public function test_a_checklist_cannot_be_created_from_a_vendor_assessment_template(): void
    {
        $vendorTemplate = $this->template(SurveyType::VENDOR_ASSESSMENT);

        $this->createChecklist($vendorTemplate->id)->assertOk();

        $this->assertSame(0, Survey::query()->where('survey_template_id', $vendorTemplate->id)->count());
    }

    public function test_a_checklist_can_be_created_from_an_active_checklist_template(): void
    {
        $checklistTemplate = $this->template(SurveyType::INTERNAL_CHECKLIST);

        $response = $this->createChecklist($checklistTemplate->id)->assertOk();

        $this->assertStringContainsString('"success": true', (string) $response->json('result.content.0.text'), (string) $response->getContent());
        $this->assertSame(1, Survey::query()->where('survey_template_id', $checklistTemplate->id)->count());
    }
}
