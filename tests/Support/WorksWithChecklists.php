<?php

namespace Tests\Support;

use App\Enums\QuestionType;
use App\Enums\SurveyStatus;
use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Models\Survey;
use App\Models\SurveyQuestion;
use App\Models\SurveyTemplate;
use App\Models\User;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\PersonalAccessTokenFactory;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Checklists, users with exact permissions and calls to the MCP endpoint.
 */
trait WorksWithChecklists
{
    /** @var array{string, string}|null */
    private static ?array $passportKeys = null;

    /** Call this in setUp() to use callTool(). */
    private function allowMcp(): void
    {
        if (self::$passportKeys === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048]);
            $this->assertNotFalse($key);
            openssl_pkey_export($key, $private);
            $details = openssl_pkey_get_details($key);
            $this->assertIsArray($details);
            self::$passportKeys = [(string) $private, (string) $details['key']];
        }

        config(['passport.private_key' => self::$passportKeys[0], 'passport.public_key' => self::$passportKeys[1]]);
        app(ClientRepository::class)->createPersonalAccessGrantClient('Tests', 'users');
        setting(['mcp.enabled' => true]);
    }

    private function question(SurveyTemplate $template): SurveyQuestion
    {
        return SurveyQuestion::create([
            'survey_template_id' => $template->id, 'question_text' => 'Is the door locked?', 'question_type' => QuestionType::BOOLEAN,
            'is_required' => true, 'sort_order' => 1,
        ]);
    }

    private function checklist(?User $approver, SurveyStatus $status = SurveyStatus::COMPLETED): Survey
    {
        $creator = User::factory()->create();
        $template = SurveyTemplate::create([
            'title' => 'Quarterly check', 'status' => SurveyTemplateStatus::ACTIVE, 'type' => SurveyType::INTERNAL_CHECKLIST, 'created_by_id' => $creator->id,
        ]);

        return Survey::create([
            'survey_template_id' => $template->id, 'title' => 'Q1 check', 'status' => $status, 'type' => SurveyType::INTERNAL_CHECKLIST,
            'created_by_id' => $creator->id, 'approver_id' => $approver?->id,
        ]);
    }

    /**
     * A non-admin with exactly these permissions, on the guards of the web and the API, and of MCP.
     */
    private function userWith(string ...$permissions): User
    {
        $user = User::factory()->create(['password_reset_required' => false]);

        foreach (['web', 'api'] as $guard) {
            $role = Role::create(['name' => 'Test role '.uniqid(), 'guard_name' => $guard]);
            foreach ($permissions as $permission) {
                // Only names the application seeds, so a typo cannot pass as a refusal.
                $this->assertDatabaseHas('permissions', ['name' => $permission, 'guard_name' => 'web']);
                $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => $guard]));
            }
            $user->roles()->attach($role);
        }

        return $user->fresh();
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create(['password_reset_required' => false]);
        $user->assignRole(Role::findOrCreate('Super Admin', 'web'));

        return $user;
    }

    private function deactivatedUser(): User
    {
        $user = User::factory()->create();
        $user->delete();

        return $user;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function callTool(User $user, array $arguments, string $tool = 'ManageChecklist'): array
    {
        $token = app(PersonalAccessTokenFactory::class)->make($user->id, 'test', ['mcp:use'], 'users')->accessToken;
        auth()->forgetGuards();

        $response = $this->withToken($token)->postJson('/mcp/opengrc', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments],
        ])->assertOk();
        $result = json_decode((string) $response->json('result.content.0.text'), true);
        $this->assertIsArray($result, (string) $response->getContent());

        return $result;
    }
}
