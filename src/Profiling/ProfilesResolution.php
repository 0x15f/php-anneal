<?php

declare(strict_types=1);

namespace Anneal\Profiling;

trait ProfilesResolution
{
    protected function resolve($abstract, $parameters = [], $raiseEvents = true)
    {
        if (! Session::enabled()) {
            return parent::resolve($abstract, $parameters, $raiseEvents);
        }
        Session::enter(is_string($abstract) ? $abstract : get_debug_type($abstract));
        $failed = true;
        try {
            $result = parent::resolve($abstract, $parameters, $raiseEvents);
            $failed = false;

            return $result;
        } finally {
            Session::leave($failed);
        }
    }
}
