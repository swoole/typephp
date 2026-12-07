--TEST--
Filter-values COW reuse preserves cursors, append indexes, nested values and reference graphs
--FILE--
<?php
function denseValues(array $a): array { return array_values(array_filter($a)); }
function ordinaryDenseValues(array $a): array {
    $filter = 'array_filter';
    return array_values($filter($a));
}
function cycleResult(bool $fast): string {
    $source = std::any([]);
    $source[] = ['back' => &$source];
    $result = $fast ? denseValues($source) : ordinaryDenseValues($source);
    $result[0]['back']['added'] = 7;
    return json_encode([array_keys($source), array_keys($result), array_keys($result[0]['back'])]);
}
function main(): void {
    $source = std::any([1, 2, 3]);
    next($source);
    $result = denseValues($source);
    echo 'cursor:', current($result), ':', current($source), ':';
    $result[] = 4;
    echo json_encode($result), ':', json_encode($source), "\n";

    $source = [1, 2, 3];
    $walker = std::any(denseValues($source));
    next($walker);
    echo 'cursor-write:', current($source), ':', current($walker), "\n";

    $source = [1, 2, 3];
    unset($source[2]);
    $result = denseValues($source);
    $result[] = 9; $source[] = 8;
    echo 'append:', json_encode($result), ':', json_encode($source), "\n";

    $source = [1, 'x', [3]];
    $result = denseValues($source);
    $result[0] = 9; $result[2][0] = 8; $source[2][0] = 7;
    echo 'nested:', json_encode($source), ':', json_encode($result), "\n";

    $value = std::any(7);
    $source = [&$value, 9];
    $result = denseValues($source); $copy = $result; $result[0] = 3;
    echo 'reference:', $value, ':', $source[0], ':', $copy[0], "\n";

    $source = [0 => 2, 2 => 4];
    $result = denseValues($source); $result[] = 5; $source[] = 6;
    echo 'sparse:', json_encode($result), ':', json_encode($source), "\n";
    $source = [1, 2, 3];
    foreach ($source as &$entry) {
        $result = denseValues($source);
        $entry = 7;
        break;
    }
    unset($entry);
    echo 'foreach:', json_encode($source), ':', json_encode($result), "\n";
    echo 'cycle:', (int) (cycleResult(true) === cycleResult(false)), "\n";
}
?>
--EXPECT--
cursor:1:2:[1,2,3,4]:[1,2,3]
cursor-write:1:2
append:[1,2,9]:{"0":1,"1":2,"3":8}
nested:[1,"x",[7]]:[9,"x",[8]]
reference:3:3:3
sparse:[2,4,5]:{"0":2,"2":4,"3":6}
foreach:[7,2,3]:[7,2,3]
cycle:1
