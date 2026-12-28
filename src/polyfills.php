<?php
/**
 * This file is part of TypePHP.
 *
 * @link     https://www.swoole.com/
 * @contact  service@swoole.com
 */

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

/** Buffer formats. AOT consumes each case directly at the call site. */
enum Bin
{
    case Int8;
    case UInt8;
    case Int16;
    case Int16LE;
    case Int16BE;
    case UInt16;
    case UInt16LE;
    case UInt16BE;
    case Int24;
    case Int24LE;
    case Int24BE;
    case UInt24;
    case UInt24LE;
    case UInt24BE;
    case Int32;
    case Int32LE;
    case Int32BE;
    case UInt32;
    case UInt32LE;
    case UInt32BE;
    case Int48;
    case Int48LE;
    case Int48BE;
    case UInt48;
    case UInt48LE;
    case UInt48BE;
    case Int64;
    case Int64LE;
    case Int64BE;
    case UInt64;
    case UInt64LE;
    case UInt64BE;
    case Int128;
    case Int128LE;
    case Int128BE;
    case UInt128;
    case UInt128LE;
    case UInt128BE;
    case BCD8;
    case BCD16;
    case BCD16LE;
    case BCD16BE;
    case BCD24;
    case BCD24LE;
    case BCD24BE;
    case BCD32;
    case BCD32LE;
    case BCD32BE;
    case BCD40;
    case BCD40LE;
    case BCD40BE;
    case BCD48;
    case BCD48LE;
    case BCD48BE;
    case BCD56;
    case BCD56LE;
    case BCD56BE;
    case BCD64;
    case BCD64LE;
    case BCD64BE;
    case Float16;
    case Float16LE;
    case Float16BE;
    case BFloat16;
    case BFloat16LE;
    case BFloat16BE;
    case Float32;
    case Float32LE;
    case Float32BE;
    case Float64;
    case Float64LE;
    case Float64BE;
    case UVarInt;
    case VarInt;
    case VLQ;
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
