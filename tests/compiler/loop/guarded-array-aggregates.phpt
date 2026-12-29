--TEST--
Property aggregates honor nullsafe fallback, array keys, shared values and lazy defaults
--FILE--
<?php
class AggregateChild {
    public array $data = ['a' => 2, 7 => 4];
}

class AggregateOwner {
    public array $data = [1, 2, 3];
    public ?AggregateChild $child = null;
    public ?int $maybe = null;
    public static array $registry = ['a' => 10, 'b' => '20'];
    public const LOOKUP = ['a' => 3, 2 => 5];

    public function lookup(string $key): int {
        return self::LOOKUP[$key] ?? 11;
    }
}

function aggregateDefault(): int {
    static $count = 0;
    return ++$count;
}

function main(): void {
    $o = new AggregateOwner();
    $sum = 0;
    for ($i = 0; $i < 4; ++$i) {
        $sum += count($o?->child?->data ?? []);
        if ($i === 0) {
            $o->child = new AggregateChild();
        }
        $o->child->data['2'] = $i;
        $sum += count($o->child->data ?? []);
        $sum += array_sum($o->data ?? []);
        $sum += array_is_list($o->data ?? []) ? 1 : 0;
        $sum += in_array(($i & 1) ? 10 : 20, AggregateOwner::$registry, true) ? 1 : 0;
        $o->maybe = ($i & 1) ? $i : null;
        $sum += $o->maybe ?? aggregateDefault();
        $o->data['z'] = $i;
    }
    var_dump($sum, aggregateDefault(), $o->child->data, $o->lookup('2'), $o->lookup('z'));
    $shared = std::any(12);
    $o->data = ['foo' => 1, 7 => 2, 'bar' => &$shared, -3 => 4];
    $copy = $o->data;
    for ($i = 0; $i < 2; ++$i) {
        $part = array_slice($o->data ?? [], -3, 2);
        $part['bar'] = 20 + $i;
        if (count($o->data ?? []) > 1) {
            var_dump($part, $shared);
        }
    }
    while (count($o->data ?? []) > 0) {
        echo array_pop($o->data), ',';
    }
    echo "\n";
    var_dump(count($copy), $o->data);
}
?>
--EXPECT--
int(58)
int(3)
array(3) {
  ["a"]=>
  int(2)
  [7]=>
  int(4)
  [2]=>
  int(3)
}
int(5)
int(11)
array(2) {
  [0]=>
  int(2)
  ["bar"]=>
  &int(20)
}
int(20)
array(2) {
  [0]=>
  int(2)
  ["bar"]=>
  &int(21)
}
int(21)
4,21,2,1,
int(4)
array(0) {
}
