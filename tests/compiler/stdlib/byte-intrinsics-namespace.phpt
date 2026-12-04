--TEST--
Byte intrinsics respect namespace shadows, imports and qualified builtin calls
--FILE--
<?php
namespace ByteProtocol {
    use function \chr as encode;
    use function \ord as decode;
    function chr(mixed $value): string { return 'shadow'; }
    function ord(mixed $value): int { return 901; }
    function read(string $bytes, int $index): int { return \OrD($bytes[$index]); }
    function write(mixed $value): string { return encode($value); }
    function run(): void {
        var_dump(chr(65), ord('A'), read("\xff", 0), write(128) === "\x80", decode('A'));
    }
}
namespace ByteProtocolLate {
    function run(string $bytes, mixed $value): array { return [ord($bytes[0]), chr($value)]; }
}
namespace {
    function main(): void {
        \ByteProtocol\run();
        eval('namespace ByteProtocolLate; function ord($value) { return 1001; } function chr($value) { return "late"; }');
        var_dump(\ByteProtocolLate\run('A', 65) === [1001, 'late']);
    }
}
?>
--EXPECT--
string(6) "shadow"
int(901)
int(255)
bool(true)
int(65)
bool(true)
