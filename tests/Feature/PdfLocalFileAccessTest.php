<?php

namespace Tests\Feature;

use App\Enums\VendorDocumentType;
use App\Enums\WorkflowStatus;
use App\Filament\Resources\AuditResource\Pages\ViewAudit;
use App\Filament\Resources\PolicyResource\Pages\ViewPolicy;
use App\Filament\Resources\ProgramResource\Pages\ProgramPage;
use App\Filament\Resources\RiskResource\Pages\ListRisks;
use App\Jobs\ExportAuditEvidenceJob;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\Control;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\FileAttachment;
use App\Models\Implementation;
use App\Models\Policy;
use App\Models\Program;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorDocument;
use App\Services\StoredFileAuthorizer;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use ZipArchive;

/**
 * DomPDF opens the local files that a report's HTML names. Reports contain rich
 * text that users write, so DomPDF must not reach private storage.
 *
 * Each image has its own width, so the PDF shows which one was embedded.
 */
class PdfLocalFileAccessTest extends TestCase
{
    use RefreshDatabase;

    private const VICTIM_WIDTH = 31;

    private const LEGITIMATE_WIDTH = 37;

    /** @var list<string> real files to remove, because DomPDF does not read fake disks */
    private array $files = [];

    /** A private vendor document in the real private storage folder. */
    private string $victim;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        Notification::fake();
        Mail::fake();

        config(['filesystems.default' => 'private']);
        Storage::fake('private');
        Filament::setCurrentPanel(Filament::getPanel('app'));

        $path = 'vendor-documents/'.Str::random(12).'.png';
        $this->victim = $this->realFile('app/private/'.$path, $this->png(self::VICTIM_WIDTH));
        VendorDocument::create([
            'vendor_id' => Vendor::factory()->create()->id,
            'document_type' => VendorDocumentType::OTHER,
            'name' => 'Network diagram',
            'file_path' => $path,
            'file_name' => 'network.png',
        ]);
    }

    protected function tearDown(): void
    {
        File::delete($this->files);

        parent::tearDown();
    }

    protected function realFile(string $pathInStorage, string $contents): string
    {
        $file = storage_path($pathInStorage);
        File::ensureDirectoryExists(dirname($file));
        File::put($file, $contents);

        return $this->files[] = $file;
    }

    protected function png(int $width): string
    {
        return UploadedFile::fake()->image('a.png', $width, 20)->getContent();
    }

    /**
     * Sign in a user with exactly these permissions, who may not read the victim.
     *
     * @param  list<string>  $permissions
     */
    protected function signInWith(array $permissions): User
    {
        $role = Role::create(['name' => 'Only '.Str::random(8), 'guard_name' => 'web'])
            ->givePermissionTo($permissions);
        $user = User::factory()->create();
        $user->assignRole($role);
        $this->actingAs($user);

        $this->assertFalse(app(StoredFileAuthorizer::class)->allows($user, 'private', 'vendor-documents/'.basename($this->victim)));

        return $user;
    }

    protected function assertEmbeds(int $width, string $pdf): void
    {
        $this->assertTrue(str_contains($pdf, "/Width {$width}\n"), "The PDF has no image {$width} pixels wide.");
    }

    protected function assertDoesNotEmbed(int $width, string $pdf): void
    {
        $this->assertFalse(str_contains($pdf, "/Width {$width}\n"), "The PDF has an image {$width} pixels wide.");
    }

    protected function downloaded(mixed $page): string
    {
        $pdf = base64_decode((string) data_get($page->effects, 'download.content'));
        $this->assertStringStartsWith('%PDF', $pdf);

        return $pdf;
    }

    // ---------------------------------------------------------------
    // The reports, each through the page or job that makes it
    // ---------------------------------------------------------------

    /**
     * @param  array<string, string>  $files  file name => stored path of response evidence
     */
    protected function report(string $report, string $html, array $files = []): string
    {
        return match ($report) {
            'policy' => $this->policyReport($html),
            'ssp' => $this->sspReport($html),
            'audit' => $this->auditReport($html, 'standards', Control::factory()->create()),
            'implementation' => $this->auditReport($html, 'implementations', Implementation::factory()->create()),
            'risk' => $this->riskReport(),
            'evidence' => $this->evidenceReport($html, $files),
        };
    }

    protected function policyReport(string $html): string
    {
        $this->signInWith(['List Policies', 'Read Policies']);
        $policy = Policy::factory()->create(['body' => $html]);

        return $this->downloaded(Livewire::test(ViewPolicy::class, ['record' => $policy->id])->assertOk()->callAction('download_policy'));
    }

    protected function sspReport(string $html): string
    {
        $this->signInWith(['List Programs', 'Read Programs']);
        $program = Program::factory()->create(['description' => $html]);

        return $this->downloaded(Livewire::test(ProgramPage::class, ['record' => $program->id])->assertOk()->callAction('download_ssp'));
    }

    protected function auditReport(string $html, string $type, Control|Implementation $auditable): string
    {
        $user = $this->signInWith(['List Audits', 'Read Audits']);
        $audit = Audit::factory()->create([
            'audit_type' => $type,
            'status' => WorkflowStatus::INPROGRESS,
            'manager_id' => $user->id,
        ]);
        AuditItem::factory()->create([
            'audit_id' => $audit->id,
            'auditable_id' => $auditable->id,
            'auditable_type' => $auditable::class,
            'auditor_notes' => $html,
        ]);

        return $this->downloaded(Livewire::test(ViewAudit::class, ['record' => $audit->id])->assertOk()->callAction('ReportsButton'));
    }

    protected function riskReport(): string
    {
        $this->signInWith(['List Risks', 'Read Risks']);

        return $this->downloaded(Livewire::test(ListRisks::class)->assertOk()->callAction('download_risk_report'));
    }

    /**
     * @param  array<string, string>  $files
     */
    protected function evidenceReport(string $html, array $files): string
    {
        setting(['storage.driver' => 's3']);
        Storage::fake('s3');
        $audit = Audit::factory()->create();
        $item = AuditItem::factory()->create(['audit_id' => $audit->id]);
        $request = DataRequest::factory()->create(['audit_id' => $audit->id, 'audit_item_id' => $item->id, 'code' => 'DR-1', 'details' => $html]);
        $response = DataRequestResponse::factory()->create(['data_request_id' => $request->id, 'response' => $html]);

        foreach ($files as $name => $path) {
            Storage::disk('s3')->put($path, $this->png(self::LEGITIMATE_WIDTH));
            FileAttachment::create([
                'file_name' => $name,
                'file_path' => $path,
                'description' => 'Evidence',
                'audit_id' => $audit->id,
                'data_request_response_id' => $response->id,
            ]);
        }

        return $this->exportedPdf($audit, User::factory()->create());
    }

    protected function exportedPdf(Audit $audit, User $user): string
    {
        ExportAuditEvidenceJob::dispatchSync($audit->id, $user->id);

        $file = $this->realFile('framework/testing/'.Str::random(12).'.zip', (string) Storage::disk('s3')->get("exports/audit_{$audit->id}/audit_{$audit->id}_data_requests.zip"));
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file));
        $pdf = (string) $zip->getFromName('data_request_DR-1.pdf');
        $zip->close();
        $this->assertStringStartsWith('%PDF', $pdf);

        return $pdf;
    }

    // ---------------------------------------------------------------
    // Private files
    // ---------------------------------------------------------------

    /**
     * Every form in which rich text can name a local file, as sanitized HTML
     * keeps it.
     *
     * @return array<string, string>
     */
    protected function htmlNamingTheVictim(): array
    {
        $inBase = Str::after($this->victim, base_path().'/');

        return [
            'absolute path' => '<img src="'.$this->victim.'">',
            'relative path' => '<img src="../'.$inBase.'">',
            'path from the application folder' => '<img src="/'.$inBase.'">',
            'path out of the public folder' => '<img src="/../'.$inBase.'">',
            'path out of the public uploads' => '<img src="/../private/vendor-documents/'.basename($this->victim).'">',
            'file URL' => '<img src="file://'.$this->victim.'">',
            'CSS background' => '<div style="height: 60px; background-image: url('.$this->victim.')">Text</div>',
            'CSS list image' => '<ul style="list-style-image: url('.$this->victim.')"><li>Text</li></ul>',
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function reportsWithRichText(): array
    {
        return [
            'policy' => ['policy'],
            'ssp' => ['ssp'],
            'audit' => ['audit'],
            'implementation' => ['implementation'],
            'evidence export' => ['evidence'],
        ];
    }

    #[Test]
    #[DataProvider('reportsWithRichText')]
    public function report_does_not_embed_a_private_file_named_in_its_text(string $report): void
    {
        // DomPDF redraws a background at another size, so count images here.
        $images = fn (string $pdf): int => substr_count($pdf, '/Subtype /Image');
        $expected = $images($this->report($report, '<p>Text</p>'));
        $embedded = [];

        foreach ($this->htmlNamingTheVictim() as $form => $html) {
            if ($images($this->report($report, "<p>Text</p>{$html}")) !== $expected) {
                $embedded[] = $form;
            }
        }

        $this->assertSame([], $embedded);
    }

    /**
     * The sanitizer removes these from rich text. DomPDF must refuse them too,
     * so that a template that skips the sanitizer does not expose private files.
     */
    #[Test]
    public function dompdf_refuses_private_files_named_in_styles_fonts_and_svg(): void
    {
        $style = $this->realFile('app/private/vendor-documents/'.Str::random(12).'.css', '@page { size: 123pt 456pt; }');
        $font = $this->realFile('app/private/vendor-documents/'.Str::random(12).'.ttf', File::get(base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans.ttf')));
        $svg = base64_encode('<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="50" height="50"><image xlink:href="'.$this->victim.'" width="50" height="50"/></svg>');
        $fonts = $this->temporaryFontFolder();

        $pdf = $this->render(<<<HTML
            <html><head>
            <link rel="stylesheet" href="{$style}">
            <style>
                @import url({$style});
                @font-face { font-family: Stolen; src: url({$font}); }
                body { background-image: url({$this->victim}); }
            </style>
            </head><body>
            <p style="font-family: Stolen">Text</p>
            <img src="data:image/svg+xml;base64,{$svg}">
            </body></html>
            HTML);

        $this->assertStringNotContainsString('123.000 456.000', $pdf);
        $this->assertSame([], glob("{$fonts}/stolen*"));
        $this->assertDoesNotEmbed(self::VICTIM_WIDTH, $pdf);
    }

    #[Test]
    public function dompdf_refuses_links_out_of_the_readable_folders_and_php_stream_wrappers(): void
    {
        $link = storage_path('app/public/'.Str::random(12).'.png');
        symlink($this->victim, $link);
        $this->files[] = $link;

        foreach ([$link, "phar://{$this->victim}", "php://filter/resource={$this->victim}", "glob://{$this->victim}"] as $uri) {
            $this->assertStringNotContainsString('/Subtype /Image', $this->render("<p>Text</p><img src=\"{$uri}\">"), $uri);
        }
    }

    #[Test]
    public function pdf_settings_differ_from_the_package_defaults_only_in_the_readable_folders(): void
    {
        $defaults = require base_path('vendor/barryvdh/laravel-dompdf/config/dompdf.php');
        $config = config('dompdf');

        $this->assertSame([public_path(), storage_path('app/public'), storage_path('app/temp')], $config['options']['chroot']);
        $this->assertSame(Arr::except($defaults, 'options.chroot'), Arr::except($config, 'options.chroot'));

        // Stated on their own, so that a new package default cannot turn them on.
        $options = app('dompdf')->getOptions();
        $this->assertFalse($options->getIsRemoteEnabled());
        $this->assertFalse($options->getIsPhpEnabled());
        $this->assertSame(['data://', 'file://', 'http://', 'https://'], array_keys($options->getAllowedProtocols()));
    }

    // ---------------------------------------------------------------
    // What must still appear
    // ---------------------------------------------------------------

    protected function render(string $html): string
    {
        return app('dompdf.wrapper')->loadHTML($html)->output();
    }

    protected function temporaryFontFolder(): string
    {
        $folder = storage_path('framework/testing/fonts-'.Str::random(8));
        File::ensureDirectoryExists($folder);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($folder));
        config(['dompdf.options.font_dir' => $folder, 'dompdf.options.font_cache' => $folder]);

        return $folder;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function reportsWithLogo(): array
    {
        return ['ssp' => ['ssp'], 'audit' => ['audit'], 'risk' => ['risk']];
    }

    #[Test]
    #[DataProvider('reportsWithLogo')]
    public function report_shows_the_default_and_the_uploaded_logo(string $report): void
    {
        $defaultWidth = (int) Arr::first((array) getimagesize(public_path('img/logo.png')));
        $this->assertEmbeds($defaultWidth, $this->report($report, '<p>Text</p>'));

        Storage::disk('private')->put('report-assets/logo.png', $this->png(self::LEGITIMATE_WIDTH));
        setting(['report.logo' => 'report-assets/logo.png']);
        $pdf = $this->report($report, '<p>Text</p>');

        $this->assertEmbeds(self::LEGITIMATE_WIDTH, $pdf);
        $this->assertDoesNotEmbed($defaultWidth, $pdf);
    }

    #[Test]
    public function a_report_shows_a_logo_of_every_type_that_can_be_uploaded(): void
    {
        foreach (['jpg' => 31, 'gif' => 33, 'webp' => 35] as $type => $width) {
            Storage::disk('private')->put("report-assets/logo.{$type}", UploadedFile::fake()->image("logo.{$type}", $width, 20)->getContent());
            setting(['report.logo' => "report-assets/logo.{$type}"]);

            $this->assertEmbeds($width, $this->report('audit', '<p>Text</p>'));
        }
    }

    #[Test]
    public function implementation_report_shows_the_default_logo_and_one_on_the_public_disk(): void
    {
        $this->assertEmbeds((int) Arr::first((array) getimagesize(public_path('img/logo.png'))), $this->report('implementation', '<p>Text</p>'));

        $logo = 'report-assets/'.Str::random(12).'.png';
        $this->realFile("app/public/{$logo}", $this->png(self::LEGITIMATE_WIDTH));
        setting(['report.logo' => $logo]);

        $this->assertEmbeds(self::LEGITIMATE_WIDTH, $this->report('implementation', '<p>Text</p>'));
    }

    /**
     * Give a control, its implementation and an audit of them an image of their
     * own width in each text, and return the PDF the user gets.
     *
     * @param  list<string>  $permissions
     */
    protected function reportWithPrivateImages(string $report, array $permissions): string
    {
        $image = function (string $path, int $width): string {
            Storage::disk('private')->put($path, $this->png($width));

            return '<img src="/media/'.$path.'">';
        };
        $control = Control::factory()->create(['description' => $image('control-images/a.png', 41)]);
        $implementation = Implementation::factory()->create(['details' => $image('implementation-images/a.png', 43)]);
        $control->implementations()->attach($implementation);

        if ($report !== 'evidence') {
            $user = $this->signInWith([...$permissions, 'List Audits', 'Read Audits']);
            $audit = Audit::factory()->create(['audit_type' => $report, 'status' => WorkflowStatus::INPROGRESS, 'manager_id' => $user->id]);
            $audited = $report === 'implementations' ? $implementation : $control;
            AuditItem::factory()->create([
                'audit_id' => $audit->id,
                'auditable_id' => $audited->id,
                'auditable_type' => $audited::class,
                'auditor_notes' => $image('audit-item-images/a.png', 47),
            ]);

            return $this->downloaded(Livewire::test(ViewAudit::class, ['record' => $audit->id])->assertOk()->callAction('ReportsButton'));
        }

        $user = $this->signInWith($permissions);
        auth()->logout();
        setting(['storage.driver' => 's3']);
        Storage::fake('s3');
        $audit = Audit::factory()->create();
        $item = AuditItem::factory()->create(['audit_id' => $audit->id, 'auditable_id' => $control->id, 'auditable_type' => Control::class]);
        $request = DataRequest::factory()->create(['audit_id' => $audit->id, 'audit_item_id' => $item->id, 'code' => 'DR-1', 'details' => $image('data-request-images/a.png', 53)]);
        DataRequestResponse::factory()->create(['data_request_id' => $request->id, 'response' => $image('data-request-response-images/a.png', 59)]);

        return $this->exportedPdf($audit, $user);
    }

    /**
     * @return array<string, array{string, array<string, list<int>>}>
     */
    public static function reportsWithPrivateImages(): array
    {
        return [
            'audit' => ['standards', ['Read Controls' => [41], 'Read Implementations' => [43], 'Read AuditItems' => [47]]],
            'implementation' => ['implementations', ['Read Implementations' => [43], 'Read AuditItems' => [47]]],
            'evidence export' => ['evidence', ['Read Controls' => [41], 'Read DataRequests' => [53, 59]]],
        ];
    }

    /**
     * @param  array<string, list<int>>  $images  permission => widths of the images it opens
     */
    #[Test]
    #[DataProvider('reportsWithPrivateImages')]
    public function report_shows_the_private_images_the_exporting_user_may_see(string $report, array $images): void
    {
        foreach ([[], ...array_map(fn (string $permission): array => [$permission], array_keys($images))] as $permissions) {
            $pdf = $this->reportWithPrivateImages($report, $permissions);

            foreach ($images as $permission => $widths) {
                foreach ($widths as $width) {
                    in_array($permission, $permissions, true) ? $this->assertEmbeds($width, $pdf) : $this->assertDoesNotEmbed($width, $pdf);
                }
            }
        }
    }

    #[Test]
    public function evidence_export_shows_uploaded_images(): void
    {
        $this->assertEmbeds(self::LEGITIMATE_WIDTH, $this->report('evidence', '<p>Text</p>', ['photo.png' => 'data-request-attachments/photo.png']));
    }

    #[Test]
    public function ssp_shows_an_image_from_its_rich_text(): void
    {
        Storage::disk('private')->put('ssp-uploads/diagram.png', $this->png(self::LEGITIMATE_WIDTH));

        $this->assertEmbeds(self::LEGITIMATE_WIDTH, $this->report('ssp', '<img src="/app/priv-storage/ssp-uploads/diagram.png">'));
    }

    #[Test]
    public function bundled_fonts_and_fonts_in_the_public_folder_still_work(): void
    {
        $fonts = $this->temporaryFontFolder();
        $font = $this->realFile('app/public/'.Str::random(12).'.ttf', File::get(base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans.ttf')));

        $pdf = $this->render('<style>@font-face { font-family: Own; src: url('.$font.'); }</style><p style="font-family: Own">Own</p><p style="font-family: DejaVu Serif">Text</p>');

        $this->assertStringContainsString('DejaVuSerif', $pdf);
        $this->assertNotSame([], glob("{$fonts}/own*"));
    }
}
