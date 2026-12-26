--TEST--
Array field consumers preserve strict keys, null defaults, references and overloaded reads
--FILE--
<?php
declare(strict_types=1);

final class ListRecord implements ArrayAccess
{
    public function offsetGet(mixed $key): mixed
    {
        echo "get $key\n";
        return $key === 'id' ? 3 : ['x' => 3, 'y' => -2];
    }
    public function offsetExists(mixed $key): bool
    {
        echo "exists $key\n";
        return $key !== 'absent';
    }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function searchLists(array $rows): void
{
    foreach ($rows as $row) {
        echo json_encode([
            array_key_first($row['items']), array_key_last($row['items']),
            array_key_exists('x', $row['items']), array_key_exists('0', $row['items']),
            array_search(3, $row['items'], true), array_search('3', $row['items'], true),
            in_array($row['id'], $row['items'], true),
            count(array_keys($row['items'])), count(array_values($row['items'])),
            count(array_slice($row['items'], -2, 1)), count(array_filter($row['items'])),
            count(array_merge($row['items'], ['x' => 1])), count($row['items'] + ['x' => 0]),
        ]), "\n";
    }
}

function totals(array $rows): void
{
    foreach ($rows as $row) {
        echo json_encode([
            count($row['items'] ?? []), array_sum($row['items'] ?? []),
            array_product($row['items'] ?? []), count(array_filter($row['absent'] ?? [])),
        ]), "\n";
    }
}

function limits(array $rows): void
{
    foreach ($rows as $row) {
        echo json_encode([is_float(array_sum($row['items'])), is_float(array_product($row['items'])),
            is_float(array_sum(array_map('abs', $row['items'])))]), "\n";
        try {
            $lo = min($row['items']);
            $hi = max($row['items']);
            echo json_encode([$lo === PHP_INT_MIN ? 'min' : $lo, $hi === PHP_INT_MAX ? 'max' : $hi]), "\n";
        } catch (ValueError $e) {
            echo "empty\n";
        }
    }
}

function invalidLists(array $rows): void
{
    foreach ($rows as $row) {
        try { var_dump(array_sum($row['items'] ?? [])); } catch (TypeError $e) { echo "sum\n"; }
        try { var_dump(array_search(3, $row['items'], true)); } catch (TypeError $e) { echo "search\n"; }
        try { var_dump(count(array_keys($row['items']))); } catch (TypeError $e) { echo "keys\n"; }
    }
}

function runLists(mixed $value, mixed $list): void
{
    $sparse = [1, 2, 3];
    unset($sparse[1]);
    searchLists([
        ['items' => [3, '3', false], 'id' => '3'],
        ['items' => ['x' => null, 'k' => &$value, -3 => '3'], 'id' => 3],
        ['items' => $sparse, 'id' => 2], ['items' => [], 'id' => null],
        ['items' => &$list, 'id' => true], new ListRecord(),
    ]);
    totals([[], ['items' => null], ['items' => &$list], ['items' => ['2', 1.5]], new ListRecord()]);
    limits([['items' => []], ['items' => [PHP_INT_MAX, 2]], ['items' => [PHP_INT_MIN, 1]], ['items' => ['3', 2]]]);
    invalidLists([['items' => false]]);
}

function main(): void
{
    runLists(3, [true, '3', 2]);
}
?>
--EXPECT--
[0,2,false,true,0,1,true,3,3,1,2,4,4]
["x",-3,true,false,"k",-3,true,3,3,1,2,3,3]
[0,2,false,true,2,false,false,2,2,1,2,3,3]
[null,null,false,false,false,false,false,0,0,0,0,1,1]
[0,2,false,true,false,1,true,3,3,1,3,4,4]
get items
get items
get items
get items
get items
get items
get id
get items
get items
get items
get items
get items
get items
get items
["x","y",true,false,"x",false,true,2,2,1,2,2,2]
[0,0,1,0]
[0,0,1,0]
[3,6,6,0]
[2,3.5,3,0]
exists items
get items
exists items
get items
exists items
get items
exists absent
[2,1,-6,0]
[false,false,false]
empty
[true,true,true]
[2,"max"]
[false,false,true]
["min",1]
[false,false,false]
[2,"3"]
sum
search
keys
