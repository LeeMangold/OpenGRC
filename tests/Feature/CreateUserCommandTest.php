<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CreateUserCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_require_password_reset_option_forces_a_password_change(): void
    {
        $this->artisan('opengrc:create-user', [
            'email' => 'first-admin@example.com',
            'password' => 'generated-secret-123',
            '--require-password-reset' => true,
        ])->assertSuccessful();

        $user = User::where('email', 'first-admin@example.com')->firstOrFail();

        $this->assertTrue((bool) $user->password_reset_required);
        $this->assertTrue(Hash::check('generated-secret-123', $user->password));
    }

    public function test_without_the_option_no_password_change_is_required(): void
    {
        $this->artisan('opengrc:create-user', [
            'email' => 'installer-admin@example.com',
            'password' => 'chosen-by-operator',
        ])->assertSuccessful();

        $user = User::where('email', 'installer-admin@example.com')->firstOrFail();

        $this->assertFalse((bool) $user->password_reset_required);
    }
}
