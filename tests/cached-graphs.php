<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Compiler\Compiler;
use Anneal\Configuration;
use Anneal\Support\Filesystem;
use Illuminate\Container\Container;

interface CachedPort {}
class CachedOpaque implements CachedPort
{
    public function __construct()
    {
        $GLOBALS['serviceConstructions'] = ($GLOBALS['serviceConstructions'] ?? 0) + 1;
    }
}
class CachedRich
{
    public function __construct(public string $value)
    {
        $GLOBALS['serviceConstructions'] = ($GLOBALS['serviceConstructions'] ?? 0) + 1;
    }
}
class CachedRoot
{
    public function __construct(public CachedPort $port, public CachedRich $rich) {}
}

class CachedLeaf {}
class CachedTwig
{
    public function __construct(public CachedLeaf $leaf) {}
}
class CachedOptionsBase
{
    protected array $baseOptions = ['base' => true];

    public function baseOptions(): array
    {
        return $this->baseOptions;
    }
}
class CachedMixedRoot extends CachedOptionsBase
{
    public function __construct(public CachedPort $port, public CachedTwig $twig, public bool $enabled = true, public array $options = ['nested' => [1, false, null]], public ?string $label = null, public $mode = 'synthetic-unreported-option') {}
}

class CachedInheritedRoot extends CachedMixedRoot {}

class CachedEmptyParent {}
class CachedParentRoot extends CachedEmptyParent
{
    public function __construct(public parent $base, public CachedTwig $twig) {}
}

class CachedInheritedParentRoot extends CachedParentRoot {}

$root = sys_get_temp_dir().'/anneal-cached-graphs-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    mkdir($root.'/app');
    $c = new Container;
    $secret = 'synthetic-uncaptured-factory-value';
    $c->bind(CachedPort::class, static function () use ($secret) {
        throw new RuntimeException($secret);
    });
    $configuration = new Configuration($root, classes: [CachedRoot::class, CachedMixedRoot::class, CachedInheritedRoot::class, CachedParentRoot::class, CachedInheritedParentRoot::class], passes: ['container', 'graphs'], intrinsics: ['framework.stock-helpers', 'graphs.stages', 'graphs.pure', 'graphs.instances']);
    $manifest = (new Compiler)->run($configuration, application: $c);
    if (isset($GLOBALS['serviceConstructions']) || str_contains(json_encode($manifest, JSON_THROW_ON_ERROR), $secret) || str_contains(json_encode($manifest, JSON_THROW_ON_ERROR), 'synthetic-unreported-option')) {
        throw new RuntimeException('Planning executed services or captured factory data.');
    }
    if (($manifest['pure_graphs'][CachedMixedRoot::class]['mixed_transient_dependencies'] ?? null) !== [CachedTwig::class]) {
        throw new RuntimeException('Planning omitted the eligible mixed transient branch.');
    }
    require $root.'/.anneal/autoload.php';
    $rows = [];
    foreach ([Container::class, Anneal\Generated\Container::class] as $type) {
        $c = new $type;
        $port = new CachedOpaque;
        $rich = new CachedRich('live');
        $c->instance(CachedPort::class, $port);
        $c->instance(CachedRich::class, $rich);
        $name = '__annealCached_'.substr(hash('sha256', CachedRoot::class), 0, 20);
        if ($type !== Container::class && ! (new ReflectionMethod($c, $name))->invoke($c) instanceof CachedRoot) {
            throw new RuntimeException('Cached dependency path did not activate.');
        }
        $before = $GLOBALS['serviceConstructions'];
        $first = $c->make(CachedRoot::class);
        $second = $c->make(CachedRoot::class);
        $state = [];
        foreach (['resolved', 'with', 'buildStack'] as $property) {
            $state[$property] = (new ReflectionProperty(Container::class, $property))->getValue($c);
        }
        $rows[] = [$first !== $second, $first->port === $port, $first->rich === $rich, $GLOBALS['serviceConstructions'] === $before, $state];
        foreach (['with' => [[], []], 'buildStack' => ['outer-a', 'outer-b']] as $property => $value) {
            end($value);
            (new ReflectionProperty(Container::class, $property))->setValue($c, $value);
        }
        $c->build(CachedRoot::class);
        $pointers = [];
        foreach (['with', 'buildStack'] as $property) {
            $value = (new ReflectionProperty(Container::class, $property))->getValue($c);
            $pointers[$property] = key($value);
        }
        $rows[] = $pointers;
    }
    if ($rows[0] !== $rows[2] || $rows[1] !== $rows[3] || $rows[1] !== ['with' => 1, 'buildStack' => 0]) {
        throw new RuntimeException('Cached construction differs from native state: '.json_encode($rows));
    }
    foreach (['replacement', 'missing', 'before', 'unrelated-before', 'after', 'context', 'alias'] as $scenario) {
        $observations = [];
        foreach ([Container::class, Anneal\Generated\Container::class] as $type) {
            $c = new $type;
            $port = new CachedOpaque;
            $rich = new CachedRich('initial');
            $c->instance(CachedPort::class, $port);
            $c->instance(CachedRich::class, $rich);
            $calls = 0;
            if ($scenario === 'replacement') {
                $rich = new CachedRich('replacement');
                $c->instance(CachedRich::class, $rich);
            } elseif ($scenario === 'missing') {
                $c->forgetInstance(CachedRich::class);
                $c->bind(CachedRich::class, function () use (&$calls) {
                    $calls++;

                    return new CachedRich('factory');
                });
            } elseif ($scenario === 'before') {
                $c->beforeResolving(CachedPort::class, function () use (&$calls) {
                    $calls++;
                });
            } elseif ($scenario === 'unrelated-before') {
                $c->beforeResolving(stdClass::class, function () use (&$calls) {
                    $calls++;
                });
            } elseif ($scenario === 'after') {
                $c->afterResolving(CachedRich::class, function () use (&$calls) {
                    $calls++;
                });
            } elseif ($scenario === 'alias') {
                $c->instance('other-service', new CachedRich('alias'));
                $c->alias('other-service', CachedRich::class);
            } elseif ($scenario === 'context') {
                $c->when(CachedRoot::class)->needs(CachedRich::class)->give(fn () => new CachedRich('context'));
            }
            if ($type !== Container::class) {
                $eligible = (new ReflectionMethod($c, $name))->invoke($c) instanceof CachedRoot;
                if ($eligible !== in_array($scenario, ['replacement', 'unrelated-before', 'after'], true)) {
                    throw new RuntimeException('Unexpected cached eligibility: '.$scenario);
                }
            }
            $result = $c->make(CachedRoot::class);
            $observations[] = [$result->port === $port, $result->rich === $rich, $result->rich->value, $calls];
        }
        if ($observations[0] !== $observations[1]) {
            throw new RuntimeException('Cached fallback differs: '.$scenario.' '.json_encode($observations));
        }
    }
    $errors = [];
    foreach ([Container::class, Anneal\Generated\Container::class] as $type) {
        $c = new $type;
        $c->instance(CachedPort::class, new CachedOpaque);
        $c->instance(CachedRich::class, new stdClass);
        if ($type !== Container::class && (new ReflectionMethod($c, $name))->invoke($c) !== null) {
            throw new RuntimeException('Incompatible cached service bypassed native type checking.');
        }
        try {
            $c->make(CachedRoot::class);
            throw new RuntimeException('Incompatible cached service did not fail.');
        } catch (TypeError $error) {
            $errors[] = [explode(', called in ', $error->getMessage(), 2)[0], (new ReflectionProperty(Container::class, 'buildStack'))->getValue($c)];
        }
    }
    if ($errors[0] !== $errors[1]) {
        throw new RuntimeException('Incompatible cache error or stack cleanup differs from native: '.json_encode($errors));
    }
    foreach ([CachedMixedRoot::class, CachedInheritedRoot::class] as $mixedRoot) {
        foreach (['warm', 'cold', 'callback', 'replacement', 'all-cached', 'primitive-context'] as $scenario) {
            $states = [];
            foreach ([Container::class, Anneal\Generated\Container::class] as $type) {
                $c = new $type;
                $port = new CachedOpaque;
                $c->instance(CachedPort::class, $port);
                if (! in_array($scenario, ['cold', 'all-cached'], true)) {
                    $c->make(CachedTwig::class);
                }
                if ($scenario === 'all-cached') {
                    $c->instance(CachedTwig::class, new CachedTwig(new CachedLeaf));
                }
                $calls = 0;
                if ($scenario === 'callback') {
                    $c->afterResolving(CachedTwig::class, function () use (&$calls) {
                        $calls++;
                    });
                }
                if ($scenario === 'primitive-context') {
                    $c->when($mixedRoot)->needs('$enabled')->give(false);
                }
                if ($scenario === 'replacement') {
                    $port = new CachedOpaque;
                    $c->instance(CachedPort::class, $port);
                }
                $with = [[], []];
                end($with);
                (new ReflectionProperty(Container::class, 'with'))->setValue($c, $with);
                $name = '__annealMixed_'.substr(hash('sha256', $mixedRoot), 0, 20);
                if ($type !== Container::class) {
                    $before = [];
                    foreach (['resolved', 'with', 'buildStack'] as $property) {
                        $before[$property] = (new ReflectionProperty(Container::class, $property))->getValue($c);
                    }
                    $probe = (new ReflectionMethod($c, $name))->invoke($c);
                    $eligible = $probe instanceof CachedMixedRoot;
                    if ($eligible !== in_array($scenario, ['warm', 'replacement', 'all-cached'], true)) {
                        throw new RuntimeException('Unexpected mixed eligibility: '.$scenario);
                    }
                    if (! $eligible) {
                        foreach ($before as $property => $value) {
                            if ((new ReflectionProperty(Container::class, $property))->getValue($c) !== $value) {
                                throw new RuntimeException('Mixed guard mutated state before falling back.');
                            }
                        }
                    }
                }
                $first = $c->make($mixedRoot);
                $second = $c->make($mixedRoot);
                if ($first->baseOptions() !== ['base' => true]) {
                    throw new RuntimeException('Inherited property defaults changed.');
                }
                if ($first->enabled !== ($scenario !== 'primitive-context') || $first->options !== ['nested' => [1, false, null]] || $first->label !== null || $first->mode !== 'synthetic-unreported-option') {
                    throw new RuntimeException('Omitted constructor defaults changed values.');
                }
                $first->options['nested'][] = 'local';
                if ($second->options !== ['nested' => [1, false, null]]) {
                    throw new RuntimeException('Omitted array defaults lost copy-on-write isolation.');
                }
                $state = [];
                foreach (['resolved', 'with', 'buildStack'] as $property) {
                    $value = (new ReflectionProperty(Container::class, $property))->getValue($c);
                    $state[$property] = [$value, key($value)];
                }
                $states[] = [$first->port === $port, $first->twig !== $second->twig, $first->twig->leaf !== $second->twig->leaf, $calls, $state];
            }
            if ($states[0] !== $states[1]) {
                throw new RuntimeException('Mixed construction differs from native: '.$scenario.' '.json_encode($states));
            }
        }
    }
    foreach ([new class extends Container
    {
        protected function resolvePrimitive(ReflectionParameter $parameter)
        {
            return $parameter->getName() === 'enabled' ? false : parent::resolvePrimitive($parameter);
        }
    }, new class extends Anneal\Generated\Container
    {
        protected function resolvePrimitive(ReflectionParameter $parameter)
        {
            return $parameter->getName() === 'enabled' ? false : parent::resolvePrimitive($parameter);
        }
    }] as $custom) {
        $custom->instance(CachedPort::class, new CachedOpaque);
        $custom->make(CachedTwig::class);
        if ($custom->make(CachedInheritedRoot::class)->enabled !== false) {
            throw new RuntimeException('Omitted default bypassed a custom primitive resolver.');
        }
    }
    foreach ([CachedParentRoot::class, CachedInheritedParentRoot::class] as $parentRoot) {
        foreach ([Container::class, Anneal\Generated\Container::class] as $type) {
            $c = new $type;
            $base = new CachedEmptyParent;
            $c->instance(CachedEmptyParent::class, $base);
            $c->make(CachedTwig::class);
            if ($type !== Container::class) {
                $method = '__annealMixed_'.substr(hash('sha256', $parentRoot), 0, 20);
                if (! (new ReflectionMethod($c, $method))->invoke($c) instanceof $parentRoot) {
                    throw new RuntimeException('Declaring-scope parent dependency did not activate.');
                }
            }
            $first = $c->make($parentRoot);
            $second = $c->make($parentRoot);
            if ($first->base !== $base || $first->twig === $second->twig) {
                throw new RuntimeException('Declaring-scope parent dependency changed cache or transient identity.');
            }
        }
    }
    echo "PASS cached/mixed opaque dependencies, callbacks, fallback, identity, construction counts, resolution state and ambient pointers\n";
} finally {
    Filesystem::remove($root);
}
