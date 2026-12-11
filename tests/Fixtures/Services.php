<?php

declare(strict_types=1);

namespace Anneal\Tests\Fixtures;

use Illuminate\Support\Facades\Facade;

interface Port {}
final class Leaf implements Port {}
final class OtherLeaf implements Port {}
final class Left
{
    public function __construct(public Port $leaf) {}
}
final class Right
{
    public function __construct(public Port $leaf) {}
}
final class Root
{
    public function __construct(public Left $left, public Right $right) {}
}
final class OptionalService
{
    public function __construct(public ?Port $port = null) {}
}
final class PrimitiveService
{
    public function __construct(public string $name) {}
}
#[\Attribute]
final class Marker {}
#[Marker]
final class AttributedService {}
final class ReferenceService
{
    public function __construct(public Port &$port) {}
}
class CustomFacade extends Facade
{
    protected static function getFacadeAccessor()
    {
        return 'fixture';
    }
}
final class Target
{
    public function __construct(private string $label = 'first') {}

    public function greet(string $name, string $suffix = '!'): string
    {
        return $this->label.':'.$name.$suffix;
    }

    public function reference(string &$value): string
    {
        $value = 'changed';

        return $value;
    }
}
