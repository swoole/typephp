--TEST--
Typed property arithmetic keeps widening results in varint mode
--FILE--
<?php
use varint_types;
class WideningProperty { public int $value = PHP_INT_MAX; }
function wideningPropertySum(WideningProperty $value): mixed { return $value->value + 1; }
function main(): void
{
    $value = new WideningProperty();
    var_dump(is_float(wideningPropertySum($value)), is_float(max($value->value + 1, 0)));
}
?>
--EXPECT--
bool(true)
bool(true)
