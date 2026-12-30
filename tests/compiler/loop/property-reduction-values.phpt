--TEST--
Property reductions preserve set comparisons and count padded or chunked values
--FILE--
<?php
class ReduceInput {
    public array $values = [];
}
function main(): void {
    $o = new ReduceInput();
    $inputs = [[1, 3, 1, -3, 0], [], [1, '1', '01', 2, '0'], ['z' => -5, 3 => 2, -1 => 7]];
    for ($i = 0; $i < count($inputs); ++$i) {
        $o->values = $inputs[$i];
        $a = array_sum(array_diff($o->values ?? [], [1, 1]));
        $b = array_sum(array_intersect($o->values ?? [], [1, 2, 3]));
        $c = array_sum(array_map('intval', $o->values ?? []));
        $d = count(array_filter(array_pad($o->values ?? [], 6, 1)));
        $e = count(array_chunk(array_values($o->values ?? []), 3));
        echo json_encode([$a, $b, $c, $d, $e]), "\n";
    }
}
?>
--EXPECT--
[0,5,2,5,2]
[0,0,0,6,0]
[3,4,5,5,2]
[4,2,4,6,1]
