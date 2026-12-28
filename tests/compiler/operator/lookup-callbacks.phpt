--TEST--
Captured lookup tables in callbacks preserve key conversion, nulls, references, short circuits and missing-key diagnostics
--SKIPIF--
<?php if (PHP_VERSION_ID < 80400) die('skip requires PHP 8.4'); ?>
--FILE--
<?php
declare(strict_types=1);

class LookupWarnings
{
    public static int $nullKeys = 0;
}

function lookups(array $rows, array $table): void
{
    $a = array_filter($rows, fn($r) => isset($table[$r['id']]));
    $b = array_filter($rows, static function ($r) use ($table) { return empty($table[$r['id']]); });
    $c = array_map(fn($r) => $table[$r['id']] ?? 10, $rows);
    $d = array_map(fn($r) => $table[$r['extra'] ?? 'none'] ?? 7, $rows);
    $k = array_find_key($rows, fn($r, $key) => isset($table[$key]) && !empty($table[$r['id']]));
    $sum = array_reduce($rows, fn($s, $r) => $s + ($table[$r['id']] ?? 10) * $r['qty'], 0);
    echo json_encode([array_keys($a), array_keys($b), $c, $d, $k, $sum]), "\n";
}

function main(): void
{
    lookups([], []);
    $rows = [
        'a' => ['id' => '2', 'qty' => 2, 'extra' => null],
        '02' => ['id' => '02', 'qty' => 3],
        -1 => ['id' => -1, 'qty' => 4, 'extra' => '02'],
        'z' => ['id' => "x\0y", 'qty' => 1, 'extra' => '2'],
        5 => ['id' => 5, 'qty' => 1],
    ];
    $holder = [4];
    $table = [2 => null, '02' => &$holder[0], -1 => 0, "x\0y" => 6, 'none' => 9];
    lookups($rows, $table);
    $snapshot = array_map(fn($r) => $table[$r['id']] ?? 0, $rows);
    $holder[0] = 11;
    echo json_encode($snapshot), "\n";
    lookups($rows, $table);
    $bad = [['id' => '02'], ['id' => []]];
    echo json_encode(array_any($bad, fn($r, $k) => $k >= 0 && isset($table[$r['id']]))), "\n";
    try {
        echo json_encode(array_map(fn($r) => $table[$r['id']] ?? 0, $bad)), "\n";
    } catch (TypeError $e) {
        echo "invalid key\n";
    }
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        if ($level === E_DEPRECATED && str_starts_with($message, 'Using null as an array offset')) {
            ++LookupWarnings::$nullKeys;
            return true;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    $missing = [['id' => 5], []];
    echo json_encode(array_map(fn($r) => isset($table[$r['id']]), $missing)), "\n";
    echo json_encode(array_map(fn($r) => $table[$r['id']] ?? 0, $missing)), "\n";
    $direct = [['id' => '02'], ['id' => '2'], ['id' => 'missing']];
    echo json_encode(array_map(fn($r) => $table[$r['id']], $direct)), "\n";
    echo json_encode(array_map(fn($r) => empty($table[$r['id']]), $missing)), "\n";
    $ids = ['2', '02', 'absent'];
    echo json_encode(array_map(fn($id) => $table[$id], $ids)), "\n";
    echo json_encode(array_map(fn($r) => $table[$r['id'] ?? 'none'], $missing)), "\n";
    restore_error_handler();
    var_dump(LookupWarnings::$nullKeys === (PHP_VERSION_ID >= 80500 ? 3 : 0));
}
?>
--EXPECT--
[[],[],[],[],null,0]
[["02",-1,"z"],["a",-1,5],{"a":10,"02":4,"-1":0,"z":6,"5":10},{"a":9,"02":9,"-1":4,"z":7,"5":9},"02",48]
{"a":0,"02":4,"-1":0,"z":6,"5":0}
[["02",-1,"z"],["a",-1,5],{"a":10,"02":11,"-1":0,"z":6,"5":10},{"a":9,"02":9,"-1":11,"z":7,"5":9},"02",69]
true
invalid key
2 Undefined array key "id"
[false,false]
2 Undefined array key "id"
[0,0]
2 Undefined array key "missing"
[11,null,null]
2 Undefined array key "id"
[true,true]
2 Undefined array key "absent"
[null,11,null]
2 Undefined array key 5
[null,9]
bool(true)
