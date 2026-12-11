<?php

declare(strict_types=1);

namespace Anneal\Profiling;

class Container extends \Illuminate\Container\Container
{
    use ProfilesResolution;
}
