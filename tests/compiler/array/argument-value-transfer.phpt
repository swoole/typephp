--TEST--
Array arguments consume owned temporaries while preserving COW and element references
--FILE--
<?php
function opaqueArrayValue(array $values): mixed { return $values; }
function editArrayArgument(array $values): array {
    $values[0] = 7;
    $values['extra'] = 11;
    return $values;
}
function main(): void {
    $source = [1, 2];
    $copy = editArrayArgument(opaqueArrayValue($source));
    echo json_encode([$source, $copy]), "\n";
    $reference =& $source[0];
    $copy = editArrayArgument(opaqueArrayValue($source));
    echo json_encode([$source, $copy, $reference]), "\n";
    $nested = ['child' => [3, 4]];
    $copy = editArrayArgument($nested['child']);
    echo json_encode([$nested, $copy]), "\n";
}
?>
--EXPECT--
[[1,2],{"0":7,"1":2,"extra":11}]
[[7,2],{"0":7,"1":2,"extra":11},7]
[{"child":[3,4]},{"0":7,"1":4,"extra":11}]
