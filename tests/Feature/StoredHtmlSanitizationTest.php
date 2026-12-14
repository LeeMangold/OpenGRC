<?php

namespace Tests\Feature;

use App\Enums\ResponseStatus;
use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Enums\WorkflowStatus;
use App\Filament\Resources\AuditItemResource;
use App\Filament\Resources\AuditResource\Pages\ViewAudit;
use App\Filament\Resources\AuditResource\RelationManagers\AuditItemRelationManager;
use App\Filament\Resources\DataRequestResource\Pages\ViewDataRequest;
use App\Filament\Resources\DataRequestResponseResource\Pages\EditDataRequestResponse;
use App\Filament\Resources\DataRequestResponseResource\Pages\ViewDataRequestResponse;
use App\Mail\SurveyInvitationMail;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\Control;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\FileAttachment;
use App\Models\Implementation;
use App\Models\Program;
use App\Models\Standard;
use App\Models\Survey;
use App\Models\SurveyTemplate;
use App\Models\User;
use Closure;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Record fields rendered as raw HTML must never carry script vectors, whether
 * they were saved through a write path that sanitizes or predate it.
 */
class StoredHtmlSanitizationTest extends TestCase
{
    use RefreshDatabase;

    private const PAYLOAD = '<img src=x onerror=alert(1)><p>Safe text</p>';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('app'));
    }

    /**
     * @param  list<string>  $permissions
     */
    protected function userWithPermissions(string $roleName, array $permissions): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::create(['name' => $roleName, 'guard_name' => 'web'])->givePermissionTo($permissions));

        return $user;
    }

    /**
     * Write a raw value straight to the table, skipping the model cast, as a
     * row saved before sanitize-on-write existed would look.
     *
     * @param  array<string, string>  $values
     */
    protected function writeRaw(string $table, int $id, array $values): void
    {
        DB::table($table)->where('id', $id)->update($values);
    }

    /**
     * An audit item on a control with a pending data request, response and
     * attachment, every rich-text field holding the raw payload.
     *
     * @return array{audit: Audit, item: AuditItem, request: DataRequest, response: DataRequestResponse}
     */
    protected function poisonedAuditItem(User $manager, User $requestee): array
    {
        $audit = Audit::factory()->create(['manager_id' => $manager->id, 'status' => WorkflowStatus::INPROGRESS]);
        $control = Control::factory()->create();
        $implementation = Implementation::factory()->create();
        $control->implementations()->attach($implementation->id);
        $item = AuditItem::factory()->forControl($control)->create(['audit_id' => $audit->id]);

        $request = DataRequest::factory()->forAuditItem($item)->create();
        $request->auditItems()->attach($item->id);

        $response = DataRequestResponse::factory()->create([
            'data_request_id' => $request->id,
            'requestee_id' => $requestee->id,
            'status' => ResponseStatus::RESPONDED,
        ]);

        FileAttachment::create([
            'data_request_response_id' => $response->id,
            'audit_id' => $audit->id,
            'file_name' => '<i>evil-file</i>.pdf',
            'file_path' => 'attachments/missing.pdf',
            'description' => '<i>evil-description</i>',
        ]);

        $this->writeRaw('controls', $control->id, [
            'title' => '<i>evil-title</i>',
            'description' => self::PAYLOAD,
            'discussion' => self::PAYLOAD,
        ]);
        $this->writeRaw('implementations', $implementation->id, ['details' => self::PAYLOAD]);
        $this->writeRaw('data_requests', $request->id, ['details' => self::PAYLOAD]);
        $this->writeRaw('data_request_responses', $response->id, ['response' => self::PAYLOAD]);

        return ['audit' => $audit, 'item' => $item, 'request' => $request, 'response' => $response];
    }

    #[Test]
    public function control_description_saved_through_the_api_is_sanitized(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Security Admin');
        $control = Control::factory()->create();

        $this->withToken($user->createToken('test')->plainTextToken)
            ->putJson("/api/controls/{$control->id}", ['description' => self::PAYLOAD])
            ->assertOk();

        $stored = (string) DB::table('controls')->where('id', $control->id)->value('description');
        $this->assertStringNotContainsString('onerror', $stored);
        $this->assertStringContainsString('<p>Safe text</p>', $stored);
    }

    /**
     * Every column edited only through a RichEditor, so it carries the
     * SanitizedHtml cast. Columns also edited as plain text are left uncast.
     *
     * @return array<string, array{0: Closure(string): Model, 1: string}>
     */
    public static function richTextColumns(): array
    {
        return [
            'control description' => [fn (string $html) => Control::factory()->create(['description' => $html]), 'description'],
            'control discussion' => [fn (string $html) => Control::factory()->create(['discussion' => $html]), 'discussion'],
            'control test' => [fn (string $html) => Control::factory()->create(['test' => $html]), 'test'],
            'program description' => [fn (string $html) => Program::factory()->create(['description' => $html]), 'description'],
            'standard description' => [fn (string $html) => Standard::factory()->create(['description' => $html]), 'description'],
            'implementation notes' => [fn (string $html) => Implementation::factory()->create(['notes' => $html]), 'notes'],
            'survey description' => [fn (string $html) => Survey::create([
                'survey_template_id' => SurveyTemplate::create([
                    'title' => 'Template',
                    'status' => SurveyTemplateStatus::ACTIVE,
                    'type' => SurveyType::QUESTIONNAIRE,
                    'created_by_id' => User::factory()->create()->id,
                ])->id,
                'created_by_id' => User::factory()->create()->id,
                'description' => $html,
            ]), 'description'],
        ];
    }

    /**
     * @param  Closure(string): Model  $create
     */
    #[Test]
    #[DataProvider('richTextColumns')]
    public function rich_text_columns_are_sanitized_on_save(Closure $create, string $column): void
    {
        $model = $create(self::PAYLOAD);

        $stored = (string) DB::table($model->getTable())->where('id', $model->getKey())->value($column);
        $this->assertStringNotContainsString('onerror', $stored);
        $this->assertStringContainsString('<p>Safe text</p>', $stored);
    }

    #[Test]
    #[RequiresPhpExtension('intl')]
    public function edit_audit_item_page_sanitizes_legacy_control_html(): void
    {
        $manager = $this->userWithPermissions('Audit Item Editor', ['List AuditItems', 'Read AuditItems', 'Update AuditItems']);
        $fixture = $this->poisonedAuditItem($manager, User::factory()->create());

        // A real page request: AuditItemPolicy reads the audit from the request
        // path, which Livewire::test() does not have. The full panel layout
        // needs ext-intl (a Filament requirement).
        $this->withoutVite()
            ->actingAs($manager)
            ->get(AuditItemResource::getUrl('edit', ['record' => $fixture['item']]))
            ->assertOk()
            ->assertSee('Safe text')
            ->assertDontSee('onerror', false);
    }

    #[Test]
    public function audit_item_relation_manager_form_sanitizes_legacy_html(): void
    {
        $fixture = $this->poisonedAuditItem(User::factory()->create(), User::factory()->create());

        // This form reads $record->control, a legacy relation with no column
        // behind it, so set it by hand and render the schema on its own.
        $item = $fixture['item']->fresh();
        $item->setRelation('control', Control::find($item->auditable_id));

        $relationManager = app(AuditItemRelationManager::class);
        $relationManager->ownerRecord = $fixture['audit'];
        $relationManager->pageClass = ViewAudit::class;

        $html = $relationManager->form(Schema::make($relationManager)->record($item))->toHtml();

        $this->assertStringContainsString('Safe text', $html);
        $this->assertStringNotContainsString('<i>evil-description</i>', $html);
        $this->assertStringContainsString('&lt;i&gt;evil-description&lt;/i&gt;', $html);
        $this->assertStringNotContainsString('onerror', $html);
    }

    #[Test]
    public function data_request_view_page_sanitizes_legacy_html(): void
    {
        $viewer = $this->userWithPermissions('Data Request Viewer', ['List DataRequests', 'Read DataRequests']);
        $fixture = $this->poisonedAuditItem(User::factory()->create(), User::factory()->create());

        Livewire::actingAs($viewer)
            ->test(ViewDataRequest::class, ['record' => $fixture['request']->getRouteKey()])
            ->assertOk()
            ->assertSee('Safe text')
            ->assertDontSee('<i>evil-title</i>', false)
            ->assertDontSee('<i>evil-file</i>', false)
            ->assertSee('&lt;i&gt;evil-file&lt;/i&gt;.pdf', false)
            ->assertDontSee('<i>evil-description</i>', false)
            ->assertSee('&lt;i&gt;evil-description&lt;/i&gt;', false)
            ->assertDontSee('onerror', false);
    }

    #[Test]
    public function data_request_response_view_page_sanitizes_legacy_html(): void
    {
        $requestee = $this->userWithPermissions('Responder Only', ['List DataRequestResponses', 'Read DataRequestResponses']);
        $fixture = $this->poisonedAuditItem(User::factory()->create(), $requestee);

        Livewire::actingAs($requestee)
            ->test(ViewDataRequestResponse::class, ['record' => $fixture['response']->getRouteKey()])
            ->assertOk()
            ->assertSee('Safe text')
            ->assertDontSee('onerror', false);
    }

    #[Test]
    public function data_request_response_edit_page_sanitizes_legacy_html(): void
    {
        $requestee = $this->userWithPermissions('Responder Only', ['List DataRequestResponses', 'Read DataRequestResponses']);
        $fixture = $this->poisonedAuditItem(User::factory()->create(), $requestee);
        $this->writeRaw('data_request_responses', $fixture['response']->id, ['status' => ResponseStatus::PENDING->value]);

        Livewire::actingAs($requestee)
            ->test(EditDataRequestResponse::class, ['record' => $fixture['response']->getRouteKey()])
            ->assertOk()
            ->assertSee('Safe text')
            ->assertDontSee('<i>evil-title</i>', false)
            ->assertDontSee('onerror', false);
    }

    #[Test]
    public function sanitized_html_columns_are_stable_across_repeated_saves(): void
    {
        $html = '<p>A &amp; B</p>';
        $control = Control::factory()->create(['description' => $html]);

        $control->update(['description' => $control->fresh()->description]);
        $control->update(['description' => $control->fresh()->description]);

        $this->assertSame($html, DB::table('controls')->where('id', $control->id)->value('description'));
    }

    /**
     * Columns that a Textarea also edits stay uncast, so plain text survives
     * repeated saves instead of being entity-encoded each time.
     *
     * @return array<string, array{0: Closure(string): Model, 1: string}>
     */
    public static function plainTextEditedColumns(): array
    {
        return [
            // EditAuditItem's "Request Evidence" action uses Textarea::make('details').
            'data request details' => [fn (string $text) => DataRequest::factory()->create(['details' => $text]), 'details'],
            // AuditItemResource::form() uses Textarea::make('auditor_notes').
            'audit item auditor notes' => [fn (string $text) => AuditItem::factory()->create(['auditor_notes' => $text]), 'auditor_notes'],
        ];
    }

    /**
     * @param  Closure(string): Model  $create
     */
    #[Test]
    #[DataProvider('plainTextEditedColumns')]
    public function plain_text_edited_columns_keep_ampersands_across_saves(Closure $create, string $column): void
    {
        $model = $create('A & B');

        $model->update([$column => $model->fresh()->{$column}]);
        $model->update([$column => $model->fresh()->{$column}]);

        $this->assertSame('A & B', DB::table($model->getTable())->where('id', $model->getKey())->value($column));
    }

    #[Test]
    public function survey_invitation_mail_sanitizes_a_legacy_description(): void
    {
        $creator = User::factory()->create();
        $template = SurveyTemplate::create([
            'title' => 'Template',
            'status' => SurveyTemplateStatus::ACTIVE,
            'type' => SurveyType::QUESTIONNAIRE,
            'created_by_id' => $creator->id,
        ]);
        $survey = Survey::create([
            'survey_template_id' => $template->id,
            'created_by_id' => $creator->id,
            'respondent_email' => 'respondent@example.com',
            'respondent_name' => 'Respondent',
        ]);
        $this->writeRaw('surveys', $survey->id, ['description' => self::PAYLOAD]);

        $body = (new SurveyInvitationMail($survey->fresh()))->render();

        $this->assertStringContainsString('<p>Safe text</p>', $body);
        $this->assertStringNotContainsString('onerror', $body);
    }
}
