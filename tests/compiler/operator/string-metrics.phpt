--TEST--
Callback substring counts and integer comparisons preserve binary data, non-overlap, signed results and diagnostics
--SKIPIF--
<?php if (PHP_VERSION_ID < 80400) die('skip requires PHP 8.4'); ?>
--FILE--
<?php
declare(strict_types=1);

class MetricRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "exists $key\n"; return true; }
    public function offsetGet(mixed $key): mixed { echo "get $key\n"; return $key === 'path' ? 'xyxyx' : 'xy'; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function stringMeasures(array $rows, string $needle): void
{
    $a = array_map(fn($r) => [
        substr_count($r['path'], $r['token']),
        strcmp($r['path'], $r['token']),
        strcasecmp($r['path'], $r['token']),
    ], $rows);
    // Only the sign of a nonzero comparison is portable across C libraries.
    foreach ($a as $i => $entry) {
        $a[$i] = [$entry[0], $entry[1] <=> 0, $entry[2] <=> 0];
    }
    $b = array_filter($rows, fn($r) => substr_count($r['path'], $r['token']) > substr_count($r['path'], $needle));
    $c = array_map(static function ($r) use ($needle) { return 1 + substr_count($r['note'] ?? '', $needle); }, $rows);
    $d = array_map(fn($r) => 0 > strcmp($r['path'], $r['token']) || strcasecmp($r['path'], 'AX') === 0, $rows);
    $key = array_find_key($rows, fn($r, $k) => $k !== 'skip' && substr_count($r['path'], $r['token']) >= 2);
    $n = array_reduce($rows, fn($s, $r) => $s + substr_count($r['path'], $needle) + (strcasecmp($r['path'], $r['token']) < 0 ? 1 : 0), 0);
    echo json_encode([$a, array_keys($b), $c, $d, $key, $n]), "\n";
}

function main(): void
{
    stringMeasures([], '');
    stringMeasures([
        'skip' => ['path' => 'aaaaa', 'token' => 'aa', 'note' => null],
        7 => ['path' => '', 'token' => 'xyz'],
        -2 => ['path' => "\0x\0x\0", 'token' => "\0x", 'note' => "\0\0"],
        '02' => ['path' => 'ax', 'token' => 'AX'],
        30 => ['path' => "\xff", 'token' => "\x01"],
    ], "\0");
    $good = ['path' => 'abab', 'token' => 'ab'];
    echo json_encode(array_map(fn($r) => substr_count($r['path'], $r['token']), [$good, new MetricRow()])), "\n";
    $keys = ['aa' => 'aaaaa', 'x' => 'abc'];
    echo json_encode(array_find_key($keys, fn($v, $k) => substr_count($v, $k) === 2)), "\n";
    $bad = [$good, ['path' => 'abc', 'token' => '']];
    echo json_encode(array_any($bad, fn($r, $k) => $k >= 0 && substr_count($r['path'], $r['token']) === 2)), "\n";
    echo json_encode(array_map(fn($r) => $r['token'] === '' ? 0 : substr_count($r['path'], $r['token']), $bad)), "\n";
    try {
        array_map(fn($r) => substr_count($r['path'], $r['token']), $bad);
    } catch (ValueError $e) {
        echo "empty needle\n";
    }
    try {
        array_map(fn($r) => strcmp($r['path'], $r['token']), [$good, ['path' => '', 'token' => []]]);
    } catch (TypeError $e) {
        echo "invalid comparison\n";
    }
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    try {
        array_map(fn($r) => substr_count($r['path'], $r['token']), [$good, []]);
    } catch (TypeError $e) {
        echo "missing arguments\n";
    }
    restore_error_handler();
}
?>
--EXPECT--
[[],[],[],[],null,0]
[{"skip":[2,1,1],"7":[0,-1,-1],"-2":[2,1,1],"02":[0,1,0],"30":[0,1,1]},["skip"],{"skip":1,"7":1,"-2":3,"02":1,"30":1},{"skip":false,"7":true,"-2":false,"02":true,"30":false},-2,4]
get path
get token
[2,2]
"aa"
true
[2,0]
empty needle
invalid comparison
2 Undefined array key "path"
2 Undefined array key "token"
missing arguments
