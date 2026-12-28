--TEST--
Loop boundary reads preserve order, references, cursor position, short circuiting and null offset diagnostics
--SKIPIF--
<?php if (PHP_VERSION_ID < 80500) die('skip requires PHP 8.5'); ?>
--FILE--
<?php
declare(strict_types=1);

class BoundaryOffsets implements ArrayAccess
{
    public int $n = 0;
    public function offsetExists(mixed $key): bool { echo "exists $key\n"; return $key === 'a'; }
    public function offsetGet(mixed $key): mixed { echo "get $key\n"; return ['id' => ++$this->n, -3 => 5]; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function checkBoundaries(array $rows): void
{
    $first = 'array_first';
    $last = 'array_last';
    $keys = 'array_keys';
    $slice = 'array_slice';
    $bad = 0;
    foreach ($rows as $r) {
        $a = $r['a'];
        $seen = [
            array_first($r['a']), array_last($r['meta']['a']),
            array_first($r['a']) ?? 'empty', array_last($r['a']) ?? 'empty',
            array_first(array_keys($r['a'])), array_last(array_keys($r['a'])),
            array_first(array_keys($r['a'], 1, true)), array_last(array_keys($r['a'], null, true)),
            array_first(array_reverse($r['a'])), array_last(array_reverse($r['a'], true)),
            array_first(array_values($r['a'])), array_last(array_values($r['a'])),
            array_first(array_slice($r['a'], -4, -1)), array_last(array_slice($r['a'], 1, 3, true)),
            array_last(array_slice($r['a'], -2, null)), array_first(array_slice($r['a'], 10, 1)),
        ];
        $expected = [
            $first($a), $last($a), $first($a) ?? 'empty', $last($a) ?? 'empty',
            $first($keys($a)), $last($keys($a)),
            $first($keys($a, 1, true)), $last($keys($a, null, true)),
            $last($a), $first($a), $first($a), $last($a),
            $first($slice($a, -4, -1)), $last($slice($a, 1, 3, true)),
            $last($slice($a, -2, null)), null,
        ];
        if ($seen !== $expected) {
            ++$bad;
        }
        if ($a && (($r['a'][array_key_first($r['a'])] ?? 'none') !== ($first($a) ?? 'none')
            || ($r['meta']['a'][array_key_last($r['meta']['a'])] ?? 'none') !== ($last($a) ?? 'none')
            || isset($r['a'][array_key_first($r['a'])]) !== ($first($a) !== null)
            || isset($r['a'][array_key_last($r['a'])]) !== ($last($a) !== null))) {
            ++$bad;
        }
    }
    echo "mismatches ", $bad, "\n";
}

function refsAndCursor(mixed $n): void
{
    $a = ['start' => &$n, 3 => 9, 'end' => &$n];
    next($a);
    $rows = [['a' => $a]];
    $out = [];
    foreach ($rows as $r) {
        $out[] = array_first($a);
        $out[] = array_last($r['a']);
        $out[] = array_last(array_slice($r['a'], -1));
        $out[] = $a[array_key_first($a)] ?? 0;
        $out[] = $r['a'][array_key_last($r['a'])] ?? 0;
    }
    $n = 99;
    echo json_encode($out), ' ', key($a), ' ', current($a), "\n";
}

function sumBoundaries(array $rows): void
{
    $head = 0;
    $tail = 0;
    foreach ($rows as $r) {
        $head += array_first($r['a']) ?? 4;
        $tail += array_last($r['extra'] ?? []) ?? 3;
    }
    echo "sums ", $head, ' ', $tail, "\n";
}

function main(): void
{
    $holes = [1, 2, 3, 4, 5, 6, 7];
    unset($holes[0], $holes[2], $holes[4], $holes[6]);
    $sets = [[], [8], $holes, [1, 2, 3, 4], ['x' => 1, 2 => 9, -7 => 2, '02' => 0],
        ['x' => null, '02' => 4], ["a\0b" => 1, '' => 8, 0 => 6, 2 => null],
        [false, 'nested' => [5]], [0, 'x' => '1', 2 => true, -8 => 1, '02' => false, 3 => null]];
    $rows = [];
    foreach ($sets as $a) {
        $rows[] = ['a' => $a, 'meta' => ['a' => $a]];
    }
    checkBoundaries($rows);
    refsAndCursor(7);
    sumBoundaries([
        ['a' => [1, 2], 'extra' => ['x' => 6]],
        ['a' => [], 'extra' => null],
        ['a' => [null, 3], 'extra' => [null]],
        ['a' => ['12'], 'extra' => [false]],
        ['a' => [true, 8]],
        new BoundaryOffsets(),
    ]);
    $n = 0;
    foreach ([[], ['a' => null], ['a' => [0, 4]], new BoundaryOffsets()] as $r) {
        echo json_encode([array_key_first($r['a'] ?? []), array_key_last($r['a'] ?? []),
            array_first($r['a'] ?? []) ?? ++$n, array_last($r['a'] ?? []) ?? ++$n]), "\n";
    }
    echo "defaults ", $n, "\n";
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    foreach ([['a' => []], [], ['a' => false], new BoundaryOffsets()] as $r) {
        try {
            echo $r['a'][array_key_first($r['a'])] ?? 42, "\n";
            echo (int)isset($r['a'][array_key_last($r['a'])]), "\n";
        } catch (TypeError $e) {
            echo "invalid key\n";
        }
        try {
            echo array_first($r['a']) ?? 42, "\n";
        } catch (TypeError $e) {
            echo "invalid source\n";
        }
        try {
            echo array_last(array_slice($r['a'] ?? [], -1)) ?? 42, "\n";
        } catch (TypeError $e) {
            echo "invalid slice\n";
        }
    }
    restore_error_handler();
}
?>
--EXPECT--
mismatches 0
[7,7,7,7,7] 3 9
get a
exists extra
sums 23 18
[null,null,1,2]
[null,null,3,4]
[0,1,0,4]
exists a
get a
exists a
get a
exists a
get a
exists a
get a
["id",-3,3,5]
defaults 4
8192 Using null as an array offset is deprecated, use an empty string instead
42
8192 Using null as an array offset is deprecated, use an empty string instead
0
42
42
2 Undefined array key "a"
invalid key
2 Undefined array key "a"
invalid source
42
invalid key
invalid source
invalid slice
get a
exists a
get a
2
get a
exists a
get a
1
get a
5
exists a
get a
5
