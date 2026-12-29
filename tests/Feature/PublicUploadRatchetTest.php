<?php

namespace Tests\Feature;

use App\Services\RichTextImages;
use App\Services\StoredPath;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\RichEditor;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Finder\Finder;
use Tests\Support\FilamentActionScanner;
use Tests\TestCase;

/**
 * Filament's default disk is public, where anyone with the address can open a
 * file. Every field that takes uploads must therefore name a private disk:
 * wrap it in RichTextImages::editor() or StoredPath::privateUpload(), or call
 * disk() or storeFiles(false). An editor may also switch off attachments.
 */
class PublicUploadRatchetTest extends TestCase
{
    /**
     * Fields whose files are meant for signed-out visitors: "path: field" and
     * the reason.
     *
     * @var array<string, string>
     */
    private const PUBLIC_ON_PURPOSE = [];

    private const PRIVATE_DISKS = [
        "'private'",
        "config('filesystems.default')",
        "fn() => config('filesystems.default')",
        "setting('storage.driver', 'private')",
        "setting('storage.driver', config('filesystems.default'))",
        StoredPath::class.'::privateDisk()',
    ];

    #[Test]
    public function every_field_that_takes_uploads_stores_them_privately(): void
    {
        $public = [];
        $fields = 0;

        foreach (Finder::create()->files()->name('*.php')->in([app_path(), base_path('Modules')])->notPath(['tests', 'vendor'])->sortByName() as $file) {
            $source = $file->getContents();
            $fields += count(self::fields($source));

            // The helper that makes a field private takes any field.
            if (! in_array($file->getRealPath(), [app_path('Services/RichTextImages.php'), app_path('Services/StoredPath.php')], true)) {
                foreach (self::publicFields($source) as $field) {
                    $public[] = str_replace(base_path().'/', '', $file->getPathname()).': '.$field;
                }
            }
        }

        $this->assertGreaterThan(50, $fields, 'The scan no longer finds the upload fields.');
        $this->assertSame([], array_values(array_diff($public, array_keys(self::PUBLIC_ON_PURPOSE))), 'These fields store uploads on the public disk.');
        $this->assertSame([], array_values(array_diff(array_keys(self::PUBLIC_ON_PURPOSE), $public)), 'These entries are no longer needed.');
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function samples(): array
    {
        return [
            'plain upload' => ["FileUpload::make('x')->image()", true],
            'plain editor' => ["RichEditor::make('x')", true],
            'plain markdown editor' => ["MarkdownEditor::make('x')->required()", true],
            'public disk' => ["FileUpload::make('x')->disk('public')", true],
            'unknown disk' => ["FileUpload::make('x')->disk(\$disk)", true],
            'other buttons disabled' => ["RichEditor::make('x')->disableToolbarButtons(['bold'])", true],
            'attachFiles among the buttons' => ["RichEditor::make('x')->toolbarButtons([['bold', 'attachFiles']])", true],
            'public disk after the helper' => ["RichTextImages::editor(RichEditor::make('x'), Policy::class)->fileAttachmentsDisk('public')", true],
            'public disk inside the helper' => ["StoredPath::privateUpload(FileUpload::make('x'), 'a', \$link)->disk('public')", true],
            'inside another call' => ["other(RichEditor::make('x'))", true],
            'private disk' => ["FileUpload::make('x')->disk('private')", false],
            'configured disk' => ["FileUpload::make('x')->disk(setting('storage.driver', 'private'))->image()", false],
            'not stored' => ["FileUpload::make('x')->storeFiles(false)", false],
            'attachments disabled' => ["RichEditor::make('x')->disableToolbarButtons(['image', 'attachFiles'])", false],
            'buttons without attachments' => ["RichEditor::make('x')->toolbarButtons(['bold'])", false],
            'private editor' => ["RichTextImages::editor(RichEditor::make('x'), Policy::class)->label('X')", false],
            'private upload' => ["StoredPath::privateUpload(FileUpload::make('x')->image(), 'a', \$link)", false],
            'another component' => ["TextInput::make('x')", false],
        ];
    }

    #[Test]
    #[DataProvider('samples')]
    public function the_scan_tells_public_fields_from_private_ones(string $code, bool $isPublic): void
    {
        $source = '<?php use Filament\Forms\Components\{FileUpload, MarkdownEditor, RichEditor, TextInput}; use App\Services\{RichTextImages, StoredPath}; '.$code.';';

        $this->assertSame($isPublic, self::publicFields($source) !== []);
    }

    /**
     * @return list<string> names of the fields that would store on the public disk
     */
    private static function publicFields(string $source): array
    {
        $public = [];
        $private = self::fieldsMadePrivate($source);

        foreach (self::fields($source) as $field) {
            $calls = $field['calls'];
            $isEditor = ! is_a($field['class'], BaseFileUpload::class, true);
            $disk = $calls[$isEditor ? 'fileAttachmentsDisk' : 'disk'][0]->value ?? null;
            $buttons = $calls['toolbarButtons'][0]->value ?? null;

            $isPrivate = in_array($field['line'].$field['name'], $private, true)
                || $disk !== null && in_array(ltrim((new Standard)->prettyPrintExpr($disk), '\\'), self::PRIVATE_DISKS, true)
                || ! $isEditor && ($calls['storeFiles'][0]->value->name ?? null)?->toString() === 'false'
                || $isEditor && self::names($calls['disableToolbarButtons'][0]->value ?? null, 'attachFiles')
                || $isEditor && $buttons !== null && ! self::names($buttons, 'attachFiles');

            if (! $isPrivate) {
                $public[] = $field['name'];
            }
        }

        return [...$public, ...self::callsNamingThePublicDisk($source)];
    }

    /**
     * @return array<int, array{class: string, name: string, calls: array<string, array<mixed>>, line: int}>
     */
    private static function fields(string $source): array
    {
        return array_filter(FilamentActionScanner::chains($source), fn (array $chain): bool => is_a($chain['class'], BaseFileUpload::class, true)
            || is_a($chain['class'], RichEditor::class, true)
            || is_a($chain['class'], MarkdownEditor::class, true));
    }

    /**
     * @return list<string> line and name of each field passed to a helper that makes it private
     */
    private static function fieldsMadePrivate(string $source): array
    {
        $fields = [];

        foreach ((new NodeFinder)->findInstanceOf(self::parse($source), StaticCall::class) as $call) {
            $helper = $call->class instanceof Name && $call->name instanceof Identifier ? $call->class->toString().'::'.$call->name->toString() : '';

            if (! in_array($helper, [RichTextImages::class.'::editor', StoredPath::class.'::privateUpload'], true)) {
                continue;
            }

            for ($field = $call->args[0]->value; $field instanceof MethodCall; $field = $field->var);

            if ($field instanceof StaticCall && ($field->args[0]->value ?? null) instanceof String_) {
                $fields[] = $field->getStartLine().$field->args[0]->value->value;
            }
        }

        return $fields;
    }

    /**
     * @return list<string>
     */
    private static function callsNamingThePublicDisk(string $source): array
    {
        $calls = (new NodeFinder)->find(self::parse($source), fn ($node): bool => $node instanceof MethodCall
            && $node->name instanceof Identifier
            && in_array($node->name->toString(), ['disk', 'fileAttachmentsDisk'], true)
            && ($node->args[0]->value ?? null) instanceof String_
            && $node->args[0]->value->value === 'public');

        return array_map(fn ($call): string => $call->name->toString()."('public')", $calls);
    }

    private static function names(mixed $node, string $button): bool
    {
        return $node !== null && (new NodeFinder)->findFirst([$node], fn ($child): bool => $child instanceof String_ && $child->value === $button) !== null;
    }

    /**
     * @return array<Node>
     */
    private static function parse(string $source): array
    {
        return (new NodeTraverser(new NameResolver))->traverse((new ParserFactory)->createForHostVersion()->parse($source) ?? []);
    }
}
