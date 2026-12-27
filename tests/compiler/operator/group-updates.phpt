--TEST--
Grouped integer updates check both levels of array sharing and preserve warnings and operand order
--FILE--
<?php
declare(strict_types=1);

final class UpdateRow implements ArrayAccess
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

function adjustGroups(array $out, array $rows, int $step): array
{
    foreach ($rows as $row) {
        $out[$row['key']]['count']++;
        $out[$row['key']]['sum'] += 3;
        $out[$row['key']]['sum'] -= $step;
        $out[$row['key']]['sum'] += ($row['qty'] ?? 2);
        --$out[$row['key']][0];
        $key = $row['key'];
        $out[$key][0] += 2;
    }
    return $out;
}

function referenceGroups(mixed $count, mixed $sum, mixed $group): void
{
    $initial = ['a' => ['count' => &$count, 'sum' => &$sum, 0 => 2], 'b' => &$group];
    $out = adjustGroups($initial, [['key' => 'a'], ['key' => 'b', 'qty' => 7]], 1);
    echo json_encode([$count, $sum, $group, $out]), "\n";
}

function main(): void
{
    $shared = ['count' => 1, 'sum' => 6, 0 => 3];
    $original = array_fill_keys(['a', 'b', 3, '03', "a\0b"], $shared);
    $rows = [
        ['key' => 'a', 'qty' => 5], ['key' => 'a', 'qty' => 8],
        ['key' => '3'], ['key' => 3, 'qty' => '7'],
        ['key' => '03', 'qty' => 3.5], ['key' => "a\0b", 'qty' => null],
    ];
    echo json_encode(adjustGroups($original, $rows, 2)), "\n";
    echo json_encode($original), "\n";
    referenceGroups(1, 5, $shared);
    $out = ['a' => ['count' => PHP_INT_MAX, 'sum' => PHP_INT_MAX, 0 => PHP_INT_MIN]];
    $overflow = adjustGroups($out, [['key' => 'a']], 1);
    var_dump(is_float($overflow['a']['count']), is_float($overflow['a']['sum']), is_float($overflow['a'][0]));
    $groups = ['a' => ['sum' => 1], 'b' => ['sum' => 2]];
    foreach ([new UpdateRow()] as $row) {
        $groups[$row['key']]['sum'] += ($row['qty'] ?? 1);
        ++$groups[$row['key']]['sum'];
    }
    echo json_encode($groups), "\n";
    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
        echo "warning $message\n";
        return true;
    });
    $fresh = ['a' => []];
    foreach ([['key' => 'a']] as $row) {
        $fresh[$row['key']]['count']++;
        $fresh[$row['key']]['sum'] += 3;
        $fresh[$row['key']][1] -= 1;
    }
    restore_error_handler();
    echo json_encode($fresh), "\n";
    try {
        adjustGroups($original, [['key' => 'a', 'qty' => 'wrong']], 1);
    } catch (TypeError $e) {
        echo "invalid quantity\n";
    }
}
?>
--EXPECT--
{"a":{"count":3,"sum":21,"0":5},"b":{"count":1,"sum":6,"0":3},"3":{"count":3,"sum":17,"0":5},"03":{"count":2,"sum":10.5,"0":4},"a\u0000b":{"count":2,"sum":9,"0":4}}
{"a":{"count":1,"sum":6,"0":3},"b":{"count":1,"sum":6,"0":3},"3":{"count":1,"sum":6,"0":3},"03":{"count":1,"sum":6,"0":3},"a\u0000b":{"count":1,"sum":6,"0":3}}
[2,9,{"count":2,"sum":15,"0":4},{"a":{"count":2,"sum":9,"0":3},"b":{"count":2,"sum":15,"0":4}}]
bool(true)
bool(true)
bool(true)
get(key) has(qty) get(qty) get(key) {"a":{"sum":5},"b":{"sum":3}}
warning Undefined array key "count"
warning Undefined array key "sum"
warning Undefined array key 1
{"a":{"count":1,"sum":3,"1":-1}}
invalid quantity
