--TEST--
Indexed reductions and row indexing preserve cursors, aliases, fallbacks and foreach bindings
--FILE--
<?php
function ranges(array $values, array $rows): void
{
    $sum = 7;
    $i = 1;
    while ($i < 4) {
        $sum += $values[$i];
        $i++;
    }
    $index = [];
    for ($j = 0; $j < count($rows); ++$j) {
        $index[$rows[$j]['key']] = $rows[$j]['value'];
    }
    $low = 99;
    $high = -1;
    foreach ($values as $value) {
        if ($low > $value) { $low = $value; }
        if ($value > $high) { $high = $value; }
    }
    echo "$i/$sum $j ", json_encode($index), " $low/$high $value\n";
}
function main(): void
{
    $rows = [['key'=>0, 'value'=>12], ['key'=>0, 'value'=>5], ['key'=>4, 'value'=>7]];
    ranges([1, 3, 7, 5], $rows);
    $rows[2]['key'] = 'x';
    ranges([2, 5, '4', 3], $rows);
    ranges([1, 4, 2, 0], []);

    $a = [0, 1, 2];
    $snapshot = $a;
    $x = 0;
    $y = 2;
    for ($i = 0; $i < 2; ++$i) {
        $t = $a[$x];
        $a[$x] = $a[$y];
        $a[$y] = $t;
        $a[$x] = ($a[$x] ?? 5) + 1;
    }
    echo json_encode([$a, $snapshot]), "\n";
    $a[0] = &$a[1];
    $a[$x] = $a[$y];
    echo json_encode($a), "\n";
}
?>
--EXPECT--
4/22 3 {"0":5,"4":7} 1/7 5
4/19 3 {"0":5,"x":7} 2/5 3
4/13 0 [] 0/4 0
[[1,1,3],[0,1,2]]
[3,3,3]
