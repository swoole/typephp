--TEST--
Unused maps preserve receiver evaluation, filtering, slice storage and observable callbacks
--FILE--
<?php
#[Native]
class Row {
    public int $id = 1;
}
function values(): std::vector<uint8> {
    echo "source\n";
    return std::vector<uint8>([1, 100, 2, 200, 3]);
}
function observed(int $v): int {
    echo $v, ' ';
    return $v;
}
function page(std::vector<uint8> $v, int $offset, int $limit): void {
    var_dump($v->filter(fn(uint8 $n): bool => $n >= 100)
               ->map(fn(uint8 $n): string => 'ok')
               ->slice($offset, $limit)
               ->map(fn(string $s): bool => $s === 'ok')->count());
    var_dump($v->map(fn(uint8 $n): uint16 => $n * 10)
               ->filter(fn(uint16 $n): bool => $n >= 1000)
               ->map(fn(uint16 $n): float32 => $n * 1.0)
               ->slice($offset, $limit)->isEmpty());
    var_dump($v->filter(fn(uint8 $n): bool => $n >= 100)->map(fn(uint8 $n): uint16 => $n + 1)
               ->slice($offset, $limit)->keyExists(1));
}
function main(): void {
    var_dump(values()->map(fn(uint8 $n): uint8 => $n * 10)->count());
    $v = values();
    $factor = 10;
    var_dump($v->map(fn(uint8 $n): int => $n * $factor)->map(fn(int $n): bool => $n > 0)->isEmpty());
    var_dump($v->map(fn(uint8 $n): uint16 => $n * 10)->slice(-4, -1)->map(fn(uint16 $n): int => $n + 2)->count());
    var_dump($v->map(fn(uint8 $n): bool => $n > 1)->slice(10)->isEmpty());
    var_dump($v->map(fn(uint8 $n): int => $n + 20)->keyExists(4));
    var_dump($v->map(fn(uint8 $n): uint8 => $n * 10)
               ->filter(fn(uint8 $n): bool => $n > 220)->map(fn(uint8 $n): int => $n + 1)->count());
    page($v, 0, 2);
    page($v, -2, -1);
    page($v, -1, 0);
    $empty = std::vector<int>();
    var_dump($empty->map(fn(int $n): int => 7)->isEmpty());
    $matrix = std::array<int, [2, 2]>([[1, 2], [3, 4]]);
    $row = 0;
    $count = $matrix[$row++]->map(fn(int $x): int => $x * 2)->slice($row)->count();
    var_dump($count, $row);
    $floats = std::array<float32, 2>([16777216.0, 0.5]);
    var_dump($floats->map(fn(float32 $x): float32 => $x + 1.0)
                    ->filter(fn(float32 $x): bool => $x > 16777216.0)
                    ->map(fn(float32 $x): float => $x * 2.0)->isEmpty());
    $map = std::map<uint8, int>();
    $map[255] = 100;
    var_dump($map->map(fn(int $n): int => $n + 2)->keyExists(-1));
    var_dump($map->map(fn(int $n): bool => $n > 0)->values()->count());
    $tree = std::orderedMap<string, int>();
    $tree['z'] = 20;
    $tree['a'] = 10;
    $names = $tree->map(fn(int $n): int => $n * 3)->keys();
    var_dump($names->first(), $names->last());
    var_dump($tree->map(fn(int $n): int => $n * 3)->filter(fn(int $n): bool => $n > 50)
                  ->map(fn(int $n): int => $n + 1)->keys()->first());
    $slots = std::array<Row, 2>();
    $slots[0] = new Row();
    try {
        $slots->map(fn(Row $item): int => $item->id)->count();
    } catch (Error $e) { echo "null check\n"; }
    $n = $v->map(fn(uint8 $x): int => observed($x))->count();
    echo "count=", $n, "\n";
    $isEmpty = $v->map(fn(uint8 $x): int => observed($x))->isEmpty();
    echo "empty\n";
    var_dump($isEmpty);
}
?>
--EXPECT--
source
int(5)
source
bool(false)
int(3)
bool(true)
bool(true)
int(1)
int(2)
bool(false)
bool(true)
int(1)
bool(false)
bool(false)
int(0)
bool(true)
bool(false)
bool(true)
int(1)
int(1)
bool(true)
bool(true)
int(1)
string(1) "a"
string(1) "z"
string(1) "z"
null check
1 100 2 200 3 count=5
1 100 2 200 3 empty
bool(false)
