--TEST--
Replacement callbacks preserve binary strings, arrays, optional fields, short circuits and argument order
--SKIPIF--
<?php if (PHP_VERSION_ID < 80400) die('skip requires PHP 8.4'); ?>
--FILE--
<?php
declare(strict_types=1);

class ReplacementRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "exists $key\n"; return true; }
    public function offsetGet(mixed $key): mixed
    {
        echo "get $key\n";
        return $key === 'from' ? 'a' : ($key === 'to' ? 'xy' : 'aba');
    }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function replacements(array $rows, string $from, string $to): void
{
    $a = array_map(fn($r) => [
        str_replace($r['from'], $r['to'], $r['path']),
        strlen(str_replace($r['from'], $r['to'], $r['path'])),
    ], $rows);
    $b = array_filter($rows, fn($r) => strlen(str_replace($r['from'], '', $r['path'])) < strlen($r['path']));
    $c = array_map(static function ($r) use ($from, $to) { return str_replace($from, $to, $r['note'] ?? ''); }, $rows);
    $k = array_find_key($rows, fn($r, $key) => $key !== 'skip' && strlen(str_replace($from, $to, $r['path'])) >= 5);
    $n = array_reduce($rows, fn($s, $r) => $s + strlen(str_replace($r['from'], $r['to'], $r['path'])), 0);
    echo json_encode([$a, array_keys($b), $c, $k, $n]), "\n";
}

function main(): void
{
    replacements([], '', '');
    replacements([
        'skip' => ['path' => 'aaaaa', 'from' => 'aa', 'to' => 'x', 'note' => null],
        7 => ['path' => '', 'from' => 'a', 'to' => 'bb'],
        -2 => ['path' => "\0x\0x\0", 'from' => "\0", 'to' => "a\0", 'note' => "\0x"],
        '02' => ['path' => 'keep', 'from' => '', 'to' => 'add'],
        30 => ['path' => 'aa', 'from' => 'a', 'to' => ''],
    ], "\0", "x\0y");
    $good = ['path' => 'abc', 'from' => 'b', 'to' => '-'];
    $items = [$good, new ReplacementRow()];
    echo json_encode(array_map(fn($r) => str_replace($r['from'], $r['to'], $r['path']), $items)), "\n";
    echo json_encode(array_map(fn($r) => strlen(str_replace($r['from'], $r['to'], $r['path'])), $items)), "\n";
    $arrays = [$good, ['path' => ['a' => 'ab', 4 => 'ba'], 'from' => ['a', 'b'], 'to' => ['x', 'y']]];
    echo json_encode(array_map(fn($r) => str_replace($r['from'], $r['to'], $r['path']), $arrays)), "\n";
    echo json_encode(array_any($arrays, fn($r, $k) => $k >= 0 && strlen(str_replace('a', 'b', $r['path'])) > 0)), "\n";
    try {
        array_map(fn($r) => strlen(str_replace('a', 'b', $r['path'])), $arrays);
    } catch (TypeError $e) {
        echo "array length\n";
    }
    try {
        array_map(fn($r) => str_replace('a', $r['to'], $r['path']), $arrays);
    } catch (TypeError $e) {
        echo "invalid replacement\n";
    }
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    try {
        array_map(fn($r) => str_replace($r['from'], $r['to'], $r['path']), [$good, []]);
    } catch (TypeError $e) {
        echo "missing arguments\n";
    }
    restore_error_handler();
}
?>
--EXPECT--
[[],[],[],null,0]
[{"skip":["xxa",3],"7":["",0],"-2":["a\u0000xa\u0000xa\u0000",8],"02":["keep",4],"30":["",0]},["skip",-2,30],{"skip":"","7":"","-2":"x\u0000yx","02":"","30":""},-2,15]
get from
get to
get path
["a-c","xybxy"]
get from
get to
get path
[3,5]
["a-c",{"a":"xy","4":"yx"}]
true
array length
invalid replacement
2 Undefined array key "from"
2 Undefined array key "to"
2 Undefined array key "path"
missing arguments
