--TEST--
Array loop guards preserve sparse indices, normalized keys, column alignment and early exits
--FILE--
<?php
declare(strict_types=1);

function maybeNumber(int $i): ?int
{
    return ($i & 1) ? null : 0;
}

function columns(array $rows): void
{
    for ($i = 0; $i < 2; $i++) {
        try {
            $map = array_combine(array_column($rows, 'id'), array_column($rows, 'v'));
            echo json_encode($map), "\n";
        } catch (ValueError $e) {
            echo "length mismatch\n";
        }
    }
}

function main(): void
{
    columns([['id' => '2', 'v' => 1], ['id' => 2, 'v' => 4], ['id' => '02', 'v' => null]]);
    columns([['id' => 5], ['v' => 8]]);
    columns([['id' => 6, 'v' => 3], ['id' => 7]]);
    $a = [0 => 1, 1 => 2, 2 => 4, 3 => 8, '01' => 6];
    $left = [1 => null, '01' => false];
    $right = [3 => 0, 0 => ''];
    $sum = 0;
    $groups = [];
    $separators = ['-', ':'];
    $needles = ['a', 'x', '', "\0"];
    for ($i = 0; $i < 4; $i++) {
        $a['1'] = $i;
        $sum += $a[($i & 1) ? '1' : 3];
        $sum += $a[count($a) - 1] ?? 13;
        $sum += maybeNumber($i) ?? 5;
        $keep = array_intersect_key($a, ($i & 1) ? $left : $right);
        $drop = array_diff_key($a, ($i & 1) ? $left : $right);
        $groups[$i & 1]['g' . ($i & 1)]['items'][] = $i;
        $b = ($i & 1) ? [] : [1, 2, 3];
        $b[0] = $i;
        for ($j = 0; $j < count($b); ++$j) {
            $sum += $b[$j];
        }
        foreach ($b as $v) {
            $sum += $v;
            if ($v === (($i & 1) + 1)) {
                break;
            }
        }
        $sum += stripos("A\0" . $i, $needles[$i]) !== false ? 1 : 0;
        $d = $separators[$i & 1];
        $tokens = explode($d, $i . $d . 'a-b', 2);
        echo json_encode([$sum, $keep, $drop, $j, $v, $tokens]), "\n";
    }
    $snapshot = $groups;
    $groups[0]['g0']['items'][] = 8;
    echo json_encode([$snapshot, $groups]), "\n";
    $mixed = [PHP_INT_MIN, -10, 0, '23', true, null];
    foreach ($mixed as $value) {
        $sum += strlen((string)$value);
    }
    $labels = [1, -25, "a\0b"];
    foreach ($labels as $label) {
        $sum += strlen((string)$label);
    }
    echo $sum, ' ', strlen((string)$label), "\n";
}
?>
--EXPECT--
{"2":4,"02":null}
{"2":4,"02":null}
{"5":8}
{"5":8}
length mismatch
length mismatch
[32,{"0":1,"3":8},{"1":0,"2":4,"01":6},3,3,["0","a-b"]]
[53,{"1":1,"01":6},{"0":1,"2":4,"3":8},1,1,["1","a-b"]]
[89,{"0":1,"3":8},{"1":2,"2":4,"01":6},3,3,["2","a-b"]]
[117,{"1":3,"01":6},{"0":1,"2":4,"3":8},1,3,["3","a-b"]]
[[{"g0":{"items":[0,2]}},{"g1":{"items":[1,3]}}],[{"g0":{"items":[0,2,8]}},{"g1":{"items":[1,3]}}]]
151 3
