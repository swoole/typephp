--TEST--
Array argument spread, key lengths, scalar types and formatted integer expressions
--FILE--
<?php
function formatNumber(int $i): void {
    echo sprintf('%d/%03d/%s', $i - 1, $i + 1, 'x'), "\n";
    echo strlen(gettype($i)), "\n";
}
function main(): void {
    $a = ['abc' => 1, 5 => 2, 'k' => 3];
    $b = [5 => 9, 'k' => 4];
    echo json_encode(array_merge(...[$a, $b])), "\n";
    echo json_encode(array_replace(...[$a, $b])), "\n";
    echo json_encode(array_intersect_key(...[$a, $b])), "\n";
    echo strlen(array_key_first($a)), ' ', strlen(array_key_last($a)), "\n";
    unset($a['abc']);
    echo array_key_first($a), "\n";
    formatNumber(-3);
    $v = std::any(1);
    echo strlen(gettype($v)), "\n";
    $v = 'x';
    echo strlen(gettype($v)), "\n";
}
?>
--EXPECT--
{"abc":1,"0":2,"k":4,"1":9}
{"abc":1,"5":9,"k":4}
{"5":2,"k":3}
3 1
5
-4/-02/x
7
7
6
