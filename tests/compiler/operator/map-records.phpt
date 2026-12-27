--TEST--
Record maps preserve key order, copy values before mutation and discard partial rows before fallback
--FILE--
<?php
declare(strict_types=1);

class FieldReader implements ArrayAccess
{
    public function offsetExists(mixed $key): bool
    {
        echo "has $key\n";
        return false;
    }

    public function offsetGet(mixed $key): mixed
    {
        echo "get $key\n";
        return $key === 'id' ? 42 : ' TEXT ';
    }

    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function convertRecords(array $rows): void
{
    $list = array_map(static fn(array $r): array => [$r['name'], $r['id'], $r['tag'] ?? null], $rows);
    $named = array_map(fn($r) => ['label' => strtolower(trim($r['name'])), 'value' => $r['id'], 'info' => $r['info']], $rows);
    $numeric = array_map(fn($r) => ['amount' => $r['id'] * 2, 'len' => strlen($r['name'])], $rows);
    echo json_encode([$list, $named, $numeric]), "\n";
}

function recordCopies(mixed $name): void
{
    $rows = [['name' => &$name, 'meta' => ['v' => 2]]];
    $copy = array_map(fn($r) => ['name' => $r['name'], 'meta' => $r['meta']], $rows);
    $name = 'new';
    $copy[0]['meta']['v'] = 9;
    echo json_encode([$rows, $copy]), "\n";
}

function readRecords(array $rows): void
{
    $out = array_map(fn($r) => ['name' => trim($r['name']), 'id' => $r['id'], 'tag' => $r['tag'] ?? 'none'], $rows);
    echo json_encode($out), "\n";
}

function missingFields(array $rows): void
{
    $out = array_map(fn($r) => [$r['name'], $r['id']], $rows);
    echo json_encode($out), "\n";
}

function countRows(array $rows): void
{
    $sum = 0;
    $row = null;
    foreach ($rows as $row) {
        if (is_array($row['value']) && count($row['value']) > 0) {
            ++$sum;
        }
    }
    echo $sum, ' ', gettype($row), "\n";
    foreach ($rows as $row) {
        if (is_int($row['value']) || is_float($row['value'])) {
            $sum++;
        }
    }
    echo $sum, ' ', gettype($row), "\n";
    foreach ($rows as $row) {
        if (is_int($row['value']) && $row['value'] > 0) {
            ++$sum;
        }
    }
    echo $sum, ' ', gettype($row), "\n";
}

function main(): void
{
    countRows([]);
    countRows([['value' => 2], ['value' => -2], ['value' => 0.5], ['value' => []], ['value' => [1]]]);
    countRows([['value' => [1]], new FieldReader()]);
    countRows(['x' => ['value' => '0'], 'y' => ['value' => 4]]);
    convertRecords([]);
    convertRecords([-3 => ['name' => ' A ', 'id' => 1, 'info' => [1]],
        '02' => ['name' => "a\0B", 'id' => 4, 'tag' => '0', 'info' => []]]);
    convertRecords([['name' => ' z ', 'id' => PHP_INT_MAX, 'tag' => null, 'info' => null]]);
    recordCopies('old');
    readRecords([['name' => ' ok ', 'id' => 3], new FieldReader()]);
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        echo $message, "\n";
        return true;
    });
    missingFields([['name' => 'ok', 'id' => 1], ['name' => 'last']]);
    readRecords([['name' => ' good ', 'id' => 2], ['name' => ' last ']]);
    restore_error_handler();
    try {
        readRecords([['name' => ' good ', 'id' => 2], ['name' => [], 'id' => 1]]);
    } catch (TypeError $e) {
        echo "type error\n";
    }
}
?>
--EXPECT--
0 NULL
0 NULL
0 NULL
1 array
4 array
5 array
get value
1 object
get value
get value
1 object
get value
1 object
0 array
1 array
2 array
[[],[],[]]
[{"-3":[" A ",1,null],"02":["a\u0000B",4,"0"]},{"-3":{"label":"a","value":1,"info":[1]},"02":{"label":"a\u0000b","value":4,"info":[]}},{"-3":{"amount":2,"len":3},"02":{"amount":8,"len":3}}]
[[[" z ",9223372036854775807,null]],[{"label":"z","value":9223372036854775807,"info":null}],[{"amount":1.8446744073709552e+19,"len":3}]]
[[{"name":"new","meta":{"v":2}}],[{"name":"old","meta":{"v":9}}]]
get name
get id
has tag
[{"name":"ok","id":3,"tag":"none"},{"name":"TEXT","id":42,"tag":"none"}]
Undefined array key "id"
[["ok",1],["last",null]]
Undefined array key "id"
[{"name":"good","id":2,"tag":"none"},{"name":"last","id":null,"tag":"none"}]
type error
