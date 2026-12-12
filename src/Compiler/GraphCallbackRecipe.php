<?php

declare(strict_types=1);

namespace Elide\Compiler;

/** Requires the existing GraphPolicy proof of callback methods and plain storage. */
final class GraphCallbackRecipe
{
    public static function condition(string $abstract, string $object = '$object'): string
    {
        return 'isset($this->globalResolvingCallbacks, $this->resolvingCallbacks, $this->globalAfterResolvingCallbacks, $this->afterResolvingCallbacks)'.
            ' && $this->globalResolvingCallbacks === [] && $this->globalAfterResolvingCallbacks === []'.
            ' && (($this->resolvingCallbacks === [] && $this->afterResolvingCallbacks === [])'.
            ' || (\\is_array($this->resolvingCallbacks) && \\is_array($this->afterResolvingCallbacks)'.
            ' && \\Elide\\Runtime\\CallbackRelevance::unrelated('.$abstract.', '.$object.', $this->resolvingCallbacks, $this->afterResolvingCallbacks)))';
    }
}
