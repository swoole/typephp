--TEST--
Closure::fromCallable keeps closure identity, argument binding, overflow and callback exceptions
--FILE--
<?php
function subtractValues($a, $b) { return $a - $b; }
function addValues($a, $b) { return $a + $b; }
function failCallback($value) { throw new RuntimeException('callback'); }
function main(): void {
    $sum = 0;
    for ($i = 0; $i < 5; $i++) {
        $f = Closure::fromCallable('subtractValues');
        $sum += $f($i, 1);
        $sum += addValues(b: 2, a: $i);
    }
    echo $sum, "\n";
    $one = Closure::fromCallable('addValues');
    $two = Closure::fromCallable('addValues');
    var_dump($one !== $two, $one instanceof Closure);
    echo (new ReflectionFunction($one))->getName(), "\n";
    var_dump(is_float(addValues(PHP_INT_MAX, 1)));
    var_dump(addValues('5', 3), addValues([1], [2, 3]));
    $g = Closure::fromCallable('subtractValues');
    echo $g(4, 2), "\n";
    $g = Closure::fromCallable('addValues');
    echo $g(4, 2), "\n";
    try {
        $fail = Closure::fromCallable('failCallback');
        $sum += $fail(2);
    } catch (RuntimeException $e) {
        echo $e->getMessage(), '/', $sum, "\n";
    }
}
?>
--EXPECT--
25
bool(true)
bool(true)
addValues
bool(true)
int(8)
array(2) {
  [0]=>
  int(1)
  [1]=>
  int(3)
}
2
6
callback/25
