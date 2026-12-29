--TEST--
Nested copies reuse only private rows and preserve aliases, sibling identity and array cursors
--FILE--
<?php
function main(): void
{
    $source = [[2, 3], [5, 7]];
    next($source[0]);
    $saved = [];
    for ($i = 0; $i < 4; $i++) {
        $source[0][0] = $i;
        $copy = $source;
        $copy[0][] = $i + 10;
        if ($i === 1) { $saved = $copy; }
        echo json_encode([$source, $copy, key($copy[0])]), "\n";
    }
    echo json_encode($saved), "\n";
    $rows = [[0, 2], [1, 3]];
    for ($j = 0; $j < 4; $j++) {
        $index = $j & 1;
        $next = $rows;
        $next[$index][1] = $j;
        echo json_encode([$rows, $next]), "\n";
        if ($j === 1) { $rows[1] = [9]; }
    }
    $nums = [[1, 2]];
    $alias = &$nums[0];
    for ($n = 0; $n < 2; $n++) {
        $dup = $nums;
        $dup[0][] = $n;
    }
    echo json_encode([$alias, $nums, $dup]), "\n";
    $texts = [[]];
    for ($v = 1; $v <= 2; $v++) {
        $line = str_repeat("x", $v);
        $texts[0]['line'] = $line;
        $line = 'done';
        echo $texts[0]['line'], "\n";
    }
}
?>
--EXPECT--
[[[0,3],[5,7]],[[0,3,10],[5,7]],1]
[[[1,3],[5,7]],[[1,3,11],[5,7]],1]
[[[2,3],[5,7]],[[2,3,12],[5,7]],1]
[[[3,3],[5,7]],[[3,3,13],[5,7]],1]
[[1,3,11],[5,7]]
[[[0,2],[1,3]],[[0,0],[1,3]]]
[[[0,2],[1,3]],[[0,2],[1,1]]]
[[[0,2],[9]],[[0,2],[9]]]
[[[0,2],[9]],[[0,2],[9,3]]]
[[1,2,0,1],[[1,2,0,1]],[[1,2,0,1]]]
x
xx
