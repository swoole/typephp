--TEST--
Grouped totals preserve key order, references, overloads, numeric conversions and integer overflow
--FILE--
<?php
declare(strict_types=1);

final class TotalRow implements ArrayAccess
{
    public string $key = 'a';
    public function offsetExists(mixed $offset): bool
    {
        echo "has($offset) ";
        return true;
    }
    public function offsetGet(mixed $offset): mixed
    {
        echo "get($offset) ";
        if ($offset === 'qty') { $this->key = 'b'; return 4; }
        return $this->key;
    }
    public function offsetSet(mixed $offset, mixed $value): void {}
    public function offsetUnset(mixed $offset): void {}
}

function totals(array $out, array $rows): array
{
    foreach ($rows as $row) {
        $out[$row['key']] = ($out[$row['key']] ?? 0) + $row['qty'];
    }
    return $out;
}

function starts(array $out, array $rows): array
{
    foreach ($rows as $row) {
        $out[$row['key']] ??= 7;
        $out[$row['key'] ?? 'other'] = 10 - ($out[$row['key'] ?? 'other'] ?? 2);
    }
    return $out;
}

function referenceTotals(mixed $n): void
{
    $refs = ['a' => &$n];
    var_dump(totals($refs, [['key' => 'a', 'qty' => 4]]), $n);
    $n = null;
    var_dump(starts($refs, [['key' => 'a']]), $n);
}

function main(): void
{
    $shared = ['a' => 2, 'b' => null, 'c' => false];
    $rows = [
        ['key' => 'a', 'qty' => '3'],
        ['key' => 'b', 'qty' => 1.5],
        ['key' => 'c', 'qty' => 7],
        ['key' => '2', 'qty' => 4],
        ['key' => 2, 'qty' => -1],
        ['key' => '02', 'qty' => 6],
        ['key' => "a\0b", 'qty' => 9],
    ];
    echo json_encode(totals($shared, $rows)), "\n";
    echo json_encode(starts($shared, $rows)), "\n";
    echo json_encode($shared), "\n";
    referenceTotals(1);
    $upper = totals(['a' => PHP_INT_MAX], [['key' => 'a', 'qty' => 1]]);
    $lower = starts(['a' => PHP_INT_MIN], [['key' => 'a']]);
    var_dump(is_float($upper['a']), is_float($lower['a']));
    $out = [];
    foreach ([[], ['tag' => null], ['tag' => '0'], ['tag' => '01']] as $row) {
        $out[$row['tag'] ?? '0'] = 3 + ($out[$row['tag'] ?? '0'] ?? 2);
    }
    var_dump($out);
    var_dump(totals($shared, [new TotalRow()]));
    var_dump(starts([], [new TotalRow()]));
    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
        echo "warning $message\n";
        return true;
    });
    var_dump(totals([], [['key' => 'a'], ['key' => 'b', 'qty' => null]]));
    restore_error_handler();
    try {
        totals([], [['key' => 1, 'qty' => 'invalid']]);
    } catch (TypeError $e) {
        echo "invalid quantity\n";
    }
}
?>
--EXPECT--
{"a":5,"b":1.5,"c":7,"2":3,"02":6,"a\u0000b":9}
{"a":8,"b":3,"c":10,"2":7,"02":3,"a\u0000b":3}
{"a":2,"b":null,"c":false}
array(1) {
  ["a"]=>
  &int(5)
}
int(5)
array(1) {
  ["a"]=>
  &int(3)
}
int(3)
bool(true)
bool(true)
array(2) {
  [0]=>
  int(11)
  ["01"]=>
  int(5)
}
get(key) get(key) get(qty) array(3) {
  ["a"]=>
  int(6)
  ["b"]=>
  NULL
  ["c"]=>
  bool(false)
}
get(key) has(key) get(key) has(key) get(key) array(1) {
  ["a"]=>
  int(3)
}
warning Undefined array key "qty"
array(2) {
  ["a"]=>
  int(0)
  ["b"]=>
  int(0)
}
invalid quantity
