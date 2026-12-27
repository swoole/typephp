--TEST--
Membership and key checks preserve comparison mode, loop state and observable reads
--FILE--
<?php
declare(strict_types=1);

class SearchRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool
    {
        echo "has($key) ";
        return true;
    }

    public function offsetGet(mixed $key): mixed
    {
        echo "get($key) ";
        return $key === 'meta' ? ['key' => '2'] : 'guest';
    }

    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function searchCounts(array $values, array $allowed, mixed $v): void
{
    $sum = 3;
    foreach ($values as $v) {
        if (in_array($v, $allowed, true)) {
            ++$sum;
        }
    }
    echo json_encode([$sum, $v]), " ";
    foreach ($values as $v) {
        if (in_array($v, $allowed)) {
            $sum++;
        }
    }
    echo json_encode([$sum, $v]), "\n";
}

function searchFields(array $rows, array $table, array $allowed): void
{
    foreach ($rows as $row) {
        $a = in_array($row['meta']['key'], $allowed, true);
        $b = in_array($row['alias'] ?? 'guest', $allowed);
        $c = array_key_exists($row['meta']['key'], $table);
        $d = array_key_exists($row['alias'] ?? 'guest', $table);
        echo json_encode([$a, $b, $c, $d]), "\n";
    }
}

function searchReferences(mixed $ref): void
{
    searchCounts([1, &$ref, 3], [1, 2], 0);
    searchCounts([1, 2, 3], [1, &$ref, 3], 0);
}

function main(): void
{
    searchCounts([], [], 'keep');
    searchCounts([1, 2, 2, 4], [2, 3], null);
    searchCounts(['01', '1', '1e2', "a\0b", 'a'], ['1', '100', "a\0b"], null);
    searchCounts([1, 2, '2', false, null], [1, 2, 0], 0);
    searchCounts([1, 2, 3], [1, '2', 3], 0);
    searchCounts([1, 2, 3], [0 => 1, 2 => 3], 0);
    searchCounts([0 => 1, 3 => 2], ['key' => 2], 0);
    searchReferences(2);
    searchFields([
        ['meta' => ['key' => '2'], 'alias' => null],
        ['meta' => ['key' => 2], 'alias' => 'absent'],
        ['meta' => ['key' => '02']],
        new SearchRow(),
    ], [2 => null, 'guest' => null], ['2', 'guest']);
}
?>
--EXPECT--
[3,"keep"] [3,"keep"]
[5,4] [7,4]
[5,"a"] [9,"a"]
[5,null] [10,null]
[5,3] [8,3]
[5,3] [7,3]
[4,2] [5,2]
[5,3] [7,3]
[6,3] [9,3]
[true,true,true,true]
[false,false,true,false]
[false,true,false,true]
get(meta) has(alias) get(alias) get(meta) has(alias) get(alias) [true,true,true,true]
