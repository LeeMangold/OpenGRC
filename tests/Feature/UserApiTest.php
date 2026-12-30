<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Spatie\Permission\Events\RoleAttached;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The API asks the same policy about users as the web pages do.
 */
class UserApiTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Correct-Horse-Battery-9';

    protected function setUp(): void
    {
        parent::setUp();

        // The password rule asks a web service about leaked passwords.
        Http::preventStrayRequests();
        Http::fake(['api.pwnedpasswords.com/*' => Http::response('')]);
        Role::create(['name' => 'Reader', 'guard_name' => 'web']);
        Role::create(['name' => 'Writer', 'guard_name' => 'web']);
    }

    #[Test]
    public function only_the_permission_to_manage_users_lets_the_api_write_users(): void
    {
        $user = User::factory()->create(['name' => 'Before']);
        $user->assignRole('Reader');
        $actor = $this->actAsUserWith('Create Users', 'Update Users');
        $count = User::count();

        $this->postJson('/api/users', $this->newUser())->assertForbidden();
        $this->putJson("/api/users/{$user->id}", ['name' => 'After', 'roles' => ['Writer']])->assertForbidden();
        $this->putJson("/api/users/{$actor->id}", ['roles' => ['Writer']])->assertForbidden();

        $this->assertSame($count, User::count());
        $this->assertSame('Before', $user->fresh()->name);
        $this->assertSame(['Reader'], $user->fresh()->getRoleNames()->all());
        $this->assertSame([], $actor->fresh()->getRoleNames()->all());
    }

    #[Test]
    public function a_user_manager_creates_and_updates_users_with_roles(): void
    {
        $this->actAsUserWith('Manage Users');

        $response = $this->postJson('/api/users', $this->newUser())
            ->assertCreated()
            ->assertJsonPath('data.roles.0.name', 'Reader')
            ->assertJsonMissingPath('data.password');
        $user = User::findOrFail($response->json('data.id'));
        $this->assertSame(['Reader'], $user->getRoleNames()->all());
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));

        $this->putJson("/api/users/{$user->id}", ['name' => 'After', 'password' => null, 'roles' => ['Writer']])
            ->assertOk()
            ->assertJsonPath('data.name', 'After')
            ->assertJsonPath('data.roles.0.name', 'Writer');
        $this->assertSame(['Writer'], $user->fresh()->getRoleNames()->all());
        $this->assertTrue(Hash::check(self::PASSWORD, $user->fresh()->password));

        $this->putJson("/api/users/{$user->id}", ['password' => 'Another-Horse-Battery-9', 'password_confirmation' => 'Another-Horse-Battery-9'])->assertOk();
        $this->assertTrue(Hash::check('Another-Horse-Battery-9', $user->fresh()->password));
        $this->assertSame(['Writer'], $user->fresh()->getRoleNames()->all(), 'Roles that are not sent stay');

        $this->putJson("/api/users/{$user->id}", ['roles' => []])->assertOk();
        $this->assertSame([], $user->fresh()->getRoleNames()->all());
    }

    #[Test]
    public function a_user_is_not_saved_without_its_roles(): void
    {
        $this->actAsUserWith('Manage Users');
        $user = User::factory()->create(['name' => 'Before']);
        $count = User::count();

        // Stands in for a database that fails once the user itself is written.
        config(['permission.events_enabled' => true]);
        $this->app['events']->listen(RoleAttached::class, fn () => throw new RuntimeException('No roles today'));

        $this->postJson('/api/users', $this->newUser())->assertServerError();
        $this->putJson("/api/users/{$user->id}", ['name' => 'After', 'roles' => ['Writer']])->assertServerError();

        $this->assertSame($count, User::count());
        $this->assertSame('Before', $user->fresh()->name);
        $this->assertSame([], $user->fresh()->getRoleNames()->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function newUser(): array
    {
        return [
            'name' => 'New user',
            'email' => 'new-user@example.com',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            'roles' => ['Reader'],
        ];
    }

    private function actAsUserWith(string ...$permissions): User
    {
        $user = User::factory()->create();

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        Sanctum::actingAs($user);

        return $user;
    }
}
