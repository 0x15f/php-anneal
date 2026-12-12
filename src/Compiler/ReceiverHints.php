<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Source\Metadata;
use Elide\Source\StableClass;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;

/** Optimization candidates, never type proofs: generated paths must retain exact-class guards. */
final class ReceiverHints extends NodeVisitorAbstract
{
    private array $scopes = [['types' => [], 'byRef' => false]];

    private array $parents = [];

    private array $classes = [];

    private array $returns = [];

    private array $members = [];

    private array $ancestors = [];

    private array $memberHints = [];

    private array $traitUses = [];

    private array $traitAliases = [];

    private array $traitPrecedence = [];

    private array $parentClasses = [];

    private array $classNames = [];

    private array $traitConsumers = [];

    private array $branches = [];

    private bool $solvingLoop = false;

    public function __construct(array $files)
    {
        $finder = new NodeFinder;
        $consumers = [];
        foreach ($files as $nodes) {
            foreach ($finder->findInstanceOf($nodes, Node\Stmt\ClassLike::class) as $class) {
                if (! isset($class->namespacedName)) {
                    continue;
                }
                $name = $class->namespacedName->toString();
                $key = strtolower($name);
                $this->classNames[$key] = $name;
                if ($class instanceof Node\Stmt\Trait_) {
                    $this->traitConsumers[$key] = [];
                } elseif ($class instanceof Node\Stmt\Class_ || $class instanceof Node\Stmt\Enum_) {
                    $consumers[$key] = $name;
                }
                if ($class instanceof Node\Stmt\Class_ && $class->extends !== null) {
                    $this->parentClasses[$key] = $class->extends->toString();
                }
                foreach ($class->getTraitUses() as $use) {
                    foreach ($use->traits as $trait) {
                        $this->traitUses[$key][] = strtolower($trait->toString());
                    }
                    foreach ($use->adaptations as $adaptation) {
                        if ($adaptation instanceof Node\Stmt\TraitUseAdaptation\Alias && $adaptation->newName !== null) {
                            $this->traitAliases[$key][strtolower($adaptation->newName->toString())] = [
                                'trait' => $adaptation->trait === null ? null : strtolower($adaptation->trait->toString()),
                                'method' => strtolower($adaptation->method->toString()),
                            ];
                        } elseif ($adaptation instanceof Node\Stmt\TraitUseAdaptation\Precedence && $adaptation->trait !== null) {
                            $this->traitPrecedence[$key][strtolower($adaptation->method->toString())] = strtolower($adaptation->trait->toString());
                        }
                    }
                }
                $parents = $class instanceof Node\Stmt\Class_ && $class->extends !== null ? [$class->extends] : [];
                if ($class instanceof Node\Stmt\Interface_) {
                    $parents = $class->extends;
                }
                $this->ancestors[strtolower($name)] = array_map(static fn (Node\Name $parent) => strtolower($parent->toString()), $parents);
                foreach ($class->getProperties() as $property) {
                    foreach ($property->props as $item) {
                        $this->members[strtolower($name)]['property'][$item->name->toString()] = self::types($property->type, $name, true);
                    }
                }
                foreach ($class->getMethods() as $method) {
                    $this->members[strtolower($name)]['method'][strtolower($method->name->toString())] = self::types($method->returnType, $name, true);
                    if (strtolower($method->name->toString()) === '__construct') {
                        foreach ($method->params as $parameter) {
                            if ($parameter->flags !== 0 && is_string($parameter->var->name)) {
                                $this->members[strtolower($name)]['property'][$parameter->var->name] = self::types($parameter->type, $name, true);
                            }
                        }
                    }
                }
            }
            foreach ($finder->findInstanceOf($nodes, Node\Stmt\Function_::class) as $function) {
                if (isset($function->namespacedName)) {
                    $this->returns[strtolower($function->namespacedName->toString())] = self::types($function->returnType);
                }
            }
        }
        foreach ($consumers as $class => $name) {
            foreach ($this->traitUses[$class] ?? [] as $trait) {
                $this->recordConsumer($trait, $name);
            }
        }
    }

    public function enterNode(Node $node): null
    {
        if (self::loop($node) && ! $this->solvingLoop) {
            $this->widenLoop($node);
        }
        if ($node instanceof Node\Stmt\If_ || $node instanceof Node\Stmt\Switch_ || $node instanceof Node\Stmt\TryCatch || self::loop($node)) {
            $this->branches[] = [
                'scope' => array_key_last($this->scopes),
                'entry' => $this->scopes[array_key_last($this->scopes)]['types'],
                'exits' => [], 'observed' => [],
                'intermediate' => $node instanceof Node\Stmt\TryCatch || self::loop($node),
                'loopCandidates' => self::loop($node) ? $this->scopes[array_key_last($this->scopes)]['types'] : [],
            ];
        } elseif ($node instanceof Node\Stmt\ElseIf_ || $node instanceof Node\Stmt\Else_ || $node instanceof Node\Stmt\Case_ || $node instanceof Node\Stmt\Catch_ || $node instanceof Node\Stmt\Finally_) {
            $branch = array_key_last($this->branches);
            if ($branch !== null && $this->branches[$branch]['scope'] === array_key_last($this->scopes)) {
                $this->branches[$branch]['exits'][] = $this->scopes[array_key_last($this->scopes)]['types'];
                $this->scopes[array_key_last($this->scopes)]['types'] = ($node instanceof Node\Stmt\Case_ || $node instanceof Node\Stmt\Catch_ || $node instanceof Node\Stmt\Finally_)
                    ? self::join([$this->branches[$branch]['entry'], ...$this->branches[$branch]['exits'], $this->branches[$branch]['observed'], $this->scopes[array_key_last($this->scopes)]['types']])
                    : $this->branches[$branch]['entry'];
            }
        }
        if ($node instanceof Node\Stmt\ClassLike) {
            $this->classes[] = isset($node->namespacedName) ? $node->namespacedName->toString() : null;
        }
        if ($node instanceof Node\FunctionLike) {
            $types = [];
            $outer = $this->scopes[array_key_last($this->scopes)]['types'];
            if ($node instanceof Node\Expr\ArrowFunction) {
                $types = $outer;
            } elseif ($node instanceof Node\Expr\Closure) {
                foreach ($node->uses as $use) {
                    if (is_string($use->var->name) && isset($outer[$use->var->name])) {
                        $types[$use->var->name] = $outer[$use->var->name];
                    }
                }
            }
            $class = $this->classes === [] ? null : $this->classes[array_key_last($this->classes)];
            if ($node instanceof Node\Stmt\ClassMethod && ! $node->isStatic() && $class !== null) {
                $types['this'] = $this->scopeTypes($class);
            } elseif (($node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction) && ! $node->static && isset($outer['this'])) {
                $types['this'] = $outer['this'];
            } else {
                unset($types['this']);
            }
            foreach ($node->getParams() as $parameter) {
                if ($parameter->var instanceof Node\Expr\Variable && is_string($parameter->var->name)) {
                    $types[$parameter->var->name] = $this->parameterTypes($parameter->type, $class);
                }
            }
            $this->scopes[] = ['types' => $types, 'byRef' => $node->returnsByRef()];
        }
        if ($node instanceof Node\Expr\Variable && is_string($node->name)) {
            $types = $this->scopes[array_key_last($this->scopes)]['types'][$node->name] ?? [];
            foreach ($this->branches as $branch) {
                if ($branch['scope'] === array_key_last($this->scopes)) {
                    $types = [...$types, ...($branch['loopCandidates'][$node->name] ?? [])];
                }
            }
            $node->setAttribute('elideReceivers', array_values(array_unique($types)));
        }
        if ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\StaticCall || $node instanceof Node\Expr\FuncCall) {
            $parent = $this->parents === [] ? null : $this->parents[array_key_last($this->parents)];
            $sensitive = $parent instanceof Node\Arg || $parent instanceof Node\Expr\AssignRef
                || ($parent instanceof Node\ArrayItem && $parent->byRef)
                || ($parent instanceof Node\Stmt\Foreach_ && $parent->byRef)
                || $this->scopes[array_key_last($this->scopes)]['byRef'];
            $node->setAttribute('elideReferenceSensitive', $sensitive);
        }
        $this->parents[] = $node;

        return null;
    }

    public function leaveNode(Node $node): null
    {
        if ($node instanceof Node\Stmt\If_ || $node instanceof Node\Stmt\Switch_ || $node instanceof Node\Stmt\TryCatch || self::loop($node)) {
            $branch = array_pop($this->branches);
            // Entry candidates cover unmatched cases and branches without an else.
            // Exact-class guards make conservative fallthrough candidates safe.
            $this->scopes[$branch['scope']]['types'] = self::join([$branch['entry'], ...$branch['exits'], $branch['observed'], $this->scopes[$branch['scope']]['types']]);
        }
        if ($node instanceof Node\Expr\New_ && $node->class instanceof Node\Name && ! $node->class->isSpecialClassName()) {
            $node->setAttribute('elideReceivers', [$node->class->toString()]);
        } elseif ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
            $name = $node->name->getAttribute('namespacedName', $node->name)->toString();
            $types = $this->returns[strtolower($name)] ?? null;
            if ($types === null && function_exists($node->name->toString())) {
                $types = self::reflectedTypes((new \ReflectionFunction($node->name->toString()))->getReturnType());
            }
            $node->setAttribute('elideReceivers', $types ?? []);
        } elseif (($node instanceof Node\Expr\PropertyFetch || $node instanceof Node\Expr\MethodCall) && $node->name instanceof Node\Identifier) {
            $kind = $node instanceof Node\Expr\PropertyFetch ? 'property' : 'method';
            $member = $kind === 'method' ? strtolower($node->name->toString()) : $node->name->toString();
            $types = [];
            foreach ($node->var->getAttribute('elideReceivers', []) as $class) {
                $types = [...$types, ...$this->memberTypes(strtolower($class), $kind, $member)];
            }
            $node->setAttribute('elideReceivers', array_values(array_unique($types)));
        } elseif ($node instanceof Node\Expr\Assign && $node->var instanceof Node\Expr\Variable && is_string($node->var->name)) {
            $variable = $node->var->name;
            $types = $node->expr->getAttribute('elideReceivers', []);
            $this->scopes[array_key_last($this->scopes)]['types'][$variable] = $types;
            $node->setAttribute('elideReceivers', $types);
            foreach ($this->branches as $index => $branch) {
                if ($branch['intermediate'] && $branch['scope'] === array_key_last($this->scopes)) {
                    $this->branches[$index]['observed'] = self::join([$branch['observed'], [$variable => $types]]);
                }
            }
        } elseif ($node instanceof Node\Expr\Ternary) {
            $node->setAttribute('elideReceivers', array_values(array_unique([
                ...($node->if ?? $node->cond)->getAttribute('elideReceivers', []), ...$node->else->getAttribute('elideReceivers', []),
            ])));
        } elseif ($node instanceof Node\Expr\Match_) {
            $types = [];
            foreach ($node->arms as $arm) {
                $types = [...$types, ...$arm->body->getAttribute('elideReceivers', [])];
            }
            $node->setAttribute('elideReceivers', array_values(array_unique($types)));
        } elseif ($node instanceof Node\Expr\BinaryOp\Coalesce) {
            $node->setAttribute('elideReceivers', array_values(array_unique([
                ...$node->left->getAttribute('elideReceivers', []), ...$node->right->getAttribute('elideReceivers', []),
            ])));
        } elseif ($node instanceof Node\Stmt\Unset_) {
            foreach ($node->vars as $variable) {
                if ($variable instanceof Node\Expr\Variable && is_string($variable->name)) {
                    unset($this->scopes[array_key_last($this->scopes)]['types'][$variable->name]);
                }
            }
        }
        if ($node instanceof Node\FunctionLike) {
            array_pop($this->scopes);
        }
        if ($node instanceof Node\Stmt\ClassLike) {
            array_pop($this->classes);
        }
        array_pop($this->parents);

        return null;
    }

    /** Solve the finite candidate lattice without executing or rewriting the loop. */
    private function widenLoop(Node $node): void
    {
        $scope = array_key_last($this->scopes);
        $entry = $this->scopes[$scope]['types'];
        $copy = (new NodeTraverser(new CloningVisitor))->traverse([$node]);
        do {
            $previous = $entry;
            $analysis = clone $this;
            $analysis->solvingLoop = true;
            $analysis->parents = [];
            $analysis->branches = [];
            $analysis->scopes[$scope]['types'] = $entry;
            (new NodeTraverser($analysis))->traverse($copy);
            $entry = self::join([$entry, $analysis->scopes[$scope]['types']]);
        } while ($entry !== $previous);
        $this->scopes[$scope]['types'] = $entry;
    }

    private static function loop(Node $node): bool
    {
        return $node instanceof Node\Stmt\For_ || $node instanceof Node\Stmt\Foreach_
            || $node instanceof Node\Stmt\While_ || $node instanceof Node\Stmt\Do_;
    }

    private static function join(array $exits): array
    {
        $types = [];
        foreach ($exits as $exit) {
            foreach ($exit as $variable => $candidates) {
                $types[$variable] = array_values(array_unique([...($types[$variable] ?? []), ...$candidates]));
            }
        }

        return $types;
    }

    private function memberTypes(string $class, string $kind, string $member): array
    {
        return $this->lookupMember($class, $kind, $member) ?? [];
    }

    private function lookupMember(string $class, string $kind, string $member, array $seen = [], ?string $consumer = null, ?string $receiver = null): ?array
    {
        $consumer ??= $this->classNames[$class] ?? $class;
        $receiver ??= $consumer;
        $key = $class.'::'.$kind.'::'.$member.'@'.$consumer.'@'.$receiver;
        if (array_key_exists($key, $this->memberHints)) {
            return $this->memberHints[$key];
        }
        if (isset($seen[$class])) {
            return null;
        }
        $seen[$class] = true;
        if (! isset($this->classNames[$class])) {
            return $this->memberHints[$key] = $this->reflectedMember($class, $kind, $member, $consumer, $receiver);
        }
        if (array_key_exists($member, $this->members[$class][$kind] ?? [])) {
            return $this->memberHints[$key] = $this->resolveTypes($this->members[$class][$kind][$member], $consumer, $receiver);
        }
        $alias = $kind === 'method' ? ($this->traitAliases[$class][$member] ?? null) : null;
        $traitMember = $alias['method'] ?? $member;
        $preferred = $alias['trait'] ?? ($kind === 'method' ? ($this->traitPrecedence[$class][$traitMember] ?? null) : null);
        $traits = $preferred === null ? ($this->traitUses[$class] ?? []) : [$preferred];
        $types = null;
        foreach ($traits as $trait) {
            $found = $this->lookupMember($trait, $kind, $traitMember, $seen, $consumer, $receiver);
            if ($found !== null) {
                $types = [...($types ?? []), ...$found];
            }
        }
        if ($types !== null) {
            return $this->memberHints[$key] = array_values(array_unique($types));
        }
        foreach ($this->ancestors[$class] ?? [] as $parent) {
            $found = $this->lookupMember($parent, $kind, $member, $seen, null, $receiver);
            if ($found !== null) {
                $types = [...($types ?? []), ...$found];
            }
        }

        return $this->memberHints[$key] = $types === null ? null : array_values(array_unique($types));
    }

    /** Inspect already-loaded external declarations, never trigger an autoloader or invoke members. */
    private function reflectedMember(string $class, string $kind, string $member, string $consumer, string $receiver): ?array
    {
        if (! class_exists($class, false) && ! interface_exists($class, false) && ! trait_exists($class, false)) {
            return null;
        }
        $reflection = new \ReflectionClass($class);
        if (($kind === 'method' && ! $reflection->hasMethod($member)) || ($kind === 'property' && ! $reflection->hasProperty($member))) {
            return null;
        }
        // Evaluated/anonymous definitions cannot supply source provenance for a reusable build.
        if (! StableClass::supports($reflection)) {
            return null;
        }
        Metadata::useClass($reflection);
        $declaration = $kind === 'method' ? $reflection->getMethod($member) : $reflection->getProperty($member);
        $owner = $declaration->getDeclaringClass();
        $scope = $owner->isTrait() ? $consumer : $owner->getName();
        if (! $owner->isTrait() && ($parent = $owner->getParentClass()) !== false) {
            $this->parentClasses[strtolower($scope)] = $parent->getName();
        }
        $type = $kind === 'method' ? $declaration->getReturnType() : $declaration->getType();

        return $this->resolveTypes(self::reflectedTypes($type, true), $scope, $receiver);
    }

    private function recordConsumer(string $trait, string $consumer, array $seen = []): void
    {
        if (isset($seen[$trait])) {
            return;
        }
        $seen[$trait] = true;
        $this->traitConsumers[$trait][$consumer] = $consumer;
        foreach ($this->traitUses[$trait] ?? [] as $nested) {
            $this->recordConsumer($nested, $consumer, $seen);
        }
    }

    private function scopeTypes(string $class): array
    {
        return array_values($this->traitConsumers[strtolower($class)] ?? [$class]);
    }

    private function parameterTypes(?Node $type, ?string $class): array
    {
        $declared = self::types($type, null, true);
        $types = [];
        foreach (($class === null ? [] : $this->scopeTypes($class)) ?: [null] as $scope) {
            $types = [...$types, ...$this->resolveTypes($declared, $scope, $scope)];
        }

        return array_values(array_unique($types));
    }

    private function resolveTypes(array $declared, ?string $consumer, ?string $receiver): array
    {
        $types = [];
        foreach ($declared as $type) {
            $resolved = match ($type) {
                '@self' => $consumer,
                '@static' => $receiver,
                '@parent' => $consumer === null ? null : ($this->parentClasses[strtolower($consumer)] ?? null),
                default => $type,
            };
            if ($resolved !== null) {
                $types[] = $this->classNames[strtolower($resolved)] ?? $resolved;
            }
        }

        return array_values(array_unique($types));
    }

    private static function types(?Node $type, ?string $class = null, bool $relative = false): array
    {
        if ($type instanceof Node\NullableType) {
            return self::types($type->type, $class, $relative);
        }
        if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            return array_values(array_unique(array_merge(...array_map(static fn ($part) => self::types($part, $class, $relative), $type->types))));
        }
        if ($type instanceof Node\Name) {
            if ($relative && in_array(strtolower($type->toString()), ['self', 'static', 'parent'], true)) {
                return ['@'.strtolower($type->toString())];
            }
            if (in_array(strtolower($type->toString()), ['self', 'static'], true)) {
                return $class === null ? [] : [$class];
            }

            return $type->isSpecialClassName() ? [] : [$type->toString()];
        }

        return [];
    }

    private static function reflectedTypes(?\ReflectionType $type, bool $relative = false): array
    {
        if ($type instanceof \ReflectionNamedType) {
            if ($type->isBuiltin()) {
                return [];
            }
            if (in_array($type->getName(), ['self', 'static', 'parent'], true)) {
                return $relative ? ['@'.$type->getName()] : [];
            }

            return [$type->getName()];
        }
        if ($type instanceof \ReflectionUnionType || $type instanceof \ReflectionIntersectionType) {
            return array_values(array_unique(array_merge(...array_map(static fn ($part) => self::reflectedTypes($part, $relative), $type->getTypes()))));
        }

        return [];
    }
}
