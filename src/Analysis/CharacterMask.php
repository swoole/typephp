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
    public static function parse(string $characters): ?string
    {
        $bits = str_repeat("\0", 32);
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
                $bits[$index] = chr(ord($bits[$index]) | (1 << ($byte & 7)));
            }
        }
        return $bits;
    }
}
