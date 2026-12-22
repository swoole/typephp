--TEST--
An invokable receiver can be overridden and escaping closures retain independent captures
--FILE--
<?php
class AddOne {
    public function __invoke($value) { return $value + 1; }
}
class AddTwo extends AddOne {
    public function __invoke($value) { return $value + 2; }
}
function dispatch(AddOne $fn, int $i): void {
    echo $fn($i), "\n";
}
function main(): void {
    dispatch(new AddOne(), 10);
    dispatch(new AddTwo(), 10);
    $results = [];
    for ($i = 0; $i < 3; $i++) {
        $factory = fn($a) => fn($b) => $a - $b;
        $results[] = $factory($i);
        echo $factory($i)(1), "\n";
    }
    foreach ($results as $callback) {
        echo $callback(2), "\n";
    }
}
?>
--EXPECT--
11
12
-1
0
1
-2
-1
0
