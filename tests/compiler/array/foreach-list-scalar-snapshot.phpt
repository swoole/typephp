--TEST--
Scalar row destructuring preserves snapshots, holes, aliases, and fallback ordering
--FILE--
<?php
function rows(array $data): void {
    $i = 0;
    foreach ($data as [$x, $y]) {
        echo $x, ':', $y, ' ';
        if (++$i === 1) {
            $data[1] = [99, 99];
            $data[] = [88, 88];
            continue;
        }
        if ($i === 4) { break; }
    }
    echo 'last=', $x, ':', $y, "\n";
}
function nested(array $data): void {
    foreach ($data as [[$x, , $y], $z]) {
        echo $x, ':', $y, ':', $z, "\n";
    }
}
function referenced(mixed $value): void {
    $a = [[1, 2], [3, &$value], [5, 6]];
    foreach ($a as [$x, $y]) {
        $value = 20;
        echo $x, ':', $y, ' ';
    }
    echo "\n";
}
function main(): void {
    rows([[1, 2], [3, 4], [5, 6], [7, 8], [9, 10]]);
    rows([2 => [1, 2], 4 => ['a', 'b'], 7 => [5, 6]]);
    rows(['key' => [1, 2], 'other' => [1 => 4, 0 => 3]]);
    nested([[[1, 2, 3], 4], [[5, 6, 7], 8]]);
    referenced(4);
}
?>
--EXPECT--
1:2 3:4 5:6 7:8 last=7:8
1:2 a:b 5:6 last=5:6
1:2 3:4 last=3:4
1:3:4
5:7:8
1:2 3:20 5:6
