--TEST--
Immediate writes after array copies respect aliases, references, cursors and holes
--FILE--
<?php
declare(strict_types=1);
function main(): void
{
    $a = [1, 2, 3, 4];
    next($a);
    $saved = [];
    for ($i = 0; $i < 6; ++$i) {
        $b = $a;
        $b[$i & 3] = $i & 15;
        if ($i === 1) {
            $saved = $b;
        }
        echo json_encode([$a, $b, $saved, key($b)]), "\n";
        if ($i === 2) {
            $external = std::any(80);
            $a[3] = &$external;
        } elseif ($i === 3) {
            unset($a[1]);
        }
    }
    echo $external, "\n";
    $matrix = [[1, 2, 3], [4, 5, 6], [7, 8, 9]];
    $sum = 0;
    for ($row = 0; $row < 3; ++$row) {
        for ($col = 0; $col < 3; ++$col) {
            $sum += $matrix[$row][$col];
        }
        echo $sum, ' ', $col, "\n";
    }
    $stack = [4, 8];
    $savedStack = $stack;
    for ($i = 0; $i < 4; $i++) {
        $item = array_pop($stack);
        $stack[] = $item + ($i & 3);
        $padded = array_pad($stack, 5, 0);
        $sum += $padded[0] + count($padded);
    }
    echo json_encode([$stack, $savedStack, $sum]), "\n";
}
?>
--EXPECT--
[[1,2,3,4],[0,2,3,4],[],1]
[[1,2,3,4],[1,1,3,4],[1,1,3,4],1]
[[1,2,3,4],[1,2,2,4],[1,1,3,4],1]
[[1,2,3,3],[1,2,3,3],[1,1,3,4],1]
[{"0":1,"2":3,"3":3},{"0":4,"2":3,"3":3},[1,1,3,4],2]
[{"0":1,"2":3,"3":3},{"0":1,"2":3,"3":3,"1":5},[1,1,3,4],2]
3
6 3
21 3
45 3
[[4,14],[4,8],81]
