<?php
namespace {
    function literalTests(mixed $v, int $offset, int $length): array {
        return [
            substr($v, $offset, $length) === "a\0b",
            'ok' != substr($v['key'], -2),
            trim($v->name) !== '',
            'POST' == strtoupper($v),
            strtolower($v) === 'post',
            stripos($v, 'tag') !== false,
            0 === stripos($v, 'tag'),
        ];
    }

    function methodTests(string $s): array {
        return [
            $s->substr(1, 3) == 'age',
            $s->trim() === 'all',
            $s->lower() === 'low',
            'HIGH' !== $s->upper(),
            $s->iIndexOf('a') === 0,
        ];
    }

    function originalTests(mixed $v, int $n): array {
        return [
            substr($v, 0, 3) == '0e1',
            '01' != trim($v),
            strtolower($v) == '12',
            strtoupper($v) === 'post',
            strtolower($v) !== 'Post',
            trim($v, 'x') === '',
            substr($v, $n++, 3) === 'key',
            substr($v->value, $n) === 'end',
            stripos($v, 'a') == 0,
            stripos($v, 'a', 1) === false,
        ];
    }
}
namespace PredicateShadow {
    function trim(string $s): string { return 'app'; }
    function tests(string $s): array {
        return [trim($s) === 'app', substr($s, 1) == 'ok', strtolower($s) === 'ok'];
    }
}
