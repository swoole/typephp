--TEST--
Extracted fields preserve empty tokens, defaults, split limits, callback counts and diagnostics
--FILE--
<?php
declare(strict_types=1);

final class TokenRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "has($key) "; return true; }
    public function offsetGet(mixed $key): mixed
    {
        echo "get($key) ";
        return $key === 'meta' ? ['text' => 'a::b'] : 'user:id:0';
    }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function readTokens(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        $out[] = explode(':', $row['text'] ?? '', 2)[0];
        $out[] = explode(':', $row['text'] ?? '', 2)[1] ?? null;
        $out[] = explode('::', $row['meta']['text'])[1] ?? 'missing';
    }
    return $out;
}

function main(): void
{
    $out = [];
    foreach (['', '0', 'x:', 'a::c', 'a:0:b:c:', "q\0r\0s"] as $text) {
        $out[] = explode(':', $text, 0)[0];
        $out[] = explode(':', $text, 1)[1] ?? 'default';
        $out[] = explode(':', $text, 3)[2] ?? '';
        $out[] = explode(':', $text, -2)[1] ?? null;
        $out[] = explode("\0", $text)[1] ?? "x\0y";
    }
    echo json_encode($out), "\n";
    $rows = [
        ['meta' => ['text' => 'aa::bb::cc']],
        ['text' => null, 'meta' => ['text' => '']],
        ['text' => 'a:', 'meta' => ['text' => 'a::']],
        ['text' => ':b:c', 'meta' => ['text' => ':::']],
        new TokenRow(),
    ];
    echo json_encode(readTokens($rows)), "\n";
    set_error_handler(static function (int $level, string $message, string $file, int $line) {
        echo $message, "\n";
        return true;
    });
    foreach (['abc'] as $text) {
        $direct = explode(':', $text)[1];
        $dropped = explode(':', $text, -1)[0];
        echo json_encode([$direct, $dropped]), "\n";
        try {
            echo explode('', $text)[0] ?? '';
        } catch (ValueError $e) { echo "separator\n"; }
    }
    restore_error_handler();
    foreach ([['text' => []]] as $row) {
        try {
            echo explode(':', $row['text'])[1] ?? 'missing';
        } catch (TypeError $e) { echo "type\n"; }
    }
}
?>
--EXPECT--
["","default","",null,"x\u0000y","0","default","",null,"x\u0000y","x:","default","",null,"x\u0000y","a::c","default","c",null,"x\u0000y","a:0:b:c:","default","b:c:","0","x\u0000y","q\u0000r\u0000s","default","",null,"r"]
has(text) get(text) has(text) get(text) get(meta) ["",null,"bb","",null,"missing","a","","","","b:c",":","user","id:0","b"]
Undefined array key 1
Undefined array key 0
[null,null]
separator
type
