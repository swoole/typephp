--TEST--
Lexical parent calls forward the receiver and named closures fall back on rebinding or dynamic arguments
--FILE--
<?php
class BaseTarget {
    public function value(): int { return static::factor(); }
    public function factor(): int { return 3; }
    public function fail(): int { throw new RuntimeException("parent"); }
}
class MiddleTarget extends BaseTarget {
    public function factor(): int { return 7; }
    public function value(): int { return parent::value() + 1; }
    public function late(): int { return static::value(); }
    public function fail(): int { return parent::fail(); }
}
class LastTarget extends MiddleTarget {
    public function factor(): int { return 9; }
    public function value(): int { return parent::value() + 2; }
}
function product($a, $b) { return $a * $b; }
function difference($a, $b) { return $a - $b; }
function applyProduct(int $n, mixed $second): void {
    $f = product(...);
    echo $f($n, 4), '/', $f($n, $second), "\n";
}
function main(): void {
    $middle = new MiddleTarget();
    $last = new LastTarget();
    echo $middle->late(), '/', $last->late(), "\n";
    $method = 'fail';
    try {
        $last->{$method}();
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    }
    applyProduct(3, 1.5);
    $fn = product(...);
    echo $fn(6, 2), "\n";
    $fn = difference(...);
    echo $fn(6, 2), "\n";
}
?>
--EXPECT--
8/12
parent
12/4.5
12
4
