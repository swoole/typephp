--TEST--
Mixed ord offsets read a single byte or use the original dimension and builtin semantics
--FILE--
<?php
declare(strict_types=1);

final class ByteSource implements ArrayAccess {
    public function offsetGet(mixed $index): mixed { echo "offset ", $index, "\n"; return 'A'; }
    public function offsetExists(mixed $index): bool { return true; }
    public function offsetSet(mixed $index, mixed $value): void {}
    public function offsetUnset(mixed $index): void {}
}

function readByte(mixed $source, int $index): int {
    return ord($source[$index]);
}

function main(): void {
    var_dump(readByte("\0\x80\xff", -1), readByte("\0\x80\xff", 1), readByte("\0", 0));
    var_dump(readByte(['b'], 0), readByte(new ByteSource(), 2));
    try { readByte([null], 0); } catch (TypeError $e) { echo "type error\n"; }
    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
        if ($level === E_WARNING) {
            throw new RuntimeException($message);
        }
        return true;
    });
    try { readByte('', 0); } catch (RuntimeException $e) { echo $e->getMessage(), "\n"; }
    restore_error_handler();
}
?>
--EXPECT--
int(255)
int(128)
int(0)
offset 2
int(98)
int(65)
type error
Uninitialized string offset 0
