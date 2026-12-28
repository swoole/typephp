--TEST--
Array shapes in loops preserve snapshots, fallback order, normalized keys and silent reads
--FILE--
<?php
declare(strict_types=1);

class ShapeSource implements ArrayAccess
{
    public function offsetExists(mixed $k): bool { echo "has $k\n"; return $k !== 'absent'; }
    public function offsetGet(mixed $k): mixed
    {
        echo "read $k\n";
        return $k === 'keys' ? ['a', 'b'] : [1, 2];
    }
    public function offsetSet(mixed $k, mixed $v): void {}
    public function offsetUnset(mixed $k): void {}
}

class LateKey
{
    public function __toString(): string
    {
        echo "convert\n";
        return 'id';
    }
}

function shapeReads(array $rows): void
{
    foreach ($rows as $r) {
        echo array_combine($r['k'], $r['v'])['id'] ?? 'missing', "\n";
        echo json_encode(array_chunk($r['v'], 2)[0] ?? []), "\n";
        echo array_pad($r['v'], -4, 'fill')[2] ?? 'none', "\n";
        var_dump(isset(array_pad($r['v'], 3, null)[2]));
    }
}

function projectShapes(array $rows): void
{
    $out = [];
    foreach ($rows as $result) {
        $out[] = array_chunk($result['values'], 2, true);
        $out[] = array_pad($result['values'], -3, 'x');
        $out[] = array_combine($result['keys'], $result['values']);
        echo count(array_chunk($result['values'], 2)), ' ', count(array_pad($result['absent'] ?? [], 3, null)), ' ',
            count(array_combine($result['keys'], $result['values'])), "\n";
        var_dump(isset(array_chunk($result['values'], 2)[1]));
        echo array_pad($result['values'], 4, -1)[3] ?? 0, ' ',
            array_combine($result['keys'], $result['values'])[7] ?? -1, "\n";
    }
    echo json_encode($out), "\n";
}

function pairedShapes(array $keys, array $rows): void
{
    foreach ($rows as $values) {
        try {
            echo json_encode(array_combine($keys, $values)), "\n";
        } catch (ValueError $e) {
            echo "unequal lengths\n";
        }
        try {
            echo count(array_combine($keys, $values)), "\n";
        } catch (ValueError $e) {
            echo "invalid count\n";
        }
    }
}

function changeShape(mixed $v): void
{
    $rows = [['v' => [1, &$v]]];
    $out = [];
    foreach ($rows as $r) {
        $out[] = array_pad($r['v'], 4, false);
        $out[] = array_chunk($r['v'], 1);
    }
    $v = 'new';
    echo json_encode($out), "\n";
}

function main(): void
{
    $keys = ['7', 'x', '07', 7, 9];
    $values = [1, 2, 'skip', 3, null];
    unset($keys[1], $values[2]);
    projectShapes([['keys' => $keys, 'values' => $values],
        ['keys' => ['id', 'name'], 'values' => ['x' => null, 8 => 2], 'absent' => null],
        ['keys' => [], 'values' => []], new ShapeSource()]);
    pairedShapes(['id', 'id'], [['first', 'last'], [1]]);
    shapeReads([['k' => ['id', new LateKey()], 'v' => [2 => 'old', 4 => 'new']],
        ['k' => ['id', 'id'], 'v' => [1, null]], ['k' => [], 'v' => []]]);
    changeShape('old');
}
?>
--EXPECT--
2 3 3
bool(true)
3 3
1 3 2
bool(false)
0 -1
0 3 0
bool(false)
-1 -1
read values
read values
read keys
read values
read values
1 has absent
3 read keys
read values
2
read values
bool(false)
read values
-1 read keys
read values
-1
[[[1,2],{"3":3,"4":null}],{"0":1,"1":2,"3":3,"4":null},{"7":3,"07":2,"9":null},[{"x":null,"8":2}],{"0":"x","x":null,"1":2},{"id":null,"name":2},[],["x","x","x"],[],[[1,2]],["x",1,2],{"a":1,"b":2}]
{"id":"last"}
1
unequal lengths
invalid count
convert
new
["old","new"]
old
bool(false)
missing
[1,null]
1
bool(false)
missing
[]
fill
bool(false)
[[1,"new",false,false],[[1],["new"]]]
