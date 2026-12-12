--TEST--
Arrow functions capture enclosing static/global variables and respect nested lexical scopes
--FILE--
<?php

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

function arrow_scope_nested_closure_use(int $outer): Closure
{
    return fn (int $param): Closure => function () use ($param, $outer): int {
        return $param + $outer;
    };
}

function arrow_scope_nested_arrow_capture(int $outer): Closure
{
    return fn (int $left): Closure => fn (int $right): int => $left + $right + $outer;
}

function arrow_scope_nested_shadows(): array
{
    $box = 99;
    $closureShadow = fn (): int => (function (): int {
        $box = 2;
        return $box;
    })();
    $arrowShadow = fn (): int => (fn (int $box): int => $box + 1)(2);
    $anonShadow = fn (): int => (new class(5) {
        public function __construct(public int $value)
        {
        }

        public function read(): int
        {
            $box = 3;
            return $this->value + $box;
        }
    })->read();

    return [$closureShadow(), $arrowShadow(), $anonShadow(), $box];
}

function main(): void
{
    $staticFn = arrow_scope_capture_static();
    var_dump($staticFn());
    var_dump(arrow_scope_local_static());

    global $arrowScopeGlobal;
    $arrowScopeGlobal = 'initial';
    $globalFn = arrow_scope_capture_global();
    var_dump($globalFn(), $arrowScopeGlobal);

    $nestedClosure = arrow_scope_nested_closure_use(10);
    var_dump($nestedClosure(5)());

    $nestedArrow = arrow_scope_nested_arrow_capture(10);
    var_dump($nestedArrow(4)(3));

    var_dump(arrow_scope_nested_shadows());

    $_SERVER['TYPEPHP_ARROW_SCOPE_TEST'] = 'before';
    $readSuperglobal = fn (): string => $_SERVER['TYPEPHP_ARROW_SCOPE_TEST'];
    $_SERVER['TYPEPHP_ARROW_SCOPE_TEST'] = 'after';
    var_dump($readSuperglobal());
}
?>
--EXPECT--
int(10)
int(4)
string(7) "initial"
string(7) "changed"
int(15)
int(17)
array(4) {
  [0]=>
  int(2)
  [1]=>
  int(3)
  [2]=>
  int(8)
  [3]=>
  int(99)
}
string(5) "after"
