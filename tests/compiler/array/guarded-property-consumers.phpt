--TEST--
Property probes respect numeric keys, strict membership, sparse counts, COW and nullsafe chains
--FILE--
<?php
class QueryRow {
    public array $data = ['x' => 7, 1 => null, '01' => '7'];
    public ?int $number = null;
    public ?QueryRow $next = null;
}
function pairSum(int $x, int $y): int {
    return $x + $y;
}
function main(): void {
    $row = new QueryRow();
    $other = new QueryRow();
    $data = ['x' => ['a' => 3], 'y' => ['a' => 5]];
    $list = [2, 8, 4, 6];
    $n = 0;
    $sum = 0;
    $snapshot = $row->data;
    for ($i = 0; $i < 4; ++$i) {
        $k = ($i & 1) ? 'x' : '1';
        $row->number ??= ++$n;
        $sum += ($row->data[$k] ?? 2) + ($row->number ?? 0) + ($row->next?->number ?? 3);
        $sum += $row?->next?->data[$k] ?? 9;
        $sum += pairSum($row->data[$k] ?? 5, $row->number ?? 3);
        $sum += ($i & 1) ? ($list[$i] ?? 0) : ($list[1] ?? 5);
        $outer = ($i & 1) ? 'x' : 'y';
        $inner = 'a';
        $sum += $data[$outer][$inner] ?? 2;
        $sum += array_key_exists($k, $row->data) ? 10 : 0;
        $sum += in_array(7, $row->data, true) ? 100 : 0;
        $row->next = $other;
        $row->data['x'] *= 2;
    }
    echo json_encode([$n, $sum, $snapshot, $row->data]), "\n";
    $row->data = [0 => 4, 2 => 17, 7 => 23];
    $value = std::any(7);
    $row->data[0] = &$value;
    for ($i = 0; $i < 2; ++$i) {
        $sum += $row->data[count($row->data) - 1];
        $sum += in_array(7, $row->data, true) ? 1 : 0;
        $k = '0';
        $row->data[$k] *= 3;
    }
    echo $sum, ' ', $value, "\n";
    $row->data = [PHP_INT_MAX];
    for ($i = 0; $i < 1; ++$i) {
        $row->data[$i] *= 2;
        echo gettype($row->data[$i]), "\n";
    }
    $source = [1, 2, 3];
    $dest = [1, 2, 3, 'old'];
    for ($i = 0; $i < 3; ++$i) {
        $source[0] = $i;
        $dest = $source;
        $dest[] = $i;
        echo json_encode([$source, $dest]), "\n";
    }
}
?>
--EXPECT--
[1,392,{"x":7,"1":null,"01":"7"},{"x":112,"1":null,"01":"7"}]
427 63
double
[[0,2,3],[0,2,3,0]]
[[1,2,3],[1,2,3,1]]
[[2,2,3],[2,2,3,2]]
