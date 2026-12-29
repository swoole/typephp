<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace TypePhp\Analysis;

/** Compile warning-free PHP trim character lists into 256 membership bits. */
final class CharacterMask
{
    /** Select original bytes whose mapped values would be removed by trim. */
    public static function beforeMapping(?string $mask, string $map): ?string
    {
        $default = self::parse(" \t\n\r\0\x0B");
        $mask ??= $default;
        $bits = array_fill(0, 32, 0);
        for ($byte = 0; $byte < 256; ++$byte) {
            $mapped = ord($map[$byte]);
            if (ord($mask[$mapped >> 3]) & (1 << ($mapped & 7))) {
                $bits[$byte >> 3] |= 1 << ($byte & 7);
            }
        }
        $result = pack('C*', ...$bits);
        return $result === $default ? null : $result;
    }

    public static function parse(string $characters): ?string
    {
        $bits = array_fill(0, 32, 0);
        $length = strlen($characters);
        for ($i = 0; $i < $length; $i++) {
            $first = ord($characters[$i]);
            $last = $first;
            if ($i + 3 < $length && $characters[$i + 1] === '.' && $characters[$i + 2] === '.'
                && ord($characters[$i + 3]) >= $first) {
                $last = ord($characters[$i + 3]);
                $i += 3;
            } elseif ($characters[$i] === '.' && $i + 1 < $length && $characters[$i + 1] === '.') {
                // Let PHP emit malformed-range warnings at their original call.
                return null;
            }
            for ($byte = $first; $byte <= $last; $byte++) {
                $index = $byte >> 3;
                $bits[$index] |= 1 << ($byte & 7);
            }
        }
        return pack('C*', ...$bits);
    }
}
