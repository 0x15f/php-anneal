<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Diagnostic;
use Elide\Source\Metadata;
use ReflectionClass;
use ReflectionMethod;

/** Literal rule calls in the native validator frame; no data or extension snapshots. */
final class ValidatorCompiler
{
    public array $diagnostics = [];

    public function compile(string $root, bool $stockHelpers = false): array
    {
        $class = new ReflectionClass('Illuminate\\Validation\\Validator');
        $names = [];
        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (! $method->isStatic() && preg_match('/^validate[A-Z]/', $method->getName())) {
                $names[] = $method->getName();
            }
        }
        sort($names);
        $framework = new FrameworkClass($class->getName(), $root, 'framework/Validator.php', $stockHelpers);
        $method = $framework->declaration->getMethod('validateAttribute');
        if ($method === null || $method->stmts === null || $names === []) {
            $this->diagnostics[] = new Diagnostic('validators', 'fallback', 'validateAttribute', 'Installed rule-dispatch protocol is unsupported.');

            return ['files' => [], 'map' => []];
        }
        $success = ValidationSuccessRecipe::supported();
        if ($success) {
            $passes = $framework->declaration->getMethod('passes');
            array_unshift($passes->stmts, GeneratedSyntax::method('public function guard() { if ($this->__elide_builtinSuccess()) { foreach ($this->after as $after) { $after(); } return $this->messages->isEmpty(); } }')->stmts[0]);
            $framework->declaration->stmts[] = ValidationSuccessRecipe::method($root);
            if (ValidationSetupRecipe::supported()) {
                $setup = ValidationSetupRecipe::prefix($root)->stmts;
                $framework->declaration->getMethod('setRules')->stmts = [...$setup, ...$framework->declaration->getMethod('setRules')->stmts];
            }
        }
        $results = ValidationResultRecipe::supported();
        if ($results) {
            $framework->declaration->getMethod('validated')->stmts = ValidationResultRecipe::method($root)->stmts;
        }
        $this->diagnostics[] = new Diagnostic('validation-results', $results ? 'compiled' : 'fallback', 'validated',
            $results ? 'Verified plain-array extraction keeps live exclusions, native dotted writes, placeholder replacement and effectful lookup fallback.' : 'Installed result-extraction protocol is unsupported; native extraction remains live.');
        if (LiteralMethodCalls::specialize($method, 'this', $names) !== 1) {
            $this->diagnostics[] = new Diagnostic('validators', 'fallback', 'validateAttribute', 'Installed validator requires one recognized dynamic rule call with variable arguments.');

            return ['files' => [], 'map' => []];
        }
        Metadata::useClass($class);
        $this->diagnostics[] = new Diagnostic('validators', 'compiled', 'validateAttribute', count($names).' literal public rule targets preserve live data, virtual overrides, custom extensions and native argument evaluation in the validator frame.'.($success ? ' Verified native plain builtin success protocol bypasses repeated per-rule bookkeeping.' : ''));

        return $framework->generate();
    }
}
