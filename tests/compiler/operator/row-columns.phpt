--TEST--
Column extraction preserves missing fields, references, key collisions and fallback effects
--FILE--
<?php
declare(strict_types=1);

class ColumnOffsets implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "has $key\n"; return true; }
    public function offsetGet(mixed $key): mixed { echo "get $key\n"; return [['v' => 6]]; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

class ColumnObject
{
    public function __isset(string $key): bool { echo "isset $key\n"; return true; }
    public function __get(string $key): mixed { echo "read $key\n"; return $key === 'v' ? 7 : 'slot'; }
}

function columns(array $rows): void
{
    foreach ($rows as $r) {
        echo json_encode(array_column($r['items'], 'v')), "\n";
        echo json_encode(array_column($r['items'], 'v', 'id')), "\n";
        echo count(array_column($r['items'], 'v')), ' ', array_sum(array_column($r['items'], 'v')), "\n";
        echo (int) isset(array_column($r['items'], 'v')[0]), ' ', array_column($r['items'], 'v', 'id')[2] ?? -1, "\n";
    }
}

function referencedColumns(mixed $n, mixed $record): void
{
    $record = ['v' => &$n, 'id' => 2];
    $rows = [['items' => [&$record]]];
    foreach ($rows as $r) {
        $values = array_column($r['items'], 'v', null);
        $records = array_column($r['items'], null, 'id');
        $n = 32;
        $record['v2'] = 5;
        echo json_encode([$values, $records]), "\n";
    }
}

function main(): void
{
    columns([
        ['items' => [['id' => 2], ['v' => null], ['id' => '2', 'v' => 1], ['id' => '02', 'v' => 5],
            ['id' => 2, 'v' => 9], ['v' => 3]]],
        ['items' => [['v' => '3.5', 'id' => false], ['v' => 4, 'id' => 'a']]],
        ['items' => [['v' => 2], ['id' => 1, 'v' => 8], new ColumnObject()]],
        ['items' => []],
    ]);
    referencedColumns(12, null);
    foreach ([[], ['items' => null], new ColumnOffsets(), ['items' => 2]] as $r) {
        try {
            echo json_encode(array_column($r['items'] ?? [], 'v')), "\n";
        } catch (TypeError $e) { echo "bad source\n"; }
    }
    foreach ([['cells' => [[0, 5], [1, 7], [0, 8]]]] as $r) {
        echo json_encode(array_column($r['cells'], 1, 0)), "\n";
        echo array_column($r['cells'], null, 0)[0][1] ?? -1, ' ',
            (int) isset(array_column($r['cells'], null, 0)[2][1]), "\n";
    }
    foreach ([['items' => [['v' => PHP_INT_MAX], ['v' => 1]]]] as $r) {
        echo (int) is_float(array_sum(array_column($r['items'], 'v'))), "\n";
    }
    foreach ([['items' => [['id' => 1, 'v' => 2], ['id' => [], 'v' => 3]]]] as $r) {
        try {
            echo array_column($r['items'], 'v', 'id')[1] ?? 0;
        } catch (TypeError $e) { echo "bad index\n"; }
    }
}
?>
--EXPECT--
[null,1,5,9,3]
{"0":null,"2":9,"02":5,"3":3}
5 18
0 9
["3.5",4]
{"0":"3.5","a":4}
2 7.5
1 -1
isset v
read v
[2,8,7]
isset v
read v
isset id
read id
{"0":2,"1":8,"slot":7}
isset v
read v
3 isset v
read v
17
isset v
read v
1 isset v
read v
isset id
read id
-1
[]
[]
0 0
0 -1
[[12],{"2":{"v":32,"id":2}}]
[]
[]
has items
get items
[6]
bad source
[8,7]
8 0
1
bad index
