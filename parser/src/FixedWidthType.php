<?php declare(strict_types=1);

namespace TypePhp\Syntax;

/** Scalar storage shared by Native properties, C++ Std containers and direct inline algorithm callbacks. */
final class FixedWidthType
{
    /** @var array<string, array{php: string, cpp: string, bytes: int}> */
    public const TYPES = [
        'int8' => ['php' => 'int', 'cpp' => 'int8_t', 'bytes' => 1],
        'int16' => ['php' => 'int', 'cpp' => 'int16_t', 'bytes' => 2],
        'int32' => ['php' => 'int', 'cpp' => 'int32_t', 'bytes' => 4],
        'uint8' => ['php' => 'int', 'cpp' => 'uint8_t', 'bytes' => 1],
        'uint16' => ['php' => 'int', 'cpp' => 'uint16_t', 'bytes' => 2],
        'uint32' => ['php' => 'int', 'cpp' => 'uint32_t', 'bytes' => 4],
        'uint64' => ['php' => 'int', 'cpp' => 'uint64_t', 'bytes' => 8],
        'float32' => ['php' => 'float', 'cpp' => 'float', 'bytes' => 4],
    ];
}
