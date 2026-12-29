--TEST--
Loop closures borrow stable references only and dynamic break limits preserve the last binding
--FILE--
<?php
function makeCounter(): Closure {
    $a = ['n' => 1];
    for ($i = 0; $i < 2; ++$i) {
        $inc = function () use (&$a): int {
            return ++$a['n'];
        };
        $inc();
    }
    return $inc;
}
function main(): void {
    $sum = 0;
    $items = [1, 2, 3, 4];
    for ($i = 0; $i < 4; ++$i) {
        $row = ['n' => $i];
        $fn = function () use (&$row): int {
            $row['n'] += 2;
            return $row['n'];
        };
        $sum += $fn();
        $row['n'] = 12;
        $sum += $fn();
        foreach ($items as &$v) {
            $v += 1;
            if ($v > ($i & 1) + 3) {
                break;
            }
        }
        $v = 7;
        unset($v);
    }
    $counter = makeCounter();
    var_dump($sum, $row, $items, $counter(), $counter());
}
?>
--EXPECT--
int(70)
array(1) {
  ["n"]=>
  int(14)
}
array(4) {
  [0]=>
  int(7)
  [1]=>
  int(4)
  [2]=>
  int(7)
  [3]=>
  int(4)
}
int(4)
int(5)
