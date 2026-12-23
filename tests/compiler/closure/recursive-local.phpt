--TEST--
Recursive local closures keep separate call state and preserve rebinding and escape semantics
--FILE--
<?php
function recursive_local(): void {
    for ($i = 1; $i <= 4; ++$i) {
        $fold = static function ($n, $acc) use (&$fold) {
            return $n === 0 ? $acc : $fold($n - 1, $acc + $n);
        };
        echo $fold($i, 10), '/', $fold(0, 2), "\n";
    }
    $visit = function ($n) use (&$visit) {
        if ($n < 0) {
            throw new RuntimeException('negative');
        }
        return $n < 2 ? $n : $visit($n - 1) + $visit($n - 2);
    };
    try {
        $visit(-1);
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    }
    echo $visit(7), "\n";
}
function recursive_rebind(): void {
    $walk = function ($n) use (&$walk) {
        return $n > 0 ? $walk($n - 1) : 5;
    };
    $saved = $walk;
    $walk = fn ($n) => $n + 100;
    echo $saved(3), "\n";
}
function recursive_escape(): void {
    $get = function ($n) use (&$get) {
        return $n === 0 ? $get : $get($n - 1);
    };
    var_dump($get(2) instanceof Closure);
}
function main(): void {
    recursive_local();
    recursive_rebind();
    recursive_escape();
}
?>
--EXPECT--
11/2
13/2
16/2
20/2
negative
13
102
bool(true)
