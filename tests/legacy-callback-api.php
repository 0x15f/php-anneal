<?php

declare(strict_types=1);

// Synthetic SDK with the pre-attribute Container API, in an isolated process.

namespace Illuminate\Container {
    class Container {}
}

namespace Illuminate\Routing {
    class ControllerDispatcher
    {
        protected function resolveClassMethodDependencies(array $parameters, $instance, $method)
        {
            return ['native', $parameters];
        }

        public function resolveMethodDependencies() {}

        protected function transformDependency() {}

        protected function alreadyInParameters() {}

        protected function spliceIntoParameters() {}
    }
}

namespace {
    use Elide\Compiler\CallbackPolicy;
    use Elide\Compiler\ControllerCompiler;
    use Elide\Generated\ControllerDispatcher;
    use Elide\Runtime\RouteParameters;

    require dirname(__DIR__).'/vendor/autoload.php';

    class LegacyCallbackController
    {
        public function index(string $name = 'native') {}
    }

    if (CallbackPolicy::forContainer([]) !== []) {
        throw new RuntimeException('Missing callback API must decline container/method plans.');
    }
    $compiler = new ControllerCompiler;
    $source = $compiler->compile([LegacyCallbackController::class], dirname(__DIR__));
    if (str_contains($source, 'case ') || ! array_filter($compiler->diagnostics, static fn ($entry) => $entry->status === 'fallback')) {
        throw new RuntimeException('Missing callback API must decline controller plans.');
    }
    eval(substr($source, 5));
    $dispatcher = new class extends ControllerDispatcher
    {
        public function parameters(array $parameters)
        {
            return $this->resolveClassMethodDependencies($parameters, new LegacyCallbackController, 'index');
        }
    };
    if ($dispatcher->parameters(['value']) !== ['native', ['value']]) {
        throw new RuntimeException('Legacy dispatcher did not retain native parameter resolution.');
    }
    if (RouteParameters::stock($dispatcher, [])) {
        throw new RuntimeException('Missing callback API passed the runtime route guard.');
    }
    echo "PASS: missing legacy callback API declines plans and keeps native route dependency resolution.\n";
}
