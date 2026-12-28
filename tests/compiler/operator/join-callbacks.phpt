--TEST--
Callback joins preserve byte lengths, integer signs, sparse keys, exceptions, warnings and conversion order
--SKIPIF--
<?php if (PHP_VERSION_ID < 80400) die('skip requires PHP 8.4'); ?>
--FILE--
<?php
declare(strict_types=1);

class JoinPart
{
    public function __toString(): string { echo "convert\n"; return 'word'; }
}

class JoinRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "exists $key\n"; return true; }
    public function offsetGet(mixed $key): mixed { echo "get $key\n"; return $key === 'sep' ? ':' : ['a', 'b']; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function joinRows(array $rows, string $glue): void
{
    $a = array_map(fn($r) => [
        implode($r['tags']),
        join($r['sep'], $r['tags']),
        strlen(implode($r['sep'], $r['tags'])),
    ], $rows);
    $b = array_filter($rows, fn($r) => strlen(implode($glue, $r['tags'])) > strlen(implode($r['tags'])));
    $c = array_map(static function ($r) use ($glue) { return implode($glue, $r['note'] ?? []); }, $rows);
    $key = array_find_key($rows, fn($r, $k) => $k !== 'skip' && strlen(join(':', $r['tags'])) >= 5);
    $n = array_reduce($rows, fn($s, $r) => $s + strlen(implode($glue, $r['note'] ?? [])), 0);
    echo json_encode([$a, array_keys($b), $c, $key, $n]), "\n";
}

function main(): void
{
    joinRows([], '');
    $items = [1 => 'a', 2 => 'discard', 7 => -22, 'key' => "x\0"];
    unset($items[2]);
    joinRows([
        'skip' => ['tags' => $items, 'sep' => "\0:", 'note' => null],
        5 => ['tags' => [], 'sep' => ''],
        -3 => ['tags' => [''], 'sep' => ':', 'note' => ['0', 0, '']],
        '02' => ['tags' => ['ab', 'cd'], 'sep' => '/', 'note' => $items],
    ], "x\0y");
    $big = [['tags' => [PHP_INT_MIN, PHP_INT_MAX, 0]]];
    $sizes = array_map(fn($r) => strlen(implode('-', $r['tags'])), $big);
    echo json_encode($sizes[0] === strlen(implode('-', $big[0]['tags']))), "\n";
    $good = ['tags' => ['aa', 'bb'], 'sep' => '/'];
    $rows = [$good, new JoinRow()];
    echo json_encode(array_map(fn($r) => implode($r['sep'], $r['tags']), $rows)), "\n";
    $parts = [$good, ['tags' => [new JoinPart(), null, true, false]]];
    echo json_encode(array_map(fn($r) => implode(':', $r['tags']), $parts)), "\n";
    echo json_encode(array_map(fn($r) => strlen(join(':', $r['tags'])), $parts)), "\n";
    echo json_encode(array_any($parts, fn($r, $k) => $k >= 0 && strlen(implode(',', $r['tags'])) > 0)), "\n";
    try {
        array_map(fn($r) => implode($r['sep'], $r['tags']), [$good, ['sep' => [], 'tags' => []]]);
    } catch (TypeError $e) {
        echo "invalid separator\n";
    }
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if ($file === '' || $line < 1) {
            return false;
        }
        echo $level, ' ', $message, "\n";
        return true;
    });
    try {
        array_map(fn($r) => strlen(implode(',', $r['tags'])), [$good, []]);
    } catch (TypeError $e) {
        echo "missing tags\n";
    }
    try {
        array_map(fn($r) => implode($r['tags']), [$good, []]);
    } catch (TypeError $e) {
        echo "missing single argument\n";
    }
    try {
        array_map(fn($r) => join(':', $r['meta']['tags']), [['meta' => []]]);
    } catch (TypeError $e) {
        echo "missing nested tags\n";
    }
    restore_error_handler();
}
?>
--EXPECT--
[[],[],[],null,0]
[{"skip":["a-22x\u0000","a\u0000:-22\u0000:x\u0000",10],"5":["","",0],"-3":["","",0],"02":["abcd","ab\/cd",5]},["skip","02"],{"skip":"","5":"","-3":"0x\u0000y0x\u0000y","02":"ax\u0000y-22x\u0000yx\u0000"},"02",20]
true
get sep
get tags
["aa\/bb","a:b"]
convert
["aa:bb","word::1:"]
convert
[5,8]
true
invalid separator
2 Undefined array key "tags"
missing tags
2 Undefined array key "tags"
missing single argument
2 Undefined array key "tags"
missing nested tags
