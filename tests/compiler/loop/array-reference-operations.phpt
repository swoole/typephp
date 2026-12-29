--TEST--
Array reference helpers preserve key normalization, aliases, cursor reset and nested copy-on-write
--FILE--
<?php
class RefOperations {
    public array $data = ['a' => 4, 7 => 17];
    public array $groups = ['g' => ['n' => 2]];
    public static array $counts = ['a' => 3];
}

function pushInt(array &$items, int $value): void {
    $items[] = $value;
}
function popInt(array &$items): int {
    return (int) array_pop($items);
}
function exchange(array &$items, string $x, string $y): void {
    $saved = $items[$x] ?? 12;
    $items[$x] = $items[$y] ?? 13;
    $items[$y] = $saved;
}
function dropKey(array &$items, string $x): void {
    unset($items[$x]);
}
function extendValues(array &$items, array $more): void {
    $items = array_merge($items, $more);
}
function addToKey(array &$items, string $key, int $delta): void {
    $items[$key] = ($items[$key] ?? 5) + $delta;
}

function main(): void {
    $o = new RefOperations();
    $saved = $o->data;
    $original = $o->groups;
    $snapshot = RefOperations::$counts;
    $extra = [9 => 4, 'b' => 8];
    $total = 0;
    for ($i = 0; $i < 3; ++$i) {
        $group = 'g';
        $key = $i ? 'other' : 'a';
        pushInt($o->data, $i);
        $total += popInt($o->data);
        exchange($o->data, 'a', '7');
        exchange($o->data, 'a', 'a');
        addToKey($o->groups[$group], 'n', $i);
        addToKey(RefOperations::$counts, $key, $i);
        RefOperations::$counts[$key] = (RefOperations::$counts[$key] ?? 0) + ($i & 3);
    }
    $o->data[] = 22;
    var_dump($saved, $total, $o->data, $original, $o->groups, $snapshot, RefOperations::$counts);
    $alias = std::any(11);
    $o->data['a'] = &$alias;
    for ($i = 0; $i < 2; ++$i) {
        exchange($o->data, 'a', 'missing');
        dropKey($o->data, '7');
        extendValues($o->data, $extra);
    }
    var_dump($alias, $o->data['a'], $o->data['missing'], array_keys($o->data));
    $o->data = [7 => 1, 'foo' => 23, 'bar' => 30];
    for ($i = 0; $i < 2; ++$i) {
        $total += popInt($o->data);
    }
    var_dump($total, $o->data);
}
?>
--EXPECT--
array(2) {
  ["a"]=>
  int(4)
  [7]=>
  int(17)
}
int(3)
array(3) {
  ["a"]=>
  int(17)
  [7]=>
  int(4)
  [8]=>
  int(22)
}
array(1) {
  ["g"]=>
  array(1) {
    ["n"]=>
    int(2)
  }
}
array(1) {
  ["g"]=>
  array(1) {
    ["n"]=>
    int(5)
  }
}
array(1) {
  ["a"]=>
  int(3)
}
array(2) {
  ["a"]=>
  int(3)
  ["other"]=>
  int(11)
}
int(11)
int(11)
int(13)
array(6) {
  [0]=>
  string(1) "a"
  [1]=>
  int(0)
  [2]=>
  string(7) "missing"
  [3]=>
  int(1)
  [4]=>
  string(1) "b"
  [5]=>
  int(2)
}
int(56)
array(1) {
  [7]=>
  int(1)
}
