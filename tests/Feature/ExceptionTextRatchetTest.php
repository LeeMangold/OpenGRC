<?php

namespace Tests\Feature;

use App\Exceptions\AuditReportException;
use App\Exceptions\ChecklistApprovalRefusedException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;
use Throwable;

/**
 * The text of an exception can hold the answer of a mail server, a query with its values or a file
 * path. It belongs in the log: call report() and tell the user in a plain sentence what happened and
 * what to do next (MailFailure does both for an email). Only exceptions whose text this application
 * writes for its users may be shown.
 */
class ExceptionTextRatchetTest extends TestCase
{
    /**
     * Exceptions with a text for users.
     */
    private const WRITTEN_FOR_USERS = [
        AuditReportException::class,
        AuthorizationException::class,
        ChecklistApprovalRefusedException::class,
        ValidationException::class,
    ];

    /**
     * Places that may pass on the text of any exception: "path: call" and the reason.
     *
     * @var array<string, string>
     */
    private const ON_PURPOSE = [
        'app/Exceptions/Handler.php: json' => 'Only the text of HTTP exceptions, or of any while debugging (ExceptionTextTest).',
        'app/Filament/Admin/Pages/Settings/Schemas/MailSchema.php: body' => 'A connection test: the administrator needs the reason.',
        'app/Filament/Admin/Pages/Settings/StorageSettings.php: body' => 'A connection test: the administrator needs the reason.',
        'app/Filament/Pages/Import.php: addError' => 'Fixed on another branch.',
        'app/Filament/Pages/Import.php: title' => 'Fixed on another branch.',
        'app/Http/Controllers/BundleController.php: return' => 'Only the console command that generates bundles reads it.',
        'Modules/DataManager/app/Filament/Admin/Pages/Export.php: body' => 'Fixed on another branch.',
        'Modules/DataManager/app/Filament/Admin/Pages/Import.php: addError' => 'Fixed on another branch.',
        'Modules/DataManager/app/Filament/Admin/Pages/Import.php: body' => 'Fixed on another branch.',
        'Modules/DataManager/app/Filament/Admin/Pages/Import.php: property' => 'Fixed on another branch.',
        'Modules/DataManager/app/Services/ImportService.php: addError' => 'Fixed on another branch.',
    ];

    /**
     * Calls whose arguments reach a page, an answer or a stored field. Calls that write the log are not among them.
     */
    private const SHOWS = [
        'abort', 'addError', 'body', 'content', 'create', 'description', 'fail', 'fill', 'forceFill', 'helperText', 'json',
        'make', 'response', 'text', 'title', 'update', 'with', 'withErrors', 'withMessages',
    ];

    #[Test]
    public function no_page_or_answer_shows_the_text_of_an_unexpected_exception(): void
    {
        $shown = [];
        $catches = 0;

        // The console is for administrators.
        foreach (Finder::create()->files()->name('*.php')->in([app_path(), base_path('Modules')])->notPath(['tests', 'vendor', 'Console'])->sortByName() as $file) {
            $source = $file->getContents();
            $catches += preg_match_all('/\bcatch \(/', $source);

            foreach (self::placesShowingExceptions($source) as $call) {
                $shown[] = str_replace(base_path().'/', '', $file->getPathname()).': '.$call;
            }
        }

        $this->assertGreaterThan(60, $catches, 'The scan no longer finds the code that catches exceptions.');
        $this->assertSame([], array_values(array_diff($shown, array_keys(self::ON_PURPOSE))), 'These places show the text of an exception.');
        $this->assertSame([], array_values(array_diff(array_keys(self::ON_PURPOSE), $shown)), 'These entries are no longer needed.');
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function samples(): array
    {
        $catch = fn (string $body, string $type = 'Exception'): string => "try { a(); } catch ({$type} \$e) { {$body} }";

        return [
            'notification body' => [$catch('Notification::make()->body($e->getMessage())->send();'), true],
            'inside a translation' => [$catch("Notification::make()->title(__('Failed: :error', ['error' => \$e->getMessage()]));"), true],
            'form error' => [$catch("\$this->addError('file', 'Invalid: '.\$e->getMessage());"), true],
            'JSON answer' => [$catch("return response()->json(['error' => \$e->getMessage()]);"), true],
            'trace' => [$catch("return response()->json(['trace' => \$e->getTraceAsString()]);"), true],
            'the exception as text' => [$catch("Notification::make()->body('Failed: '.\$e);"), true],
            'interpolated' => [$catch('Notification::make()->body("Failed: {$e->getMessage()}");'), true],
            'through a variable' => [$catch("\$text = 'Failed: '; \$text .= \$e->getMessage(); \$body = nl2br(\$text); Notification::make()->body(\$body);"), true],
            'through an array' => [$catch("\$errors[] = \$e->getMessage(); Notification::make()->body(implode(' ', \$errors));"), true],
            'property' => [$catch('$this->error = $e->getMessage();'), true],
            'returned' => [$catch("return ['error' => \$e->getMessage()];"), true],
            'stored' => [$catch("\$record->update(['error' => \$e->getMessage()]);"), true],
            'object for the page' => [$catch('return new HtmlString($e->getMessage());'), true],
            'an exception for users made of it' => [$catch('throw new \Illuminate\Auth\Access\AuthorizationException($e->getMessage());'), true],
            'inside a closure' => [$catch('return tap($n, function ($n) use ($e) { $n->body($e->getMessage()); });'), true],
            'parameter' => ['class A { function failed(Throwable $e) { Notification::make()->body($e->getMessage()); } }', true],
            'one of two types is unexpected' => [$catch('Notification::make()->body($e->getMessage());', '\Illuminate\Validation\ValidationException|RuntimeException'), true],
            'written for users' => [$catch('Notification::make()->body($e->getMessage());', '\Illuminate\Validation\ValidationException|\Illuminate\Auth\Access\AuthorizationException'), false],
            'logged' => [$catch("Log::error('Failed: '.\$e->getMessage(), ['error' => \$e->getMessage()]); Notification::make()->body('It failed.');"), false],
            'reported' => [$catch('Notification::make()->body(MailFailure::report($e));'), false],
            'as the cause' => [$catch('throw new \App\Exceptions\AuditReportException($e);'), false],
            'logged in a closure' => [$catch('return tap($n, function () use ($e) { Log::error($e->getMessage()); });'), false],
            'thrown again' => [$catch("throw new RuntimeException('Failed: '.\$e->getMessage(), previous: \$e);"), false],
            'variable of another method' => ['class A { function a() { try { b(); } catch (Exception $e) { $m = $e->getMessage(); Log::error($m); } } function b() { $m = "x"; Notification::make()->body($m); } }', false],
        ];
    }

    #[Test]
    #[DataProvider('samples')]
    public function the_scan_tells_shown_exceptions_from_logged_ones(string $code, bool $isShown): void
    {
        $this->assertSame($isShown, self::placesShowingExceptions('<?php '.$code) !== []);
    }

    /**
     * @return list<string> the calls that get the text of an exception
     */
    private static function placesShowingExceptions(string $source): array
    {
        $statements = (new NodeTraverser(new NameResolver, new ParentConnectingVisitor))
            ->traverse((new ParserFactory)->createForHostVersion()->parse($source) ?? []);
        $finder = new NodeFinder;
        $places = [];

        // Variables are followed within a method, closures included.
        foreach ([...$finder->findInstanceOf($statements, Stmt\ClassMethod::class), ...($finder->findFirstInstanceOf($statements, Stmt\ClassLike::class) ? [] : [$statements])] as $scope) {
            $nodes = $scope instanceof Node ? [$scope] : $scope;
            $holding = [];

            do {
                $known = count($holding);

                foreach ($finder->find($nodes, fn (Node $node): bool => $node instanceof Expr\Assign || $node instanceof Expr\AssignOp) as $assignment) {
                    $target = $assignment->var;

                    while ($target instanceof Expr\ArrayDimFetch) {
                        $target = $target->var;
                    }

                    if ($target instanceof Expr\Variable && is_string($target->name) && self::holdsText($assignment->expr, $holding)) {
                        $holding[$target->name] = true;
                    }
                }
            } while (count($holding) > $known);

            $shows = fn (Node $node): bool => array_filter(self::shown($node)[1] ?? [], fn (Node $value): bool => self::holdsText($value, $holding)) !== [];

            foreach ($finder->find($nodes, $shows) as $node) {
                // An answer that is returned is listed by the call that makes it.
                if (! $node instanceof Stmt\Return_ || $finder->findFirst([$node->expr], $shows) === null) {
                    $places[] = self::shown($node)[0];
                }
            }
        }

        return array_values(array_unique($places));
    }

    /**
     * @return array{string, array<Node>}|null what a node shows, and the name to list it by
     */
    private static function shown(Node $node): ?array
    {
        if ($node instanceof Expr\New_) {
            $class = $node->class instanceof Node\Name ? $node->class->toString() : '';

            return is_a($class, Throwable::class, true) && ! in_array($class, self::WRITTEN_FOR_USERS, true)
                ? null
                : ['new '.class_basename($class), $node->args];
        }

        if ($node instanceof Stmt\Return_ && $node->expr !== null) {
            return ['return', [$node->expr]];
        }

        if ($node instanceof Expr\Assign || $node instanceof Expr\AssignOp) {
            for ($target = $node->var; $target instanceof Expr\ArrayDimFetch; $target = $target->var);

            return $target instanceof Expr\PropertyFetch || $target instanceof Expr\StaticPropertyFetch ? ['property', [$node->expr]] : null;
        }

        if ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall || $node instanceof Expr\StaticCall || $node instanceof Expr\FuncCall) {
            $name = $node->name instanceof Expr\Variable ? $node->name->name : $node->name;
            $name = $name instanceof Node\Identifier || $name instanceof Node\Name ? $name->toString() : $name;

            return is_string($name) && in_array($name, self::SHOWS, true) ? [$name, $node->args] : null;
        }

        return null;
    }

    /**
     * @param  array<string, true>  $holding  variables that hold the text of an exception
     */
    private static function holdsText(Node $value, array $holding): bool
    {
        return (new NodeFinder)->findFirst([$value], function (Node $node) use ($holding, $value): bool {
            // What a closure returns or shows is found there.
            for ($around = $node; $around !== $value; $around = $around->getAttribute('parent')) {
                if ($around instanceof Expr\Closure) {
                    return false;
                }
            }

            if ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) {
                return $node->name instanceof Node\Identifier
                    && in_array($node->name->toString(), ['getMessage', 'getTraceAsString', '__toString'], true)
                    && ! self::isWrittenForUsers($node->var);
            }

            if (! $node instanceof Expr\Variable || ! is_string($node->name)) {
                return false;
            }

            $parent = $node->getAttribute('parent');
            // An exception made of another one takes it as its cause, not as text.
            $isText = $node === $value || $parent === $value && $parent instanceof Node\Arg && ! $parent->getAttribute('parent') instanceof Expr\New_
                || $parent instanceof Expr\Cast\String_ || $parent instanceof Expr\BinaryOp\Concat || $parent instanceof Node\Scalar\InterpolatedString;

            return isset($holding[$node->name])
                || $isText && self::isCaught($node) && ! self::isWrittenForUsers($node);
        }) !== null;
    }

    private static function isCaught(Expr\Variable $variable): bool
    {
        return array_filter(self::types($variable), fn (string $type): bool => is_a($type, Throwable::class, true)) !== [];
    }

    private static function isWrittenForUsers(Expr $exception): bool
    {
        $types = $exception instanceof Expr\Variable ? self::types($exception) : [];

        return $types !== [] && array_diff($types, self::WRITTEN_FOR_USERS) === [];
    }

    /**
     * @return list<string> the classes that the nearest catch, parameter or class gives a variable
     */
    private static function types(Expr\Variable $variable): array
    {
        for ($node = $variable->getAttribute('parent'); $node instanceof Node; $node = $node->getAttribute('parent')) {
            $declared = match (true) {
                $node instanceof Stmt\Catch_ && $node->var?->name === $variable->name => $node->types,
                $node instanceof Node\FunctionLike => array_values(array_filter(array_map(
                    fn (Node\Param $param): ?Node => $param->var instanceof Expr\Variable && $param->var->name === $variable->name ? $param->type : null,
                    $node->getParams(),
                ))),
                $node instanceof Stmt\Class_ && $variable->name === 'this' => [$node->namespacedName],
                default => [],
            };

            if ($declared !== []) {
                return array_values(array_map(fn (Node\Name $name): string => $name->toString(), (new NodeFinder)->findInstanceOf($declared, Node\Name::class)));
            }
        }

        return [];
    }
}
