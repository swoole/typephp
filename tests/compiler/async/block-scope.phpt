--TEST--
Async blocks capture previous bindings and literal compact names, and own their loop variables
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
function main(): void
{
    $task = std::any(9);
    $task = async { return $task; };
    $i = 'outside';
    $j = true;
    $x = 10;
    $y = 20;
    $result = async {
        for ($i = 0, $j = $i + 1; $i < 2; $i++) {
            $j++;
        }
        return compact('i', ['j', ['x', 'y']]);
    };
    await $task, $result;
    var_dump($task, $result, $i, $j);
}
?>
--EXPECT--
int(9)
array(4) {
  ["i"]=>
  int(2)
  ["j"]=>
  int(3)
  ["x"]=>
  int(10)
  ["y"]=>
  int(20)
}
string(7) "outside"
bool(true)
