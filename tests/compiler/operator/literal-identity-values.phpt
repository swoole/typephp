--TEST--
Literal strict comparisons retain exact types, references, binary strings and single evaluation
--FILE--
<?php
function literalIdentity(mixed $value): array {
    return [$value === 7, 7 === $value, $value !== "a\0b", "a\0b" === $value];
}
function nextIdentity(int &$calls): mixed { ++$calls; return 7; }
function main(): void {
    foreach ([7, 7.0, '7', true, null, "a\0b", [], new stdClass()] as $value) {
        echo json_encode(literalIdentity($value)), "\n";
    }
    $value = 7;
    $rows = [&$value];
    echo json_encode(literalIdentity($rows[0])), "\n";
    $value = 8;
    echo json_encode(literalIdentity($rows[0])), "\n";
    $calls = 0;
    echo (int)(nextIdentity($calls) === 7), ':', $calls, "\n";
}
?>
--EXPECT--
[true,true,true,false]
[false,false,true,false]
[false,false,true,false]
[false,false,true,false]
[false,false,true,false]
[false,false,false,true]
[false,false,true,false]
[false,false,true,false]
[true,true,true,false]
[false,false,true,false]
1:1
