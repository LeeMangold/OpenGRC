<?php

namespace Tests\Feature;

use App\Enums\SurveyType;
use App\Enums\VendorDocumentType;
use App\Filament\Exports\RiskExporter;
use App\Models\Application;
use App\Models\Audit;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\FileAttachment;
use App\Models\Program;
use App\Models\Survey;
use App\Models\SurveyAnswer;
use App\Models\SurveyAttachment;
use App\Models\SurveyQuestion;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorDocument;
use App\Services\StoredFileAuthorizer;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PrivateFileAccessTest extends TestCase
{
    use RefreshDatabase;

    /** A 1x1 transparent PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private const PDF = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

    protected User $noRole;

    protected function setUp(): void
    {
        parent::setUp();

        // The 404 error page uses Vite; the test container has no build.
        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        Notification::fake();
        Mail::fake();

        config(['filesystems.default' => 's3']);
        Storage::fake('private');
        Storage::fake('s3');

        $this->noRole = User::factory()->create();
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

    protected function superAdmin(): User
    {
        $user = User::factory()->create();
        $user->assignRole('Super Admin');

        return $user;
    }

    protected function putOnBothDisks(string $path, string $contents = self::PDF): void
    {
        Storage::disk('private')->put($path, $contents);
        Storage::disk('s3')->put($path, $contents);
    }

    /**
     * @return array{DataRequestResponse, FileAttachment, User}
     */
    protected function dataRequestAttachment(): array
    {
        $requestee = $this->userWith(['Read DataRequestResponses']);
        $response = DataRequestResponse::factory()->create(['requestee_id' => $requestee->id]);
        $path = 'data-request-attachments/abcd1234-evidence.pdf';
        $this->putOnBothDisks($path);

        $attachment = FileAttachment::create([
            'file_name' => 'evidence.pdf',
            'file_path' => $path,
            'description' => 'Evidence',
            'audit_id' => $response->dataRequest->audit_id,
            'data_request_response_id' => $response->id,
        ]);

        return [$response, $attachment, $requestee];
    }

    protected function auditAttachment(string $path = 'firewall-config.pdf'): FileAttachment
    {
        $audit = Audit::factory()->create();
        $this->putOnBothDisks($path);

        return FileAttachment::create([
            'file_name' => basename($path),
            'file_path' => $path,
            'description' => 'Audit file',
            'audit_id' => $audit->id,
        ]);
    }

    protected function surveyAttachment(
        SurveyType $type = SurveyType::VENDOR_ASSESSMENT,
        string $path = 'survey-attachments/01HXYZ-soc2.pdf',
    ): SurveyAttachment {
        $creator = User::factory()->create();
        $template = SurveyTemplate::create(['title' => 'Vendor review', 'created_by_id' => $creator->id, 'type' => $type]);
        $question = SurveyQuestion::create(['survey_template_id' => $template->id, 'question_text' => 'Upload your SOC 2']);
        $survey = Survey::create(['survey_template_id' => $template->id, 'title' => 'Acme review', 'created_by_id' => $creator->id, 'type' => $type]);
        $answer = SurveyAnswer::create(['survey_id' => $survey->id, 'survey_question_id' => $question->id]);

        $this->putOnBothDisks($path);

        return SurveyAttachment::create([
            'survey_answer_id' => $answer->id,
            'file_name' => 'soc2.pdf',
            'file_path' => $path,
        ]);
    }

    protected function export(User $owner): Export
    {
        $export = new Export;
        $export->forceFill([
            'file_disk' => 'private',
            'file_name' => 'export-1-risks',
            'exporter' => RiskExporter::class,
            'total_rows' => 1,
            'user_id' => $owner->id,
        ])->save();

        Storage::disk('private')->put("filament_exports/{$export->id}/export-1-risks.csv", "id,name\n1,Risk\n");

        return $export;
    }

    // ---------------------------------------------------------------
    // A user with no role is refused every mapped file
    // ---------------------------------------------------------------

    #[Test]
    public function user_without_role_cannot_download_data_request_attachment(): void
    {
        [, $attachment] = $this->dataRequestAttachment();

        $this->actingAs($this->noRole)->get('/app/priv-storage/'.$attachment->file_path)->assertNotFound();
        $this->actingAs($this->noRole)->get('/media/'.$attachment->file_path)->assertNotFound();
    }

    #[Test]
    public function requestee_can_download_their_data_request_attachment(): void
    {
        [, $attachment, $requestee] = $this->dataRequestAttachment();

        $response = $this->actingAs($requestee)->get('/app/priv-storage/'.$attachment->file_path);

        $response->assertOk();
        $this->assertSame(self::PDF, $response->streamedContent());
    }

    #[Test]
    public function data_request_response_reader_who_is_not_requestee_is_refused(): void
    {
        [, $attachment] = $this->dataRequestAttachment();
        $other = $this->userWith(['Read DataRequestResponses']);

        $this->actingAs($other)->get('/app/priv-storage/'.$attachment->file_path)->assertNotFound();
    }

    #[Test]
    public function user_without_role_cannot_download_audit_evidence_export(): void
    {
        $attachment = $this->auditAttachment('exports/audit_1/audit_1_data_requests.zip');

        $this->actingAs($this->noRole)->get('/app/priv-storage/'.$attachment->file_path)->assertNotFound();
        $this->actingAs($this->noRole)->get('/media/'.$attachment->file_path)->assertNotFound();
    }

    #[Test]
    public function audit_reader_can_download_audit_attachment(): void
    {
        $attachment = $this->auditAttachment();
        $reader = $this->userWith(['Read Audits']);

        $this->actingAs($reader)->get('/app/priv-storage/'.$attachment->file_path)->assertOk();
        $this->actingAs($reader)->get('/media/'.$attachment->file_path)->assertOk();
        $this->actingAs($this->noRole)->get('/app/priv-storage/'.$attachment->file_path)->assertNotFound();
    }

    #[Test]
    public function audit_report_needs_read_audits(): void
    {
        $audit = Audit::factory()->create();
        $path = "audit_reports/AuditReport-{$audit->id}.pdf";
        $this->putOnBothDisks($path);

        $this->actingAs($this->noRole)->get('/media/'.$path)->assertNotFound();
        $this->actingAs($this->userWith(['Read Audits']))->get('/media/'.$path)->assertOk();
    }

    #[Test]
    public function filament_export_is_served_only_to_its_owner(): void
    {
        $owner = User::factory()->create();
        $export = $this->export($owner);
        $url = "/app/priv-storage/filament_exports/{$export->id}/export-1-risks.csv";

        $this->actingAs($this->noRole)->get($url)->assertNotFound();
        $this->actingAs($this->userWith(['Read Risks']))->get($url)->assertNotFound();
        $this->actingAs($owner)->get($url)->assertOk();
    }

    #[Test]
    public function survey_attachment_download_route_requires_read_surveys(): void
    {
        $attachment = $this->surveyAttachment();
        $url = route('survey-attachment.download', $attachment);

        $this->actingAs($this->noRole)->get($url)->assertNotFound();

        $response = $this->actingAs($this->userWith(['Read Surveys']))->get($url);
        $response->assertOk();
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('soc2.pdf', (string) $response->headers->get('Content-Disposition'));
    }

    #[Test]
    public function survey_attachment_by_path_requires_read_surveys(): void
    {
        $attachment = $this->surveyAttachment();

        $this->actingAs($this->noRole)->get('/media/'.$attachment->file_path)->assertNotFound();
        $this->actingAs($this->noRole)->get('/app/priv-storage/'.$attachment->file_path)->assertNotFound();
        $this->actingAs($this->userWith(['Read Surveys']))->get('/media/'.$attachment->file_path)->assertOk();
    }

    #[Test]
    public function vendor_document_needs_its_policy_permission(): void
    {
        $path = 'vendor-documents/01HXYZ-pentest.pdf';
        $this->putOnBothDisks($path);
        VendorDocument::create([
            'vendor_id' => Vendor::factory()->create()->id,
            'document_type' => VendorDocumentType::PENETRATION_TEST,
            'name' => 'Pentest',
            'file_path' => $path,
            'file_name' => 'pentest.pdf',
        ]);

        $this->actingAs($this->noRole)->get('/media/'.$path)->assertNotFound();
        $this->actingAs($this->userWith(['Read Surveys']))->get('/media/'.$path)->assertOk();
    }

    #[Test]
    public function program_lister_gets_ssp_image_inline_and_sandboxed(): void
    {
        $path = 'ssp-uploads/01HXYZdiagram_1.png';
        Storage::disk('private')->put($path, base64_decode(self::PNG));
        Program::factory()->create([
            'description' => '<p>Boundary</p><img src="http://localhost/app/priv-storage/'.$path.'" data-id="'.$path.'">',
        ]);

        $this->actingAs($this->noRole)->get('/app/priv-storage/'.$path)->assertNotFound();

        $response = $this->actingAs($this->userWith(['List Programs']))->get('/app/priv-storage/'.$path);

        $response->assertOk();
        $response->assertHeader('Content-Type', 'image/png');
        $this->assertStringStartsWith('inline', (string) $response->headers->get('Content-Disposition'));
        $response->assertHeader('Content-Security-Policy', 'sandbox');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    #[Test]
    public function application_and_vendor_logos_need_read_permission(): void
    {
        $appLogo = 'application-logos/01HXYZapp_logo.png';
        $vendorLogo = 'vendor-logos/01HXYZvendor_logo.png';
        Storage::disk('s3')->put($appLogo, base64_decode(self::PNG));
        Storage::disk('s3')->put($vendorLogo, base64_decode(self::PNG));

        // The column is cast to array; cover both a bare path and a map shape.
        Application::factory()->create(['logo' => $appLogo]);
        Vendor::factory()->create(['logo' => ['01HXYZ-uuid' => $vendorLogo]]);

        $this->actingAs($this->noRole)->get('/media/'.$appLogo)->assertNotFound();
        $this->actingAs($this->noRole)->get('/media/'.$vendorLogo)->assertNotFound();
        $this->actingAs($this->userWith(['Read Applications']))->get('/media/'.$appLogo)->assertOk();
        $this->actingAs($this->userWith(['Read Vendors']))->get('/media/'.$vendorLogo)->assertOk();
        $this->actingAs($this->userWith(['Read Vendors']))->get('/media/'.$appLogo)->assertNotFound();
    }

    #[Test]
    public function program_users_see_ssp_image_before_any_program_names_it(): void
    {
        // A RichEditor image is uploaded before the program is saved, and a
        // description is client-written, so the rule does not depend on it.
        $path = 'ssp-uploads/01HXYZnew_diagram.png';
        Storage::disk('private')->put($path, base64_decode(self::PNG));

        $this->actingAs($this->noRole)->get('/app/priv-storage/'.$path)->assertNotFound();
        $this->actingAs($this->userWith(['Read Risks']))->get('/app/priv-storage/'.$path)->assertNotFound();
        $this->actingAs($this->userWith(['Read Programs']))->get('/app/priv-storage/'.$path)->assertOk();
        $this->actingAs($this->userWith(['Create Programs']))->get('/app/priv-storage/'.$path)->assertOk();
        $this->actingAs($this->userWith(['Update Programs']))->get('/app/priv-storage/'.$path)->assertOk();
    }

    #[Test]
    public function checklist_attachment_is_served_to_checklist_readers(): void
    {
        $attachment = $this->surveyAttachment(SurveyType::INTERNAL_CHECKLIST, 'checklist-attachments/01HXYZ-evidence.pdf');
        $url = route('survey-attachment.download', $attachment);
        $checklistUser = $this->userWith(['Read Checklists', 'Update Checklists']);

        $this->actingAs($this->noRole)->get($url)->assertNotFound();
        $this->actingAs($this->noRole)->get('/media/'.$attachment->file_path)->assertNotFound();

        $this->actingAs($checklistUser)->get($url)->assertOk();
        $this->actingAs($checklistUser)->get('/media/'.$attachment->file_path)->assertOk();
        // Checklists have permissions of their own, although they are stored with the surveys.
        $this->actingAs($this->userWith(['Read Surveys']))->get($url)->assertNotFound();
        $this->get('/media/'.$attachment->file_path)->assertNotFound();
    }

    #[Test]
    public function checklist_permissions_do_not_open_vendor_survey_attachments(): void
    {
        $attachment = $this->surveyAttachment();

        $this->actingAs($this->userWith(['Read Checklists', 'Update Checklists']))
            ->get(route('survey-attachment.download', $attachment))
            ->assertNotFound();
    }

    #[Test]
    public function survey_attachment_row_naming_a_file_outside_the_upload_folders_is_not_served(): void
    {
        // A row like this could only come from a forged answer path.
        $attachment = $this->surveyAttachment(path: 'policies/secret.pdf');
        $reader = $this->userWith(['Read Surveys']);

        $this->actingAs($reader)->get(route('survey-attachment.download', $attachment))->assertNotFound();
        $this->actingAs($reader)->get('/media/policies/secret.pdf')->assertNotFound();
    }

    #[Test]
    public function a_later_row_copying_another_answers_file_grants_nothing(): void
    {
        // The vendor survey's own upload, then a copy of its path on a checklist
        // answer, as a forged path could create before answer paths were checked.
        $original = $this->surveyAttachment();
        $copy = $this->surveyAttachment(SurveyType::INTERNAL_CHECKLIST, $original->file_path);
        $this->assertGreaterThan($original->id, $copy->id);

        $checklistUser = $this->userWith(['Read Checklists']);

        $this->actingAs($checklistUser)->get(route('survey-attachment.download', $copy))->assertNotFound();
        $this->actingAs($checklistUser)->get('/media/'.$original->file_path)->assertNotFound();

        $surveyReader = $this->userWith(['Read Surveys']);
        $this->actingAs($surveyReader)->get(route('survey-attachment.download', $original))->assertOk();
        $this->actingAs($surveyReader)->get('/media/'.$original->file_path)->assertOk();
    }

    #[Test]
    public function data_request_reader_can_download_response_attachment(): void
    {
        [$response, $attachment] = $this->dataRequestAttachment();
        $reader = $this->userWith(['Read DataRequests']);

        $this->assertNotNull(DataRequest::find($response->data_request_id));
        $this->actingAs($reader)->get('/app/priv-storage/'.$attachment->file_path)->assertOk();
        $this->actingAs($this->userWith(['List DataRequests']))->get('/app/priv-storage/'.$attachment->file_path)->assertNotFound();
    }

    #[Test]
    public function report_asset_needs_manage_preferences(): void
    {
        $path = 'report-assets/01HXYZlogo.png';
        Storage::disk('s3')->put($path, base64_decode(self::PNG));

        $this->actingAs($this->noRole)->get('/media/'.$path)->assertNotFound();
        $this->actingAs($this->userWith(['Manage Preferences']))->get('/media/'.$path)->assertOk();
    }

    #[Test]
    public function audit_evidence_export_follows_the_audit_in_its_path(): void
    {
        $audit = Audit::factory()->create();
        $path = "exports/audit_{$audit->id}/audit_{$audit->id}_data_requests.zip";
        $this->putOnBothDisks($path);
        FileAttachment::create(['file_name' => basename($path), 'file_path' => $path, 'description' => 'Export', 'audit_id' => $audit->id]);

        // A row on the attacker's own response that names the ZIP.
        [$response, , $requestee] = $this->dataRequestAttachment();
        FileAttachment::create(['file_name' => 'x.zip', 'file_path' => $path, 'description' => 'Forged', 'audit_id' => $response->dataRequest->audit_id, 'data_request_response_id' => $response->id]);

        foreach (['/app/priv-storage/', '/media/'] as $route) {
            $this->actingAs($requestee)->get($route.$path)->assertNotFound();
            $this->actingAs($this->userWith(['Read Audits']))->get($route.$path)->assertOk();
        }
    }

    #[Test]
    public function audit_evidence_export_must_be_recorded_for_that_audit(): void
    {
        $audit = Audit::factory()->create();
        $other = Audit::factory()->create();
        $path = "exports/audit_{$audit->id}/audit_{$audit->id}_data_requests.zip";
        $this->putOnBothDisks($path);
        $reader = $this->userWith(['Read Audits']);

        $this->actingAs($reader)->get('/media/'.$path)->assertNotFound();

        $row = FileAttachment::create(['file_name' => basename($path), 'file_path' => $path, 'description' => 'Export', 'audit_id' => $other->id]);
        $this->actingAs($reader)->get('/media/'.$path)->assertNotFound();

        // Nor does evidence of a response that names the ZIP; the job records it without one.
        $response = $this->dataRequestAttachment()[0];
        $row->update(['audit_id' => $audit->id, 'data_request_response_id' => $response->id]);
        $this->actingAs($reader)->get('/media/'.$path)->assertNotFound();

        $row->update(['data_request_response_id' => null]);
        $this->actingAs($reader)->get('/media/'.$path)->assertOk();
    }

    #[Test]
    public function a_row_naming_another_path_under_exports_grants_nothing(): void
    {
        $audit = Audit::factory()->create();
        $path = "exports/audit_{$audit->id}/nested/evidence.zip";
        $this->putOnBothDisks($path);
        FileAttachment::create(['file_name' => 'evidence.zip', 'file_path' => $path, 'description' => 'Forged', 'audit_id' => $audit->id]);

        $this->actingAs($this->userWith(['Read Audits']))->get('/media/'.$path)->assertNotFound();
    }

    #[Test]
    public function requestee_without_read_permission_can_download_only_their_own_attachment(): void
    {
        [$response, $attachment] = $this->dataRequestAttachment();
        $requestee = User::factory()->create();
        $response->update(['requestee_id' => $requestee->id]);

        $this->assertFalse($requestee->can('view', $response));
        $this->actingAs($requestee)->get('/app/priv-storage/'.$attachment->file_path)->assertOk();
        $this->actingAs($requestee)->get('/media/'.$attachment->file_path)->assertOk();

        // Someone else's response stays closed to them.
        $other = DataRequestResponse::factory()->create(['requestee_id' => User::factory()->create()->id]);
        $this->putOnBothDisks('data-request-attachments/other.pdf');
        FileAttachment::create(['file_name' => 'other.pdf', 'file_path' => 'data-request-attachments/other.pdf', 'description' => 'Other', 'audit_id' => $other->dataRequest->audit_id, 'data_request_response_id' => $other->id]);
        $this->actingAs($requestee)->get('/app/priv-storage/data-request-attachments/other.pdf')->assertNotFound();
    }

    // ---------------------------------------------------------------
    // Paths that map to no record, and malformed paths
    // ---------------------------------------------------------------

    #[Test]
    public function unmapped_path_is_refused_even_for_super_admin(): void
    {
        $this->putOnBothDisks('bundlegen/x.json', '{"secret":true}');

        $this->actingAs($this->noRole)->get('/app/priv-storage/bundlegen/x.json')->assertNotFound();
        $this->actingAs($this->noRole)->get('/media/bundlegen/x.json')->assertNotFound();
        $this->actingAs($this->superAdmin())->get('/app/priv-storage/bundlegen/x.json')->assertNotFound();
        $this->actingAs($this->superAdmin())->get('/media/bundlegen/x.json')->assertNotFound();
    }

    #[Test]
    public function local_default_disk_does_not_expose_the_private_folder(): void
    {
        config(['filesystems.default' => 'local']);
        Storage::fake('local');
        [, $attachment] = $this->dataRequestAttachment();
        Storage::disk('local')->put('private/'.$attachment->file_path, self::PDF);

        $this->actingAs($this->superAdmin())->get('/media/private/'.$attachment->file_path)->assertNotFound();
    }

    #[Test]
    public function traversal_path_is_refused_even_for_super_admin_when_a_record_names_it(): void
    {
        // A record whose stored path climbs out of its folder must not make the
        // target readable: the path is rejected before any lookup.
        $audit = Audit::factory()->create();
        Storage::disk('private')->put('secret.txt', 'top secret');
        FileAttachment::create([
            'file_name' => 'secret.txt',
            'file_path' => 'data-request-attachments/../secret.txt',
            'description' => 'Planted',
            'audit_id' => $audit->id,
        ]);

        $this->actingAs($this->superAdmin())
            ->get('/app/priv-storage/data-request-attachments/%2E%2E/secret.txt')
            ->assertNotFound();
    }

    #[Test]
    public function absolute_path_is_refused_even_for_super_admin(): void
    {
        $this->actingAs($this->superAdmin())->get('/app/priv-storage//etc/passwd')->assertNotFound();
        $this->actingAs($this->superAdmin())->get('/media//etc/passwd')->assertForbidden();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedPaths(): array
    {
        return [
            'empty' => [''],
            'absolute' => ['/etc/passwd'],
            'parent segment' => ['attachments/../.env'],
            'leading parent' => ['../.env'],
            'current segment' => ['attachments/./x.pdf'],
            'double slash' => ['attachments//x.pdf'],
            'backslash' => ['attachments\\..\\.env'],
            'null byte' => ["attachments/x.pdf\0.png"],
        ];
    }

    #[Test]
    #[DataProvider('malformedPaths')]
    public function malformed_paths_are_rejected(string $path): void
    {
        $this->assertNull(StoredFileAuthorizer::normalizePath($path));
        $this->assertFalse(app(StoredFileAuthorizer::class)->allows($this->superAdmin(), 'private', $path));
    }

    // ---------------------------------------------------------------
    // Response headers
    // ---------------------------------------------------------------

    #[Test]
    public function pdf_is_served_as_private_attachment(): void
    {
        $attachment = $this->auditAttachment('policy.pdf');
        $reader = $this->userWith(['Read Audits']);

        foreach (['/app/priv-storage/', '/media/'] as $prefix) {
            $response = $this->actingAs($reader)->get($prefix.$attachment->file_path);

            $response->assertOk();
            $this->assertStringStartsWith('attachment', (string) $response->headers->get('Content-Disposition'));
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->assertStringNotContainsString('public', (string) $response->headers->get('Cache-Control'));
            $response->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertFalse($response->headers->has('Content-Security-Policy'));
        }
    }

    #[Test]
    public function svg_is_never_served_inline(): void
    {
        $path = 'ssp-uploads/01HXYZdrawing.svg';
        Storage::disk('private')->put($path, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        Program::factory()->create(['description' => '<img data-id="'.$path.'">']);

        $response = $this->actingAs($this->userWith(['List Programs']))->get('/app/priv-storage/'.$path);

        $response->assertOk();
        $this->assertStringStartsWith('attachment', (string) $response->headers->get('Content-Disposition'));
    }
}
