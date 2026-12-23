--TEST--
Array walk callbacks preserve reference aliases, COW, exceptions and implicit parameter reads
--FILE--
<?php
function main(): void {
    $items = [1, 2, 3];
    $copy = $items;
    array_walk($items, function (&$item, $key) { $item += 1; });
    echo json_encode($items), '|', json_encode($copy), "\n";
    $n = std::any(10);
    $items[0] =& $n;
    try {
        array_walk($items, function (&$item, $key, $extra) {
            if ($key === 1) { throw new RuntimeException("stop"); }
            $item += $extra;
        }, 5);
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    }
    echo $n, '|', json_encode($items), "\n";
    $nested = ['a' => [7], 'b' => [8]];
    array_walk_recursive($nested, function (&$item, $key) {
        echo json_encode(compact('key')), "\n";
        $item += 2;
    });
    echo json_encode($nested), "\n";
}
?>
--EXPECT--
[2,3,4]|[1,2,3]
stop
15|[15,3,4]
{"key":0}
{"key":0}
{"a":[9],"b":[10]}
