--TEST--
Search callbacks distinguish false and zero and preserve binary strings, argument order, exceptions and short circuits
--SKIPIF--
<?php if (PHP_VERSION_ID < 80400) die('skip requires PHP 8.4'); ?>
--FILE--
<?php
declare(strict_types=1);

class SearchRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "exists $key\n"; return true; }
    public function offsetGet(mixed $key): mixed { echo "get $key\n"; return $key === 'path' ? 'aXY' : 'X'; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function searchRows(array $rows, string $needle): void
{
    $a = array_filter($rows, fn($r) => false !== strpos($r['path'], $r['token']));
    $b = array_map(fn($r) => [
        stripos($r['path'], $r['token']) !== 0,
        0 === strpos($r['path'], $r['token']),
        str_contains($r['path'], $r['token']),
        str_ends_with($r['path'], $r['token']),
        str_starts_with($r['path'], $r['token']),
    ], $rows);
    $c = array_map(static function ($r) use ($needle) { return stripos($r['note'] ?? '', $needle) !== false; }, $rows);
    $d = array_map(fn($r) => [strrpos($r['path'], 'a') === false, strrpos($r['path'], 'a') === 0, strstr($r['path'], '0') !== false], $rows);
    $e = array_map(fn($r) => [stripos(trim($r['path']), 'A') === 0, stripos(strtoupper($r['path']), 'x') === false], $rows);
    $k = array_find_key($rows, fn($r, $key) => $key !== 'skip' && stripos($r['path'], $r['token']) === 0);
    $n = array_reduce($rows, fn($sum, $r) => $sum + (strpos($r['path'], $needle) !== false ? 1 : 0), 0);
    echo json_encode([array_keys($a), $b, $c, $d, $e, $k, $n]), "\n";
}

function main(): void
{
    searchRows([], '');
    searchRows([
        'skip' => ['path' => 'aba', 'token' => 'A', 'note' => 'a'],
        7 => ['path' => ' a0', 'token' => 'a'],
        -2 => ['path' => "a\0X", 'token' => "A\0x", 'note' => "a\0x"],
        '02' => ['path' => '', 'token' => '', 'note' => null],
        30 => ['path' => '0', 'token' => '00'],
    ], "\0x");
    searchRows([['path' => '0', 'token' => '']], '');
    $keyed = ['zz' => ['name' => 'abc'], 'bc' => ['name' => 'abc'], 8 => ['name' => '8']];
    echo json_encode(array_any($keyed, fn($r, $k) => str_contains($r['name'], $k))), "\n";
    try {
        array_any([['name' => '0']], fn($r, $k) => str_contains($r['name'], $k));
    } catch (TypeError $e) {
        echo "integer key\n";
    }
    $good = ['path' => 'ab', 'token' => 'a'];
    $objects = [$good, new SearchRow()];
    echo json_encode(array_map(fn($r) => strpos($r['path'], $r['token']) !== false, $objects)), "\n";
    $bad = [$good, ['path' => [], 'token' => '']];
    echo json_encode(array_any($bad, fn($r, $k) => $k >= 0 && stripos($r['path'], $r['token']) === 0)), "\n";
    try {
        array_map(fn($r) => strpos($r['path'], $r['token']) !== false, $bad);
    } catch (TypeError $e) {
        echo "invalid input\n";
    }
    try {
        array_map(fn($r) => stripos($r['path'], $r['token']) === false, [$good, ['path' => '', 'token' => []]]);
    } catch (TypeError $e) {
        echo "invalid needle\n";
    }
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    try {
        array_map(fn($r) => strpos($r['path'], $r['token']) !== false, [$good, []]);
    } catch (TypeError $e) {
        echo "missing arguments\n";
    }
    restore_error_handler();
}
?>
--EXPECT--
[[],[],[],[],[],null,0]
[[7,"02"],{"skip":[false,false,false,false,false],"7":[true,false,true,false,false],"-2":[false,false,false,false,false],"02":[false,true,true,true,true],"30":[true,false,false,false,false]},{"skip":false,"7":false,"-2":true,"02":false,"30":false},{"skip":[false,false,false],"7":[false,false,true],"-2":[false,true,false],"02":[true,false,false],"30":[true,false,true]},{"skip":[true,true],"7":[true,true],"-2":[true,false],"02":[false,true],"30":[false,true]},-2,0]
[[0],[[false,true,true,true,true]],[true],[[true,false,true]],[[false,true]],0,1]
true
integer key
get path
get token
[true,true]
true
invalid input
invalid needle
2 Undefined array key "path"
2 Undefined array key "token"
missing arguments
