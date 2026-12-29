--TEST--
Reference calls respect copies, shared cells, numeric string keys and nonmatching callback bodies
--FILE--
<?php
class ReferenceCalls {
    public array $data = ['a' => 3, 2 => 1];
    public array $items = [3, 5];
}

function adjustCounter(array &$a, string $key, int $amount): void {
    $a[$key] = ($a[$key] ?? 4) + $amount;
}

function differentCounter(array &$a, string $key, int $amount): void {
    $a[$key] = ($a['a'] ?? 4) + $amount;
}

function increaseItem(int &$item, int $key): void {
    $item += 2;
}

function increaseByKey(int &$item, int $key): void {
    $item += $key;
}

function main(): void {
    $o = new ReferenceCalls();
    $before = $o->data;
    $saved = $o->items;
    for ($i = 0; $i < 4; ++$i) {
        $key = ($i & 1) ? '2' : 'z';
        adjustCounter($o->data, $key, $i + 1);
        array_walk($o->items, 'increaseItem');
    }
    var_dump($before, $saved, $o->data, $o->items);
    $a = std::any(12);
    $o->data['a'] = &$a;
    $b = std::any(4);
    $o->items[0] = &$b;
    for ($i = 0; $i < 2; ++$i) {
        $key = 'a';
        adjustCounter($o->data, $key, 2);
        $key = 'other';
        differentCounter($o->data, $key, 1);
        array_walk($o->items, 'increaseItem');
        array_walk($o->items, 'increaseByKey');
    }
    var_dump($a, $b, $o->data['other'], $o->items[1]);
}
?>
--EXPECT--
array(2) {
  ["a"]=>
  int(3)
  [2]=>
  int(1)
}
array(2) {
  [0]=>
  int(3)
  [1]=>
  int(5)
}
array(3) {
  ["a"]=>
  int(3)
  [2]=>
  int(7)
  ["z"]=>
  int(8)
}
array(2) {
  [0]=>
  int(11)
  [1]=>
  int(13)
}
int(16)
int(8)
int(17)
int(19)
