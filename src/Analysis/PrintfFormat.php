<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace TypePhp\Analysis;

/** Literal bytes and positional substitutions that PHPX can write in one allocation. */
final class PrintfFormat
{
    // Bound both generated code and stack storage for the decimal buffers.
    public const MAX_PARTS = 32;

    /** @return list<string|array{index:int,code:string,width:int}>|null */
    public static function parse(string $format, int $arguments): ?array
    {
        $parts = [];
        $literal = '';
        $next = 0;
        $used = [];
        for ($start = 0; ($pos = strpos($format, '%', $start)) !== false;) {
            $literal .= substr($format, $start, $pos - $start);
            if (($format[$pos + 1] ?? '') === '%') {
                $literal .= '%';
                $start = $pos + 2;
                continue;
            }
            if (!preg_match('/\G%(?:([1-9][0-9]?)\$)?(0[1-9][0-9]?)?([sd])/', $format, $field, 0, $pos)) {
                return null;
            }
            // Numbered fields do not advance the implicit argument cursor.
            $index = $field[1] === '' ? $next++ : (int) $field[1] - 1;
            $width = (int) $field[2];
            if ($index >= $arguments || $width > 19 || ($width && $field[3] !== 'd')) {
                return null;
            }
            if ($literal !== '') {
                $parts[] = $literal;
                $literal = '';
            }
            $parts[] = ['index' => $index, 'code' => $field[3], 'width' => $width];
            if (count($parts) > self::MAX_PARTS) {
                return null;
            }
            $used[$index] = true;
            $start = $pos + strlen($field[0]);
        }
        $literal .= substr($format, $start);
        if ($literal !== '') {
            $parts[] = $literal;
        }
        // Never eliminate evaluation of a surplus argument.
        return count($used) === $arguments && count($parts) <= self::MAX_PARTS ? $parts : null;
    }
}
