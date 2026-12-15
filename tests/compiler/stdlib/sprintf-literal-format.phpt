--TEST--
Literal sprintf preserves positions, bytes, sign padding, conversions and evaluation order
--FILE--
<?php
declare(strict_types=1);

final class RenderText {
    public function __toString(): string { echo "convert\n"; return "obj"; }
    public function __get(string $name): mixed { echo "read ", $name, "\n"; return $this; }
}

function formatValues(mixed $text, mixed $number): void {
    echo sprintf('%2$04d/%1$s/%2$d %% %s.', $text, $number), "\n";
}

function formatObject(mixed $value): void {
    echo sprintf('%1$s:%1$s', $value->text), "\n";
}

function formatNext(int $i): void {
    echo sprintf('%2$d/%1$d', $i++, $i++), "/", $i, "\n";
}

function formatBytes(string $text, int $id): void {
    echo bin2hex(sprintf("a\0%s%%\0%d", $text, 17)), "\n";
    var_dump(sprintf('%04d', $id) === (string) PHP_INT_MIN);
}

function main(): void {
    formatValues('a', -2);
    formatValues(42, 0);
    formatValues(null, '23');
    formatValues(false, 10000);
    formatObject(new RenderText());
    formatNext(5);
    formatBytes("b\0", PHP_INT_MIN);
    try { sprintf('%s %d', 'x'); } catch (ArgumentCountError $e) { echo "missing\n"; }
    try { sprintf('%Q', 1); } catch (ValueError $e) { echo "invalid\n"; }
}
?>
--EXPECT--
-002/a/-2 % a.
0000/42/0 % 42.
0023//23 % .
10000//10000 % .
read text
convert
convert
obj:obj
6/5/7
6100620025003137
bool(true)
missing
invalid
