<?php

namespace Tests\Feature;

use App\Console\Commands\SecureFiles;
use App\Filament\Resources\PolicyResource\Pages\ViewPolicy;
use App\Models\Asset;
use App\Models\Control;
use App\Models\DataRequestResponse;
use App\Models\Implementation;
use App\Models\Policy;
use App\Models\Program;
use App\Models\SurveyTemplate;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter as LocalAdapter;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

class SecureFilesCommandTest extends TestCase
{
    use RefreshDatabase;

    private const HASH_NAME = '~^/media/control-images/[A-Za-z0-9_-]*[0-9a-f]{16}\.png$~';

    protected function setUp(): void
    {
        parent::setUp();

        setting(['storage.driver' => 'private']);
        config(['filesystems.default' => 'private']);
        Storage::fake('private');
        Storage::fake('public');
    }

    private function secure(int $exitCode = 0, bool $dryRun = false): string
    {
        $actual = Artisan::call('opengrc:secure-files', ['--dry-run' => $dryRun]);
        $output = Artisan::output();
        $this->assertSame($exitCode, $actual, $output);

        return $output;
    }

    private function control(string $description): Control
    {
        return $this->store(Control::factory()->create(), ['description' => $description]);
    }

    /**
     * Set and read columns as they are in the database. The models sanitize
     * rich text both ways, which hides what the command did.
     *
     * @template T of Model
     *
     * @param  T  $record
     * @param  array<string, string>  $values
     * @return T
     */
    private function store(Model $record, array $values): Model
    {
        DB::table($record->getTable())->where('id', $record->getKey())->update($values);

        return $record;
    }

    private function stored(Model $record, string $column): string
    {
        return (string) DB::table($record->getTable())->where('id', $record->getKey())->value($column);
    }

    private function publicFile(string $path, string $content = 'image'): void
    {
        Storage::disk('public')->put($path, $content);
    }

    private function assertMoved(string $from, string $to, string $content = 'image'): void
    {
        Storage::disk('public')->assertMissing($from);
        $this->assertSame($content, Storage::disk('private')->get($to));
    }

    #[Test]
    public function it_moves_policy_documents(): void
    {
        $this->publicFile('policies/a.pdf', 'pdf');
        $this->publicFile('policies/deleted.pdf', 'pdf 2');
        $policy = Policy::factory()->create(['document_path' => 'policies/a.pdf']);
        $deleted = Policy::factory()->create(['document_path' => 'policies/deleted.pdf']);
        $deleted->delete();

        $this->secure();

        $this->assertMoved('policies/a.pdf', 'policies/a.pdf', 'pdf');
        $this->assertMoved('policies/deleted.pdf', 'policies/deleted.pdf', 'pdf 2');
        $this->assertSame('policies/a.pdf', $policy->fresh()->document_path);
    }

    #[Test]
    public function it_moves_asset_images_from_the_disk_root(): void
    {
        $this->publicFile('laptop.png');
        $asset = Asset::create(['name' => 'Laptop', 'asset_tag' => 'A-1', 'image_url' => 'laptop.png']);

        $this->secure();

        $this->assertMoved('laptop.png', 'asset-images/laptop.png');
        $this->assertSame('asset-images/laptop.png', $asset->fresh()->image_url);
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function references(): array
    {
        $path = 'control-images/a.png';

        return [
            'relative' => [$path, '/storage/control-images/a.png', $path, $path],
            'no leading slash' => [$path, 'storage/control-images/a.png', $path, $path],
            'absolute' => [$path, 'https://old-host.example:8443/storage/control-images/a.png', $path, $path],
            'protocol relative' => [$path, '//old-host.example/storage/control-images/a.png', $path, $path],
            'in a subfolder' => [$path, 'https://old-host.example/grc/storage/control-images/a.png', $path, $path],
            'with a query' => [$path, '/storage/control-images/a.png?v=1&amp;b=2#x', $path, $path],
            'encoded' => ['control-images/my image.png', '/storage/control-images/my%20image.png', 'control-images/my image.png', ''],
            'not encoded' => ['control-images/my image.png', '/storage/control-images/my image.png', 'control-images/my image.png', ''],
            'percent in the name' => ['control-images/100%25.png', '/storage/control-images/100%25.png', 'control-images/100%25.png', ''],
            'two dots in the name' => ['control-images/v1..2.png', '/storage/control-images/v1..2.png', 'control-images/v1..2.png', ''],
            'encoded slashes' => [$path, '&#47;storage&#47;control-images&#47;a.png', $path, $path],
            'disk root' => ['a.png', 'https://old-host.example/storage/a.png', 'a.png', $path],
        ];
    }

    #[Test]
    #[DataProvider('references')]
    public function it_rewrites_a_reference_and_nothing_else(string $file, string $src, string $id, string $expected): void
    {
        $this->publicFile($file);
        $this->publicFile('control-images/other.png', 'other');
        $before = "<P  class='x'>5 < 6 &amp; caf\u{e9} &nbsp;<br/>\n<!-- /storage/control-images/other.png --><IMG alt=\"a > b\" src=\"";
        $after = "\" width=10 >\r\n text /storage/control-images/other.png <a href='https://example.com/storage/other.png'>x</a>";
        $control = $this->control($before.$src.'" data-id="'.$id.$after);

        $this->secure();

        $html = $this->stored($control, 'description');
        $this->assertStringStartsWith($before, $html);
        $this->assertStringEndsWith($after, $html);
        $this->assertSame(1, preg_match('~^(/media/(\S+))" data-id="(\S+)$~', substr($html, strlen($before), -strlen($after)), $matches), $html);
        $this->assertSame($matches[2], $matches[3]);
        $expected === ''
            ? $this->assertMatchesRegularExpression(self::HASH_NAME, $matches[1])
            : $this->assertSame($expected, $matches[2]);
        $this->assertMoved($file, $matches[2]);
        Storage::disk('public')->assertExists('control-images/other.png');
    }

    #[Test]
    public function it_rewrites_links_and_single_quoted_and_unquoted_attributes(): void
    {
        $this->publicFile('control-images/a.png');
        $control = $this->control("<a href='/storage/control-images/a.png'><img src=/storage/control-images/a.png></a>");

        $this->secure();

        $this->assertSame("<a href='/media/control-images/a.png'><img src=\"/media/control-images/a.png\"></a>", $this->stored($control, 'description'));
    }

    #[Test]
    public function it_handles_every_field_and_deleted_records(): void
    {
        foreach (['p1', 'p2', 'p3', 'i1', 'i2', 'r1', 's1'] as $name) {
            $this->publicFile($name.'.png', $name);
        }
        $html = fn (string $name): string => '<img src="/storage/'.$name.'.png">';
        $policy = $this->store(Policy::factory()->create(), ['policy_scope' => $html('p1'), 'purpose' => $html('p2'), 'body' => $html('p3')]);
        $policy->delete();
        $implementation = $this->store(Implementation::factory()->create(), ['details' => $html('i1'), 'notes' => $html('i2')]);
        $response = $this->store(DataRequestResponse::factory()->create(), ['response' => $html('r1')]);
        $program = $this->store(Program::factory()->create(), ['description' => $html('s1')]);

        $this->secure();

        $image = fn (string $path): string => '<img src="/media/'.$path.'.png">';
        $policy = Policy::withTrashed()->findOrFail($policy->id);
        $this->assertTrue($policy->trashed());
        $this->assertSame([$image('policy-images/p1'), $image('policy-images/p2'), $image('policy-images/p3')], [$this->stored($policy, 'policy_scope'), $this->stored($policy, 'purpose'), $this->stored($policy, 'body')]);
        $this->assertSame([$image('implementation-images/i1'), $image('implementation-images/i2')], [$this->stored($implementation, 'details'), $this->stored($implementation, 'notes')]);
        $this->assertSame($image('data-request-response-images/r1'), $this->stored($response, 'response'));
        $this->assertSame($image('ssp-uploads/s1'), $this->stored($program, 'description'));
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    #[Test]
    public function it_adds_the_address_to_private_images_that_were_saved_without_one(): void
    {
        Storage::disk('private')->put('ssp-uploads/a.png', 'image');
        $program = $this->store(Program::factory()->create(), ['description' => '<img data-id="ssp-uploads/a.png"><img data-id="ssp-uploads/gone.png"><img src="https://b.example/ssp-uploads/a.png?X-Amz-Signature=1" data-id="ssp-uploads/a.png">']);

        $this->secure();

        $this->assertSame('<img src="/media/ssp-uploads/a.png" data-id="ssp-uploads/a.png"><img data-id="ssp-uploads/gone.png"><img src="/media/ssp-uploads/a.png" data-id="ssp-uploads/a.png">', $this->stored($program, 'description'));
    }

    #[Test]
    public function a_reader_sees_the_moved_image_and_others_do_not(): void
    {
        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->publicFile('policy-images/a.png', UploadedFile::fake()->image('a.png', 20, 20)->getContent());
        $policy = $this->store(Policy::factory()->create(), ['body' => '<img src="/storage/policy-images/a.png" data-id="policy-images/a.png">']);

        $this->secure();

        $user = function (string ...$permissions): User {
            $user = User::factory()->create();

            return $user->assignRole(Role::create(['name' => 'Only '.$permissions[0], 'guard_name' => 'web'])->givePermissionTo($permissions));
        };
        $this->actingAs($user('Read Policies', 'List Policies'));
        Livewire::test(ViewPolicy::class, ['record' => $policy->id])->assertOk()->assertSeeHtml('src="/media/policy-images/a.png"');
        $this->get('/media/policy-images/a.png')->assertOk();
        $this->actingAs($user('Read Risks'))->get('/media/policy-images/a.png')->assertNotFound();
    }

    #[Test]
    public function it_changes_neither_timestamps_nor_logs_and_fires_no_events(): void
    {
        Carbon::setTestNow('2025-01-02 03:04:05');
        $this->publicFile('control-images/a.png');
        $control = $this->control('<img src="/storage/control-images/a.png">');
        Carbon::setTestNow('2026-01-02 03:04:05');
        $activities = DB::table('activity_log')->count();
        $saved = false;
        Event::listen('eloquent.*', function (string $event) use (&$saved): void {
            $saved = $saved || str_contains($event, 'saving') || str_contains($event, 'updating');
        });

        $this->secure();

        $this->assertStringContainsString('/media/', $this->stored($control, 'description'));
        $this->assertSame('2025-01-02 03:04:05', (string) $control->fresh()->updated_at);
        $this->assertSame($activities, DB::table('activity_log')->count());
        $this->assertFalse($saved);
    }

    #[Test]
    public function it_moves_leftover_files_no_record_names(): void
    {
        foreach (['policies/x.pdf', 'policy-images/y.png', 'control-images/sub/z.png'] as $path) {
            $this->publicFile($path);
        }

        $this->secure();

        foreach (['policies/x.pdf', 'policy-images/y.png', 'control-images/sub/z.png'] as $path) {
            $this->assertMoved($path, $path);
        }
    }

    #[Test]
    public function it_leaves_other_public_files_alone(): void
    {
        $files = ['.gitignore', 'irl-template.csv', 'unreferenced.png', 'trust-center/logo.png', 'policies/.hidden'];
        foreach ($files as $path) {
            $this->publicFile($path);
        }
        $html = '<img src="/storage/trust-center/logo.png"><img src="/storage/.gitignore"><a href="/storage/irl-template.csv">x</a><img src="/storage/policies/../unreferenced.png">';
        $control = $this->control($html);

        $output = $this->secure();

        $this->assertStringContainsString('Files directly in storage/app/public that no record uses: 1.', $output);
        $this->assertSame(1, substr_count($output, "\n"));
        $this->assertSame($html, $this->stored($control, 'description'));
        $this->assertEqualsCanonicalizing($files, Storage::disk('public')->allFiles());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function rootFiles(): array
    {
        return [
            'no record' => ['', '1'],
            'an email template' => ['settings', '0'],
            'a control' => ['controls', '0'],
        ];
    }

    #[Test]
    #[DataProvider('rootFiles')]
    public function files_at_the_disk_root_are_counted_unless_something_uses_them(string $table, string $count): void
    {
        foreach (['import.csv', 'irl-template.csv', '.gitignore'] as $path) {
            $this->publicFile($path);
        }
        match ($table) {
            'settings' => DB::table('settings')->insert(['key' => 'mail.templates.test', 'value' => (string) json_encode('<a href="/storage/import.csv">x</a>')]),
            'controls' => $this->control('<p style="background: url(/storage/import.csv)">x</p>'),
            default => null,
        };

        foreach ([true, false] as $dryRun) {
            $output = $this->secure(dryRun: $dryRun);
            $count === '0'
                ? $this->assertSame('', $output)
                : $this->assertStringContainsString("no record uses: {$count}.", $output);
        }
        $this->assertCount(3, Storage::disk('public')->allFiles());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    #[Test]
    public function it_never_overwrites_a_different_private_file(): void
    {
        $this->publicFile('control-images/a.png', 'new');
        Storage::disk('private')->put('control-images/a.png', 'other');
        $control = $this->control('<img src="/storage/control-images/a.png">');

        $this->secure();

        $this->assertSame('other', Storage::disk('private')->get('control-images/a.png'));
        $this->assertSame(1, preg_match('~src="/media/(control-images/a-[0-9a-f]{16}\.png)"~', $this->stored($control, 'description'), $matches));
        $this->assertMoved('control-images/a.png', $matches[1], 'new');
    }

    #[Test]
    public function a_path_that_both_disks_hold_with_different_content_is_left_to_a_person(): void
    {
        foreach (['policies/a.pdf', 'policies/b.pdf'] as $path) {
            $this->publicFile($path, 'public');
            Storage::disk('private')->put($path, 'private');
        }
        $policies = Policy::factory()->count(2)->create(['document_path' => 'policies/a.pdf']);
        Policy::factory()->create(['document_path' => 'policies/b.pdf']);
        $this->publicFile('laptop.png', 'public');
        Storage::disk('private')->put('laptop.png', 'private');
        $asset = Asset::create(['name' => 'Laptop', 'asset_tag' => 'A-1', 'image_url' => 'laptop.png']);
        // This one can only mean the public file, which still has to stay.
        $control = $this->control('<a href="/storage/policies/a.pdf">x</a>');

        foreach ([true, false] as $dryRun) {
            $output = $this->secure(1, $dryRun);

            foreach (["Policy {$policies[0]->id}", "Policy {$policies[1]->id}", "Asset {$asset->id}"] as $record) {
                $this->assertStringContainsString("Not moved: {$record} (public and private storage have different files at", $output);
            }
            $this->assertStringNotContainsString('Would move policies/a.pdf', $output);
            $this->assertSame(['policies/a.pdf', 'policies/a.pdf', 'laptop.png'], [$policies[0]->fresh()->document_path, $policies[1]->fresh()->document_path, $asset->fresh()->image_url]);
            $this->assertSame(['public', 'public'], [Storage::disk('public')->get('policies/a.pdf'), Storage::disk('public')->get('laptop.png')]);
            $this->assertSame(['private', 'private'], [Storage::disk('private')->get('policies/a.pdf'), Storage::disk('private')->get('laptop.png')]);
            $this->assertEqualsCanonicalizing(['laptop.png', 'policies/a.pdf', 'policies/b.pdf', ...$dryRun ? [] : ['control-images/a.pdf']], Storage::disk('private')->allFiles());
        }
        $this->assertStringContainsString('/media/control-images/a.pdf', $this->stored($control, 'description'));

        // Once a person has decided, it goes on.
        Storage::disk('private')->delete(['policies/a.pdf', 'policies/b.pdf', 'laptop.png']);
        $this->secure();
        $this->assertMoved('policies/a.pdf', 'policies/a.pdf', 'public');
        $this->assertMoved('laptop.png', 'asset-images/laptop.png', 'public');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function otherWaysToNameAFile(): array
    {
        return [
            'srcset' => ['<img srcset="/storage/control-images/a.png 2x">'],
            'style' => ['<p style="background: url(/storage/control-images/a.png)">x</p>'],
            'encoded slash in a style' => ['<p style="background: url(&quot;&#47;storage&#47;control-images&#47;a.png&quot;)">x</p>'],
            'encoded letter' => ['<p style="background: url(/%73torage/control-images/a.png)">x</p>'],
            'encoded twice' => ['<p style="background: url(&amp;#47;storage%252Fcontrol-images%252Fa.png)">x</p>'],
            'plain text' => ['https://grc.example/storage/control-images/a.png'],
        ];
    }

    #[Test]
    #[DataProvider('otherWaysToNameAFile')]
    public function a_file_a_record_names_in_another_way_stays_public(string $html): void
    {
        $this->publicFile('control-images/a.png');
        $control = $this->control($html);

        foreach ([true, false] as $dryRun) {
            $this->assertStringContainsString("Still public: control-images/a.png, because Control {$control->id} uses it", $this->secure(dryRun: $dryRun));
        }

        Storage::disk('public')->assertExists('control-images/a.png');
        $this->assertSame($html, $this->stored($control, 'description'));
    }

    #[Test]
    public function naming_the_private_file_does_not_keep_the_public_one(): void
    {
        $this->publicFile('control-images/a.png');
        $this->control('<p style="background: url(/app/priv-storage/control-images/a.png)">x</p><img src="/storage/control-images/a.png">');

        $this->secure();

        $this->assertMoved('control-images/a.png', 'control-images/a.png');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function overlappingStorage(): array
    {
        return [
            'the public disk' => ['public', ''],
            'the same folder' => ['private', 'public'],
            'a link to the same folder' => ['private', 'link'],
            'inside the public folder' => ['private', 'public/policies'],
            'inside the public folder and not created yet' => ['private', 'public/new/private'],
            'around the public folder' => ['private', ''],
        ];
    }

    #[Test]
    #[DataProvider('overlappingStorage')]
    public function storage_that_overlaps_the_public_folder_is_refused(string $driver, string $folder): void
    {
        $this->publicFile('policies/a.pdf');
        $this->publicFile('a.png');
        $control = $this->control('<img src="/storage/a.png">');
        Policy::factory()->create(['document_path' => 'policies/a.pdf']);
        $public = rtrim(Storage::disk('public')->path(''), '/');
        $root = dirname($public);
        $link = $root.'/link';
        @unlink($link);
        symlink($public, $link);
        // The folder has another name when tests run in parallel.
        $folder = preg_replace('/^public/', basename($public), $folder);
        setting(['storage.driver' => $driver]);
        if ($driver === 'private') {
            Storage::set('private', Storage::build(['driver' => 'local', 'root' => $root.'/'.$folder]));
        }

        try {
            foreach ([true, false] as $dryRun) {
                $this->assertStringContainsString("Nothing was moved: the storage driver \"{$driver}\"", $this->secure(1, $dryRun));
            }
        } finally {
            unlink($link);
        }

        $this->assertEqualsCanonicalizing(['a.png', 'policies/a.pdf'], Storage::disk('public')->allFiles());
        $this->assertSame('<img src="/storage/a.png">', $this->stored($control, 'description'));
    }

    #[Test]
    public function a_private_folder_that_links_to_the_public_one_loses_no_file(): void
    {
        $this->publicFile('policies/a.pdf');
        symlink(Storage::disk('public')->path('policies'), Storage::disk('private')->path('policies'));

        $this->assertStringContainsString('its private folder is a link to public storage', $this->secure(1));
        Storage::disk('public')->assertExists('policies/a.pdf');
    }

    #[Test]
    public function a_file_two_record_types_show_is_copied_for_both(): void
    {
        $this->publicFile('shared.png');
        $control = $this->control('<img src="/storage/shared.png">');
        $policy = $this->store(Policy::factory()->create(), ['body' => '<img src="/storage/shared.png">']);

        $this->secure();

        $this->assertSame('<img src="/media/control-images/shared.png">', $this->stored($control, 'description'));
        $this->assertSame('<img src="/media/policy-images/shared.png">', $this->stored($policy, 'body'));
        $this->assertMoved('shared.png', 'control-images/shared.png');
        $this->assertMoved('shared.png', 'policy-images/shared.png');
    }

    #[Test]
    public function a_missing_file_changes_nothing(): void
    {
        $control = $this->control('<img src="/storage/control-images/gone.png" data-id="control-images/gone.png">');
        $policy = Policy::factory()->create(['document_path' => 'policies/gone.pdf']);

        $this->assertSame('', $this->secure());

        $this->assertStringContainsString('/storage/control-images/gone.png', $this->stored($control, 'description'));
        $this->assertSame('policies/gone.pdf', $policy->fresh()->document_path);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function publicTexts(): array
    {
        $html = '<img src="https://grc.example/storage/control-images/a.png">';

        return [
            'survey shown to vendors' => ['survey_templates', $html],
            'email template' => ['settings', (string) json_encode($html)],
            'relative and encoded' => ['survey_templates', '<img src="/storage/control%2Dimages/a.png">'],
        ];
    }

    #[Test]
    #[DataProvider('publicTexts')]
    public function a_file_that_is_also_used_in_public_keeps_its_public_copy(string $table, string $text): void
    {
        $this->publicFile('control-images/a.png');
        $control = $this->control('<img src="/storage/control-images/a.png">');
        if ($table === 'settings') {
            DB::table('settings')->insert(['key' => 'mail.templates.test', 'value' => $text]);
        } else {
            SurveyTemplate::create(['title' => 'Survey', 'description' => '', 'created_by_id' => User::factory()->create()->id])->update(['description' => $text]);
        }

        $output = $this->secure();

        $this->assertStringContainsString('Still public: control-images/a.png, because '.$table.'.', $output);
        Storage::disk('public')->assertExists('control-images/a.png');
        Storage::disk('private')->assertExists('control-images/a.png');
        $this->assertSame('<img src="/media/control-images/a.png">', $this->stored($control, 'description'));
    }

    #[Test]
    public function a_failing_private_disk_keeps_everything_and_fails(): void
    {
        $this->publicFile('control-images/a.png');
        $this->publicFile('policies/a.pdf');
        $control = $this->control('<img src="/storage/control-images/a.png">');
        $policy = Policy::factory()->create(['document_path' => 'policies/a.pdf']);
        Storage::set('private', $this->diskThatDoesNot('writeStream'));

        $output = $this->secure(1);

        $this->assertStringContainsString('Not moved: control-images/a.png', $output);
        $this->assertStringContainsString('Not moved: policies/a.pdf', $output);
        Storage::disk('public')->assertExists(['control-images/a.png', 'policies/a.pdf']);
        $this->assertSame('<img src="/storage/control-images/a.png">', $this->stored($control, 'description'));
        $this->assertSame('policies/a.pdf', $policy->fresh()->document_path);
    }

    #[Test]
    public function an_incomplete_copy_is_removed_and_the_other_files_still_move(): void
    {
        $this->publicFile('control-images/a.png');
        $this->publicFile('control-images/b.png');
        $control = $this->control('<img src="/storage/control-images/a.png"><img src="/storage/control-images/b.png">');
        Storage::set('private', $this->diskThatDoesNot('complete the first'));

        $this->assertStringContainsString('Not moved: control-images/a.png (its private copy is not complete)', $this->secure(1));

        Storage::disk('public')->assertExists('control-images/a.png');
        $this->assertMoved('control-images/b.png', 'control-images/b.png');
        $this->assertSame(['control-images/b.png'], Storage::disk('private')->allFiles());
        $this->assertSame('<img src="/storage/control-images/a.png"><img src="/media/control-images/b.png">', $this->stored($control, 'description'));
    }

    #[Test]
    public function the_next_run_deletes_what_an_interrupted_one_left(): void
    {
        $this->publicFile('a.png');
        $control = $this->control('<img src="/storage/a.png">');
        $public = Storage::disk('public');
        Storage::set('public', $this->diskThatDoesNot('delete', 'public'));

        $this->assertStringContainsString('could not be deleted', $this->secure(1));
        $this->assertSame('<img src="/media/control-images/a.png">', $this->stored($control, 'description'));
        $public->assertExists('a.png');

        Storage::set('public', $public);
        $this->secure();
        $this->assertMoved('a.png', 'control-images/a.png');
    }

    #[Test]
    public function an_edit_made_while_it_runs_is_not_lost(): void
    {
        $this->publicFile('control-images/a.png');
        $control = $this->control('<img src="/storage/control-images/a.png">');
        $edited = '<p>Edited</p><img src="/storage/control-images/a.png">';
        // The first copy happens after the row was read.
        Storage::set('private', $this->diskThatDoesNot('nothing', 'private', fn (int $write) => $write === 1 && DB::table('controls')->where('id', $control->id)->update(['description' => $edited])));

        $this->secure();

        $this->assertSame('<p>Edited</p><img src="/media/control-images/a.png">', $this->stored($control, 'description'));
        $this->assertMoved('control-images/a.png', 'control-images/a.png');
    }

    #[Test]
    public function a_file_a_record_starts_to_use_while_it_runs_stays_until_the_next_run(): void
    {
        $this->publicFile('control-images/a.png');
        $first = $this->control('<img src="/storage/control-images/gone.png">');
        $this->control('<img src="/storage/control-images/a.png">');
        // The first record was handled before this copy.
        Storage::set('private', $this->diskThatDoesNot('nothing', 'private', fn (int $write) => $write === 1 && $this->store($first, ['description' => '<img src="/storage/control-images/a.png">'])));

        $this->assertStringContainsString('Still public: control-images/a.png, because Control '.$first->id, $this->secure());
        Storage::disk('public')->assertExists('control-images/a.png');

        $this->secure();
        $this->assertSame('<img src="/media/control-images/a.png">', $this->stored($first, 'description'));
        $this->assertMoved('control-images/a.png', 'control-images/a.png');
    }

    #[Test]
    public function an_asset_image_another_asset_starts_to_use_while_it_runs_stays_until_the_next_run(): void
    {
        $this->publicFile('a.png');
        $first = Asset::create(['name' => 'Laptop', 'asset_tag' => 'A-1', 'image_url' => 'gone.png']);
        Asset::create(['name' => 'Laptop', 'asset_tag' => 'A-2', 'image_url' => 'a.png']);
        Storage::set('private', $this->diskThatDoesNot('nothing', 'private', fn (int $write) => $write === 1 && $this->store($first, ['image_url' => 'a.png'])));

        $this->assertStringContainsString('Still public: a.png, because Asset '.$first->id, $this->secure());
        Storage::disk('public')->assertExists('a.png');

        $this->secure();
        $this->assertSame('asset-images/a.png', $first->fresh()->image_url);
        $this->assertMoved('a.png', 'asset-images/a.png');
    }

    #[Test]
    public function a_private_disk_that_does_not_exist_is_reported(): void
    {
        setting(['storage.driver' => 'nowhere']);
        $this->publicFile('policies/a.pdf');

        $this->assertStringContainsString('Not moved: the remaining files', $this->secure(1));
        Storage::disk('public')->assertExists('policies/a.pdf');
    }

    #[Test]
    public function a_second_run_does_nothing(): void
    {
        $this->publicFile('control-images/a.png');
        $this->publicFile('policies/a.pdf');
        $control = $this->control('<img src="/storage/control-images/a.png" data-id="control-images/a.png">');
        Policy::factory()->create(['document_path' => 'policies/a.pdf']);
        $this->assertNotSame('', $this->secure());
        $html = $this->stored($control, 'description');
        $files = Storage::disk('private')->allFiles();

        $writes = 0;
        DB::listen(function ($query) use (&$writes): void {
            $writes += preg_match('/^\s*(insert|update|delete)/i', $query->sql);
        });

        $this->assertSame('', $this->secure());
        $this->assertSame(0, $writes);
        $this->assertSame($html, $this->stored($control, 'description'));
        $this->assertSame($files, Storage::disk('private')->allFiles());
    }

    #[Test]
    public function a_dry_run_changes_nothing(): void
    {
        $this->publicFile('a.png');
        $this->publicFile('policies/a.pdf');
        $control = $this->control('<img src="/storage/a.png">');
        Policy::factory()->create(['document_path' => 'policies/a.pdf']);

        $output = $this->secure(dryRun: true);

        $this->assertStringContainsString('Would move a.png to control-images/a.png', $output);
        $this->assertStringContainsString('Would move 2 files to private storage and update 1 records.', $output);
        $this->assertSame('<img src="/storage/a.png">', $this->stored($control, 'description'));
        $this->assertCount(2, Storage::disk('public')->allFiles());
        $this->assertSame([], Storage::disk('private')->allFiles());
        $this->assertSame([], Storage::disk('private')->allDirectories());
    }

    #[Test]
    public function new_files_get_the_access_of_the_storage_folder(): void
    {
        $root = Storage::disk('private')->path('');
        chmod($root, 02775);
        $this->publicFile('policies/a.pdf');
        // Not deleted, so its copy is not looked at again.
        $this->publicFile('policies/b.pdf');
        SurveyTemplate::create(['title' => 'Survey', 'description' => '<a href="/storage/policies/b.pdf">x</a>', 'created_by_id' => User::factory()->create()->id]);

        $this->secure();

        clearstatcache();
        $this->assertSame(02775, fileperms($root.'policies') & 07777);
        $this->assertSame(0664, fileperms($root.'policies/a.pdf') & 07777);
        $this->assertSame(0664, fileperms($root.'policies/b.pdf') & 07777);
        chmod($root, 0755);
    }

    #[Test]
    public function a_private_copy_an_interrupted_run_left_gets_the_same_access(): void
    {
        $this->publicFile('policies/a.pdf');
        Policy::factory()->create(['document_path' => 'policies/a.pdf']);
        Storage::disk('private')->put('policies/a.pdf', 'image');
        $file = Storage::disk('private')->path('policies/a.pdf');
        chmod(dirname($file), 02775);
        chmod($file, 0600);

        $this->secure();

        clearstatcache();
        $this->assertSame(0664, fileperms($file) & 07777);
        $this->assertMoved('policies/a.pdf', 'policies/a.pdf');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function momentsOfACopy(): array
    {
        return ['before the file is read' => ['read'], 'before it is written' => ['before'], 'after it is written' => ['after']];
    }

    #[Test]
    #[DataProvider('momentsOfACopy')]
    public function two_runs_at_once_lose_no_file(string $moment): void
    {
        $this->publicFile('control-images/a.png');
        $this->publicFile('policies/a.pdf', 'pdf');
        $control = $this->control('<img src="/storage/control-images/a.png">');
        Policy::factory()->create(['document_path' => 'policies/a.pdf']);
        [$public, $private] = [Storage::disk('public'), Storage::disk('private')];
        // The other run starts and finishes in the middle of this one's copy.
        $otherRun = function (int $time) use ($public, $private): void {
            if ($time === 1) {
                $ours = Storage::disk('private');
                Storage::set('private', $private);
                Storage::set('public', $public);
                $command = app(SecureFiles::class);
                $command->setLaravel(app());
                $this->assertSame(0, $command->run(new ArrayInput([]), new NullOutput));
                Storage::set('private', $ours);
            }
        };
        $moment === 'read'
            ? Storage::set('public', $this->diskThatDoesNot('nothing', 'public', beforeRead: $otherRun))
            : Storage::set('private', $this->diskThatDoesNot('nothing', 'private', ...["{$moment}Write" => $otherRun]));

        $this->secure();

        $this->assertMoved('control-images/a.png', 'control-images/a.png');
        $this->assertMoved('policies/a.pdf', 'policies/a.pdf', 'pdf');
        $this->assertEqualsCanonicalizing(['control-images/a.png', 'policies/a.pdf'], $private->allFiles());
        $this->assertSame('<img src="/media/control-images/a.png">', $this->stored($control, 'description'));
    }

    #[Test]
    public function a_file_that_appears_under_the_name_of_the_copy_is_not_overwritten(): void
    {
        $this->publicFile('control-images/a.png');
        $control = $this->control('<img src="/storage/control-images/a.png">');
        Storage::set('private', $this->diskThatDoesNot('nothing', 'private', afterWrite: fn (int $write) => $write === 1 && Storage::disk('private')->put('control-images/a.png', 'other')));

        $this->secure();

        $this->assertSame('other', Storage::disk('private')->get('control-images/a.png'));
        $this->assertSame(1, preg_match('~src="/media/(control-images/a-[0-9a-f]{16}\.png)"~', $this->stored($control, 'description'), $matches));
        $this->assertMoved('control-images/a.png', $matches[1]);
    }

    /**
     * @return array<string, array{callable(): mixed}>
     */
    public static function changesAfterTheCopy(): array
    {
        return [
            'the private copy is deleted' => [fn () => Storage::disk('private')->delete('control-images/a.png')],
            'the private copy is replaced' => [fn () => Storage::disk('private')->put('control-images/a.png', 'other')],
            'the public file is replaced' => [fn () => Storage::disk('public')->put('control-images/a.png', 'other')],
        ];
    }

    #[Test]
    #[DataProvider('changesAfterTheCopy')]
    public function a_public_file_is_only_deleted_if_its_private_copy_is_still_the_same(callable $change): void
    {
        $this->publicFile('control-images/a.png');
        $this->publicFile('control-images/b.png');
        $this->control('<img src="/storage/control-images/a.png"><img src="/storage/control-images/b.png">');
        // The first file is ready when the second one is copied.
        Storage::set('private', $this->diskThatDoesNot('nothing', 'private', fn (int $write) => $write === 2 && $change()));

        $this->assertStringContainsString('Not moved: control-images/a.png (its private copy control-images/a.png is missing or different)', $this->secure(1));

        Storage::disk('public')->assertExists('control-images/a.png');
        $this->assertMoved('control-images/b.png', 'control-images/b.png');
    }

    #[Test]
    public function a_copy_on_a_cloud_disk_is_read_back(): void
    {
        $this->publicFile('control-images/a.png');
        $control = $this->control('<img src="/storage/control-images/a.png">');

        foreach ([true, false] as $damaged) {
            Storage::set('private', $this->cloudDisk($damaged));
            $output = $this->secure($damaged ? 1 : 0);

            if ($damaged) {
                $this->assertStringContainsString('Not moved: control-images/a.png (its private copy is not complete)', $output);
                Storage::disk('public')->assertExists('control-images/a.png');
                $this->assertSame([], Storage::disk('private')->allFiles());
                $this->assertSame('<img src="/storage/control-images/a.png">', $this->stored($control, 'description'));
            }
        }

        $this->assertMoved('control-images/a.png', 'control-images/a.png');
        $this->assertSame(['control-images/a.png'], Storage::disk('private')->allFiles());
    }

    #[Test]
    public function files_from_two_folders_never_get_the_same_name_on_a_cloud_disk(): void
    {
        Storage::set('private', $this->cloudDisk(false));
        $this->publicFile('a.png', 'root');
        $control = $this->control('<img src="/storage/a.png">');

        $this->secure();

        $name = 'control-images/a-'.substr(hash('sha256', 'root'), 0, 16).'.png';
        $this->assertSame('<img src="/media/'.$name.'">', $this->stored($control, 'description'));
        $this->assertMoved('a.png', $name, 'root');
    }

    /**
     * A disk that is not known to be local, which may store other content of
     * the same size.
     */
    private function cloudDisk(bool $damaged): FilesystemAdapter
    {
        $root = Storage::disk('private')->path('');
        $adapter = new LocalAdapter($root);

        return new class($damaged, new Filesystem($adapter), $adapter, ['root' => $root, 'throw' => false]) extends FilesystemAdapter
        {
            /**
             * @param  array<string, mixed>  $config
             */
            public function __construct(private bool $damaged, Filesystem $driver, LocalAdapter $adapter, array $config)
            {
                parent::__construct($driver, $adapter, $config);
            }

            public function writeStream($path, $resource, array $options = [])
            {
                return $this->damaged ? $this->put($path, strrev((string) stream_get_contents($resource))) : parent::writeStream($path, $resource, $options);
            }
        };
    }

    /**
     * A disk whose given operation fails the way the configured ones do, by
     * returning false. The callbacks get the number of the write or read.
     */
    private function diskThatDoesNot(string $operation, string $disk = 'private', ?callable $beforeWrite = null, ?callable $afterWrite = null, ?callable $beforeRead = null): LocalFilesystemAdapter
    {
        $root = Storage::disk($disk)->path('');
        $adapter = new LocalAdapter($root);

        return new class($operation, $beforeWrite ?? fn () => null, $afterWrite ?? fn () => null, $beforeRead ?? fn () => null, new Filesystem($adapter), $adapter, ['root' => $root, 'throw' => false]) extends LocalFilesystemAdapter
        {
            private int $writes = 0;

            private int $reads = 0;

            /**
             * @param  array<string, mixed>  $config
             */
            public function __construct(private string $operation, private mixed $beforeWrite, private mixed $afterWrite, private mixed $beforeRead, Filesystem $driver, LocalAdapter $adapter, array $config)
            {
                parent::__construct($driver, $adapter, $config);
            }

            public function writeStream($path, $resource, array $options = [])
            {
                $write = ++$this->writes;

                if ($this->operation === 'writeStream') {
                    return false;
                }

                if ($this->operation === 'complete the first' && $write === 1) {
                    return $this->put($path, 'im');
                }

                ($this->beforeWrite)($write);
                $result = parent::writeStream($path, $resource, $options);
                ($this->afterWrite)($write);

                return $result;
            }

            public function readStream($path)
            {
                ($this->beforeRead)(++$this->reads);

                return parent::readStream($path);
            }

            public function delete($paths)
            {
                return $this->operation === 'delete' ? false : parent::delete($paths);
            }
        };
    }
}
