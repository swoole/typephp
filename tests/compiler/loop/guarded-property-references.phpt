--TEST--
Property reference calls preserve copy-on-write, actual references, branch keys and child identity
--FILE--
<?php
class RefTable {
    public array $data = ['a' => 3, 2 => null];
    public int $value = 10;
}
class RefOwner {
    public ?RefTable $child = null;
}

function recordKey(array &$a, string $key): void {
    if (!isset($a[$key])) {
        $a[$key] = 2;
    } else {
        $a[$key] += 5;
    }
}
function recordOther(array &$a, string $key): void {
    if (isset($a[$key])) {
        $a['a'] += 7;
    } else {
        $a[$key] = 3;
    }
}
function subtractDelta(int &$n, int $delta): void {
    $n -= $delta;
}

function main(): void {
    $owner = new RefOwner();
    $o = new RefTable();
    $owner->child = $o;
    $original = $o->data;
    for ($i = 0; $i < 4; ++$i) {
        $k = ($i & 1) ? '2' : 'new';
        recordKey($owner->child->data, $k);
        recordOther($o->data, $k);
        subtractDelta($o->value, $i & 3);
    }
    var_dump($original[2], $o->data, $o->value);
    $external = std::any(13);
    $o->data['a'] = &$external;
    for ($i = 0; $i < 2; ++$i) {
        $k = 'a';
        recordKey($o->data, $k);
        foreach ($o->data as &$v) {
            $v += 1;
        }
        unset($v);
    }
    var_dump($external, $o->data[2]);
    $other = new RefTable();
    $other->data = ['x' => 1, 'y' => 2, 'z' => 5];
    $saved = $other->data;
    for ($i = 0; $i < 2; ++$i) {
        foreach ($other->data as &$item) {
            $item += 2;
            if ($item >= 4) {
                break;
            }
        }
        $item = 12;
        unset($item);
    }
    var_dump($saved, $other->data);
}
?>
--EXPECT--
NULL
array(3) {
  ["a"]=>
  int(31)
  [2]=>
  int(7)
  ["new"]=>
  int(7)
}
int(4)
int(25)
int(9)
array(3) {
  ["x"]=>
  int(1)
  ["y"]=>
  int(2)
  ["z"]=>
  int(5)
}
array(3) {
  ["x"]=>
  int(12)
  ["y"]=>
  int(12)
  ["z"]=>
  int(5)
}
