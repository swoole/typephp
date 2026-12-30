--TEST--
Array chunk reductions preserve grouping, empty input, prior chunks and mixed values
--FILE--
<?php
class ChunkInput {
    public array $items = [];
}
function main(): void {
    $o = new ChunkInput();
    $sum = 0;
    $inputs = [['a' => 3, 2 => 4, 9 => 5, 'b' => -9], ['u' => 7, 'v' => 2, 'w' => 9], [], [11, '6'], [1, 1, '1', '01']];
    $seps = [':', "\0-"];
    $history = [];
    for ($i = 0; $i < count($inputs); ++$i) {
        $o->items = $inputs[$i];
        foreach (array_chunk($o->items ?? [], 2) as $row) {
            $sum += array_sum($row);
        }
        $history[] = $row;
        $a = count(array_unique(array_values($o->items ?? [])));
        $b = count(array_count_values(array_values($o->items ?? [])));
        $c = strlen(implode($seps[$i & 1], $o->items ?? []));
        $d = strlen(implode(':', array_pad(array_values($o->items ?? []), 4, 0)));
        $e = array_sum(array_pad($o->items ?? [], 5, -2));
        echo json_encode([$sum, $row, $a, $b, $c, $d, $e]), "\n";
    }
    echo json_encode($history), "\n";
}
?>
--EXPECT--
[3,[5,-9],4,4,8,8,1]
[21,[9],3,3,7,7,14]
[21,[9],0,0,0,7,-10]
[38,[11,"6"],2,2,5,8,11]
[42,["1","01"],2,2,8,8,2]
[[5,-9],[9],[9],[11,"6"],["1","01"]]
