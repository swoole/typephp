--TEST--
Array stack and range methods use the same local mutation semantics as function calls
--FILE--
<?php
declare(strict_types=1);

function main(): void {
    $queue = ['a', 'b'];
    $saved = $queue;
    echo $queue->push('c', 'd'), "\n";
    echo $queue->pop(), " ", $queue->shift(), "\n";
    echo json_encode([$queue, $saved]), "\n";
    $queue->push($queue);
    echo json_encode($queue), "\n";
    echo $queue->unshift("a", "b"), "\n";
    $removed = $queue->splice(1, 2, ["z"]);
    echo json_encode([$queue, $removed]), "\n";
}
?>
--EXPECT--
4
d a
[["b","c"],["a","b"]]
["b","c",["b","c"]]
5
[["a","z","c",["b","c"]],["b","b"]]
