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

    function directClassLookups(string $name, array $first, array $second): int {
        $sum = 0;
        for ($i = 0; $i < 2; ++$i) {
            if (class_exists($name) || interface_exists($name)) {
                $reflection = new ReflectionClass($name);
                $sum += count($reflection->getAttributes());
            }
        }
        $result = array_replace($first, $second);
        return $sum + count($result) + strlen(str_ireplace('ab', 'cd', $name));
    }

    function ordinaryClassLookups(string $name, array $values): int {
        $reflection = new ReflectionClass(...$values);
        $attributes = $reflection->getAttributes($name);
        $result = array_replace($values, $values, $values);
        return count($result) + count($attributes) + strlen(str_ireplace('ab', 'c', $name));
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

    function shadowable(string $s): int {
        return strlen(str_ireplace('a', 'b', $s));
    }
}
