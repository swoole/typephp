--TEST--
Literal key unpack checks field order, references, non-scalar targets and array separation
--FILE--
<?php
function rows(array $records): void {
    foreach ($records as $row) {
        $record = (array) $row;
        ['left' => $x, 'right' => $y] = $record;
        echo $x, '/', $y, "\n";
    }
}
function main(): void {
    $ref = std::any(5);
    $hole = ['remove' => 4, 'left' => 3, 'right' => 1];
    unset($hole['remove']);
    rows([['left' => 7, 'right' => 2], ['right' => 8, 'left' => 4], $hole,
          ['left' => &$ref, 'right' => 'word'], ['left' => 1.5, 'right' => 9]]);
    $data = ['left' => 10, 'right' => 11, 0 => '4'];
    $old = $data;
    $sum = 0;
    for ($i = 0; $i < 3; $i++) {
        $data['left'] = $i;
        ['left' => $a, 'right' => $b] = $data;
        $sum += $a + $b;
    }
    $sum += $data[0];
    unset($data[0]);
    $data[0] = 5;
    $sum += $data[0];
    echo $sum, '/', $old['left'], '/', $old[0], "\n";
    ['right' => $same, 'left' => $same] = $data;
    echo $same, "\n";
}
?>
--EXPECT--
7/2
4/8
3/1
5/word
1.5/9
45/10/4
2
