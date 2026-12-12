<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Diagnostic;
use Elide\Source\Definition;
use Elide\Source\Metadata;
use PhpParser\PrettyPrinter\Standard;
use ReflectionClass;

/** Avoid Collection pipelines for ordinary, unconditional string rules. */
final class ValidationRuleParserCompiler
{
    public array $diagnostics = [];

    public function compile(string $root, bool $stockHelpers = false): array
    {
        if (! $stockHelpers || ! ValidationSetupRecipe::collectionSupported()) {
            return ['files' => [], 'map' => []];
        }
        $class = new ReflectionClass('Illuminate\\Validation\\ValidationRuleParser');
        $framework = new FrameworkClass($class->getName(), $root, 'framework/ValidationRuleParser.php', true);
        $method = $framework->declaration->getMethod('filterConditionalRules');
        if ($method === null || $method->stmts === null || count($method->params) !== 2 || ! $method->isStatic()) {
            return ['files' => [], 'map' => []];
        }
        $expectedMethod = GeneratedSyntax::method(<<<'SOURCE'
public static function filterConditionalRules($rules, array $data = [])
{
    return (new \Illuminate\Support\Collection($rules))->mapWithKeys(function ($attributeRules, $attribute) use ($data) {
        if (! is_array($attributeRules) && ! $attributeRules instanceof \Illuminate\Validation\ConditionalRules) {
            return [$attribute => $attributeRules];
        }
        if ($attributeRules instanceof \Illuminate\Validation\ConditionalRules) {
            return [$attribute => $attributeRules->passes($data)
                ? array_filter($attributeRules->rules($data))
                : array_filter($attributeRules->defaultRules($data)), ];
        }
        return [$attribute => (new \Illuminate\Support\Collection($attributeRules))->map(function ($rule) use ($data) {
            if (! $rule instanceof \Illuminate\Validation\ConditionalRules) {
                return [$rule];
            }
            return $rule->passes($data) ? $rule->rules($data) : $rule->defaultRules($data);
        })->filter()->flatten(1)->values()->all()];
    })->all();
}
SOURCE);
        $printer = new Standard;
        if ($printer->prettyPrint($method->stmts) !== $printer->prettyPrint($expectedMethod->stmts)) {
            $this->diagnostics[] = new Diagnostic('validation-parser', 'fallback', 'filterConditionalRules',
                'Installed conditional filtering policy differs from the recognized native algorithm.');

            return ['files' => [], 'map' => []];
        }
        $collection = new ReflectionClass('Illuminate\\Support\\Collection');
        $arr = new ReflectionClass('Illuminate\\Support\\Arr');
        Metadata::useClass($class);
        Metadata::useClass($collection);
        Metadata::useClass($arr);
        $expected = var_export(Definition::of($collection, $root) + Definition::of($arr, $root), true);
        $prefix = GeneratedSyntax::method('public static function filterConditionalRules($rules, array $data = []) {
            static $elideCollection;
            if (static::class === self::class && is_array($rules)
                && ($elideCollection ??= (\\Elide\\Runtime\\DefinitionPlan::accepts(\\Illuminate\\Support\\Collection::class, '.$expected.')
                    && \\Elide\\Runtime\\DefinitionPlan::accepts(\\Illuminate\\Support\\Arr::class, '.$expected.')))) {
                $elideSimple = true;
                $elideRules = [];
                foreach ($rules as $elideAttribute => $elideRule) {
                    if (is_string($elideRule)) {
                        $elideRules[$elideAttribute] = $elideRule;
                        continue;
                    }
                    if (! is_array($elideRule)) { $elideSimple = false; break; }
                    foreach ($elideRule as $elideValue) {
                        if (! is_string($elideValue)) { $elideSimple = false; break 2; }
                    }
                    $elideRules[$elideAttribute] = array_values($elideRule);
                }
                if ($elideSimple) { return $elideRules; }
            }
        }');
        $method->stmts = [...$prefix->stmts, ...$method->stmts];
        $this->diagnostics[] = new Diagnostic('validation-parser', 'compiled', 'filterConditionalRules',
            'Unconditional string rule sets bypass Collection allocation; conditional, nested and object rules retain native filtering.');

        return $framework->generate();
    }
}
