<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Source\Syntax;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\PrettyPrinter\Standard;
use ReflectionClass;

/** Build live placeholder needles once while retaining native recursive array copies. */
final class ValidationPlaceholderRecipe
{
    public static function supported(): bool
    {
        if (! class_exists('Illuminate\\Validation\\Validator')) {
            return false;
        }
        $class = new ReflectionClass('Illuminate\\Validation\\Validator');
        if (! ValidationState::plain($class) || ! $class->hasProperty('placeholderHash')) {
            return false;
        }
        $file = $class->getFileName();
        if ($file === false || ! is_file($file)) {
            return false;
        }
        // Native typed helper calls reject integer keys in a strict SDK file.
        if (Syntax::strictTypes($file)) {
            return false;
        }
        foreach ([
            'replacePlaceholders' => 'befd5b9420c362c008cf74842458f546277516e35e09e0b0e36742e4a2b9795e',
            'replacePlaceholderInString' => '2f258bc915286347ad710414ad9513cb38441dec8c5e5b86f49c09dd44512274',
        ] as $name => $digest) {
            if (! $class->hasMethod($name) || ! NativeExecutionPolicy::method($class->getMethod($name)) || ($file = $class->getMethod($name)->getFileName()) === false || ! is_file($file)) {
                return false;
            }
            if (hash('sha256', (new Standard)->prettyPrint([NativeMethod::read($class->getName(), $name)])) !== $digest) {
                return false;
            }
        }

        return true;
    }

    /** Prepend these statements to native replacePlaceholders(). */
    public static function prefix(): ClassMethod
    {
        return GeneratedSyntax::method(<<<'SOURCE'
protected function replacePlaceholders($data)
{
    if (\get_class($this) === self::class && \is_array($data) && isset(static::$placeholderHash) && \is_string(static::$placeholderHash)
        && !\function_exists('Illuminate\\Validation\\str_replace') && !\function_exists('Illuminate\\Validation\\is_array')) {
        return $this->__elide_replacePlaceholders($data, ['__dot__'.static::$placeholderHash, '__asterisk__'.static::$placeholderHash]);
    }
}
SOURCE);
    }

    /** Append this private helper only when the source protocol is supported. */
    public static function helper(): ClassMethod
    {
        return GeneratedSyntax::method(<<<'SOURCE'
private function __elide_replacePlaceholders(array $data, array $needles)
{
    $result = [];
    foreach ($data as $key => $value) {
        $result[\str_replace($needles, ['.', '*'], (string) $key)] = \is_array($value)
            ? $this->__elide_replacePlaceholders($value, $needles)
            : $value;
    }
    return $result;
}
SOURCE);
    }
}
