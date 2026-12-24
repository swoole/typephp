--TEST--
Integer replacement lengths and mixed value properties use PHP byte semantics
--FILE--
<?php
enum WireValue: string { case EmptyText = ''; case Binary = "x\0y"; }
class NamedValue {
    public function __get(string $name): string { echo $name, "\n"; return "ab"; }
}
function sizeOfValue(mixed $x): int { return strlen($x->value); }
function lengthAfter(string $s, int $n, int $offset, int $length): int {
    return strlen(substr_replace($s, (string)$n, $offset, $length));
}
function main(): void {
    var_dump(lengthAfter("a\0bc", -256, -2, 5), lengthAfter('abc', 0, 99, 2));
    var_dump(lengthAfter('hello', 10, 1, -1), lengthAfter('', 71, -5, -3));
    var_dump(sizeOfValue(WireValue::Binary), sizeOfValue(WireValue::EmptyText));
    var_dump(sizeOfValue(new NamedValue()));
}
?>
--EXPECT--
int(6)
int(4)
int(4)
int(2)
int(3)
int(0)
value
int(2)
