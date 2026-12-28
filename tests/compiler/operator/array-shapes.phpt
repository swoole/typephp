--TEST--
Array callback chunks, padding and paired columns preserve keys, errors and short circuits
--FILE--
<?php
declare(strict_types=1);

class ShapeKey
{
    public function __toString(): string
    {
        echo "convert\n";
        return "key";
    }
}

function shapes(array $rows): void
{
    echo json_encode(array_map(fn($r) => array_chunk($r['v'] ?? [], 2), $rows)), "\n";
    echo json_encode(array_map(fn($r) => array_chunk($r['v'] ?? [], 2, true), $rows)), "\n";
    echo json_encode(array_map(fn($r) => array_pad($r['v'] ?? [], -3, 'x'), $rows)), "\n";
    echo json_encode(array_map(fn($r) => array_pad($r['v'] ?? [], 4, null), $rows)), "\n";
    echo json_encode(array_map(fn($r) => count(array_chunk($r['v'] ?? [], PHP_INT_MAX)), $rows)), "\n";
    echo json_encode(array_map(fn($r) => count(array_pad($r['v'] ?? [], -3, -1)), $rows)), "\n";
    echo json_encode(array_map(fn($r) => array_combine($r['k'] ?? [], $r['v'] ?? []), $rows)), "\n";
    echo json_encode(array_map(fn($r) => count(array_combine($r['k'] ?? [], $r['v'] ?? [])), $rows)), "\n";
}

function paired(array $rows): void
{
    var_dump(array_any($rows, fn($r, $k) => count(array_combine($r['k'], $r['v'])) === 1));
    try {
        array_map(fn($r) => array_combine($r['k'], $r['v']), $rows);
    } catch (ValueError $e) {
        echo "mismatch\n";
    }
    try {
        array_map(fn($r) => count(array_chunk($r['v'], 0)), $rows);
    } catch (ValueError $e) {
        echo "invalid width\n";
    }
}

function refShape(mixed $v): void
{
    $rows = [['v' => [1, &$v]]];
    $groups = array_map(fn($r) => array_chunk($r['v'], 1), $rows);
    $padded = array_map(fn($r) => array_pad($r['v'], 3, 0), $rows);
    $v = 'changed';
    echo json_encode([$groups, $padded]), "\n";
}

function main(): void
{
    $keys = ['7', 'unused', 7, '07', -1];
    $values = [1, 'ignore', 'two', 3, null];
    unset($keys[1], $values[1]);
    shapes([4 => ['k' => $keys, 'v' => $values], 'b' => ['k' => ['p', 'q'], 'v' => [9 => 2, 'id' => 5]],
        'c' => ['k' => null], 'd' => []]);
    shapes([['k' => ['a'], 'v' => [1]], ['k' => [new ShapeKey()], 'v' => [2]]]);
    paired([['k' => ['a'], 'v' => [1]], ['k' => ['b'], 'v' => []]]);
    refShape('original');
}
?>
--EXPECT--
{"4":[[1,"two"],[3,null]],"b":[[2,5]],"c":[],"d":[]}
{"4":[{"0":1,"2":"two"},{"3":3,"4":null}],"b":[{"9":2,"id":5}],"c":[],"d":[]}
{"4":{"0":1,"2":"two","3":3,"4":null},"b":{"0":"x","1":2,"id":5},"c":["x","x","x"],"d":["x","x","x"]}
{"4":{"0":1,"2":"two","3":3,"4":null},"b":{"0":2,"id":5,"1":null,"2":null},"c":[null,null,null,null],"d":[null,null,null,null]}
{"4":1,"b":1,"c":0,"d":0}
{"4":4,"b":3,"c":3,"d":3}
{"4":{"7":"two","07":3,"-1":null},"b":{"p":2,"q":5},"c":[],"d":[]}
{"4":3,"b":2,"c":0,"d":0}
[[[1]],[[2]]]
[[[1]],[[2]]]
[["x","x",1],["x","x",2]]
[[1,null,null,null],[2,null,null,null]]
[1,1]
[3,3]
convert
[{"a":1},{"key":2}]
convert
[1,1]
bool(true)
mismatch
invalid width
[[[[1],["changed"]]],[[1,"changed",0]]]
