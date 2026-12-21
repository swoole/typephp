<?php

namespace {
    function directBuiltins(mixed $value): array {
        return [
            php_sapi_name(),
            strrev($value),
            strrev(string: $value),
            str_split($value, 2),
            preg_replace('/a/', 'b', $value),
            substr_replace($value, '-', 1, 1),
        ];
    }

    function dispatchLength(): int {
        return 1;
    }

    function lastQuickSlot(string $format): string {
        return pack($format, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11);
    }

    function otherCalls(string $name, string $value, array $arguments): array {
        $count = 0;
        $matches = [];
        return [
            str_split(length: dispatchLength(), string: $value),
            strrev(...$arguments),
            str_replace('a', 'b', $value, $count),
            preg_match('/a/', $value, $matches),
            $name($value),
            strrev(...),
            pack($name, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12),
        ];
    }
}

namespace Dispatch {
    use function strrev as reverse;

    function imported(string $s): string {
        return reverse($s);
    }

    function fallback(string $s): string {
        return strrev($s);
    }
}
