<?php

namespace Tests\Support;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Symfony\Component\Finder\Finder;

/**
 * Reads every `SomeAction::make(...)->...` chain out of PHP source, without running it.
 */
class FilamentActionScanner
{
    /**
     * @return array<string, string> source by path relative to app/Filament
     */
    public static function sources(): array
    {
        $sources = [];

        foreach (Finder::create()->files()->name('*.php')->in(app_path('Filament'))->sortByName() as $file) {
            $sources[$file->getRelativePathname()] = $file->getContents();
        }

        return $sources;
    }

    /**
     * @return array<int, array{class: string, name: string, calls: array<string, array<Node\Arg|Node\VariadicPlaceholder>>, line: int}>
     */
    public static function chains(string $source): array
    {
        $statements = (new NodeTraverser(new NameResolver))->traverse(
            (new ParserFactory)->createForHostVersion()->parse($source) ?? []
        );
        $finder = new NodeFinder;
        $chains = [];

        /** @var array<MethodCall> $methodCalls */
        $methodCalls = $finder->findInstanceOf($statements, MethodCall::class);
        // Calls are found outside in, so the first one to reach a make() is the end of its chain.
        foreach ($methodCalls as $call) {
            $calls = [];

            for ($node = $call; $node instanceof MethodCall; $node = $node->var) {
                if ($node->name instanceof Node\Identifier) {
                    $calls[$node->name->toString()] = $node->args;
                }
            }

            if (self::isMake($node) && ! isset($chains[spl_object_id($node)])) {
                $chains[spl_object_id($node)] = self::describe($node, $calls);
            }
        }

        foreach ($finder->find($statements, self::isMake(...)) as $node) {
            $chains[spl_object_id($node)] ??= self::describe($node, []);
        }

        return array_values($chains);
    }

    private static function isMake(Node $node): bool
    {
        return $node instanceof StaticCall
            && $node->class instanceof Node\Name
            && $node->name instanceof Node\Identifier
            && $node->name->toString() === 'make';
    }

    /**
     * @param  array<string, array<Node\Arg|Node\VariadicPlaceholder>>  $calls
     * @return array{class: string, name: string, calls: array<string, array<Node\Arg|Node\VariadicPlaceholder>>, line: int}
     */
    private static function describe(StaticCall $make, array $calls): array
    {
        $name = $make->args[0]->value ?? null;

        return [
            'class' => $make->class->toString(),
            'name' => $name instanceof Node\Scalar\String_ ? $name->value : '',
            'calls' => $calls,
            'line' => $make->getStartLine(),
        ];
    }
}
