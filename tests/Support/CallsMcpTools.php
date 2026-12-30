<?php

namespace Tests\Support;

use App\Models\User;
use Database\Seeders\ChecklistPermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\PersonalAccessTokenFactory;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Calls the MCP server the way a client does: a POST to its route with a Passport token.
 */
trait CallsMcpTools
{
    /** @var array<int, string> by user ID */
    private array $mcpTokens = [];

    private bool $permissionsAreSeeded = true;

    /**
     * @var array{string, string}|null
     */
    private static ?array $passportKeys = null;

    /**
     * @param  bool  $seeded  false saves seconds, and then a permission needs no seeder to exist
     */
    protected function setUpMcp(bool $seeded = true): void
    {
        if (self::$passportKeys === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048]);
            $this->assertNotFalse($key);
            openssl_pkey_export($key, $private);
            $details = openssl_pkey_get_details($key);
            $this->assertIsArray($details);
            self::$passportKeys = [(string) $private, (string) $details['key']];
        }

        config([
            'passport.private_key' => self::$passportKeys[0],
            'passport.public_key' => self::$passportKeys[1],
        ]);

        if ($seeded) {
            $this->seed(RolePermissionSeeder::class);
            $this->seed(ChecklistPermissionSeeder::class);
        }

        $this->permissionsAreSeeded = $seeded;
        app(ClientRepository::class)->createPersonalAccessGrantClient('MCP tests', 'users');
        setting(['mcp.enabled' => true]);
    }

    /**
     * A non-admin holding exactly these permissions.
     *
     * @param  list<string>  $permissions
     */
    protected function userWithPermissions(array $permissions): User
    {
        $role = Role::create(['name' => 'MCP test role '.uniqid(), 'guard_name' => 'web']);

        if (! $this->permissionsAreSeeded) {
            array_map(fn (string $name) => Permission::findOrCreate($name, 'web'), $permissions);
        }

        // Refuses a name that the application does not seed, so a typo can't pass as a refusal.
        $role->givePermissionTo($permissions);

        $user = User::factory()->create(['password_reset_required' => false]);
        $user->assignRole($role);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    protected function callMcp(User $user, string $method, array $params): TestResponse
    {
        $token = $this->mcpTokens[$user->id] ??= app(PersonalAccessTokenFactory::class)
            ->make($user->id, 'test', ['mcp:use'], 'users')
            ->accessToken;
        auth()->forgetGuards();

        return $this->withToken($token)->postJson('/mcp/opengrc', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $method,
            'params' => $params,
        ])->assertOk();
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function callTool(User $user, string $tool, array $arguments, bool $succeeds = true): array
    {
        $response = $this->callMcp($user, 'tools/call', ['name' => $tool, 'arguments' => $arguments]);
        $result = json_decode((string) $response->json('result.content.0.text'), true);

        $this->assertIsArray($result, (string) $response->getContent());
        $this->assertSame($succeeds, $result['success'] ?? null, (string) $response->getContent());

        return $result;
    }
}
