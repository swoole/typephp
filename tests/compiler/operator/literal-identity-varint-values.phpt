--TEST--
Literal strict comparisons retain widened numeric types in varint mode
--FILE--
<?php
use varint_types;
function identityWidened(mixed $value): bool { return $value === 7; }
function main(): void {
    $value = 7;
    var_dump(identityWidened($value));
    $value += 0.0;
    var_dump(identityWidened($value));
    $value = PHP_INT_MAX;
    ++$value;
    var_dump(identityWidened($value));
}
?>
--EXPECT--
bool(true)
bool(false)
bool(false)
