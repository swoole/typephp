<?php

#[Native]
class ArrowScopeNativeBox
{
    public int $value = 1;
}

function arrow_scope_capture_static(): Closure
{
    static $counter = 10;
    $fn = fn (): int => $counter;
    $counter = 20;
    return $fn;
}

function arrow_scope_local_static(): int
{
    static $counter = 4;
    $fn = fn (): int => $counter;
    $counter = 9;
    return $fn();
}

function arrow_scope_capture_global(): Closure
{
    global $arrowScopeGlobal;
    $fn = fn (): mixed => $arrowScopeGlobal;
    $arrowScopeGlobal = 'changed';
    return $fn;
}

function arrow_scope_nested_closure_shadow(): Closure
{
    $box = new ArrowScopeNativeBox();
    return fn (): int => (function (): int {
        $box = 2;
        return $box;
    })();
}

function arrow_scope_nested_closure_use(int $outer): Closure
{
    return fn (int $param): Closure => function () use ($param, $outer): int {
        return $param + $outer;
    };
}

function arrow_scope_nested_arrow_shadow(): Closure
{
    $box = new ArrowScopeNativeBox();
    return fn (): int => (fn (int $box): int => $box + 1)(2);
}

function arrow_scope_nested_arrow_capture(int $outer): Closure
{
    return fn (int $left): Closure => fn (int $right): int => $left + $right + $outer;
}

function arrow_scope_layered(int $base): Closure
{
    return fn (int $a) => fn (int $b) => fn (int $c) => $base + $a + $b + $c;
}

function arrow_scope_anon_class_shadow(int $arg): Closure
{
    $box = new ArrowScopeNativeBox();
    return fn (): object => new class($arg) {
        public function __construct(public int $value)
        {
        }

        public function read(): int
        {
            $box = 2;
            return $this->value + $box;
        }
    };
}

function arrow_scope_superglobal(): Closure
{
    $ignored = isset($_SERVER['TYPEPHP_ARROW_SCOPE']);
    return fn (): bool => isset($_SERVER['TYPEPHP_ARROW_SCOPE']);
}
