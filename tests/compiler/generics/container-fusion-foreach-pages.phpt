--TEST--
Foreach fuses dynamic pages on rows, fields and temporary containers while preserving evaluation order and keys
--FILE--
<?php
#[Native]
class Pages {
    public std::vector<uint8> $items;
    public function values(): std::vector<int> {
        echo "method\n";
        return std::vector<int>([1, 2, 3, 4, 5]);
    }
}
function source(): std::vector<int> {
    echo "source\n";
    return std::vector<int>([1, 2, 3, 4, 5, 6, 7, 8]);
}
function firstMatch(int $offset, int $limit): int {
    foreach (source()->filter(fn(int $n): bool => $n % 2 === 0)
                     ->slice($offset, $limit) as $n) {
        return $n;
    }
    return -1;
}
function checkPage(std::vector<int> $v, int $offset, int $size, bool $tail): void {
    $filtered = $v->filter(fn(int $x): bool => $x % 2 === 0);
    $page = $filtered->slice($tail ? -$size : $offset, $size > 0 ? $size : 0);
    $expected = 0;
    foreach ($page as $idx => $n) {
        $expected = $expected * 10 + $n + $idx;
    }
    $result = 0;
    foreach ($v->filter(fn(int $x): bool => $x % 2 === 0)
               ->slice($tail ? -$size : $offset, $size > 0 ? $size : 0) as $i => $value) {
        $offset = 0;
        $size = 0;
        $tail = !$tail;
        $result = $result * 10 + $value + $i;
    }
    if ($result !== $expected) {
        throw new RuntimeException('dynamic page mismatch');
    }
}
function selectedOffset(std::vector<int> $v): int {
    echo "offset\n";
    $v->clear();
    return 1;
}
function main(): void {
    $v = source();
    for ($offset = -5; $offset <= 5; ++$offset) {
        for ($size = -1; $size <= 5; ++$size) {
            checkPage($v, $offset, $size, false);
            checkPage($v, $offset, $size, true);
        }
    }
    echo "pages ok\n";
    var_dump(firstMatch(-2, 2), firstMatch(0, 0));
    $rows = std::array<int, [2, 4]>([[1, 2, 3, 4], [5, 6, 7, 8]]);
    $row = 0;
    $width = 2;
    $sum = 0;
    foreach ($rows[$row++]->filter(fn(int $n): bool => $n > $row)
                          ->slice($row, $width) as $key => $num) {
        $sum += $key + $num;
    }
    var_dump($row, $sum);
    $p = new Pages();
    $p->items[] = 1;
    $p->items[] = 100;
    $p->items[] = 2;
    $p->items[] = 200;
    $factor = 10;
    $total = 0;
    foreach ($p->items->map(fn(uint8 $x): uint8 => $x * $factor)
                      ->filter(fn(uint8 $x): bool => $x > 200)
                      ->slice(-$width) as $idx => $val) {
        $factor = 0;
        $total += $val + $idx;
    }
    var_dump($total, $p->items->count());
    $start = 1;
    $acc = 0;
    foreach ($p->values()->slice($start, $width + 1)
                         ->filter(fn(int $x): bool => $x > 1)
                         ->slice(-$width) as $pos => $value) {
        if ($pos === 0) {
            continue;
        }
        $acc = $value;
        break;
    }
    var_dump($acc, $pos);
    $tail = true;
    $nested = 0;
    foreach ($v->filter(fn(int $n): bool => $n > 2)
               ->slice($tail && $width > 0 ? -$width : $start, $width) as $pos => $n) {
        $nested += $n + $pos;
    }
    var_dump($nested);
    $fallback = 0;
    foreach ($v->filter(fn(int $x): bool => $x <= 4)
               ->slice($tail ? selectedOffset($v) : 0, $width) as $n) {
        $fallback += $n;
    }
    var_dump($fallback, $v->count());
}
?>
--EXPECT--
source
pages ok
source
source
int(6)
int(-1)
int(1)
int(8)
int(441)
int(4)
method
int(4)
int(1)
int(16)
offset
int(5)
int(0)
