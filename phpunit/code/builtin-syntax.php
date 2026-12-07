<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

function syntaxNamed(string $s, int $p, int $n): string
{
    return strtolower(substr(length: $n, string: $s, offset: $p));
}
function syntaxMethod(string $s, int $p, int $n): string
{
    return $s->substr($p, $n)->lower();
}
function syntaxTrim(string $s, int $p, int $n): string
{
    return $s->substr($p, $n)->trim();
}
function syntaxKeys(array $a): string
{
    return $a->keys()->join(',');
}
function syntaxUnique(array $a): array
{
    return $a->unique()->values();
}
function syntaxPredicate(array $a): array
{
    return array_values(array_filter($a, 'IS_INT'));
}
function syntaxFloat(array $a): array
{
    return array_values(array_filter($a, 'is_float'));
}
function syntaxBool(array $a): array
{
    return array_values(array_filter($a, '\is_bool'));
}
function syntaxDynamic(array $a, string $f): array
{
    return array_values(array_filter($a, $f));
}
function syntaxMode(array $a): array
{
    return array_values(array_filter($a, 'is_int', ARRAY_FILTER_USE_KEY));
}
function syntaxAlias(array $a): array
{
    return array_values(array_filter($a, 'is_integer'));
}
function syntaxInvalidPrefix(array $a): array
{
    return array_values(array_filter($a, '\\\\is_int'));
}
function syntaxEffect(string &$s): int
{
    $s='changed';
    return 1;
}
function syntaxNamedEffects(string $s): string
{
    return strtolower(substr(string: $s, offset: syntaxEffect($s), length: 2));
}
class SyntaxObject
{
    public function substr(int $p, int $n): SyntaxObject
    {
        return $this;
    }

    public function lower(): string
    {
        return 'object';
    }
}
function syntaxObject(SyntaxObject $o): string
{
    return $o->substr(1, 2)->lower();
}
function syntaxNullsafe(?SyntaxObject $o): ?string
{
    return $o?->substr(1,2)->lower();
}

function syntaxEncoded(array $a): string { return $a->jsonEncode(); }
