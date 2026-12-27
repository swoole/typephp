<?php
/**
 * This file is part of TypePHP.
 *
 * @link     https://www.swoole.com/
 * @contact  service@swoole.com
 */

namespace {

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_FUNCTION)]
final readonly class Native
{
}

#[Attribute(Attribute::TARGET_CLASS)]
final class CxxInclude
{
    public function __construct(public array $headers)
    {
    }
}

#[Attribute(Attribute::TARGET_CLASS)]
final class CxxExtends
{
    public function __construct(public string $base)
    {
    }
}

#[Attribute(Attribute::TARGET_PROPERTY)]
final class CxxType
{
    public function __construct(public string $type)
    {
    }
}

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class MethodsFor
{
    public function __construct(public string $target)
    {
    }
}

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_FUNCTION | Attribute::TARGET_METHOD)]
final readonly class NoExport
{
}

/**
 * Expose a statically typed function through a WASI 0.2 component interface.
 *
 * This is a compile-time attribute. It is never instantiated by the PHP
 * runtime and therefore adds no reflection or dispatch overhead.
 */
#[Attribute(Attribute::TARGET_FUNCTION)]
final readonly class WasmExport
{
    public function __construct(public ?string $name = null)
    {
    }
}

#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class Getter
{
}

#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class Setter
{
}

#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class With
{
}

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Printer
{
    public function __construct(public ?array $fields = null)
    {
    }
}

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Arrayable
{
    public function __construct(public ?array $fields = null)
    {
    }
}

#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class NotNull
{
}

#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class NotEmpty
{
}

#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class Validate
{
    public function __construct(
        public int $filter,
        public int|array $options = 0,
        public ?string $message = null,
    ) {
    }
}

#[Attribute(Attribute::TARGET_FUNCTION | Attribute::TARGET_METHOD)]
final readonly class MustUse
{
}

#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_PARAMETER)]
final readonly class Immutable
{
}

#[Attribute(Attribute::TARGET_FUNCTION | Attribute::TARGET_METHOD)]
final readonly class Hot
{
}

#[Attribute(Attribute::TARGET_FUNCTION | Attribute::TARGET_METHOD)]
final readonly class Cold
{
}

#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class Constructor
{
}

/**
 * Public type symbols for compile-time attributes such as MethodsFor.
 * This root class is deliberately distinct from the compiler-internal TypePhp\Type.
 */
final class Type
{
    public const string Int = 'int';
    public const string Float = 'float';
    public const string Bool = 'bool';
    public const string BigInt = 'bigint';
    public const string BigFloat = 'bigfloat';
    public const string Decimal = 'decimal';
    public const string String = 'string';
    public const string Str = 'string';
    public const string Array = 'array';
    public const string Object = 'object';
    public const string Any = 'any';
    public const string Stream = 'stream';
    public const string Box = 'box';
}

/** Compiler directive that opts inferred integer locals into Variant storage. */
class varint_types
{
}

class std
{
    public static function int(mixed $value): int
    {
        return intval($value);
    }

    public static function float(mixed $value): float
    {
        return floatval($value);
    }

    public static function bool(mixed $value): bool
    {
        return boolval($value);
    }

    public static function bigInt(mixed $value): mixed
    {
        return $value;
    }

    public static function decimal(mixed $value): mixed
    {
        return $value;
    }

    public static function bigFloat(mixed $value): mixed
    {
        return $value;
    }

    public static function any(mixed $value): mixed
    {
        return $value;
    }

    public static function object(mixed $value, string $class): object
    {
        if (!is_object($value)) {
            throw new TypeError(sprintf(
                'std::object(): Argument #1 ($value) must be an object, %s given',
                get_debug_type($value),
            ));
        }
        if (!$value instanceof $class) {
            throw new TypeError(sprintf(
                'std::object(): Argument #1 ($value) must be an instance of %s, %s given',
                $class,
                $value::class,
            ));
        }
        return $value;
    }

    public static function &ref(mixed &$var): mixed
    {
        return $var;
    }

    public static function expected(mixed $condition): bool
    {
        return (bool) $condition;
    }

    public static function unexpected(mixed $condition): bool
    {
        return (bool) $condition;
    }
}

}

namespace Std {

/** IDE and PHP placeholders. AOT resolves each format by name at the call site. */
final class Bin
{
    private function __construct()
    {
    }

    public const string Int8 = 'Int8';
    public const string UInt8 = 'UInt8';
    public const string Int16 = 'Int16';
    public const string Int16LE = 'Int16LE';
    public const string Int16BE = 'Int16BE';
    public const string UInt16 = 'UInt16';
    public const string UInt16LE = 'UInt16LE';
    public const string UInt16BE = 'UInt16BE';
    public const string Int32 = 'Int32';
    public const string Int32LE = 'Int32LE';
    public const string Int32BE = 'Int32BE';
    public const string UInt32 = 'UInt32';
    public const string UInt32LE = 'UInt32LE';
    public const string UInt32BE = 'UInt32BE';
    public const string Int64 = 'Int64';
    public const string Int64LE = 'Int64LE';
    public const string Int64BE = 'Int64BE';
    public const string UInt64 = 'UInt64';
    public const string UInt64LE = 'UInt64LE';
    public const string UInt64BE = 'UInt64BE';
    public const string Float32 = 'Float32';
    public const string Float32LE = 'Float32LE';
    public const string Float32BE = 'Float32BE';
    public const string Float64 = 'Float64';
    public const string Float64LE = 'Float64LE';
    public const string Float64BE = 'Float64BE';
    public const string UVarInt = 'UVarInt';
    public const string VarInt = 'VarInt';
}

}
