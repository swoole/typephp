--TEST--
Dynamic packed array construction preserves payloads, references and copy-on-write
--FILE--
<?php
function dynamicPayload(int $seed, string $name): array {
    $child = [$seed, $seed + 1];
    return [$seed, $seed + 1, $name, $child, true, null, 1.5];
}
function main(): void {
    $original = dynamicPayload(3, "a\0b");
    $copy = $original;
    $copy[3][0] = 99;
    $copy[0] = 9;
    echo bin2hex($original[2]), ':', json_encode([$original[0], $original[3][0], $copy[0], $copy[3][0]]), "\n";
    echo json_encode([array_is_list($original), count($original), $original[4], $original[5], $original[6]]), "\n";
    $fresh = dynamicPayload(3, 'fresh');
    echo json_encode($fresh[3]), "\n";
    $source = [4];
    $references = [&$source[0], $source[0]];
    $source[0] = 8;
    echo json_encode($references), "\n";
}
?>
--EXPECT--
610062:[3,3,9,99]
[true,7,true,null,1.5]
[3,4]
[8,4]
