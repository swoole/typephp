<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace {
    function spanTrim(string $s, int $a, int $b): string
    {
        return trim(substr($s, $a, $b));
    }
    function spanLeft(string $s, int $a, int $b): string
    {
        return ltrim(substr($s, $a, $b));
    }
    function spanRight(string $s, int $a, int $b): string
    {
        return rtrim(substr($s, $a, $b));
    }
    function spanMask(string $s): string
    {
        return trim(substr($s, 1, -1), 'a..z');
    }
    function spanLower(string $s, int $a, int $b): string
    {
        return strtolower(substr($s, $a, $b));
    }
    function spanUpper(string $s, int $a, int $b): string
    {
        return strtoupper(substr($s, $a, $b));
    }
    function spanTail(string $s, int $a): string
    {
        return trim(substr($s, $a));
    }
    function spanDifference(string $s, int $a, int $b): string
    {
        return trim(substr($s, $a, $b - $a));
    }
    function spanReplace(string $a, string $b, string $s, int $o, int $n): string
    {
        return str_replace($a, $b, substr($s, $o, $n));
    }
    function spanMixed(mixed $s, int $a, int $b): string
    {
        return trim(substr($s, $a, $b));
    }
    function spanDynamicMask(string $s, string $m): string
    {
        return trim(substr($s, 1, -1), $m);
    }
    function spanInvalidMask(string $s): string
    {
        return trim(substr($s, 1, -1), 'z..a');
    }
    function spanNullable(string $s, ?int $n): string
    {
        return strtolower(substr($s, 1, $n));
    }
    function spanNamed(string $s): string
    {
        return strtolower(substr(string: $s, offset: 1, length: 2));
    }
    function spanChange(string &$s): int
    {
        $s='changed';
        return 1;
    }
    function spanSideEffect(string $s): string
    {
        return strtolower(substr($s, spanChange($s), 2));
    }
    function keyJoined(array $a): string
    {
        return implode(',', array_keys($a));
    }
    function keyJoinedVariable(string $g, array $a): string
    {
        return implode($g, array_keys($a));
    }
    function keySource(array $a): array
    {
        return $a;
    }
    function keyProducer(array $a): string
    {
        return implode(',', array_keys(keySource($a)));
    }
    function keyUnsafeGlue(string $g, array $a): string
    {
        return implode($g, array_keys(keySource($a)));
    }
    function keyFiltered(array $a): string
    {
        return implode(',', array_keys($a, 1, true));
    }
    function composedMd5(string $a, string $b, bool $raw): string
    {
        return md5($a . '|' . $b, $raw);
    }
    function composedSha1(string $a, string $b): string
    {
        return sha1($a . $b);
    }
    function composedHash(string $a, string $b): string
    {
        return hash('SHA256', $a . $b);
    }
    function dynamicHashAlgorithm(string $algorithm, string $a, string $b): string
    {
        return hash($algorithm, $a . $b);
    }
    function mixedDigest(mixed $a, string $b): string
    {
        return md5($a . $b);
    }
    function ordinaryMd5(string $a): string
    {
        return md5($a);
    }
}

namespace CompositionImported {
    use function strtolower as lower;
    use function substr as section;

    function value(string $s): string
    {
        return lower(section($s, 1, -1));
    }
}

namespace CompositionShadow {
    function substr(string $s, int $a, int $b): string
    {
        return 'shadow';
    }
    function value(string $s): string
    {
        return \strtolower(substr($s, 1, 2));
    }
}
