--TEST--
Value filters preserve duplicates, shared references, append indices, cursors and ordered fallback
--FILE--
<?php
declare(strict_types=1);

class FilterOffsets implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "has $key\n"; return true; }
    public function offsetGet(mixed $key): mixed { echo "get $key\n"; return $key === 'a' ? [1, 2] : ['2']; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

class FilterText
{
    public function __toString(): string { echo "convert\n"; return 'x'; }
}

class FilterFailure
{
    public function __toString(): string { throw new RuntimeException("stop"); }
}

function checkValueFilters(array $rows): void
{
    $diff = 'array_diff';
    $intersect = 'array_intersect';
    foreach ($rows as $r) {
        $d = array_diff($r['a'], $r['b']);
        $i = array_intersect($r['a'], $r['b']);
        $dx = $diff($r['a'], $r['b']);
        $ix = $intersect($r['a'], $r['b']);
        if ($d !== $dx || $i !== $ix || key($d) !== key($dx) || key($i) !== key($ix)
            || array_values(array_diff($r['a'], $r['b'])) !== array_values($dx)
            || array_values(array_intersect($r['a'], $r['b'])) !== array_values($ix)) {
            echo "wrong projection\n";
        }
        echo json_encode([
            count(array_diff($r['a'], $r['b'])),
            count(array_intersect($r['a'], $r['b'])),
            isset(array_diff($r['a'], $r['b'])[1]),
            isset(array_intersect($r['a'], $r['b'])['x']),
            array_diff($r['a'], $r['b'])[0] ?? 'missing',
            array_values(array_intersect($r['a'], $r['b']))[1] ?? 'missing',
        ]), "\n";
        $d[] = 11;
        $dx[] = 11;
        $i[] = 11;
        $ix[] = 11;
        if ($d !== $dx || $i !== $ix) {
            echo "wrong next index\n";
        }
    }
}

function filterReferences(mixed $v): void
{
    $a = ['x' => &$v, 5 => '02', 7 => '2', 11 => 5];
    unset($a[11]);
    next($a);
    checkValueFilters([['a' => $a, 'b' => [2]], ['a' => $a, 'b' => []]]);
    foreach ([['a' => $a, 'b' => ['2'], 'c' => ['02']]] as $r) {
        $i = array_intersect($r['a'], $r['b']);
        $d = array_diff($r['a'], $r['c']);
        $snapshot = array_intersect($r['a'], $r['b'])['x'] ?? null;
        $list = array_values(array_diff($r['a'], $r['c']));
        $v = 9;
        echo json_encode([$i, $d, $snapshot, $list]), "\n";
    }
}

function main(): void
{
    filterReferences(2);
    $empty = [1, 2];
    unset($empty[0], $empty[1]);
    checkValueFilters([
        ['a' => $empty, 'b' => []],
        ['a' => $empty, 'b' => [2]],
        ['a' => [2, '2', '02', 2, 3], 'b' => ['2', '2']],
        ['a' => [1, 33, 65], 'b' => [1, 33]],
        ['a' => [1, 33, 65], 'b' => [33]],
        ['a' => ['x' => 'A', 5 => 'a', 7 => "x\0b", 8 => "x\0a"], 'b' => ['A', "x\0a"]],
        ['a' => [-4 => 2, -2 => 3, 5 => 4], 'b' => [4]],
        ['a' => [true, '1', null, '', false, 1.5], 'b' => [1, '1.5', '']],
        ['a' => range(1, 43), 'b' => range(0, 40)],
    ]);
    foreach ([[], ['a' => null, 'b' => [2]], new FilterOffsets(), ['a' => false]] as $r) {
        try {
            echo json_encode(array_diff($r['a'] ?? [], $r['b'] ?? [])), "\n";
        } catch (TypeError $e) { echo "bad source\n"; }
    }
    foreach ([['a' => ['x', 'y', new FilterText()], 'b' => ['x']]] as $r) {
        echo (int) isset(array_diff($r['a'], $r['b'])[1]), "\n";
        echo json_encode(array_values(array_diff($r['a'], $r['b']))), "\n";
    }
    foreach ([['a' => [1, 2], 'b' => [1, new FilterFailure()]]] as $r) {
        try {
            echo array_intersect($r['a'], $r['b'])[0] ?? 'missing';
        } catch (RuntimeException $e) { echo $e->getMessage(), "\n"; }
    }
}
?>
--EXPECT--
[1,2,false,true,"missing","2"]
[3,0,false,false,"missing","missing"]
[{"x":9,"7":"2"},{"x":9,"7":"2"},2,[9,"2"]]
[0,0,false,false,"missing","missing"]
[0,0,false,false,"missing","missing"]
[2,3,false,false,"missing","2"]
[1,2,false,false,"missing",33]
[2,1,false,false,1,"missing"]
[2,2,false,true,"missing","x\u0000a"]
[2,1,false,false,"missing","missing"]
[0,6,false,false,"missing","1"]
[3,40,false,false,"missing",2]
[]
[]
has a
get a
has b
get b
[1]
bad source
convert
1
convert
["y"]
stop
