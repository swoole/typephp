--TEST--
Array transform callbacks preserve keys, value references, strict matches, diagnostics and short circuits
--SKIPIF--
<?php if (PHP_VERSION_ID < 80400) die('skip requires PHP 8.4'); ?>
--FILE--
<?php
declare(strict_types=1);

class TransformRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "exists $key\n"; return true; }
    public function offsetGet(mixed $key): mixed { echo "get $key\n"; return ['tag' => 1, 8 => 2]; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function checkTransforms(array $rows): void
{
    $arrays = array_map(fn($r) => [
        array_keys($r['fields']), array_values($r['fields']),
        array_reverse($r['fields']), array_reverse($r['fields'], true),
        array_keys($r['fields'], 1, true), array_keys($r['fields'], null, true),
        array_keys($r['fields'], '1', true), array_keys($r['fields'], false, true),
    ], $rows);
    $entries = array_map(fn($r) => [
        array_keys($r['fields'])[0] ?? 'missing', array_values($r['fields'])[1] ?? 'missing',
        array_reverse($r['fields'])[0] ?? 'missing', array_reverse($r['fields'], true)[2] ?? 'missing',
        array_keys($r['fields'], 1, true)[1] ?? 'missing', count(array_keys($r['fields'], null, true)),
    ], $rows);
    $keys = 'array_keys';
    $values = 'array_values';
    $reverse = 'array_reverse';
    $bad = 0;
    foreach ($rows as $k => $row) {
        $f = $row['fields'];
        $expected = [
            $keys($f), $values($f), $reverse($f), $reverse($f, true),
            $keys($f, 1, true), $keys($f, null, true), $keys($f, '1', true), $keys($f, false, true),
        ];
        $selected = [
            $expected[0][0] ?? 'missing', $expected[1][1] ?? 'missing',
            $expected[2][0] ?? 'missing', $expected[3][2] ?? 'missing',
            $expected[4][1] ?? 'missing', count($expected[5]),
        ];
        if ($arrays[$k] !== $expected || $entries[$k] !== $selected) {
            ++$bad;
        }
    }
    echo "mismatches ", $bad, "\n";
    $keep = array_filter($rows, fn($r) => isset(array_values($r['fields'])[1]));
    $key = array_find_key($rows, fn($r, $k) => $k !== 'skip' && count(array_keys($r['fields'], 1, true)) > 1);
    $sum = array_reduce($rows, fn($s, $r) => $s + count(array_reverse($r['fields'])), 0);
    $extras = array_map(fn($r) => [array_keys($r['extra'] ?? []), array_values($r['extra'] ?? []),
        array_reverse($r['extra'] ?? []), count(array_keys($r['extra'] ?? [], 1, true))], $rows);
    echo json_encode([array_keys($keep), $key, $sum, $extras]), "\n";
}

function references(mixed $value): void
{
    $rows = [['fields' => [1, &$value]], ['fields' => ['02' => 1, -4 => &$value]]];
    $values = array_map(fn($r) => array_values($r['fields']), $rows);
    $parts = array_map(fn($r) => array_reverse($r['fields']), $rows);
    $kept = array_map(fn($r) => array_reverse($r['fields'], true), $rows);
    $read = array_map(fn($r) => array_values($r['fields'])[1], $rows);
    $keys = array_map(fn($r) => array_keys($r['fields'], 7, true), $rows);
    $value = 9;
    echo json_encode([$values, $parts, $kept, $read, $keys]), "\n";
}

function main(): void
{
    $holes = [2, 1, 3, 4, 1];
    unset($holes[0], $holes[2]);
    checkTransforms([]);
    checkTransforms([
        'skip' => ['fields' => $holes],
        -3 => ['fields' => [1, '1', true, null, false], 'extra' => null],
        '02' => ['fields' => ['01' => 1, 8 => null, 'key' => 1, 2 => 7, -3 => 5, 'end' => 3], 'extra' => $holes],
        5 => ['fields' => ["a\0b" => 3, '' => 2]],
        'none' => ['fields' => []],
    ]);
    references(7);
    $good = ['fields' => [1, 2]];
    $objects = [$good, new TransformRow()];
    echo json_encode(array_map(fn($r) => array_keys($r['fields']), $objects)), "\n";
    echo json_encode(array_any($objects, fn($r, $k) => $k === 0 && isset(array_values($r['fields'])[1]))), "\n";
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    $missing = [$good, []];
    try {
        array_map(fn($r) => array_keys($r['fields']), $missing);
    } catch (TypeError $e) {
        echo "missing keys\n";
    }
    try {
        array_map(fn($r) => array_values($r['fields']), $missing);
    } catch (TypeError $e) {
        echo "missing values\n";
    }
    try {
        array_map(fn($r) => array_reverse($r['fields']), $missing);
    } catch (TypeError $e) {
        echo "missing reverse\n";
    }
    try {
        array_map(fn($r) => array_keys($r['fields'], 1, true), $missing);
    } catch (TypeError $e) {
        echo "missing strict keys\n";
    }
    $short = [$good, ['fields' => []]];
    echo json_encode(array_map(fn($r) => array_values($r['fields'])[0], $short)), "\n";
    echo json_encode(array_map(fn($r) => array_keys($r['fields'])[1], $short)), "\n";
    echo json_encode(array_map(fn($r) => array_reverse($r['fields'])[0], $short)), "\n";
    restore_error_handler();
}
?>
--EXPECT--
mismatches 0
[[],null,0,[]]
mismatches 0
[["skip",-3,5],"02",16,{"skip":[[],[],[],0],"-3":[[],[],[],0],"02":[[1,3,4],[1,4,1],[1,4,1],2],"5":[[],[],[],0],"none":[[],[],[],0]}]
[[[1,9],[1,9]],[[9,1],{"0":9,"02":1}],[{"1":9,"0":1},{"-4":9,"02":1}],[7,7],[[1],[-4]]]
get fields
[[0,1],["tag",8]]
true
2 Undefined array key "fields"
missing keys
2 Undefined array key "fields"
missing values
2 Undefined array key "fields"
missing reverse
2 Undefined array key "fields"
missing strict keys
2 Undefined array key 0
[1,null]
2 Undefined array key 1
[1,null]
2 Undefined array key 0
[2,null]
