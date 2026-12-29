<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\QueueMonitor;
use App\Filament\Admin\Pages\RolePermissionMatrix;
use App\Filament\Admin\Resources\BundleResource\Pages\ListBundles;
use App\Filament\Admin\Resources\UserResource\Pages\ListUsers;
use App\Filament\Admin\Resources\VendorUserResource\Pages\CreateVendorUser;
use App\Filament\Admin\Resources\VendorUserResource\Pages\EditVendorUser;
use App\Filament\Admin\Resources\VendorUserResource\Pages\ListVendorUsers;
use App\Mail\VendorInvitationMail;
use App\Models\Bundle;
use App\Models\QueueJob;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorUser;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\ActionCase;
use Tests\Support\CallsFilamentActions;
use Tests\TestCase;

class AdminActionAuthorizationTest extends TestCase
{
    use CallsFilamentActions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFilamentActions();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Notification::fake();
        // The account mails print it.
        setting(['general.url' => 'https://grc.example.com']);
    }

    #[Test]
    public function the_permission_matrix_is_closed_to_everybody_who_cannot_manage_users(): void
    {
        foreach ([$this->regularUser(), $this->securityAdmin()] as $user) {
            $this->actingAs($user);
            Livewire::test(RolePermissionMatrix::class)->assertForbidden();
        }
    }

    #[Test]
    public function permissions_are_only_toggled_by_somebody_who_manages_users(): void
    {
        $role = Role::findByName('Regular User');
        $permission = Permission::findByName('Delete Audits');
        $admin = $this->regularUser(['Manage Users']);
        $this->actingAs($admin);
        $page = Livewire::test(RolePermissionMatrix::class)->assertOk();

        $page->call('togglePermission', $role->id, $permission->id);
        $this->assertTrue($role->fresh()->hasPermissionTo($permission));

        $admin->revokePermissionTo('Manage Users');
        $this->actingAs($admin->fresh());
        $page->call('togglePermission', $role->id, $permission->id)->assertForbidden();
        $this->assertTrue($role->fresh()->hasPermissionTo($permission));
    }

    #[Test]
    public function the_queue_monitor_is_for_people_who_manage_preferences(): void
    {
        $this->actingAs($this->regularUser());
        Livewire::test(QueueMonitor::class)->assertForbidden();

        $this->actingAs($this->securityAdmin());
        Livewire::test(QueueMonitor::class)->assertOk();
    }

    #[Test]
    #[DataProvider('queueActions')]
    public function a_queued_job_can_still_be_removed_by_an_administrator(bool $bulk): void
    {
        DB::table('jobs')->insert([
            'queue' => 'default', 'payload' => '{"displayName":"Job"}', 'attempts' => 0, 'available_at' => 1, 'created_at' => 1,
        ]);
        $job = QueueJob::sole();

        $this->assertActionPermitted(new ActionCase(
            QueueMonitor::class,
            $bulk ? TestAction::make('delete')->table()->bulk() : TestAction::make('delete')->table($job),
            [],
            fn () => self::assertSame(0, QueueJob::count()),
            selected: $bulk ? [$job] : null,
            access: ['Manage Preferences'],
            panel: 'admin',
        ));
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function queueActions(): array
    {
        return ['one' => [false], 'bulk' => [true]];
    }

    #[Test]
    public function inviting_a_user_works_with_manage_users(): void
    {
        $this->assertActionPermitted(new ActionCase(
            ListUsers::class,
            'create',
            [],
            fn () => self::assertTrue(User::where('email', 'new@example.com')->sole()->hasRole('Regular User')),
            data: ['name' => 'New', 'email' => 'new@example.com', 'role' => 'Regular User'],
            access: ['Manage Users'],
            panel: 'admin',
        ));
    }

    #[Test]
    #[DataProvider('userActions')]
    public function user_account_actions_work_with_manage_users(string $action, bool $active): void
    {
        $user = User::factory()->create(['last_activity' => $active ? now() : null]);
        $password = $user->password;

        $this->assertActionPermitted(new ActionCase(
            ListUsers::class,
            TestAction::make($action)->table($user),
            [],
            fn () => self::assertNotSame($password, $user->fresh()->password),
            access: ['Manage Users'],
            panel: 'admin',
        ));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function userActions(): array
    {
        return ['reset' => ['reset_password', true], 'reinvite' => ['reinvite', false]];
    }

    #[Test]
    #[DataProvider('vendorUserActions')]
    public function vendor_accounts_need_update_on_vendors(string $action, bool $active, bool $bulk): void
    {
        $contact = VendorUser::create([
            'vendor_id' => Vendor::factory()->create()->id,
            'name' => 'Contact',
            'email' => 'contact@example.com',
            'password' => $active ? bcrypt('secret-password') : null,
        ])->fresh();
        $case = new ActionCase(
            ListVendorUsers::class,
            $bulk ? TestAction::make($action)->table()->bulk() : TestAction::make($action)->table($contact),
            ['Update Vendors'],
            fn () => match ($action) {
                'delete' => self::assertNull(VendorUser::find($contact->id)),
                'resend_invitation', 'resend_invitations' => Mail::assertSent(VendorInvitationMail::class),
                'reset_password' => Notification::assertSentTo($contact, ResetPassword::class),
                default => self::assertNotSame([], Mail::sent(fn (Mailable $mail): bool => true)->all()),
            },
            selected: $bulk ? [$contact] : null,
            panel: 'admin',
        );

        $this->assertActionRefused($case);
        $this->assertActionPermitted($case);
    }

    /**
     * @return array<string, array{string, bool, bool}>
     */
    public static function vendorUserActions(): array
    {
        return [
            'resend invitation' => ['resend_invitation', false, false],
            'magic link' => ['send_magic_link', true, false],
            'password reset' => ['reset_password', true, false],
            'delete' => ['delete', false, false],
            'bulk resend' => ['resend_invitations', false, true],
            'bulk delete' => ['delete', false, true],
        ];
    }

    #[Test]
    public function vendor_account_pages_follow_the_vendor_permissions(): void
    {
        $contact = VendorUser::create(['vendor_id' => Vendor::factory()->create()->id, 'name' => 'Contact', 'email' => 'contact@example.com']);

        $this->actingAs(User::factory()->create());
        Livewire::test(ListVendorUsers::class)->assertForbidden();

        $this->actingAs($this->regularUser());
        Livewire::test(ListVendorUsers::class)->assertOk();
        Livewire::test(CreateVendorUser::class)->assertForbidden();
        Livewire::test(EditVendorUser::class, ['record' => $contact->id])->assertForbidden();

        $this->actingAs($this->securityAdmin());
        Livewire::test(CreateVendorUser::class)->assertOk();
        Livewire::test(EditVendorUser::class, ['record' => $contact->id])->assertOk();
    }

    #[Test]
    public function bundles_are_imported_by_bundle_managers(): void
    {
        $bundle = Bundle::factory()->create();
        $case = new ActionCase(
            ListBundles::class, TestAction::make('Import')->table($bundle), ['Manage Bundles'], fn () => null,
            access: ['View Bundles'], panel: 'admin',
        );

        $this->assertActionRefused($case);
        $case->action = TestAction::make('fetch')->table();
        $this->assertActionRefused($case);

        $this->actingAs($this->regularUser(['View Bundles', 'Manage Bundles']));
        Livewire::test(ListBundles::class)
            ->assertActionVisible(TestAction::make('Import')->table($bundle))
            ->assertActionVisible(TestAction::make('fetch')->table());
    }

    protected function securityAdmin(): User
    {
        $user = User::factory()->create();
        $user->assignRole('Security Admin');

        return $user;
    }
}
