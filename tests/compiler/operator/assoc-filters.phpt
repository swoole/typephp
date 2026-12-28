--TEST--
Associative array filters compare string values at identical keys and rebuild append indices
--FILE--
<?php
declare(strict_types=1);

class AssocFilterValue
{
    public function __toString(): string { echo "convert\n"; return "same"; }
}

class AssocFilterError
{
    public function __toString(): string { throw new RuntimeException("stop"); }
}

function checkAssocFilters(array $rows): void
{
    $diff = 'array_diff_assoc';
    $intersect = 'array_intersect_assoc';
    foreach ($rows as $r) {
        $d = array_diff_assoc($r['a'], $r['b']);
        $i = array_intersect_assoc($r['a'], $r['b']);
        $dx = $diff($r['a'], $r['b']);
        $ix = $intersect($r['a'], $r['b']);
        if ($d !== $dx || $i !== $ix || key($d) !== key($dx) || key($i) !== key($ix)
            || array_values(array_diff_assoc($r['a'], $r['b'])) !== array_values($dx)
            || array_values(array_intersect_assoc($r['a'], $r['b'])) !== array_values($ix)) {
            echo "wrong result\n";
        }
        echo json_encode([
            count(array_diff_assoc($r['a'], $r['b'])),
            count(array_intersect_assoc($r['a'], $r['b'])),
            isset(array_diff_assoc($r['a'], $r['b'])['x']),
            isset(array_intersect_assoc($r['a'], $r['b'])['x']),
            array_diff_assoc($r['a'], $r['b'])[1] ?? 'missing',
            array_values(array_intersect_assoc($r['a'], $r['b']))[0] ?? 'missing',
        ]), "\n";
        $d[] = $dx[] = 42;
        $i[] = $ix[] = 42;
        if ($d !== $dx || $i !== $ix) {
            echo "wrong next index\n";
        }
    }
}

function checkAssocRefs(mixed $v, mixed $w): void
{
    $a = ['x' => &$v, 4 => &$w];
    $b = ['x' => '2', 4 => '03'];
    foreach ([['a' => $a, 'b' => $b]] as $r) {
        $d = array_diff_assoc($r['a'], $r['b']);
        $i = array_intersect_assoc($r['a'], $r['b']);
        $list = array_values(array_diff_assoc($r['a'], $r['b']));
        $snapshot = array_intersect_assoc($r['a'], $r['b'])['x'] ?? null;
        $v = 7;
        $w = 8;
        echo json_encode([$d, $i, $list, $snapshot]), "\n";
    }
}

function main(): void
{
    checkAssocRefs(2, 3);
    $a = [2 => 'x', 7 => 'z', 10 => 'w', 99 => 't'];
    unset($a[99]);
    next($a);
    checkAssocFilters([
        ['a' => $a, 'b' => []],
        ['a' => $a, 'b' => [2 => 'x', 10 => 'w']],
        ['a' => [], 'b' => [1]],
        ['a' => ['x' => null, 1 => false, 2 => true, 3 => 0], 'b' => ['x' => '', 1 => 0, 2 => '1', 3 => false]],
        ['a' => ['x' => 2, 1 => 2, 3 => '02', 5 => 'a'], 'b' => [1 => '02', 'x' => '2', 3 => 2, 4 => 'a']],
        ['a' => ['x' => '02', 1 => 1.5, 2 => "a\0b", '03' => '3'], 'b' => ['x' => '2', 1 => '1.5', 2 => "a\0c", 3 => '3']],
        ['a' => [-2 => 4, -1 => 5, 5 => 4], 'b' => [-2 => '4', -1 => 7]],
    ]);
    foreach ([[], ['a' => null], ['a' => ['x' => 4]], ['a' => false]] as $r) {
        try {
            echo json_encode(array_diff_assoc($r['a'] ?? [], $r['b'] ?? [])), "\n";
        } catch (TypeError $e) { echo "bad input\n"; }
    }
    foreach ([['a' => ['x' => 1, 'y' => new AssocFilterValue()], 'b' => ['x' => 1, 'y' => 'same']]] as $r) {
        echo (int) isset(array_intersect_assoc($r['a'], $r['b'])['x']), "\n";
        echo json_encode(array_values(array_diff_assoc($r['a'], $r['b']))), "\n";
    }
    foreach ([['a' => [1, 2], 'b' => [0, new AssocFilterError()]]] as $r) {
        try {
            echo array_diff_assoc($r['a'], $r['b'])[0] ?? -1;
        } catch (RuntimeException $e) { echo $e->getMessage(), "\n"; }
    }
}
?>
--EXPECT--
[{"4":8},{"x":7},[8],2]
[3,0,false,false,"missing","missing"]
[1,2,false,false,"missing","x"]
[0,0,false,false,"missing","missing"]
[2,2,false,false,false,"missing"]
[3,1,false,true,2,2]
[3,1,true,false,"missing",1.5]
[2,1,false,false,"missing",4]
[]
[]
{"x":4}
bad input
convert
1
convert
[]
stop
