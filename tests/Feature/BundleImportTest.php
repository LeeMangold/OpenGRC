<?php

namespace Tests\Feature;

use App\Enums\ControlCategory;
use App\Enums\ControlEnforcementCategory;
use App\Enums\ControlType;
use App\Http\Controllers\BundleController;
use App\Models\Bundle;
use App\Models\Control;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BundleImportTest extends TestCase
{
    use RefreshDatabase;

    private function importBundleWithControls(array $controls): Bundle
    {
        $bundle = Bundle::forceCreate([
            'code' => 'TEST-BUNDLE',
            'name' => 'Test Bundle',
            'version' => '1.0',
            'description' => 'A bundle for tests',
            'authority' => 'Test Authority',
            'repo_url' => 'https://bundles.example.test/TEST-BUNDLE.json',
        ]);

        Http::fake([
            'bundles.example.test/*' => Http::response([
                'code' => 'TEST-BUNDLE',
                'name' => 'Test Bundle',
                'authority' => 'Test Authority',
                'description' => 'A bundle for tests',
                'controls' => $controls,
            ]),
        ]);

        BundleController::importBundle($bundle);

        return $bundle->refresh();
    }

    public function test_bundle_with_values_outside_the_control_enums_imports(): void
    {
        $bundle = $this->importBundleWithControls([
            [
                'code' => 'SAMM-G-SM-1',
                'title' => 'Strategy and Metrics, Level 1',
                'description' => 'Identify objectives',
                'type' => 'Governance',
                'category' => 'Strategy and Metrics',
                'enforcement' => 'Level 1',
            ],
        ]);

        $this->assertSame('imported', $bundle->status);

        $control = Control::where('code', 'SAMM-G-SM-1')->sole();
        $this->assertSame(ControlType::OTHER, $control->type);
        $this->assertSame(ControlCategory::OTHER, $control->category);
        $this->assertSame(ControlEnforcementCategory::OTHER, $control->enforcement);
    }

    public function test_known_values_are_kept_and_matched_case_insensitively(): void
    {
        $this->importBundleWithControls([
            [
                'code' => 'KNOWN-1',
                'title' => 'Known values',
                'description' => 'Uses the app vocabulary',
                'type' => 'technical',
                'category' => 'Detective',
                'enforcement' => ' ADDRESSABLE ',
            ],
            [
                'code' => 'MISSING-1',
                'title' => 'Missing values',
                'description' => 'Omits the classification fields',
            ],
        ]);

        $known = Control::where('code', 'KNOWN-1')->sole();
        $this->assertSame(ControlType::TECHNICAL, $known->type);
        $this->assertSame(ControlCategory::DETECTIVE, $known->category);
        $this->assertSame(ControlEnforcementCategory::ADDRESSABLE, $known->enforcement);

        $missing = Control::where('code', 'MISSING-1')->sole();
        $this->assertSame(ControlType::OTHER, $missing->type);
        $this->assertSame(ControlCategory::OTHER, $missing->category);
        $this->assertSame(ControlEnforcementCategory::OTHER, $missing->enforcement);
    }
}
