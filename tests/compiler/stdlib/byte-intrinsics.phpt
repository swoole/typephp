--TEST--
Byte intrinsics preserve binary values, negative offsets, references and call forms
--FILE--
<?php
declare(strict_types=1);

function readByte(string $bytes, int $index): int { return ord($bytes[$index]); }
function makeByte(mixed $value): string { return chr($value); }
function readReference(string &$bytes, int $index): int { return ord($bytes[$index]); }
function readChanging(string $bytes): array {
    $index = 0;
    $value = ord($bytes[$index++]) | (ord($bytes[$index++]) << 8);
    return [$value, $index];
}
function replaceBytes(string &$bytes): int { $bytes = 'Z'; return 0; }
function readReentrant(string $bytes): array { $value = ord($bytes[replaceBytes($bytes)]); return [$value, $bytes]; }
function &byteReferenceValue(mixed &$value): mixed { return $value; }
class ByteValueBox {
    public mixed $value = 65;
    public function __destruct() { $this->value = 7; }
}
function makeByteValueBox(): ByteValueBox { return new ByteValueBox; }

function main(): void {
    $bytes = '';
    for ($i = 0; $i < 256; ++$i) { $bytes .= makeByte($i); }
    $snapshot = $bytes;
    $correct = true;
    for ($i = 0; $i < 256; ++$i) {
        $correct = $correct && readByte($bytes, $i) === $i && readByte($bytes, $i - 256) === $i;
    }
    var_dump($correct, $bytes === $snapshot);
    var_dump(readChanging("\x80\xff") === [65408, 2]);
    var_dump(readReentrant('A') === [90, 'Z']);
    $alias =& $bytes;
    var_dump(readReference($alias, -1) === 255, makeByte(128) === "\x80");
    $value = 255;
    $reference =& $value;
    var_dump(makeByte($reference) === "\xff", $reference === 255);
    $failures = 0;
    $messageCorrect = true;
    $types = ['true', 'false', 'float', 'string', 'null', 'array', 'stdClass'];
    $position = 0;
    foreach ([true, false, 65.0, '65', null, [], new stdClass] as $invalid) {
        try { makeByte($invalid); }
        catch (TypeError $error) {
            ++$failures;
            $messageCorrect = $messageCorrect && $error->getMessage()
                === 'chr(): Argument #1 ($codepoint) must be of type int, ' . $types[$position] . ' given';
        }
        ++$position;
    }
    var_dump($failures === 7, $messageCorrect);
    var_dump(chr(codepoint: 65) === 'A', ord(character: "\xff") === 255);
    $arguments = [128];
    var_dump(chr(...$arguments) === "\x80");
    $encode = chr(...);
    $decode = ord(...);
    var_dump($decode($encode(255)) === 255);
    var_dump(chr(byteReferenceValue($value)) === "\xff");
    var_dump(chr(makeByteValueBox()->value) === 'A');
}
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
