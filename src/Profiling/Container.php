<?php

declare(strict_types=1);

namespace Elide\Profiling;

class Container extends \Illuminate\Container\Container
{
    use ProfilesResolution;
}
