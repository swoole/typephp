--TEST--
Associative key lengths, mixed array reversal, offset ranges and static counter ordering
--FILE--
<?php
class KeyedState {
    public static int $counter = 2;
    public array $data = ['a' => 2, 'bb' => 5, 4 => 3];
}
function main(): void {
    $o = new KeyedState();
    $before = $o->data;
    $sum = 0;
    $left = [4, 6];
    $right = [1, 2, 3];
    $map = ['a' => 3, 'bb' => 4, 'ccc' => 7];
    for ($i = 0; $i < 3; ++$i) {
        $tmp = $o->data['a'];
        $o->data['a'] = $o->data['bb'];
        $o->data['bb'] = $tmp;
        $sum += ++KeyedState::$counter + KeyedState::$counter--;
        $sum += KeyedState::$counter++ + ++KeyedState::$counter;
        $k = $i ? 'a' : 'missing';
        $sum += intdiv($map[$k] ?? 9, 3);
        foreach ($map as $name => $value) {
            if ($value > 5) {
                break;
            }
            $sum += strlen((string) $name);
        }
        var_dump($value, $name);
        $reversed = array_reverse($o->data ?? []);
        for ($r = 0; $r < count($left); ++$r) {
            for ($c = 1; $c < count($right); ++$c) {
                $sum += $left[$r] + $right[$c];
            }
        }
        $map[20] = 1;
        $map['ccc'] = 2;
    }
    var_dump($r, $c, $tmp, $sum, KeyedState::$counter, $before, $reversed);
}
?>
--EXPECT--
int(7)
string(3) "ccc"
int(1)
int(20)
int(1)
int(20)
int(2)
int(3)
int(2)
int(174)
int(8)
array(3) {
  ["a"]=>
  int(2)
  ["bb"]=>
  int(5)
  [4]=>
  int(3)
}
array(3) {
  [0]=>
  int(3)
  ["bb"]=>
  int(2)
  ["a"]=>
  int(5)
}
