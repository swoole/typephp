--TEST--
Integer aggregate callbacks preserve empty arrays, references, overflow, warnings and short circuits
--SKIPIF--
<?php if (PHP_VERSION_ID < 80400) die('skip requires PHP 8.4'); ?>
--FILE--
<?php
declare(strict_types=1);

class AggregateRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "exists $key\n"; return true; }
    public function offsetGet(mixed $key): mixed { echo "get $key\n"; return [1, 2, 3]; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function aggregates(array $rows, int $limit): void
{
    $a = array_map(fn($r) => [
        array_sum($r['scores']), array_product($r['scores']),
        min($r['scores']), max($r['scores']),
        array_sum(array_map('abs', $r['scores'])),
    ], $rows);
    $b = array_filter($rows, static function ($r) use ($limit) {
        return min($r['scores']) >= 0 && max($r['scores']) <= $limit;
    });
    $c = array_map(fn($r) => [array_sum($r['extra'] ?? []), array_product($r['extra'] ?? [])], $rows);
    $k = array_find_key($rows, fn($r, $k) => $k !== 'skip' && array_sum($r['scores']) > 3);
    $n = array_reduce($rows, fn($s, $r) => $s + (max($r['scores']) - min($r['scores'])), 0);
    echo json_encode([$a, array_keys($b), $c, $k, $n]), "\n";
}

function referencedScores(mixed $v): void
{
    $items = [1 => 4, 'x' => &$v, 7 => 100, 8 => 2];
    unset($items[7]);
    aggregates([
        'skip' => ['scores' => $items, 'extra' => null],
        -1 => ['scores' => [0, 4, 2], 'extra' => $items],
        '02' => ['scores' => [9], 'extra' => []],
        9 => ['scores' => [1, 1]],
    ], 5);
}

function main(): void
{
    aggregates([], 1);
    referencedScores(-3);
    $ok = ['scores' => [2, 3]];
    $large = [['scores' => [PHP_INT_MAX, 2]], ['scores' => [PHP_INT_MIN, -1]]];
    $sum = array_map(fn($r) => array_sum($r['scores']), $large);
    $product = array_map(fn($r) => array_product($r['scores']), $large);
    $absolute = array_map(fn($r) => array_sum(array_map('abs', $r['scores'])), $large);
    echo json_encode([is_float($sum[0]), is_float($sum[1]), is_float($product[0]),
        is_float($product[1]), is_float($absolute[1])]), "\n";
    $mixed = [$ok, ['scores' => ['4', 1.5, 2]], ['scores' => [false, true]], $ok];
    echo json_encode(array_map(fn($r) => [array_sum($r['scores']), array_product($r['scores']),
        min($r['scores']), max($r['scores'])], $mixed)), "\n";
    echo json_encode(array_map(fn($r) => array_sum($r['scores']), [$ok, new AggregateRow()])), "\n";
    echo json_encode(array_any([$ok, []], fn($r, $k) => $k === 0 && max($r['scores']) === 3)), "\n";
    try {
        array_map(fn($r) => min($r['scores'] ?? []), [$ok, []]);
    } catch (ValueError $e) {
        echo "empty min\n";
    }
    try {
        array_filter([$ok, ['scores' => []]], fn($r) => max($r['scores']) > 1);
    } catch (ValueError $e) {
        echo "empty max\n";
    }
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    echo json_encode(array_map(fn($r) => array_sum($r['scores']), [$ok, ['scores' => [1, [], 3]]])), "\n";
    try {
        array_map(fn($r) => array_product($r['scores']), [$ok, []]);
    } catch (TypeError $e) {
        echo "missing scores\n";
    }
    restore_error_handler();
}
?>
--EXPECT--
[[],[],[],null,0]
[{"skip":[3,-24,-3,4,9],"-1":[6,0,0,4,6],"02":[9,9,9,9,9],"9":[2,1,1,1,2]},[-1,9],{"skip":[0,1],"-1":[3,-24],"02":[0,1],"9":[0,1]},-1,11]
[true,true,true,true,true]
[[5,6,2,3],[7.5,12,1.5,"4"],[1,0,false,true],[5,6,2,3]]
get scores
[5,6]
true
empty min
empty max
2 array_sum(): Addition is not supported on type array
[5,4]
2 Undefined array key "scores"
missing scores
