<?php

namespace Tests\Feature;

use App\Filament\Resources\RiskResource\Pages\CreateRisk;
use App\Filament\Resources\RiskResource\Pages\ViewRisk;
use App\Models\Risk;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * The pages store the score that the API and the import store: likelihood times impact.
 */
class RiskScoreTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_new_risk_gets_its_scores(): void
    {
        $this->actAsUserWith('List Risks', 'Read Risks', 'Create Risks');

        Livewire::test(CreateRisk::class)->assertOk()
            ->fillForm(['code' => '7', 'name' => 'Fire', 'inherent_likelihood' => 5, 'inherent_impact' => 4, 'residual_likelihood' => 2, 'residual_impact' => 3])
            ->call('create')->assertHasNoFormErrors();

        $this->assertScores([5, 4, 20, 2, 3, 6], Risk::sole());
    }

    #[Test]
    public function a_new_risk_with_the_likelihoods_and_impacts_of_the_form_gets_its_scores(): void
    {
        $this->actAsUserWith('List Risks', 'Read Risks', 'Create Risks');

        Livewire::test(CreateRisk::class)->assertOk()
            ->fillForm(['code' => '7', 'name' => 'Fire'])
            ->call('create')->assertHasNoFormErrors();

        $this->assertScores([3, 3, 9, 3, 3, 9], Risk::sole());
    }

    #[Test]
    public function a_changed_risk_gets_its_scores(): void
    {
        $this->actAsUserWith('List Risks', 'Read Risks', 'Update Risks');
        // The scores of this one are wrong, as those of an old record can be.
        $risk = Risk::factory()->create([
            'inherent_likelihood' => 5, 'inherent_impact' => 5, 'inherent_risk' => 1,
            'residual_likelihood' => 4, 'residual_impact' => 2, 'residual_risk' => 1,
        ]);

        Livewire::test(ViewRisk::class, ['record' => $risk->id])->assertOk()
            ->mountAction('Update Risk')->fillForm(['inherent_impact' => 3])
            ->callMountedAction()->assertHasNoFormErrors();

        $this->assertScores([5, 3, 15, 4, 2, 8], $risk->refresh());
    }

    /**
     * @param  list<int>  $expected
     */
    private function assertScores(array $expected, Risk $risk): void
    {
        $this->assertEquals($expected, array_values($risk->only([
            'inherent_likelihood', 'inherent_impact', 'inherent_risk', 'residual_likelihood', 'residual_impact', 'residual_risk',
        ])));
    }

    private function actAsUserWith(string ...$permissions): void
    {
        $user = User::factory()->create();

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        $this->actingAs($user);
    }
}
