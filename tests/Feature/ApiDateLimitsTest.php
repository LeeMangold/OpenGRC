<?php

namespace Tests\Feature;

use App\Enums\ResponseStatus;
use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Models\Audit;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\Policy;
use App\Models\Survey;
use App\Models\SurveyTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ApiDateLimitsTest extends TestCase
{
    use RefreshDatabase;

    private function actAsUserWith(string ...$permissions): User
    {
        $user = User::factory()->create();

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        Sanctum::actingAs($user);

        return $user;
    }

    private function requestOnAuditOf(User $user): DataRequest
    {
        return DataRequest::factory()->create(['audit_id' => Audit::factory()->create(['manager_id' => $user->id])->id, 'audit_item_id' => null]);
    }

    #[Test]
    #[TestWith(['effective_date'])]
    #[TestWith(['retired_date'])]
    public function a_policy_date_has_to_fit(string $field): void
    {
        $this->actAsUserWith('Create Policies', 'Update Policies', 'Read Policies', 'List Policies');
        $policy = ['code' => 'POL-1', 'name' => 'Policy'];

        foreach (['+10000-01-01', '0999-12-31', '20310115', 20310115] as $date) {
            $this->postJson('/api/policies', [...$policy, $field => $date])->assertJsonValidationErrorFor($field);
        }

        $id = $this->postJson('/api/policies', [...$policy, $field => '2050-06-01'])->assertCreated()->json('data.id');
        $this->putJson("/api/policies/$id", [$field => '+10000-01-01'])->assertJsonValidationErrorFor($field);
        $this->assertSame('2050-06-01', Policy::findOrFail($id)->{$field}->toDateString());

        $this->putJson("/api/policies/$id", [$field => '15.01.2031'])->assertOk();
        $this->assertSame('2031-01-15', Policy::findOrFail($id)->{$field}->toDateString());
    }

    #[Test]
    public function the_due_date_of_a_checklist_has_to_fit(): void
    {
        $user = $this->actAsUserWith('Create Checklists', 'Update Checklists', 'Read Checklists', 'List Checklists');
        $template = SurveyTemplate::create(['title' => 'Daily', 'type' => SurveyType::INTERNAL_CHECKLIST, 'status' => SurveyTemplateStatus::ACTIVE, 'created_by_id' => $user->id]);

        $this->postJson('/api/checklists', ['survey_template_id' => $template->id, 'due_date' => '+10000-01-01'])->assertJsonValidationErrorFor('due_date');
        $id = $this->postJson('/api/checklists', ['survey_template_id' => $template->id, 'due_date' => '2050-06-01'])->assertCreated()->json('data.id');
        $this->putJson("/api/checklists/$id", ['due_date' => '+10000-01-01'])->assertJsonValidationErrorFor('due_date');
        $this->assertSame('2050-06-01', Survey::findOrFail($id)->due_date->toDateString());
    }

    #[Test]
    #[TestWith(['start_date'])]
    #[TestWith(['end_date'])]
    public function an_audit_date_has_to_fit(string $field): void
    {
        $user = $this->actAsUserWith('Update Audits', 'Read Audits', 'List Audits');
        $audit = Audit::factory()->create(['manager_id' => $user->id])->fresh();

        $this->putJson("/api/audits/{$audit->id}", [$field => '+10000-01-01'])->assertJsonValidationErrorFor($field);
        $this->assertSame($audit->{$field}->toDateString(), $audit->fresh()->{$field}->toDateString());
    }

    #[Test]
    public function the_api_creates_a_data_request_response_with_its_due_date(): void
    {
        $user = $this->actAsUserWith('Create DataRequestResponses', 'Update DataRequests');
        $request = $this->requestOnAuditOf($user);
        $requestee = User::factory()->create();
        $data = ['data_request_id' => $request->id, 'requestee_id' => $requestee->id, 'response' => 'Answer'];

        $this->postJson('/api/data-request-responses', [...$data, 'due_at' => '2038-06-01'])->assertJsonValidationErrorFor('due_at');
        $this->postJson('/api/data-request-responses', [...$data, 'due_at' => '20310115000000'])->assertJsonValidationErrorFor('due_at');
        $this->postJson('/api/data-request-responses', [...$data, 'status' => 'Unknown'])->assertJsonValidationErrorFor('status');
        // Names from before, which the table does not have.
        $this->postJson('/api/data-request-responses', [...$data, 'due_date' => '2031-01-15', 'response_text' => 'Answer'])->assertJsonValidationErrors(['due_date', 'response_text']);
        $this->assertSame(0, DataRequestResponse::count());

        $this->postJson('/api/data-request-responses', [...$data, 'due_at' => '2031-01-15'])->assertCreated();
        $response = DataRequestResponse::sole();
        $this->assertSame('2031-01-15', $response->due_at->toDateString());
        $this->assertSame([$user->id, $requestee->id, 'Answer', ResponseStatus::PENDING], [$response->requester_id, $response->requestee_id, $response->response, $response->status]);
    }

    #[Test]
    public function a_response_cannot_be_added_to_a_request_the_user_may_not_change(): void
    {
        $this->actAsUserWith('Create DataRequestResponses', 'Update DataRequests');
        $request = $this->requestOnAuditOf(User::factory()->create());

        $this->postJson('/api/data-request-responses', ['data_request_id' => $request->id, 'requestee_id' => User::factory()->create()->id])->assertForbidden();
        $this->assertSame(0, DataRequestResponse::count());
    }

    #[Test]
    public function only_someone_who_may_change_the_request_can_move_the_due_date(): void
    {
        $user = $this->actAsUserWith('Read DataRequestResponses');
        $request = $this->requestOnAuditOf(User::factory()->create());
        $response = DataRequestResponse::factory()->pending()->create(['data_request_id' => $request->id, 'requestee_id' => $user->id, 'due_at' => '2031-01-15']);
        $url = "/api/data-request-responses/{$response->id}";

        $this->putJson($url, ['due_at' => '2032-01-15'])->assertJsonValidationErrorFor('due_at');
        $this->putJson($url, ['due_at' => null])->assertJsonValidationErrorFor('due_at');
        $this->putJson($url, ['due_at' => $this->getJson($url)->json('data.due_at'), 'response' => 'Answer'])->assertOk();
        $this->putJson($url, ['due_at' => '2031-01-14T19:00:00-05:00'])->assertOk();
        $this->assertSame(['2031-01-15', 'Answer'], [$response->fresh()->due_at->toDateString(), $response->fresh()->response]);

        $user->givePermissionTo(Permission::findOrCreate('Update DataRequests', 'web'));
        $request->audit->members()->attach($user);
        Sanctum::actingAs($user->fresh());
        $this->putJson($url, ['due_at' => '2038-06-01'])->assertJsonValidationErrorFor('due_at');
        $this->putJson($url, ['due_at' => '2032-01-15'])->assertOk();
        $this->assertSame('2032-01-15', $response->fresh()->due_at->toDateString());
    }

    #[Test]
    public function an_accepted_response_keeps_the_text_that_was_accepted(): void
    {
        $user = $this->actAsUserWith('Read DataRequestResponses');
        $response = DataRequestResponse::factory()->create(['requestee_id' => $user->id, 'status' => ResponseStatus::ACCEPTED, 'response' => 'Accepted text, C:\\']);
        $url = "/api/data-request-responses/{$response->id}";

        $this->putJson($url, ['response' => $response->fresh()->response])->assertOk();
        $this->putJson($url, ['response' => $response->fresh()->response, 'status' => 'Accepted'])->assertOk();
        $this->assertSame(['Accepted text, C:\\', ResponseStatus::ACCEPTED], [$response->fresh()->response, $response->fresh()->status]);

        // Another text is a new answer, which nobody has accepted yet.
        foreach ([['response' => 'Other text'], ['response' => null], ['response' => 'Third text', 'status' => 'Accepted'], ['response' => 'Fourth text', 'status' => 'Pending']] as $data) {
            $response->refresh()->update(['status' => ResponseStatus::ACCEPTED]);
            $this->putJson($url, $data)->assertOk();
            $status = ($data['status'] ?? null) === 'Pending' ? ResponseStatus::PENDING : ResponseStatus::RESPONDED;
            $this->assertSame([$data['response'], $status], [$response->fresh()->response, $response->fresh()->status]);
        }
    }

    #[Test]
    public function responses_can_be_searched_and_sorted_by_due_date(): void
    {
        // The list holds the responses that the caller may read, such as their own.
        $mine = ['requestee_id' => $this->actAsUserWith('List DataRequestResponses', 'Read DataRequestResponses')->id];
        $later = DataRequestResponse::factory()->create([...$mine, 'response' => 'Firewall export', 'due_at' => '2032-01-15']);
        $sooner = DataRequestResponse::factory()->create([...$mine, 'response' => 'Firewall rules', 'due_at' => '2031-01-15']);
        DataRequestResponse::factory()->create([...$mine, 'response' => 'Payroll', 'due_at' => '2030-01-15']);

        $ids = $this->getJson('/api/data-request-responses?search=Firewall&sort=due_at&direction=asc')->assertOk()->json('data.*.id');
        $this->assertSame([$sooner->id, $later->id], $ids);
    }
}
