--TEST--
Local closure lowering falls back when overwriting parameters or escaping via compact()
--FILE--
<?php

use function compact as pack_locals;

function local_closure_mixed_param(mixed $f): int
{
    $f = fn (): int => 7;
    return $f();
}

function local_closure_byref_param(mixed &$f): int
{
    $f = fn (): int => 8;
    return $f();
}

function local_closure_optional_param(?callable $f = null): int
{
    $f = fn (): int => 9;
    return $f();
}

function local_closure_compact(): array
{
    $f = fn (): int => 10;
    $value = $f();
    return compact('f', 'value');
}

function local_closure_aliased_compact(): array
{
    $f = fn (): int => 11;
    $value = $f();
    return pack_locals('f', 'value');
}

function local_closure_fresh_still_lowers(int $x): int
{
    $f = fn (): int => $x + 1;
    return $f();
}

function local_closure_selective_compact(): array
{
    $f = fn (): int => 3;
    $class = fn (): int => 4;
    $value = $f() + $class();
    return pack_locals(['0' => 'f', 0 => ['class']], 'value');
}

function main(): void
{
    var_dump(local_closure_mixed_param(null));

    $out = null;
    var_dump(local_closure_byref_param($out), $out instanceof Closure, $out());

    var_dump(local_closure_optional_param());

    $packed = local_closure_compact();
    var_dump($packed['value'], $packed['f'] instanceof Closure, ($packed['f'])());

    $aliased = local_closure_aliased_compact();
    var_dump($aliased['value'], $aliased['f'] instanceof Closure, ($aliased['f'])());

    var_dump(local_closure_fresh_still_lowers(41));

    $selected = local_closure_selective_compact();
    var_dump(isset($selected['f']), $selected['value'], ($selected['class'])());
}
?>
--EXPECT--
int(7)
int(8)
bool(true)
int(8)
int(9)
int(10)
bool(true)
int(10)
int(11)
bool(true)
int(11)
int(42)
bool(false)
int(7)
int(4)
