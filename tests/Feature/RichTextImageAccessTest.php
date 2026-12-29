<?php

namespace Tests\Feature;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Enums\ControlCategory;
use App\Enums\ControlEnforcementCategory;
use App\Enums\ControlType;
use App\Filament\Resources\ControlResource\Pages\CreateControl;
use App\Filament\Resources\PolicyResource\Pages\CreatePolicy;
use App\Filament\Resources\PolicyResource\Pages\ViewPolicy;
use App\Filament\Resources\ProgramResource\Pages\EditProgram;
use App\Filament\Resources\ProgramResource\Pages\ProgramPage;
use App\Http\Controllers\PdfHelper;
use App\Models\Audit;
use App\Models\FileAttachment;
use App\Models\Policy;
use App\Models\Program;
use App\Models\Standard;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorUser;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Rich text is client-written, so an image it references is only shown or
 * embedded in a PDF for a user who may read that file.
 */
class RichTextImageAccessTest extends TestCase
{
    use RefreshDatabase;

    /** An audit's private screenshot, which the attacker cannot read. */
    private const VICTIM = 'attachments/1730000000-ab/screenshot.png';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        Notification::fake();
        Mail::fake();

        config(['filesystems.default' => 'private']);
        Storage::fake('private');
        Storage::fake('public');
        Filament::setCurrentPanel(Filament::getPanel('app'));

        Storage::disk('private')->put(self::VICTIM, $this->png());
        FileAttachment::create([
            'file_name' => 'screenshot.png',
            'file_path' => self::VICTIM,
            'description' => 'Screenshot',
            'audit_id' => Audit::factory()->create()->id,
        ]);
    }

    protected function png(): string
    {
        return UploadedFile::fake()->image('a.png', 20, 20)->getContent();
    }

    /**
     * @param  list<string>  $permissions
     */
    protected function userWith(array $permissions): User
    {
        $role = Role::create(['name' => 'Only '.Str::random(8), 'guard_name' => 'web'])
            ->givePermissionTo($permissions);

        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /**
     * Images in the PDF the user downloads from the policy page.
     *
     * @param  list<string>  $permissions
     */
    protected function imagesInPolicyPdf(array $permissions, string $src): int
    {
        $policy = Policy::factory()->create(['body' => '<p>Body</p><img src="'.$src.'">']);
        $this->actingAs($this->userWith($permissions));

        return $this->imagesInDownload(Livewire::test(ViewPolicy::class, ['record' => $policy->id])->assertOk()->callAction('download_policy'));
    }

    protected function imagesInDownload(mixed $page): int
    {
        $pdf = base64_decode((string) data_get($page->effects, 'download.content'));
        $this->assertStringStartsWith('%PDF', $pdf);

        return substr_count($pdf, '/Subtype /Image');
    }

    /**
     * Every form of reference that reads the private disk.
     *
     * @return array<string, array{string}>
     */
    public static function privateReferences(): array
    {
        return [
            'private route' => ['/app/priv-storage/%s'],
            'private route with host' => ['http://localhost/app/priv-storage/%s'],
            'media route' => ['/media/%s'],
            'public prefix' => ['/storage/%s'],
        ];
    }

    #[Test]
    #[DataProvider('privateReferences')]
    public function policy_pdf_embeds_a_private_image_only_for_a_user_who_may_read_it(string $reference): void
    {
        config(['app.url' => 'http://localhost']);
        $src = sprintf($reference, self::VICTIM);
        $withoutImage = $this->imagesInPolicyPdf(['List Policies', 'Read Policies'], '/nothing.png');

        $this->assertSame($withoutImage, $this->imagesInPolicyPdf(['List Policies', 'Read Policies'], $src));
        $this->assertGreaterThan($withoutImage, $this->imagesInPolicyPdf(['List Policies', 'Read Policies', 'Read Audits'], $src));
    }

    #[Test]
    public function ssp_pdf_embeds_program_images_and_no_other_private_image(): void
    {
        Storage::disk('private')->put('ssp-uploads/diagram.png', $this->png());
        $this->actingAs($this->userWith(['List Programs', 'Read Programs']));
        $images = function (string $src): int {
            $program = Program::factory()->create(['description' => '<p>Boundary</p><img src="'.$src.'">']);

            return $this->imagesInDownload(Livewire::test(ProgramPage::class, ['record' => $program->id])->assertOk()->callAction('download_ssp'));
        };
        $withoutImage = $images('/nothing.png');

        $this->assertSame($withoutImage, $images('/app/priv-storage/'.self::VICTIM));

        $this->assertGreaterThan($withoutImage, $images('/app/priv-storage/ssp-uploads/diagram.png'));
        $this->assertGreaterThan($withoutImage, $images('/storage/ssp-uploads/diagram.png'));
        $this->assertGreaterThan($withoutImage, $images('https://bucket.s3.amazonaws.com/ssp-uploads/diagram.png?X-Amz-Expires=300'));
    }

    #[Test]
    public function policy_pdf_does_not_embed_a_program_image_for_a_user_without_program_access(): void
    {
        Storage::disk('private')->put('ssp-uploads/diagram.png', $this->png());
        $withoutImage = $this->imagesInPolicyPdf(['List Policies', 'Read Policies'], '/nothing.png');

        foreach (['/app/priv-storage/ssp-uploads/diagram.png', 'http://127.0.0.1/ssp-uploads/diagram.png'] as $src) {
            $this->assertSame($withoutImage, $this->imagesInPolicyPdf(['List Policies', 'Read Policies'], $src));
            $this->assertGreaterThan($withoutImage, $this->imagesInPolicyPdf(['List Policies', 'Read Policies', 'Read Programs'], $src));
        }
    }

    #[Test]
    public function policy_pdf_embeds_an_image_from_the_public_disk(): void
    {
        Storage::disk('public')->put('policy.png', $this->png());

        $this->assertGreaterThan(
            $this->imagesInPolicyPdf(['List Policies', 'Read Policies'], '/nothing.png'),
            $this->imagesInPolicyPdf(['List Policies', 'Read Policies'], '/storage/policy.png'),
        );
    }

    #[Test]
    public function without_a_signed_in_user_only_program_images_are_embedded(): void
    {
        // A queued job has no user to ask about.
        Storage::disk('private')->put('ssp-uploads/diagram.png', $this->png());
        $victim = '<img src="/app/priv-storage/'.self::VICTIM.'">';

        $this->assertSame($victim, PdfHelper::convertImagesToBase64($victim));
        $this->assertStringContainsString('data:image/png', PdfHelper::convertImagesToBase64('<img src="/app/priv-storage/ssp-uploads/diagram.png">'));
    }

    #[Test]
    public function a_vendor_portal_user_gets_no_private_image(): void
    {
        Storage::disk('private')->put('ssp-uploads/diagram.png', $this->png());
        $this->actingAs(VendorUser::create([
            'vendor_id' => Vendor::factory()->create()->id,
            'name' => 'Vendor Contact',
            'email' => 'contact@vendor.test',
            'password' => 'password-123456',
        ]), 'vendor');
        $html = '<img src="/app/priv-storage/ssp-uploads/diagram.png">';

        $this->assertSame($html, PdfHelper::convertImagesToBase64($html));

        // Also where the vendor guard is not the default one: that is not "nobody signed in".
        Auth::shouldUse('web');
        $this->assertSame($html, PdfHelper::convertImagesToBase64($html));
    }

    // ---------------------------------------------------------------
    // Images uploaded in rich text editors
    // ---------------------------------------------------------------

    /**
     * Upload an image in each given editor of a create page and save it.
     *
     * @param  class-string  $page
     * @param  list<string>  $editors
     * @param  array<string, mixed>  $form
     */
    protected function createWithImages(string $page, array $editors, array $form): void
    {
        $test = Livewire::test($page)->assertOk();

        foreach ($editors as $editor) {
            $test->set("componentFileAttachments.data.{$editor}.img", UploadedFile::fake()->image('a.png', 20, 20));
            $form[$editor] = ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['id' => 'img', 'src' => 'blob:x']]]];
        }

        $test->fillForm($form)->call('create')->assertHasNoErrors();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function privateRichTextDisks(): array
    {
        return ['private' => ['private', '/app/priv-storage/'], 's3' => ['s3', '/media/']];
    }

    #[Test]
    #[DataProvider('privateRichTextDisks')]
    public function policy_images_are_served_to_policy_readers(string $disk, string $route): void
    {
        setting(['storage.driver' => $disk]);
        config(['filesystems.default' => $disk]);
        Storage::fake($disk);
        $this->actingAs($this->userWith(['List Policies', 'Read Policies', 'Create Policies']));

        $status = Taxonomy::query()->firstOrCreate(['slug' => 'policy-status'], ['name' => 'Policy Status', 'type' => 'policy']);
        $draft = $status->children()->firstOrCreate(['slug' => 'draft-status'], ['name' => 'Draft', 'type' => 'policy']);
        $this->createWithImages(CreatePolicy::class, ['policy_scope', 'purpose', 'body'], ['code' => 'POL-1', 'name' => 'Policy', 'status_id' => $draft->id]);

        $this->assertServedTo('Read Policies', $disk, $route, 3);
    }

    #[Test]
    #[DataProvider('privateRichTextDisks')]
    public function control_images_are_served_to_control_readers(string $disk, string $route): void
    {
        setting(['storage.driver' => $disk]);
        config(['filesystems.default' => $disk]);
        Storage::fake($disk);
        $this->actingAs($this->userWith(['List Controls', 'Read Controls', 'Create Controls']));

        $this->createWithImages(CreateControl::class, ['description', 'discussion', 'test'], [
            'code' => 'AC-1',
            'title' => 'Access',
            'enforcement' => ControlEnforcementCategory::MANDATORY->value,
            'type' => ControlType::ADMINISTRATIVE->value,
            'category' => ControlCategory::PREVENTIVE->value,
            'standard_id' => Standard::factory()->create()->id,
        ]);

        $this->assertServedTo('Read Controls', $disk, $route, 3);
    }

    protected function assertServedTo(string $permission, string $disk, string $route, int $expected): void
    {
        $paths = array_values(array_filter(
            Storage::disk($disk)->allFiles(),
            fn (string $path): bool => $path !== self::VICTIM && ! str_starts_with($path, 'livewire-tmp/'),
        ));
        $this->assertCount($expected, $paths);

        foreach ($paths as $path) {
            $this->actingAs($this->userWith([$permission]))->get($route.$path)->assertOk();
            $this->actingAs($this->userWith(['Read Risks']))->get($route.$path)->assertNotFound();
        }

        // Reading the record type does not open other files at the disk root.
        Storage::disk($disk)->put('root.png', $this->png());
        $this->actingAs($this->userWith([$permission]))->get($route.'root.png')->assertNotFound();
    }

    #[Test]
    public function program_editor_gives_no_link_to_a_file_outside_its_folder(): void
    {
        // The link is presigned on S3, so it would open whatever the text names.
        setting(['storage.driver' => 's3']);
        Storage::fake('s3');
        Storage::disk('s3')->put(self::VICTIM, 'x');
        Storage::disk('s3')->put('ssp-uploads/diagram.png', 'x');
        $this->actingAs($this->userWith(['List Programs', 'Read Programs', 'Update Programs']));
        $state = function (string $id): string {
            $program = Program::factory()->create(['description' => '<p>a</p><img data-id="'.$id.'">']);

            return (string) json_encode(Livewire::test(EditProgram::class, ['record' => $program->id])->assertOk()->get('data.description'), JSON_UNESCAPED_SLASHES);
        };

        $this->assertStringNotContainsString('screenshot.png?', $state(self::VICTIM));
        $this->assertStringContainsString('ssp-uploads/diagram.png?', $state('ssp-uploads/diagram.png'));
    }
}
