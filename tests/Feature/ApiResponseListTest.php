<?php

namespace Tests\Feature;

use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Kirschbaum\Commentions\CommentSubscription;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * GET /api/data-request-responses has the same responses that can be opened one by one.
 */
class ApiResponseListTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, DataRequestResponse> */
    private array $responses;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $request = DataRequest::factory()->create();

        foreach (['own', 'followed', 'mentioned', 'other'] as $name) {
            $this->responses[$name] = DataRequestResponse::create([
                'data_request_id' => $request->id,
                'requester_id' => User::factory()->create()->id,
                'requestee_id' => $name === 'own' ? $this->user->id : User::factory()->create()->id,
                'response' => "The {$name} answer",
                'status' => 'Pending',
            ]);
        }

        CommentSubscription::create([
            'subscribable_type' => DataRequestResponse::class,
            'subscribable_id' => $this->responses['followed']->id,
            'subscriber_type' => User::class,
            'subscriber_id' => $this->user->id,
        ]);
        $author = User::factory()->create();
        foreach (['mentioned' => $this->user, 'other' => $author] as $name => $mentioned) {
            $this->responses[$name]->comments()->create([
                'body' => '<p><span data-type="mention" data-id="'.$mentioned->id.'">@Someone</span></p>',
                'author_type' => User::class,
                'author_id' => $author->id,
            ]);
        }
    }

    #[Test]
    public function the_list_has_the_responses_that_can_be_opened(): void
    {
        $this->actWith('List DataRequestResponses', 'Read DataRequestResponses');

        $this->assertListed(['own', 'followed', 'mentioned']);

        foreach ($this->responses as $name => $response) {
            $this->getJson("/api/data-request-responses/{$response->id}")->assertStatus($name === 'other' ? 403 : 200);
        }

        $this->getJson('/api/data-request-responses?search=other+answer')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/data-request-responses?no_pagination=1')->assertOk()->assertJsonCount(3, 'data');
    }

    #[Test]
    public function the_list_is_empty_for_someone_who_may_not_read_responses(): void
    {
        $this->actWith('List DataRequestResponses');

        $this->assertListed([]);
    }

    #[Test]
    public function a_super_admin_gets_every_response(): void
    {
        $this->user->assignRole(Role::findOrCreate('Super Admin', 'web'));
        Sanctum::actingAs($this->user);

        $this->assertListed(['own', 'followed', 'mentioned', 'other']);
    }

    /**
     * @param  list<string>  $names
     */
    private function assertListed(array $names): void
    {
        $this->assertEqualsCanonicalizing(
            array_map(fn (string $name): int => $this->responses[$name]->id, $names),
            $this->getJson('/api/data-request-responses')->assertOk()->json('data.*.id'),
        );
    }

    private function actWith(string ...$permissions): void
    {
        foreach ($permissions as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        Sanctum::actingAs($this->user);
    }
}
