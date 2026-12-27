--TEST--
Fused slices use source positions before filtering and survivor positions afterwards
--FILE--
<?php
#[Native]
class Row {
    public int $id = 7;
}
function source(): std::vector<int> {
    echo "source\n";
    return std::vector<int>([1, 2, 3, 4, 5, 6, 7, 8]);
}
function section(std::vector<int> $v, int $offset, int $length): int {
    return $v->slice($offset, $length)->reduce(fn(int $s, int $n): int => $s * 10 + $n, 0);
}
function traceValue(int $n): int {
    echo $n;
    return $n;
}
function offset(std::vector<int> $v): int {
    $v->clear();
    return 1;
}
function main(): void {
    $v = source();
    var_dump(section($v, 2, 3), section($v, -4, -1), section($v, -99, 2), section($v, 5, -9));
    var_dump($v->slice(2)->slice(1, -1)->count(), $v->slice(99)->isEmpty());
    $page = $v->filter(fn(int $n): bool => $n % 2 === 0)
              ->slice(1, 2)->map(fn(int $n): int => $n * 10);
    var_dump($page->count(), $page->first(), $page->last());
    $page[0] = 0;
    var_dump($v[3]);
    $nested = source()->slice(-7, -1)->filter(fn(int $n): bool => $n >= 3)
                      ->slice(1, 3)->filter(fn(int $n): bool => $n !== 6)->slice(1);
    var_dump($nested->count(), $nested->last());
    var_dump($v->filter(fn(int $x): bool => $x > 2)->slice(0, 3)->last());
    var_dump($v->filter(fn(int $x): bool => $x > 2)->slice(1, 3)->indexOf(6));
    var_dump($v->filter(fn(int $x): bool => $x > 2)->slice(0, 2)->filter(fn(int $x): bool => $x > 4)->count());
    var_dump($v->filter(fn(int $x): bool => true)->slice(0, 0)->isEmpty());
    var_dump($v->filter(fn(int $x): bool => $x > 7)->slice(1)->count());
    var_dump($v->filter(fn(int $x): bool => $x > 1)->slice(1, 2)->contains(5));
    var_dump($v->filter(fn(int $x): bool => $x % 2 === 0)->slice(-2, -1)->first());
    var_dump($v->map(fn(int $x): int => $x * 2)->slice(-3, 2)->first());
    try {
        $v->filter(fn(int $x): bool => $x > 2)->slice(20, 3)->last();
    } catch (UnderflowException $e) { echo "empty\n"; }
    $empty = std::vector<int>();
    var_dump($empty->slice(-1)->reduce(fn(int $s, int $n): int => $s + $n, 42));
    $matrix = std::array<int, [2, 2]>([[1, 2], [3, 4]]);
    $index = 0;
    $selected = $matrix[$index++]->slice($index)->first();
    var_dump($selected, $index);
    $words = std::vector<string>(['skip', 'a', 'skip', 'b', 'c']);
    var_dump($words->filter(fn(string $s): bool => $s !== 'skip')->slice(1, 1)->last());
    for ($i = 0; $i < 3; ++$i) {
        var_dump($v->filter(fn(int $n): bool => $n > $i)->slice(1, 1)->first());
    }
    $small = std::array<uint8, 4>([100, 200, 100, 2]);
    $bytes = $small->slice(1)->map(fn(uint8 $n): uint8 => $n * 10)
                   ->filter(fn(uint8 $n): bool => $n > 200)->slice(1, 1);
    var_dump($bytes->first());
    $floats = std::vector<float32>([0.5, 16777216.0, 1.0]);
    var_dump($floats->slice(1, 2)->map(fn(float32 $n): float32 => $n + 1.0)
                    ->reduce(fn(float $s, float32 $n): float => $s + $n, 0.0) === 16777218.0);
    $bits = std::vector<bool>([true, false, true]);
    var_dump($bits->slice(-2)->first(), $bits->slice(0, 2)->last());
    $rows = std::array<Row, 2>();
    $r = new Row();
    $rows[0] = $r;
    $kept = $rows->slice(0, 1)->filter(fn(Row $item): bool => $item->id === 7);
    var_dump($kept->first() === $r);
    try {
        $rows->map(fn(Row $item): int => $item->id)->slice(0, 1)->count();
    } catch (Error $e) { echo "null\n"; }
    $part = $v->map(fn(int $n): int => traceValue($n))->slice(0, 1);
    echo " first=", $part->first(), "\n";
    $result = $v->filter(fn(int $n): bool => $n > 3)->slice(offset($v), 1);
    var_dump($result->first(), $v->count());
}
?>
--EXPECT--
source
int(345)
int(567)
int(12)
int(0)
int(4)
bool(true)
int(2)
int(40)
int(60)
int(4)
source
int(1)
int(5)
int(5)
int(2)
int(0)
bool(true)
int(0)
bool(false)
int(6)
int(12)
empty
int(42)
int(2)
int(1)
string(1) "b"
int(2)
int(3)
int(4)
int(232)
bool(true)
bool(false)
bool(false)
bool(true)
null
12345678 first=1
int(5)
int(0)
