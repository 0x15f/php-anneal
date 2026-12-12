<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Diagnostic;
use Anneal\Source\Definition;
use Anneal\Source\Metadata;
use PhpParser\PrettyPrinter\Standard;
use ReflectionClass;

/** Avoid Collection pipelines for ordinary, unconditional string rules. */
final class ValidationRuleParserCompiler
{
    public array $diagnostics = [];

    public function compile(string $root, bool $stockHelpers = false): array
    {
        if (! $stockHelpers) {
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
        Metadata::useClass($class);
        Metadata::useClass($collection);
        $expected = var_export(Definition::of($collection, $root), true);
        $prefix = GeneratedSyntax::method('public static function filterConditionalRules($rules, array $data = []) {
            static $annealCollection;
            if (static::class === self::class && is_array($rules)
                && ($annealCollection ??= \\Anneal\\Runtime\\DefinitionPlan::accepts(\\Illuminate\\Support\\Collection::class, '.$expected.'))) {
                $annealSimple = true;
                $annealRules = [];
                foreach ($rules as $annealAttribute => $annealRule) {
                    if (is_string($annealRule)) {
                        $annealRules[$annealAttribute] = $annealRule;
                        continue;
                    }
                    if (! is_array($annealRule)) { $annealSimple = false; break; }
                    foreach ($annealRule as $annealValue) {
                        if (! is_string($annealValue)) { $annealSimple = false; break 2; }
                    }
                    $annealRules[$annealAttribute] = array_values($annealRule);
                }
                if ($annealSimple) { return $annealRules; }
            }
        }');
        $method->stmts = [...$prefix->stmts, ...$method->stmts];
        $this->diagnostics[] = new Diagnostic('validation-parser', 'compiled', 'filterConditionalRules',
            'Unconditional string rule sets bypass Collection allocation; conditional, nested and object rules retain native filtering.');

        return $framework->generate();
    }
}
