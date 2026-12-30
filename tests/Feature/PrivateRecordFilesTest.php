<?php

namespace Tests\Feature;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Enums\ControlCategory;
use App\Enums\ControlEnforcementCategory;
use App\Enums\ControlType;
use App\Filament\Resources\AssetResource\Pages\CreateAsset;
use App\Filament\Resources\AssetResource\Pages\EditAsset;
use App\Filament\Resources\AssetResource\Pages\ViewAsset;
use App\Filament\Resources\ControlResource\Pages\CreateControl;
use App\Filament\Resources\ControlResource\Pages\EditControl;
use App\Filament\Resources\ControlResource\Pages\ViewControl;
use App\Filament\Resources\DataRequestResource\Pages\ViewDataRequest;
use App\Filament\Resources\PolicyResource\Pages\CreatePolicy;
use App\Filament\Resources\PolicyResource\Pages\EditPolicy;
use App\Filament\Resources\PolicyResource\Pages\ViewPolicy;
use App\Filament\Resources\PolicyResource\Pages\ViewPolicyDetails;
use App\Filament\Resources\ProgramResource\Pages\EditProgram;
use App\Models\Asset;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\Control;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\FileAttachment;
use App\Models\Policy;
use App\Models\Program;
use App\Models\Standard;
use App\Models\User;
use App\Services\RichTextImages;
use App\Services\StoredPath;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\Support\IgnoresCaseLikeMySql;
use Tests\TestCase;

/**
 * Files uploaded to internal records are stored where only a signed-in user
 * who may read the record type can open them, and still show on its pages.
 */
class PrivateRecordFilesTest extends TestCase
{
    use IgnoresCaseLikeMySql;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        Notification::fake();
        Mail::fake();

        $this->useDisk('private');
        Storage::fake('public');
        Filament::setCurrentPanel(Filament::getPanel('app'));
    }

    protected function useDisk(string $disk): void
    {
        setting(['storage.driver' => $disk]);
        config(['filesystems.default' => $disk]);
        Storage::fake($disk);

        if ($disk === 'private') {
            // A faked disk makes temporary links, which the real one doesn't.
            Storage::set($disk, Storage::build([...config('filesystems.disks.private'), 'root' => Storage::disk($disk)->path('')]));
        }

        if ($disk === 's3') {
            Storage::disk('s3')->buildTemporaryUrlsUsing(fn (string $path): string => "https://bucket.test/{$path}?X-Amz-Signature=1");
        }
    }

    /**
     * @param  list<string>  $permissions
     */
    protected function userWith(array $permissions): User
    {
        $role = Role::create(['name' => 'Only '.Str::random(8), 'guard_name' => 'web'])->givePermissionTo($permissions);
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    protected function png(): string
    {
        return UploadedFile::fake()->image('a.png', 20, 20)->getContent();
    }

    /**
     * @return list<string>
     */
    protected function filesOn(string $disk): array
    {
        return array_values(array_filter(Storage::disk($disk)->allFiles(), fn (string $path): bool => ! str_starts_with($path, 'livewire-tmp/')));
    }

    /**
     * Add an uploaded image to each editor of an open form.
     *
     * @param  list<string>  $editors
     */
    protected function addImages(Testable $page, array $editors): Testable
    {
        $form = [];

        foreach ($editors as $editor) {
            $page->set("componentFileAttachments.data.{$editor}.img", UploadedFile::fake()->image('a.png', 20, 20));
            $form[$editor] = ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['id' => 'img', 'src' => 'blob:x']]]];
        }

        return $page->fillForm($form);
    }

    /**
     * @return array<string, mixed>
     */
    protected function policyForm(): array
    {
        $status = Taxonomy::query()->firstOrCreate(['slug' => 'policy-status'], ['name' => 'Policy Status', 'type' => 'policy']);
        $draft = $status->children()->firstOrCreate(['slug' => 'draft-status'], ['name' => 'Draft', 'type' => 'policy']);

        return ['code' => 'POL-1', 'name' => 'Policy', 'status_id' => $draft->id];
    }

    /**
     * Upload through the create page, or for programs the edit page, of a
     * record type and return the texts that were saved.
     *
     * @return array<string, string>
     */
    protected function saveImages(string $type): array
    {
        $editors = ['policy' => ['policy_scope', 'purpose', 'body'], 'control' => ['description', 'discussion', 'test'], 'program' => ['description']][$type];
        $label = ucfirst(Str::plural($type));
        $this->actingAs($this->userWith(["List {$label}", "Read {$label}", "Create {$label}", "Update {$label}"]));

        $page = match ($type) {
            'policy' => Livewire::test(CreatePolicy::class)->fillForm($this->policyForm()),
            'control' => Livewire::test(CreateControl::class)->fillForm([
                'code' => 'AC-1',
                'title' => 'Access',
                'enforcement' => ControlEnforcementCategory::MANDATORY->value,
                'type' => ControlType::ADMINISTRATIVE->value,
                'category' => ControlCategory::PREVENTIVE->value,
                'standard_id' => Standard::factory()->create()->id,
            ]),
            default => Livewire::test(EditProgram::class, ['record' => Program::factory()->create()->id]),
        };
        $this->addImages($page->assertOk(), $editors)->call($type === 'program' ? 'save' : 'create')->assertHasNoErrors();

        $model = ['policy' => Policy::class, 'control' => Control::class, 'program' => Program::class][$type];

        return $model::query()->latest('id')->firstOrFail()->only($editors);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function editors(): array
    {
        $cases = [];

        foreach (['policy' => 'policy-images', 'control' => 'control-images', 'program' => 'ssp-uploads'] as $type => $folder) {
            foreach (['private', 's3'] as $disk) {
                $cases["{$type} on {$disk}"] = [$type, $folder, $disk];
            }
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('editors')]
    public function an_image_added_to_a_text_is_stored_privately_and_named_by_a_lasting_address(string $type, string $folder, string $disk): void
    {
        $this->useDisk($disk);
        $label = ucfirst(Str::plural($type));

        foreach ($this->saveImages($type) as $html) {
            $this->assertSame(1, preg_match('~^<img src="(/media/('.$folder.'/[A-Za-z0-9]+\.png))" data-id="\2"~', $html, $matches), $html);
            [, $url, $path] = $matches;

            Storage::disk($disk)->assertExists($path);
            $this->assertSame([], $this->filesOn('public'));

            $this->actingAs($this->userWith(["Read {$label}"]))->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
            $this->actingAs($this->userWith(['Read Risks']))->get($url)->assertNotFound();
            auth()->logout();
            $this->get($url)->assertRedirect();
        }
    }

    #[Test]
    public function the_policy_pages_and_pdf_show_the_images(): void
    {
        $this->saveImages('policy');
        $policy = Policy::query()->latest('id')->firstOrFail();
        $this->actingAs($this->userWith(['List Policies', 'Read Policies']));

        foreach ([ViewPolicy::class, ViewPolicyDetails::class] as $page) {
            $this->assertSame(3, substr_count(Livewire::test($page, ['record' => $policy->id])->assertOk()->html(), 'src="/media/policy-images/'), $page);
        }

        $images = function (Policy $policy): int {
            $page = Livewire::test(ViewPolicy::class, ['record' => $policy->id])->callAction('download_policy');
            $pdf = base64_decode((string) data_get($page->effects, 'download.content'));
            $this->assertStringStartsWith('%PDF', $pdf);

            return substr_count($pdf, '/Subtype /Image');
        };
        $this->assertGreaterThan($images(Policy::factory()->create(['body' => '<p>Text</p>'])), $images($policy));
    }

    #[Test]
    public function the_control_page_shows_the_images(): void
    {
        $this->saveImages('control');
        $this->actingAs($this->userWith(['List Controls', 'Read Controls']));

        $html = Livewire::test(ViewControl::class, ['record' => Control::query()->latest('id')->firstOrFail()->id])->assertOk()->html();
        $this->assertGreaterThanOrEqual(2, substr_count($html, 'src="/media/control-images/'));
    }

    #[Test]
    public function saving_a_text_again_keeps_its_images(): void
    {
        $this->useDisk('s3');
        $before = $this->saveImages('control');
        $control = Control::query()->latest('id')->firstOrFail();

        $page = Livewire::test(EditControl::class, ['record' => $control->id])->assertOk();
        // The editor itself loads the image with a presigned link.
        $this->assertStringContainsString('X-Amz-Signature', (string) json_encode($page->get('data.description')));
        $page->fillForm(['title' => 'Changed'])->call('save')->assertHasNoErrors();

        $this->assertSame('Changed', $control->fresh()->title);
        $this->assertSame($before, $control->fresh()->only(array_keys($before)));
    }

    #[Test]
    public function saving_a_text_whose_image_is_still_public_keeps_the_image(): void
    {
        Storage::disk('public')->put('control-images/old.png', $this->png());
        $url = Storage::disk('public')->url('control-images/old.png');
        $control = Control::factory()->create(['description' => '<p>a</p><img src="'.$url.'" data-id="control-images/old.png"><img src="/storage/control-images/both.png">']);
        Storage::disk('public')->put('control-images/both.png', $this->png());
        Storage::disk('private')->put('control-images/both.png', 'another image');
        $this->actingAs($this->userWith(['List Controls', 'Read Controls', 'Update Controls']));

        $page = Livewire::test(EditControl::class, ['record' => $control->id])->assertOk();
        $this->assertStringContainsString($url, (string) json_encode($page->get('data.description'), JSON_UNESCAPED_SLASHES));
        $page->fillForm(['title' => 'Changed'])->call('save')->assertHasNoErrors();

        $this->assertSame('Changed', $control->fresh()->title);
        $this->assertStringContainsString('<img src="'.$url.'" data-id="control-images/old.png"', $control->fresh()->description);
        $this->assertStringContainsString('<img src="/storage/control-images/both.png"', $control->fresh()->description);
    }

    /**
     * Open the edit page of a control, let the command move the files, and save.
     */
    protected function savedAfterTheMove(string $html): string
    {
        $control = Control::factory()->create(['description' => $html]);
        $this->actingAs($this->userWith(['List Controls', 'Read Controls', 'Update Controls']));
        $page = Livewire::test(EditControl::class, ['record' => $control->id])->assertOk();

        $this->artisan('opengrc:secure-files')->assertSuccessful();
        $page->fillForm(['title' => 'Changed'])->call('save')->assertHasNoErrors();

        $this->assertSame('Changed', $control->fresh()->title);

        return (string) $control->fresh()->description;
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function movedImages(): array
    {
        $url = '/storage/control-images/a.png';

        return [
            'image' => ['control-images/a.png', '<img src="'.$url.'">', '~<img src="/media/(control-images/a\.png)"~'],
            'image with the name of the editor' => ['control-images/a.png', '<img src="'.$url.'" data-id="control-images/a.png">', '~<img src="/media/(control-images/a\.png)" data-id="\1"~'],
            'absolute address' => ['control-images/a.png', '<img src="https://old.example'.$url.'">', '~<img src="/media/(control-images/a\.png)"~'],
            'link' => ['control-images/a.png', '<p><a href="'.$url.'">x</a></p>', '~href="/media/(control-images/a\.png)"~'],
            'from another folder' => ['policy-images/a.png', '<img src="/storage/policy-images/a.png" data-id="policy-images/a.png">', '~<img src="/media/(control-images/a\.png)" data-id="\1"~'],
            'name that could not be kept' => ['control-images/my image.png', '<img src="/storage/control-images/my%20image.png">', '~<img src="/media/(control-images/my-image-[0-9a-f]{16}\.png)"~'],
        ];
    }

    #[Test]
    #[DataProvider('movedImages')]
    public function a_form_that_was_open_while_the_files_moved_saves_their_new_address(string $file, string $html, string $expected): void
    {
        Storage::disk('public')->put($file, $this->png());

        $saved = $this->savedAfterTheMove('<p>a</p>'.$html);

        $this->assertSame(1, preg_match($expected, $saved, $matches), $saved);
        $this->assertStringNotContainsString('/storage/', $saved);
        $this->get('/media/'.$matches[1])->assertOk();
    }

    #[Test]
    public function an_old_address_stays_if_the_private_copy_is_missing_or_not_certain(): void
    {
        Storage::disk('public')->put('control-images/two.png', $this->png());
        Storage::disk('private')->put('control-images/two.png', 'another image');
        Storage::disk('private')->put('control-images/logo.png', $this->png());

        $saved = $this->savedAfterTheMove('<img src="/storage/control-images/gone.png"><img src="/storage/control-images/two.png"><img src="/storage/trust-center/logo.png">');

        foreach (['control-images/gone.png', 'control-images/two.png', 'trust-center/logo.png'] as $path) {
            $this->assertStringContainsString('src="/storage/'.$path.'"', $saved);
        }
    }

    // ---------------------------------------------------------------
    // Policy documents
    // ---------------------------------------------------------------

    #[Test]
    #[DataProvider('disks')]
    public function an_uploaded_policy_document_is_private_and_opens_from_the_policy_page(string $disk): void
    {
        $this->useDisk($disk);
        $this->actingAs($this->userWith(['List Policies', 'Read Policies', 'Create Policies']));
        Livewire::test(CreatePolicy::class)
            ->fillForm([...$this->policyForm(), 'document_path' => UploadedFile::fake()->create('policy.pdf', 10, 'application/pdf')])
            ->call('create')->assertHasNoErrors();
        $policy = Policy::query()->latest('id')->firstOrFail();

        $this->assertStringStartsWith('policies/', (string) $policy->document_path);
        $this->assertSame([$policy->document_path], $this->filesOn($disk));
        $this->assertSame([], $this->filesOn('public'));

        $link = $disk === 's3' ? "https://bucket.test/{$policy->document_path}?X-Amz-Signature=1" : Storage::disk('private')->url($policy->document_path);
        $reader = $this->userWith(['List Policies', 'Read Policies']);
        $this->actingAs($reader);
        Livewire::test(ViewPolicy::class, ['record' => $policy->id])->assertOk()->assertSeeHtml('href="'.$link.'"');
        Livewire::test(ViewPolicyDetails::class, ['record' => $policy->id])->assertOk()->assertSeeHtml('href="'.$link.'"');

        $route = ($disk === 's3' ? '/media/' : '/app/priv-storage/').$policy->document_path;
        $this->get($route)->assertOk();
        $this->actingAs($this->userWith(['List Policies']))->get($route)->assertNotFound();
        auth()->logout();
        $this->get($route)->assertRedirect();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function disks(): array
    {
        return ['private' => ['private'], 's3' => ['s3']];
    }

    #[Test]
    public function the_document_of_a_deleted_policy_opens_for_a_policy_reader(): void
    {
        Storage::disk('private')->put('policies/a.pdf', '%PDF-1.4');
        Policy::factory()->create(['document_path' => 'policies/a.pdf'])->delete();

        $this->actingAs($this->userWith(['Read Policies']))->get('/app/priv-storage/policies/a.pdf')->assertOk();
        $this->actingAs($this->userWith(['Read Risks']))->get('/app/priv-storage/policies/a.pdf')->assertNotFound();
    }

    #[Test]
    public function a_document_that_is_still_public_is_linked_and_survives_saving_the_policy(): void
    {
        Storage::disk('public')->put('policies/old.pdf', '%PDF-1.4');
        $policy = Policy::factory()->create([...$this->policyForm(), 'document_path' => 'policies/old.pdf']);
        $url = Storage::disk('public')->url('policies/old.pdf');
        $this->actingAs($this->userWith(['List Policies', 'Read Policies', 'Update Policies']));

        Livewire::test(ViewPolicy::class, ['record' => $policy->id])->assertOk()->assertSeeHtml('href="'.$url.'"');

        $page = Livewire::test(EditPolicy::class, ['record' => $policy->id])->assertOk();
        $this->assertSame([$url], $this->filesInField($page, 'form.document_path'));
        $page->fillForm(['name' => 'Changed'])->call('save')->assertHasNoErrors();
        $this->assertSame('Changed', $policy->fresh()->name);
        $this->assertSame('policies/old.pdf', $policy->fresh()->document_path);
    }

    #[Test]
    public function a_policy_naming_another_records_file_gives_no_link_to_it(): void
    {
        Storage::disk('private')->put('data-request-attachments/victim.pdf', 'x');
        $policy = Policy::factory()->create(['document_path' => 'data-request-attachments/victim.pdf']);
        $this->actingAs($this->userWith(['List Policies', 'Read Policies']));

        foreach ([ViewPolicy::class, ViewPolicyDetails::class] as $page) {
            Livewire::test($page, ['record' => $policy->id])->assertOk()->assertDontSeeHtml('priv-storage/data-request-attachments');
        }
    }

    /**
     * @return list<?string> links the browser gets for the files of an upload field
     */
    protected function filesInField(Testable $page, string $field): array
    {
        $page->call('callSchemaComponentMethod', $field, 'getUploadedFiles');

        return array_map(fn (?array $file): ?string => $file['url'] ?? null, array_values((array) data_get($page->effects, 'returns.0')));
    }

    // ---------------------------------------------------------------
    // Asset images
    // ---------------------------------------------------------------

    /**
     * @return array<string, int>
     */
    protected function assetTerms(): array
    {
        $terms = [];
        foreach (['asset_type_id' => 'asset-type', 'status_id' => 'asset-status'] as $field => $slug) {
            $parent = Taxonomy::query()->firstOrCreate(['slug' => $slug], ['name' => $slug, 'type' => 'asset']);
            $terms[$field] = $parent->children()->create(['slug' => $slug.'-a', 'name' => 'A', 'type' => 'asset'])->id;
        }

        return $terms;
    }

    #[Test]
    public function an_asset_image_is_stored_privately_and_shown_to_asset_readers(): void
    {
        $this->actingAs($this->userWith(['List Assets', 'Read Assets', 'Create Assets']));
        Livewire::test(CreateAsset::class)
            ->fillForm([...$this->assetTerms(), 'asset_tag' => 'A-1', 'name' => 'Laptop', 'image_url' => UploadedFile::fake()->image('laptop.png', 20, 20)])
            ->call('create')->assertHasNoErrors();
        $asset = Asset::query()->latest('id')->firstOrFail();

        $this->assertStringStartsWith('asset-images/', (string) $asset->image_url);
        $this->assertSame([$asset->image_url], $this->filesOn('private'));
        $this->assertSame([], $this->filesOn('public'));

        $this->actingAs($this->userWith(['List Assets', 'Read Assets']));
        Livewire::test(ViewAsset::class, ['record' => $asset->id])->assertOk()->assertSeeHtml('src="'.url(Storage::disk('private')->url($asset->image_url)).'"');
        $this->get('/app/priv-storage/'.$asset->image_url)->assertOk();
        // The asset page shows deleted assets too.
        $asset->delete();
        $this->get('/app/priv-storage/'.$asset->image_url)->assertOk();
        $this->actingAs($this->userWith(['List Assets']))->get('/app/priv-storage/'.$asset->image_url)->assertNotFound();
    }

    #[Test]
    public function an_asset_image_that_is_still_public_is_shown_and_survives_saving(): void
    {
        Storage::disk('public')->put('old.png', $this->png());
        $asset = Asset::create([...$this->assetTerms(), 'name' => 'Laptop', 'asset_tag' => 'A-1', 'image_url' => 'old.png']);
        $url = Storage::disk('public')->url('old.png');
        $this->actingAs($this->userWith(['List Assets', 'Read Assets', 'Update Assets']));

        Livewire::test(ViewAsset::class, ['record' => $asset->id])->assertOk()->assertSeeHtml('src="'.url($url).'"');

        $page = Livewire::test(EditAsset::class, ['record' => $asset->id])->assertOk();
        $this->assertSame([$url], $this->filesInField($page, 'form.image_url'));
        $page->fillForm(['name' => 'Changed'])->call('save')->assertHasNoErrors();
        $this->assertSame(['Changed', 'old.png'], [$asset->fresh()->name, $asset->fresh()->image_url]);
    }

    #[Test]
    public function an_asset_naming_an_audit_attachment_gives_no_link_to_it(): void
    {
        $this->useDisk('s3');
        Storage::disk('s3')->put('evidence.png', $this->png());
        FileAttachment::create(['file_name' => 'evidence.png', 'file_path' => 'evidence.png', 'description' => 'x', 'audit_id' => Audit::factory()->create()->id]);
        $asset = Asset::create(['name' => 'Laptop', 'asset_tag' => 'A-1', 'image_url' => 'evidence.png']);
        $this->actingAs($this->userWith(['List Assets', 'Read Assets', 'Update Assets']));

        Livewire::test(ViewAsset::class, ['record' => $asset->id])->assertOk()->assertDontSeeHtml('evidence.png?');
        $this->assertSame([null], $this->filesInField(Livewire::test(EditAsset::class, ['record' => $asset->id])->assertOk(), 'form.image_url'));
    }

    #[Test]
    public function an_asset_image_is_shown_next_to_an_audit_attachment_that_differs_only_by_case(): void
    {
        $this->ignoreCaseOf('file_attachments', 'file_path');
        Storage::disk('private')->put('laptop.png', $this->png());
        FileAttachment::create(['file_name' => 'Laptop.png', 'file_path' => 'Laptop.png', 'description' => 'x', 'audit_id' => Audit::factory()->create()->id]);
        $asset = Asset::create(['name' => 'Laptop', 'asset_tag' => 'A-1', 'image_url' => 'laptop.png']);
        $this->actingAs($this->userWith(['List Assets', 'Read Assets']));

        Livewire::test(ViewAsset::class, ['record' => $asset->id])->assertOk()->assertSeeHtml('src="'.url(Storage::disk('private')->url('laptop.png')).'"');
    }

    // ---------------------------------------------------------------
    // Who may open an image
    // ---------------------------------------------------------------

    #[Test]
    public function each_image_folder_follows_its_record_type(): void
    {
        // Access to a response depends on the response, see the tests below.
        foreach (Arr::except(RichTextImages::FIELDS, DataRequestResponse::class) as $model => [$folder]) {
            $path = $folder[0].'a.png';
            Storage::disk('private')->put($path, $this->png());
            $label = Str::plural(class_basename($model));

            $this->actingAs($this->userWith(["List {$label}"]))->get('/media/'.$path)->assertOk();
            $this->actingAs($this->userWith(['Read Risks']))->get('/media/'.$path)->assertNotFound();
        }
    }

    /**
     * @param  list<string>  $images
     */
    protected function response(array $images, ?User $requestee = null): DataRequestResponse
    {
        $html = '';

        foreach ($images as $image) {
            Storage::disk('private')->put('data-request-response-images/'.$image, $this->png());
            $html .= '<img src="/media/data-request-response-images/'.$image.'">';
        }

        return DataRequestResponse::factory()->create([
            'data_request_id' => DataRequest::factory()->create()->id,
            'requestee_id' => ($requestee ?? User::factory()->create())->id,
            'response' => $html,
        ]);
    }

    #[Test]
    public function a_requestee_cannot_open_the_image_of_another_response_by_naming_it(): void
    {
        [$victim, $attacker] = User::factory()->count(2)->create()->all();
        $this->response(['victim.png'], $victim);
        $own = $this->response(['own.png'], $attacker);
        $folder = '/media/data-request-response-images/';

        $this->actingAs($victim)->get($folder.'victim.png')->assertOk();
        $this->get($folder.'own.png')->assertNotFound();

        $this->actingAs($attacker)->get($folder.'victim.png')->assertNotFound();
        $own->update(['response' => $own->response.'<img src="'.$folder.'victim.png">']);
        $this->get($folder.'victim.png')->assertNotFound();
        $this->get($folder.'own.png')->assertOk();
    }

    #[Test]
    public function a_response_image_opens_for_those_who_may_read_the_response(): void
    {
        $response = $this->response(['a.png']);
        $url = '/media/data-request-response-images/a.png';
        $subscribed = $this->userWith(['Read DataRequestResponses']);
        $response->subscribe($subscribed);
        $mentioned = $this->userWith(['Read DataRequestResponses']);
        $response->comment('<span data-type="mention" data-id="'.$mentioned->id.'">@x</span>', User::factory()->create());

        foreach ([$subscribed, $mentioned, $this->userWith(['Read DataRequests'])] as $reader) {
            $this->actingAs($reader)->get($url)->assertOk();
        }

        foreach ([['Read DataRequestResponses'], ['List DataRequestResponses'], ['Create DataRequestResponses'], ['List DataRequests']] as $permissions) {
            $this->actingAs($this->userWith($permissions))->get($url)->assertNotFound();
        }

        // Subscribed without the permission to read responses.
        $follower = User::factory()->create();
        $response->subscribe($follower);
        $this->actingAs($follower)->get($url)->assertNotFound();
    }

    #[Test]
    public function the_data_request_page_shows_the_image_of_its_response(): void
    {
        $response = $this->response(['a.png']);
        $this->actingAs($this->userWith(['List DataRequests', 'Read DataRequests']));

        Livewire::test(ViewDataRequest::class, ['record' => $response->data_request_id])
            ->assertOk()->assertSeeHtml('src="/media/data-request-response-images/a.png"');
    }

    #[Test]
    public function a_response_image_no_response_names_opens_for_nobody(): void
    {
        $this->response(['a.png'])->update(['response' => 'a.png']);
        $this->actingAs($this->userWith(['List DataRequests', 'Read DataRequests', 'List DataRequestResponses', 'Read DataRequestResponses']))
            ->get('/media/data-request-response-images/a.png')->assertNotFound();
    }

    #[Test]
    public function an_unfinished_copy_is_not_served(): void
    {
        $this->actingAs($this->userWith(['List Controls', 'Read Controls', 'Read Policies']));

        foreach (['control-images/', 'policies/'] as $folder) {
            foreach (['a.png' => true, StoredPath::STAGING_PREFIX.'a.png' => false] as $name => $served) {
                Storage::disk('private')->put($folder.$name, $this->png());
                Policy::factory()->create(['document_path' => $folder.$name]);

                foreach (['/media/', '/app/priv-storage/'] as $route) {
                    $this->get($route.$folder.$name)->assertStatus($served ? 200 : 404);
                }
                $this->assertSame($served, StoredPath::link($folder.$name, [$folder]) !== null);
            }
        }
    }

    #[Test]
    public function a_requestee_without_read_permission_sees_the_images_of_the_response_page_only(): void
    {
        foreach (['control-images/shown.png', 'control-images/other.png', 'data-request-images/shown.png', 'data-request-response-images/shown.png'] as $path) {
            Storage::disk('private')->put($path, $this->png());
        }
        $control = Control::factory()->create(['description' => '<img src="/media/control-images/shown.png">']);
        $audit = Audit::factory()->create();
        $item = AuditItem::factory()->create(['audit_id' => $audit->id, 'auditable_type' => Control::class, 'auditable_id' => $control->id]);
        $request = DataRequest::factory()->create(['audit_id' => $audit->id, 'audit_item_id' => $item->id, 'details' => '<img src="/media/data-request-images/shown.png">']);
        $requestee = User::factory()->create();
        DataRequestResponse::factory()->create(['data_request_id' => $request->id, 'requestee_id' => $requestee->id, 'response' => '<img src="/media/data-request-response-images/shown.png"><img src="/media/control-images/other.png">']);

        $this->actingAs($requestee)->get('/media/control-images/shown.png')->assertOk();
        $this->get('/media/data-request-images/shown.png')->assertOk();
        $this->get('/media/data-request-response-images/shown.png')->assertOk();
        $this->get('/media/control-images/other.png')->assertNotFound();
        $this->actingAs(User::factory()->create())->get('/media/control-images/shown.png')->assertNotFound();

        // The same page is open to users who follow the response or were mentioned on it.
        $response = DataRequestResponse::sole();
        [$subscribed, $mentioned, $neither] = [$this->userWith(['Read DataRequestResponses']), $this->userWith(['Read DataRequestResponses']), $this->userWith(['Read DataRequestResponses'])];
        $response->subscribe($subscribed);
        $response->comment('<span data-type="mention" data-id="'.$mentioned->id.'">@x</span>', User::factory()->create());

        foreach ([$subscribed, $mentioned] as $reader) {
            $this->actingAs($reader)->get('/media/control-images/shown.png')->assertOk();
            $this->get('/media/control-images/other.png')->assertNotFound();
        }

        $this->actingAs($neither)->get('/media/control-images/shown.png')->assertNotFound();
        $subscribed->syncRoles([]);
        $this->actingAs($subscribed)->get('/media/control-images/shown.png')->assertNotFound();
    }

    #[Test]
    public function an_image_name_outside_the_disk_does_not_break_saving(): void
    {
        $html = '<img data-id="../../.env">';
        $links = new \ReflectionMethod(RichTextImages::class, 'withStableLinks');

        $this->assertSame($html, $links->invoke(null, $html, 'control-images/'));
    }
}
