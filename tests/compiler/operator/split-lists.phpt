--TEST--
Explode list assignments preserve aliases, skipped tokens, limits and fallback order
--FILE--
<?php
declare(strict_types=1);

final class SplitLine implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "has($key) "; return true; }
    public function offsetGet(mixed $key): mixed
    {
        echo "get($key) ";
        return $key === 'meta' ? ['text' => 'a::b::c'] : 'x:y:z';
    }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function lines(array $rows): void
{
    foreach ($rows as $row) {
        [$a, $b] = explode('::', $row['meta']['text'], 2);
        [$c, $d] = explode(':', $row['text'] ?? '0::', -1);
        echo json_encode([$a, $b, $c, $d]), "\n";
    }
}

function overlap(array $values): void
{
    foreach ($values as $s) {
        [$a, , $c] = explode(':', $s);
        [$b, $b] = explode(':', $s, 2);
        [$s, $tail] = explode(':', $s, 2);
        echo json_encode([$a, $c, $b, $s, $tail]), "\n";
    }
}

function partial(mixed $first, mixed $last): void
{
    set_error_handler(static function (int $level, string $message, string $file, int $line) {
        throw new RuntimeException($message);
    });
    foreach (['left'] as $text) {
        try {
            [$first, $last] = explode(':', $text);
        } catch (RuntimeException $e) {
            echo $e->getMessage(), ' ', $first, ' ', $last, "\n";
        }
    }
    restore_error_handler();
}

function main(): void
{
    partial('old', 'unchanged');
    lines([['meta' => ['text' => '::a::']], new SplitLine()]);
    overlap(['a::c', ':b:c:d', str_repeat('word', 8) . ':x:y', "x\0z:0:"]);
    foreach (["a\0\0b\0c"] as $line) {
        [$a, $b, $c] = explode("\0", $line, -1);
        [$all] = explode("\0", $line, 0);
        echo json_encode([$a, $b, $c, $all]), "\n";
    }
    set_error_handler(static function (int $level, string $message, string $file, int $line) {
        echo $message, "\n";
        return true;
    });
    foreach (['no-delimiter', 'one:two', []] as $text) {
        try {
            [$first, $last] = explode(':', $text, -1);
            echo json_encode([$first, $last]), "\n";
        } catch (TypeError $e) { echo "type\n"; }
    }
    restore_error_handler();
}
?>
--EXPECT--
Undefined array key 1 left unchanged
["","a::","0",""]
get(meta) has(text) get(text) ["a","b::c","x","y"]
["a","c",":c","a",":c"]
["","c","b:c:d","","b:c:d"]
["wordwordwordwordwordwordwordword","y","x:y","wordwordwordwordwordwordwordword","x:y"]
["x\u0000z","","0:","x\u0000z","0:"]
["a","","b","a\u0000\u0000b\u0000c"]
Undefined array key 0
Undefined array key 1
[null,null]
Undefined array key 1
["one",null]
type
