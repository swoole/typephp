--TEST--
Array padding preserves references, order and fallback validation
--FILE--
<?php
function padRow(array $items, int $size): array {
    return array_pad($items, $size, 0);
}
function main(): void {
    $ref = std::any(3);
    $input = [1, &$ref];
    $left = padRow($input, -4);
    $right = padRow($input, 4);
    $ref = 9;
    echo json_encode([$left, $right, padRow($input, 1)]), "\n";
    echo json_encode(padRow([3 => 1, 'id' => 2], 3)), "\n";
    $holes = [1, 2, 3];
    unset($holes[1]);
    echo json_encode(padRow($holes, 4)), "\n";
    echo json_encode(array_pad($input, 4, 'end')), "\n";
    try {
        padRow($input, PHP_INT_MIN);
    } catch (ValueError $e) {
        echo "invalid size\n";
    }
}
?>
--EXPECT--
[[0,0,1,9],[1,9,0,0],[1,9]]
{"0":1,"id":2,"1":0}
[1,3,0,0]
[1,9,"end","end"]
invalid size
