--TEST--
Unique values preserve first keys, references, append offsets and conversions after a match
--FILE--
<?php
declare(strict_types=1);

class UniqueOffsets implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "has $key\n"; return $key === 'items'; }
    public function offsetGet(mixed $key): mixed { echo "read $key\n"; return ['x', 'x', 'y']; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

class UniqueText
{
    public function __toString(): string { echo "convert\n"; return 'x'; }
}

class UniqueFailure
{
    public function __toString(): string { throw new RuntimeException('stop'); }
}

function uniqueChecks(array $rows): void
{
    $native = 'array_unique';
    foreach ($rows as $r) {
        $expected = $native($r['items']);
        $result = array_unique($r['items']);
        $list = array_values(array_unique($r['items']));
        $keys = array_keys(array_unique($r['items']));
        if ($result !== $expected || $list !== array_values($expected) || $keys !== array_keys($expected)) {
            echo "wrong projection\n";
        }
        echo count(array_unique($r['items'])), ' ', count(array_values(array_unique($r['items']))), ' ',
            json_encode($keys), "\n";
        echo json_encode([
            array_unique($r['items'])[1] ?? 'absent',
            array_unique($r['items'])['end'] ?? 'absent',
            isset(array_unique($r['items'])[2]),
            array_values(array_unique($r['items']))[1] ?? 'absent',
            isset(array_values(array_unique($r['items']))[2]),
        ]), "\n";
        $result[] = 42;
        $expected[] = 42;
        if ($result !== $expected) {
            echo "wrong append\n";
        }
    }
}

function uniqueReferences(mixed $v): void
{
    foreach ([['items' => ['start' => &$v, 2 => '2', 'end' => '02']]] as $r) {
        $result = array_unique($r['items']);
        $list = array_values(array_unique($r['items']));
        $snapshot = array_unique($r['items'])['start'] ?? null;
        $v = 8;
        echo json_encode([$result, $list, $snapshot]), "\n";
    }
}

function main(): void
{
    uniqueReferences(2);
    $sparse = [4 => 'one', 11 => 'two'];
    unset($sparse[11]);
    uniqueChecks([
        ['items' => [2, '2', '02', '-0', 0, -2, '-2', 'a', 'a', "x\0a", "x\0b"]],
        ['items' => ['2', 2, 'end' => 2]],
        ['items' => ['first' => 2, -3 => 'hi', 3 => '2', 'end' => '02']],
        ['items' => [2, 34, 2, 66, '34']],
        ['items' => ['a', 'A', 'a', '2', '02', '-1', -1]],
        ['items' => [true, 1, '1', false, '', null, 1.5, '1.5']],
        ['items' => range(1, 33)],
        ['items' => array_fill(0, 64, 5)],
        ['items' => $sparse],
        ['items' => []],
    ]);
    foreach ([[], ['items' => null], new UniqueOffsets(), ['items' => 5]] as $r) {
        try {
            echo json_encode(array_values(array_unique($r['items'] ?? []))), "\n";
        } catch (TypeError $e) { echo "bad source\n"; }
    }
    foreach ([['items' => ['x', 'y', new UniqueText()]]] as $r) {
        echo array_unique($r['items'])[0] ?? 'empty', "\n";
        echo (int) isset(array_values(array_unique($r['items']))[1]), "\n";
        echo count(array_unique($r['items'])), "\n";
        echo json_encode(array_keys(array_unique($r['items']))), "\n";
    }
    foreach ([['items' => ['x', new UniqueFailure()]]] as $r) {
        try {
            echo array_unique($r['items'])[0] ?? 'empty';
        } catch (RuntimeException $e) { echo $e->getMessage(), "\n"; }
    }
}
?>
--EXPECT--
[{"start":8,"end":"02"},[8,"02"],2]
8 8 [0,2,3,4,5,7,9,10]
["absent","absent",true,"02",true]
1 1 [0]
["absent","absent",false,"absent",false]
3 3 ["first",-3,"end"]
["absent","02",false,"hi",true]
3 3 [0,1,3]
[34,"absent",false,34,true]
5 5 [0,1,3,4,5]
["A","absent",false,"A",true]
3 3 [0,3,6]
["absent","absent",false,false,true]
33 33 [0,1,2,3,4,5,6,7,8,9,10,11,12,13,14,15,16,17,18,19,20,21,22,23,24,25,26,27,28,29,30,31,32]
[2,"absent",true,2,true]
1 1 [0]
["absent","absent",false,"absent",false]
1 1 [4]
["absent","absent",false,"absent",false]
0 0 []
["absent","absent",false,"absent",false]
[]
[]
has items
read items
["x","y"]
bad source
convert
x
convert
1
convert
2
convert
[0,1]
stop
