--TEST--
Array projections in loops preserve live offsets, mixed keys, references and source diagnostics
--FILE--
<?php
declare(strict_types=1);

class ViewOffsets implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "exists $key\n"; return $key === 'a'; }
    public function offsetGet(mixed $key): mixed { echo "get $key\n"; return ['x' => 7, 2 => 9]; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function checkViews(array $rows): void
{
    $keys = 'array_keys';
    $values = 'array_values';
    $slice = 'array_slice';
    $reverse = 'array_reverse';
    $bad = 0;
    foreach ($rows as $r) {
        $a = $r['a'];
        $tail = $slice($a, -4, -1);
        $keep = $slice($a, 1, null, true);
        $rev = $reverse($a);
        $match = $keys($a, 1, true);
        $plain = $values($a);
        $seen = [
            array_slice($r['a'], -4, -1)[0] ?? -1,
            array_slice($r['a'], -4, -1)['x'] ?? -1,
            array_slice($r['a'], 1, null, true)[2] ?? -1,
            isset(array_slice($r['a'], 1, null, true)['02']),
            array_reverse($r['a'])[1] ?? -1,
            array_reverse($r['a'])['x'] ?? -1,
            isset(array_reverse($r['a'], true)[2]),
            array_values($r['meta']['a'])[1] ?? -1,
            array_keys($r['a'], 1, true)[0] ?? 'none',
            isset(array_keys($r['a'], null, true)[0]),
        ];
        if ($seen !== [$tail[0] ?? -1, $tail['x'] ?? -1, $keep[2] ?? -1, isset($keep['02']),
            $rev[1] ?? -1, $rev['x'] ?? -1, isset($a[2]), $plain[1] ?? -1,
            $match[0] ?? 'none', in_array(null, $a, true)]) {
            ++$bad;
        }
        if (count(array_slice($r['a'], 1, null, true)) !== count($keep)
            || count(array_keys($r['a'], '1', true)) !== count($keys($a, '1', true))
            || count(array_reverse($r['a'], true)) !== count($a)
            || array_keys($r['a']) !== $keys($a)
            || array_values($r['a']) !== $plain
            || array_keys($r['a'], 1, true) !== $match
            || array_reverse($r['a'], true) !== $reverse($a, true)
            || array_slice($r['a'], 1, null, true) !== $keep) {
            ++$bad;
        }
        $out = array_values($r['extra'] ?? []);
        $out[] = 88;
        $plain[] = 88;
        if ($out !== $plain || $r['a'] !== $a) {
            ++$bad;
        }
    }
    echo "mismatches ", $bad, "\n";
}

function viewReferences(mixed $n): void
{
    $rows = [['a' => ['x' => &$n, 2 => &$n]]];
    $out = [];
    foreach ($rows as $r) {
        $out[] = array_slice($r['a'], 0, null, true);
        $out[] = array_reverse($r['a'], true);
        $out[] = array_values($r['a'])[0] ?? 0;
        $out[] = array_slice($r['a'], 0)['x'] ?? 0;
    }
    $n = 9;
    echo json_encode($out), "\n";
}

function main(): void
{
    $holes = [1, 2, 3, 4, 5];
    unset($holes[1], $holes[3]);
    $sets = [[], [8], $holes, ['x' => 3, 2 => 9, -7 => 2, '02' => 0], ['x' => null, '02' => 4],
        ["a\0b" => 1, '' => 8, 0 => 6, 2 => null], [1, 2, 3], ['x' => false, 'nested' => [5], -7 => 4],
        [0, 'x' => '1', 2 => true, -8 => 1, '02' => false, 3 => null]];
    $rows = [];
    foreach ($sets as $a) {
        $rows[] = ['a' => $a, 'extra' => $a, 'meta' => ['a' => $a]];
    }
    checkViews($rows);
    viewReferences(7);
    foreach ([[], ['a' => null], new ViewOffsets()] as $r) {
        echo json_encode(array_values($r['a'] ?? [])), "\n";
        echo array_slice($r['a'] ?? [], 0, 2)['x'] ?? -1, "\n";
        echo (int)isset(array_reverse($r['missing'] ?? [])['x']), "\n";
        echo count(array_keys($r['a'] ?? [], 7, true)), "\n";
    }
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    foreach ([[], ['a' => null], ['a' => false], new ViewOffsets()] as $r) {
        try {
            echo array_reverse($r['a'])['x'] ?? -1, "\n";
        } catch (TypeError $e) {
            echo "invalid read\n";
        }
        try {
            echo count(array_slice($r['a'], -1, null, true)), "\n";
        } catch (TypeError $e) {
            echo "invalid count\n";
        }
        try {
            echo (int)isset(array_values($r['a'] ?? [])[1]), "\n";
        } catch (TypeError $e) {
            echo "invalid optional\n";
        }
    }
    restore_error_handler();
}
?>
--EXPECT--
mismatches 0
[{"x":9,"2":9},{"2":9,"x":9},7,7]
[]
-1
0
0
[]
-1
0
0
exists a
get a
[7,9]
exists a
get a
7
exists missing
0
exists a
get a
1
2 Undefined array key "a"
invalid read
2 Undefined array key "a"
invalid count
0
invalid read
invalid count
0
invalid read
invalid count
invalid optional
get a
7
get a
1
exists a
get a
1
