--TEST--
Array expression foreach preserves snapshots, keys, references and assignment targets
--FILE--
<?php
function rows(int &$calls): array { $calls++; return ['a' => 1, 'b' => 2]; }
function main(): void
{
    $calls = 0;
    $seen = [];
    foreach (rows($calls) as $key => $value) { $seen[] = [$key, $value]; }
    echo json_encode($seen), ':', $calls, "\n";
    $source = ['a' => 1, 'b' => 2];
    $seen = [];
    foreach (array_values($source) as $key => $value) {
        $seen[] = [$key, $value];
        $source['b'] = 9;
    }
    echo json_encode($seen), ':', json_encode($source), "\n";
    $seen = [];
    foreach ([3, 4] as $key => $value) { $seen[] = [$key, $value]; }
    echo json_encode($seen), "\n";
    $source = ['a', 'b'];
    $seen = [];
    foreach (array_keys($source) as $value) { $seen[] = $value; }
    echo json_encode($seen), "\n";
    // Typed locals, destructuring and references retain general assignment.
    $value = 0;
    foreach (array_values([5, 6]) as $value) { echo $value; }
    echo ':', $value, "\n";
    foreach ([[7, 8], [9, 10]] as [$left, $right]) { echo $left + $right, "\n"; }
    $source = [1, 2];
    foreach ($source as &$reference) { $reference *= 2; }
    unset($reference);
    echo json_encode($source), "\n";
    $seen = [];
    foreach (new ArrayIterator(['x' => 11, 'y' => 12]) as $key => $item) { $seen[] = [$key, $item]; }
    echo json_encode($seen), "\n";
}
?>
--EXPECT--
[["a",1],["b",2]]:1
[[0,1],[1,2]]:{"a":1,"b":9}
[[0,3],[1,4]]
[0,1]
56:6
15
19
[2,4]
[["x",11],["y",12]]
