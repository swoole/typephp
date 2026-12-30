--TEST--
Reading a partial Std array creates a new container of the remaining shape
--FILE--
<?php
function change(std::array<int, 8> $row): void { $row[0] = 90; }
function selectRow(std::array<int, [4, 8]> $matrix): std::array<int, 8> {
    return $matrix[2];
}
function matrix(): std::array<int, [4, 8]> {
    $m = std::array<int, [4, 8]>();
    $m[2][0] = 12;
    return $m;
}
function main(): void {
    $v1 = matrix();
    $i = 2;
    $v2 = $v1[$i++];
    $v3 = $v2;
    $v3[0] = 45;
    var_dump($i, $v2->count(), $v2[0], $v1[2][0]);
    change($v1[2]);
    var_dump($v1[2][0]);
    change($v2);
    var_dump($v3[0]);
    $v2 = $v1[1];
    $v2[0] = 33;
    var_dump($v3[0], $v1[1][0]);
    $v1[1] = $v2;
    $v2[0] = 44;
    var_dump($v1[1][0]);
    $r = selectRow($v1);
    $r[0] = 9;
    var_dump($v1[2][0], $r->sum());
    $snapshot = matrix()[2];
    var_dump($snapshot->sum());
    $cube = std::array<uint8, [2, 3, 4]>();
    $cube[1][1][1] = 256;
    $plane = $cube[1];
    $line = $plane[1];
    $line[1] = 259;
    var_dump($plane->count(), $line->count(), $line[1], $plane[1][1], $cube[1][1][1]);
}
?>
--EXPECT--
int(3)
int(8)
int(45)
int(12)
int(12)
int(90)
int(90)
int(0)
int(33)
int(12)
int(9)
int(12)
int(3)
int(4)
int(3)
int(0)
int(0)
