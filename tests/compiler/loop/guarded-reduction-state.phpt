--TEST--
Loop reductions preserve stop positions, empty inputs, implicit keys and captures
--FILE--
<?php
function main(): void {
    $sum = 0;
    $k = std::any(7);
    $v = std::any(8);
    $keys = ['a', '0', 'z'];
    $map = ['a' => 9, 0 => 2];
    for ($i = 0; $i < 3; ++$i) {
        $a = [1, 2, 15, 4];
        $a[0] = $i;
        foreach ($a as $k => $v) {
            if ($v > 10) { break; }
            $sum += $k;
        }
        var_dump($k, $v);
        $map['a'] = $i;
        $sum += array_reduce($keys, function (int $carry, string $key) use ($map): int {
            return $carry + ($map[$key] ?? 7);
        }, 1);
        if ($i === 1) {
            $a[1] = null;
        }
        while (($v = array_shift($a)) !== null) {
            $sum += $v;
        }
        $a[] = -1;
        var_dump($v, $a, $sum);
    }
    $items = ['a', 'b'];
    $map['b'] = '3';
    for ($i = 0; $i < 2; ++$i) {
        $sum += array_reduce($items, fn(int $n, string $k): int => $n + ($map[$k] ?? 2), 5);
    }
    var_dump($sum);
}
?>
--EXPECT--
int(2)
int(15)
NULL
array(1) {
  [0]=>
  int(-1)
}
int(32)
int(2)
int(15)
NULL
array(3) {
  [0]=>
  int(15)
  [1]=>
  int(4)
  [2]=>
  int(-1)
}
int(45)
int(2)
int(15)
NULL
array(1) {
  [0]=>
  int(-1)
}
int(81)
int(101)
