<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Compiler\MethodPolicyProtocol;
use Illuminate\Container\BoundMethod;
use Illuminate\Container\Container;

class ChangedMethodDependencyProtocol
{
    protected static function addDependencyForCallParameter($container, $parameter, array &$parameters, &$dependencies)
    {
        $dependencies[] = 'custom';
    }
}
class ChangedMethodCleanupProtocol
{
    public function call($callback, array $parameters = [], $defaultMethod = null)
    {
        return null;
    }
}

$policy = MethodPolicyProtocol::capture();
if (! isset($policy['optional_class_defaults'], $policy['cleanup_on_failure'])
    || ! is_bool($policy['optional_class_defaults']) || ! is_bool($policy['cleanup_on_failure'])) {
    throw new RuntimeException('The installed supported method protocol was not recognized.');
}
if (MethodPolicyProtocol::capture(ChangedMethodDependencyProtocol::class, Container::class) !== []) {
    throw new RuntimeException('Changed method dependency semantics were accepted.');
}
if (MethodPolicyProtocol::capture(BoundMethod::class, ChangedMethodCleanupProtocol::class) !== []) {
    throw new RuntimeException('Changed method failure cleanup semantics were accepted.');
}
echo "PASS installed method protocol and changed dependency/cleanup fallback\n";
