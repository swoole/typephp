--TEST--
Array scalar stores keep integer widening values and keys dynamic
--FILE--
<?php
use varint_types;
function main(): void {
    $value = PHP_INT_MAX;
    ++$value;
    $values = [];
    $values['wide'] = $value;
    echo is_float($values['wide']) ? "float\n" : "wrong\n";
    $index = 0;
    $values[$index] = 7;
    echo $values[0], "\n";
}
?>
--EXPECT--
float
7
