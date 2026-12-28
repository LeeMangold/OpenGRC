<?php

namespace Tests\Support;

use App\Models\User;
use Closure;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

/**
 * Calls Filament actions the way a hostile client does: by posting to the component, without
 * first asking whether the button is visible.
 */
trait CallsFilamentActions
{
    protected function setUpFilamentActions(): void
    {
        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Mail::fake();
        Queue::fake();
    }

    /**
     * A user with the seeded Regular User role (List and Read everywhere) plus exactly these permissions.
     *
     * @param  array<string>  $permissions
     */
    protected function regularUser(array $permissions = []): User
    {
        $user = User::factory()->create();
        $user->assignRole('Regular User');
        $this->grant($user, $permissions);

        return $user;
    }

    /**
     * @param  array<string>  $permissions
     */
    protected function grant(User $user, array $permissions): void
    {
        foreach ($permissions as $permission) {
            // The seeder and the migrations own the names; a typo must not create a new one.
            $user->givePermissionTo(Permission::findByName($permission, 'web'));
        }
    }

    protected function open(ActionCase $case, User $user): Testable
    {
        Filament::setCurrentPanel(Filament::getPanel($case->panel));
        $this->actingAs($user);

        $page = Livewire::test($case->component, $case->parameters);
        // Refusals below must come from the action, not from the page.
        $page->assertOk();

        return $page;
    }

    /**
     * @param  string|TestAction|array<int, string|TestAction>  $action
     * @param  array<string, mixed>  $data
     * @param  array<int, Model>|null  $selected
     */
    protected function forceAction(Testable $page, string|TestAction|array $action, array $data = [], ?array $selected = null): void
    {
        if ($selected !== null) {
            $page->set('selectedTableRecords', array_map(fn (Model $record): string => (string) $record->getKey(), $selected));
        }

        $depth = is_array($action) ? count($action) : 1;
        $page->mountAction($action);

        if (count($page->instance()->mountedActions ?? []) < $depth) {
            return;
        }

        if ($data !== []) {
            $page->fillForm($data);
        }

        $page->callMountedAction();
    }

    protected function assertActionRefused(ActionCase $case): void
    {
        $user = $this->regularUser($case->access);
        $page = $this->open($case, $user);
        $before = $this->databaseFingerprint();

        $this->forceAction($page, $case->action, $case->data, $case->selected);

        $this->assertDatabaseUnchanged($before);
        $this->assertNoSideEffects($page);
    }

    protected function assertActionPermitted(ActionCase $case): void
    {
        $user = $this->regularUser($case->access);
        $case->grant instanceof Closure ? ($case->grant)($user) : $this->grant($user, $case->grant);

        $page = $this->open($case, $user->fresh());
        $before = $this->databaseFingerprint();

        if ($case->selected !== null) {
            $page->selectTableRecords($case->selected);
        }

        $page->callAction($case->action, $case->data);
        $page->assertHasNoFormErrors();

        ($case->succeeded)($user);

        // Admission is not outcome: something must actually have happened.
        $this->assertTrue(
            $before !== $this->databaseFingerprint() || $this->hasSideEffects($page),
            'The permitted action did nothing.'
        );
    }

    /**
     * @param  array<string, string>  $before
     */
    protected function assertDatabaseUnchanged(array $before): void
    {
        $this->assertSame([], array_keys(array_diff_assoc($this->databaseFingerprint(), $before)), 'A refused action changed these tables.');
    }

    protected function assertNoSideEffects(Testable $page): void
    {
        $this->assertFalse($this->hasSideEffects($page), 'A refused action sent mail, queued a job, downloaded a file or redirected.');
    }

    protected function hasSideEffects(Testable $page): bool
    {
        return Mail::sent(fn (Mailable $mail): bool => true)->isNotEmpty()
            || Mail::queued(fn (Mailable $mail): bool => true)->isNotEmpty()
            || Queue::pushedJobs() !== []
            || isset($page->effects['download'])
            || isset($page->effects['redirect']);
    }

    /**
     * A checksum of every table's content, so that a swapped pivot row is caught as well as a count.
     *
     * @return array<string, string>
     */
    protected function databaseFingerprint(): array
    {
        $fingerprint = [];

        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if (in_array($table, ['sessions', 'cache', 'cache_locks', 'personal_access_tokens'], true)) {
                continue;
            }

            $rows = DB::table($table)->get()->map(fn (object $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE))->sort()->values()->all();
            $fingerprint[$table] = md5(implode("\n", $rows));
        }

        return $fingerprint;
    }
}
