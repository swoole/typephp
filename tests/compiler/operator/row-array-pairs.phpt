--TEST--
Two-array builtins in loops preserve key selection, order, aliases, optional fields and warnings
--FILE--
<?php
declare(strict_types=1);

class PairOffsets implements ArrayAccess
{
    public array $fields = ['x' => 7, 2 => 9];

    public function offsetExists(mixed $key): bool { echo "exists $key\n"; return $key !== 'missing'; }
    public function offsetGet(mixed $key): mixed
    {
        echo "get $key\n";
        if ($key === 'b') {
            $this->fields['x']++;
            return ['x' => null];
        }
        return $this->fields;
    }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function checkRowPairs(array $rows, array $mask): void
{
    $intersect = 'array_intersect_key';
    $diff = 'array_diff_key';
    $merge = 'array_merge';
    $replace = 'array_replace';
    $bad = 0;
    foreach ($rows as $r) {
        $a = $r['a'];
        $b = $r['b'];
        $common = $intersect($a, $b);
        $other = $diff($a, $b);
        $joined = $merge($a, $b);
        $patched = $replace($a, $b);
        if (array_intersect_key($r['a'], $r['b']) !== $common || array_diff_key($r['a'], $r['b']) !== $other
            || array_merge($r['a'], $r['b']) !== $joined || array_replace($r['a'], $r['b']) !== $patched
            || array_intersect_key($r['meta']['a'], $mask) !== $intersect($a, $mask)
            || array_diff_key($mask, $r['b']) !== $diff($mask, $b)) {
            ++$bad;
        }
        if (count(array_intersect_key($r['a'], $r['b'])) !== count($common)
            || count(array_diff_key($r['a'], $r['b'])) !== count($other)
            || count(array_merge($r['a'], $r['b'])) !== count($joined)
            || count(array_replace($r['a'], $r['b'])) !== count($patched)) {
            ++$bad;
        }
        $seen = [
            array_intersect_key($r['a'], $r['b'])['x'] ?? 'none',
            array_diff_key($r['a'], $r['b'])[2] ?? 'none',
            array_merge($r['a'], $r['b'])[1] ?? 'none',
            array_replace($r['a'], $r['b'])['02'] ?? 'none',
            isset(array_diff_key($r['a'], $r['b'])['x']),
            isset(array_intersect_key($r['a'], $r['b'])[2]),
        ];
        if ($seen !== [$common['x'] ?? 'none', $other[2] ?? 'none', $joined[1] ?? 'none',
            $patched['02'] ?? 'none', isset($other['x']), isset($common[2])]) {
            ++$bad;
        }
    }
    echo "mismatches ", $bad, "\n";
}

function sharedPairs(mixed $v): void
{
    $rows = [['a' => ['x' => &$v, 2 => &$v], 'b' => ['x' => null]]];
    $out = [];
    foreach ($rows as $r) {
        $out[] = array_intersect_key($r['a'], $r['b']);
        $out[] = array_diff_key($r['a'], $r['b']);
        $out[] = array_replace($r['a'], $r['b']);
        $out[] = array_merge($r['a'], $r['b']);
        $out[] = array_diff_key($r['a'], $r['b'])[2] ?? 0;
    }
    $v = 8;
    echo json_encode($out), "\n";
}

function main(): void
{
    $holes = [1, 2, 3, 4, 5];
    unset($holes[1], $holes[3]);
    $sets = [[], [8], $holes, ['x' => 3, 2 => 9, -7 => 2, '02' => 0], ['x' => null, '02' => 4],
        ["a\0b" => 1, '' => 8, 0 => 6, 2 => null], [1, 2, 3], ['x' => false, 'nested' => [5], -7 => 4]];
    $rows = [];
    foreach ($sets as $a) {
        foreach ($sets as $b) {
            $rows[] = ['a' => $a, 'b' => $b, 'meta' => ['a' => $a]];
        }
    }
    checkRowPairs($rows, ['x' => null, 2 => false, -7 => null]);
    sharedPairs(7);
    $mask = ['x' => true];
    foreach ([['a' => ['x' => 9], 'b' => ['x' => null]], new PairOffsets()] as $r) {
        echo json_encode(array_intersect_key($r['a'], $r['b'])), "\n";
        echo count(array_merge($r['a'], $r['b'])), "\n";
        echo array_intersect_key($r['a'], $r['b'])['x'] ?? -1, "\n";
        echo (int)isset(array_diff_key($r['a'], $r['b'])[2]), "\n";
        echo count(array_diff_key($r['missing'] ?? [], $mask)), "\n";
    }
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    foreach ([[], ['a' => null], ['a' => false], ['a' => ['x' => 1, 3 => 4]]] as $r) {
        try {
            echo json_encode(array_diff_key($r['a'] ?? [], $mask)), "\n";
        } catch (TypeError $e) {
            echo "invalid optional\n";
        }
        try {
            echo count(array_intersect_key($r['a'], $mask)), "\n";
        } catch (TypeError $e) {
            echo "invalid count\n";
        }
        try {
            echo array_replace($mask, $r['a'])['x'] ?? -1, "\n";
        } catch (TypeError $e) {
            echo "invalid read\n";
        }
    }
    restore_error_handler();
}
?>
--EXPECT--
mismatches 0
[{"x":8},{"2":8},{"x":null,"2":8},{"x":null,"0":8},7]
{"x":9}
1
9
0
0
get a
get b
{"x":7}
get a
get b
2
get a
get b
9
get a
get b
1
exists missing
0
[]
2 Undefined array key "a"
invalid count
2 Undefined array key "a"
invalid read
[]
invalid count
invalid read
invalid optional
invalid count
invalid read
{"3":4}
1
1
