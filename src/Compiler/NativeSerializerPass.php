<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Diagnostic;
use Anneal\Runtime\SerializerFields;
use Anneal\Source\Definition;
use Anneal\Source\Metadata;
use Anneal\Source\StableClass;
use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;
use ReflectionClass;
use ReflectionProperty;

final class NativeSerializerPass extends NodeVisitorAbstract
{
    public array $diagnostics = [];

    public array $plans = [];

    public function __construct(private readonly string $file, private readonly bool $scope = false) {}

    public function leaveNode(Node $node): ?Node
    {
        if (! $node instanceof Node\Stmt\Class_ || ! isset($node->namespacedName) || ! is_subclass_of($node->namespacedName->toString(), 'Spatie\\LaravelData\\Data')) {
            return null;
        }
        $class = $node->namespacedName->toString();
        try {
            $reflection = new ReflectionClass($class);
            if (! StableClass::supports($reflection) || (! $this->scope && $reflection->getMethod('transform')->getDeclaringClass()->getName() !== 'Spatie\\LaravelData\\Data')) {
                throw new \LogicException('Conditional declarations or custom transform methods retain native serialization.');
            }
            SerializerFields::assertHelpers();
            $fields = [];
            foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
                if (! $property->isStatic()) {
                    $fields[] = $property->getName();
                }
            }
            $key = substr(hash('sha256', $class), 0, 20);
            $recipe = NativeSerializerRecipe::make($fields, $key);
            if (! $this->scope) {
                $parameter = $recipe['root']['node']->params[0]->var->name;
                $wrapper = clone $recipe['root']['node'];
                $wrapper->stmts = GeneratedSyntax::method('public function transform() { if (static::class !== self::class) { return parent::transform($'.$parameter.'); } return (\\Closure::bind(\\Anneal\\Generated\\SerializerPlans::$transform_'.$key.', $this, \\Spatie\\LaravelData\\Data::class))($'.$parameter.'); }')->stmts;
                $node->stmts[] = $wrapper;
                $node->setAttribute('annealStructural', true);
            }
            $recipe['class'] = $class;
            $this->plans[$key] = $recipe;
            Metadata::useClass($reflection);
            Metadata::useClass(new ReflectionClass('Spatie\\LaravelData\\Support\\DataClass'));
            Metadata::useClass(new ReflectionClass('Spatie\\LaravelData\\Support\\DataProperty'));
            Metadata::useClass(new ReflectionClass('Illuminate\\Support\\Collection'));
            $this->diagnostics[] = new Diagnostic('serializers', 'compiled', $class,
                'Native field loop specialized; nested values, attributes, partials, depth, wrapping and live transformers use native helpers.', $this->file, $node->getStartLine());

            return $node;
        } catch (\LogicException|\ReflectionException $error) {
            $this->diagnostics[] = new Diagnostic('serializers', 'fallback', $class, $error->getMessage(), $this->file, $node->getStartLine());

            return null;
        }
    }

    public static function generate(array $plans, string $root): array
    {
        if ($plans === []) {
            return [];
        }
        ksort($plans);
        $printer = new Standard;
        $php = "<?php\nnamespace Anneal\\Generated;\nfinal class SerializerPlans {\npublic static ?bool \$definition = null;\npublic const DEFINITION = ".var_export(Definition::of(new ReflectionClass(NativeSerializerRecipe::RESOLVER), $root), true).";\n";
        $shapes = [];
        foreach (['Illuminate\\Support\\Collection', 'Spatie\\LaravelData\\Support\\DataClass', 'Spatie\\LaravelData\\Support\\DataProperty'] as $class) {
            $shapes[$class] = Definition::of(new ReflectionClass($class), $root);
        }
        $php .= 'public const SHAPES = '.var_export($shapes, true).";\n";
        foreach ($plans as $key => $_) {
            $php .= 'public static \\Closure $transform_'.$key.'; public static \\Closure $execute_'.$key.'; public static \\Closure $fields_'.$key.";\n";
        }
        $files = ['SerializerPlans.php' => $php."}\n"];
        foreach (['root' => 'transform', 'execute' => 'execute', 'fields' => 'fields'] as $part => $prefix) {
            $first = reset($plans)[$part];
            $php = "<?php\n".($first['strict'] ? "declare(strict_types=1);\n" : '').'namespace '.$first['namespace'].";\n";
            foreach ($plans as $key => $recipe) {
                if ($recipe[$part]['strict'] !== $first['strict'] || $recipe[$part]['namespace'] !== $first['namespace']) {
                    throw new \LogicException('Serializer recipes disagree on their installed source mode.');
                }
                $method = $recipe[$part]['node'];
                $params = $method->params;
                $statements = $method->stmts;
                if ($part === 'root') {
                    array_unshift($statements, new Node\Stmt\Expression(new Node\Expr\StaticCall(new Node\Name\FullyQualified('Anneal\\Runtime\\SerializerFields'), 'assertHelpers')));
                }
                $closure = new Node\Expr\Closure(['static' => false, 'params' => $params, 'stmts' => $statements, 'returnType' => $method->returnType]);
                $php .= '\\Anneal\\Generated\\SerializerPlans::$'.$prefix.'_'.$key.' = \\Closure::bind('.$printer->prettyPrintExpr($closure).', null, \\'.($part === 'root' ? 'Spatie\\LaravelData\\Data' : NativeSerializerRecipe::RESOLVER).'::class);'."\n";
            }
            $files['Serializer'.ucfirst($prefix).'.php'] = $php;
        }

        return $files;
    }
}
