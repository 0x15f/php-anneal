<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Anneal\Runtime\DefinitionPlan;
use Anneal\Source\Definition;

foreach ([ArrayAccess::class, stdClass::class, DateTimeImmutable::class] as $class) {
    $schema = Definition::of(new ReflectionClass($class), null);
    if (($schema[$class]['internal'] ?? null) !== true || ! DefinitionPlan::accepts($class, $schema)) {
        throw new RuntimeException('Native definition identity was not represented: '.$class);
    }
}
$wrong = Definition::of(new ReflectionClass(JsonSerializable::class), null);
$wrong[JsonSerializable::class]['interface'] = false;
if (DefinitionPlan::accepts(JsonSerializable::class, $wrong)) {
    throw new RuntimeException('A mismatched native symbol kind was accepted.');
}
class InternalDefinitionUser {}
$fake = Definition::of(new ReflectionClass(stdClass::class), null)[stdClass::class];
if (DefinitionPlan::accepts(InternalDefinitionUser::class, [InternalDefinitionUser::class => $fake])) {
    throw new RuntimeException('A user declaration was accepted as a native symbol.');
}
echo "PASS: native interface/class identities and rejection of mismatched or user declarations.\n";
