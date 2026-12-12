<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Diagnostic;
use Elide\Source\Metadata;
use Elide\Source\Syntax;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;
use ReflectionClass;

/** Body-only FormRequest overlay: PHP retains native parent, interface and trait loading. */
final class FormRequestCompiler
{
    public array $diagnostics = [];

    public function compile(array $classes, string $root): array
    {
        if (! FormRequestAttributeRecipe::supported()) {
            $this->diagnostics[] = new Diagnostic('form-request-attributes', 'fallback', 'Illuminate\\Foundation\\Http\\FormRequest::nearestClassWithAttribute',
                'Unsupported attribute lookup or source execution/identity policy retains the native FormRequest implementation.');

            return ['files' => [], 'map' => []];
        }
        $prefix = FormRequestAttributeRecipe::prefix($classes, $root);
        if ($prefix === []) {
            return ['files' => [], 'map' => []];
        }
        $class = new ReflectionClass('Illuminate\\Foundation\\Http\\FormRequest');
        $file = $class->getFileName();
        $nodes = (new NodeTraverser(new CloningVisitor))->traverse(Syntax::file($file));
        $target = (new NodeFinder)->findFirst($nodes, static fn (Node $node): bool => $node instanceof Node\Stmt\Class_
            && isset($node->namespacedName) && $node->namespacedName->toString() === $class->getName());
        if (! $target instanceof Node\Stmt\Class_ || ($method = $target->getMethod('nearestClassWithAttribute')) === null || $method->stmts === null) {
            return ['files' => [], 'map' => []];
        }
        $method->stmts = [...$prefix, ...$method->stmts];
        $nodes = (new NodeTraverser(new class($file) extends NodeVisitorAbstract
        {
            public function __construct(private string $file) {}

            public function leaveNode(Node $node): ?Node
            {
                return match (true) {
                    $node instanceof Node\Scalar\MagicConst\File => new Node\Scalar\String_($this->file),
                    $node instanceof Node\Scalar\MagicConst\Dir => new Node\Scalar\String_(dirname($this->file)),
                    $node instanceof Node\Scalar\MagicConst\Line => new Node\Scalar\Int_($node->getStartLine()),
                    default => null,
                };
            }
        }))->traverse($nodes);
        Metadata::useClass($class);
        $this->diagnostics[] = new Diagnostic('form-request-attributes', 'compiled', $class->getName().'::nearestClassWithAttribute',
            'Immutable attribute locations are compiled behind live definition guards; native attribute construction and dependency loading remain unchanged.');
        $original = str_starts_with($file, $root.'/') ? ['project' => substr($file, strlen($root) + 1)] : ['external' => $file];

        return ['files' => ['framework/FormRequest.php' => (new Standard)->prettyPrintFile($nodes)."\n"],
            'map' => [$class->getName() => ['file' => 'framework/FormRequest.php', 'original' => $original]]];
    }
}
