--TEST--
First and last values in callbacks preserve nulls, key types, slice order, references and callback replay
--SKIPIF--
<?php if (PHP_VERSION_ID < 80500) die('skip requires PHP 8.5'); ?>
--FILE--
<?php
declare(strict_types=1);

class EndpointOffsets implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "exists $key\n"; return $key === 'a'; }
    public function offsetGet(mixed $key): mixed { echo "get $key\n"; return ['x' => 7, -2 => 9]; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function checkEndpoints(array $rows, int $offset, int $target): void
{
    $first = 'array_first';
    $last = 'array_last';
    $slice = 'array_slice';
    $keys = 'array_keys';
    $expected = [];
    $selected = [];
    $sum = 0;
    foreach ($rows as $k => $r) {
        $a = $r['a'];
        $expected[$k] = [
            $first($a), $last($a), $first($keys($a)), $last($keys($a, 1, true)),
            $first($keys($a, null, true)), $last($slice($a, $offset, -1, true)),
            $first($slice($a, -2, 1)), $last($a), $first($a), $last($r['extra'] ?? []) ?? 'empty',
        ];
        if ($first($a) === $target || $last($a) === null) {
            $selected[] = $k;
        }
        $sum += $first($slice($a, 1)) ?? 0;
    }
    $seen = array_map(static function (array $r) use ($offset): array {
        return [
            array_first($r['a']), array_last($r['meta']['a']), array_first(array_keys($r['a'])),
            array_last(array_keys($r['a'], 1, true)), array_first(array_keys($r['a'], null, true)),
            array_last(array_slice($r['a'], $offset, -1, true)), array_first(array_slice($r['a'], -2, 1)),
            array_first(array_reverse($r['a'])), array_first(array_values($r['a'])),
            array_last($r['extra'] ?? []) ?? 'empty',
        ];
    }, $rows);
    $matched = array_filter($rows, static function ($r) use ($target) {
        return array_first($r['a']) === $target || array_last($r['a']) === null;
    });
    $total = array_reduce($rows, fn($s, $r) => $s + (array_first(array_slice($r['a'], 1)) ?? 0), 0);
    echo json_encode([$expected === $seen, $selected === array_keys($matched), $sum === $total]), "\n";
}

function referenceEndpoints(mixed $n): void
{
    $a = ['first' => &$n, 2 => 8, 'last' => &$n];
    next($a);
    $rows = [['a' => $a]];
    $pair = array_map(fn($r) => [array_first($r['a']), array_last($r['a'])], $rows);
    $keys = array_map(fn($r) => array_last(array_keys($r['a'], 4, true)), $rows);
    $n = 99;
    echo json_encode([$pair, $keys, key($a), current($a)]), "\n";
}

function replayEndpoints(array $rows): void
{
    echo json_encode(array_map(fn($r) => array_first($r['a']), $rows)), "\n";
    echo json_encode(array_map(fn($r) => array_last($r['a'] ?? []) ?? 42, $rows)), "\n";
    echo json_encode(array_reduce($rows, fn($s, $r) => $s + (array_last($r['a']) ?? 0), 0)), "\n";
    echo json_encode(array_keys(array_filter($rows, fn($r) => array_first($r['a']) === 7))), "\n";
}

function main(): void
{
    $holes = [1, 2, 3, 4, 5, 6, 7];
    unset($holes[0], $holes[2], $holes[4], $holes[6]);
    $sets = [[], [8], $holes, [1, 2, 3, 4], ['x' => 1, 2 => 9, -7 => 2, '02' => 0],
        ['x' => null, '02' => 4], ["a\0b" => 1, '' => 8, 0 => 6, 2 => null],
        [false, 2, true], [0, 'x' => '1', 2 => true, -8 => 1, '02' => false, 3 => null]];
    $rows = [];
    foreach ($sets as $k => $a) {
        $r = ['a' => $a, 'meta' => ['a' => $a]];
        if ($k % 3) {
            $r['extra'] = $k % 2 ? null : $a;
        }
        $rows['r' . $k] = $r;
    }
    checkEndpoints([], 0, 1);
    checkEndpoints($rows, 1, 1);
    checkEndpoints($rows, -3, 0);
    referenceEndpoints(4);
    $good = ['a' => ['x' => 2, -4 => 4]];
    replayEndpoints([$good, new EndpointOffsets()]);
    $short = [$good, []];
    echo json_encode([
        array_any($short, fn($r, $k) => array_last($r['a']) === 4),
        array_all($short, fn($r, $k) => array_first($r['a']) !== 2),
        array_find_key($short, fn($r, $k) => $k === 0 && array_last($r['a']) === 4),
        array_find($short, fn($r, $k) => array_first($r['a']) === 2),
    ]), "\n";
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    try {
        array_map(fn($r) => array_first($r['a']), $short);
    } catch (TypeError $e) {
        echo "missing source\n";
    }
    $bad = [$good, ['a' => false]];
    try {
        array_filter($bad, fn($r) => array_last($r['a'] ?? []) === null);
    } catch (TypeError $e) {
        echo "invalid source\n";
    }
    $empty = [$good, ['a' => []]];
    try {
        array_map(fn(array $r): int => array_last($r['a']), $empty);
    } catch (TypeError $e) {
        echo "invalid result\n";
    }
    restore_error_handler();
}
?>
--EXPECT--
[true,true,true]
[true,true,true]
[true,true,true]
[[[4,4]],["last"],2,8]
get a
[2,7]
exists a
get a
[4,9]
get a
13
get a
[1]
[true,false,0,{"a":{"x":2,"-4":4}}]
2 Undefined array key "a"
missing source
invalid source
invalid result
