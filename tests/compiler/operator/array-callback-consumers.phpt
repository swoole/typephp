--TEST--
Filtered values, keys, counts, columns and mapped sums preserve PHP results and callback effects
--FILE--
<?php
declare(strict_types=1);

function projections(array $rows, int $limit): void
{
    $active = array_values(array_filter($rows, static fn(array $r): bool => $r['active']));
    $keys = array_keys(array_filter($rows, static fn(array $r): bool => $r['rank'] > $limit));
    $count = count(array_filter($rows, static fn($r) => $r['active'] && $r['rank'] > $limit));
    $ids = array_column(array_filter($rows, static fn($r) => $r['active']), 'id');
    $sum = array_sum(array_map(static fn(array $r): int => $r['rank'] * 2, $rows));
    echo json_encode([count($active), $keys, $count, $ids, $sum]), "\n";
    if ($active) {
        $active[0]['rank'] = 999;
        echo $rows[-3]['rank'], "\n";
    }
}

function numbers(array $items): void
{
    echo json_encode(array_values(array_filter($items, static fn(int $v): bool => $v > 0))), "\n";
    $sum = array_sum(array_map(static fn(int $v) => $v * 2, $items));
    echo is_float($sum) ? "float\n" : "int\n";
}

function convertedValues(mixed $v): void
{
    $items = [&$v, true, false];
    numbers($items);
    echo json_encode(array_keys(array_filter($items, static fn(string $s): bool => $s === '1'))), "\n";
    echo json_encode($items), "\n";
}

function effects(array $rows): void
{
    $calls = 0;
    $result = array_keys(array_filter($rows, static function ($v) use (&$calls) {
        ++$calls;
        return $v > 0;
    }));
    echo json_encode([$calls, $result]), "\n";
}

function sumKeys(array $rows): void
{
    for ($i = 0; $i < 2; ++$i) {
        echo array_sum(array_map(static fn(string $k): string => '1' . $k, array_keys($rows))), "\n";
    }
}

function main(): void
{
    projections([], 1);
    projections([
        -3 => ['active' => true, 'id' => null, 'rank' => 3],
        '08' => ['active' => false, 'id' => 7, 'rank' => 5],
        12 => ['active' => true, 'rank' => 0],
        'last' => ['active' => true, 'id' => 9, 'rank' => 4],
    ], 2);
    numbers([1, -2, 3]);
    numbers([PHP_INT_MIN]);
    numbers([intdiv(PHP_INT_MIN, 2), -1]);
    numbers([1, 2, '3']);
    convertedValues('4');
    try {
        numbers([1, 2, 'bad']);
    } catch (TypeError $e) {
        echo "type error\n";
    }
    effects([1, -2, 3]);
    sumKeys(['01' => 1, '02' => 2]);
}
?>
--EXPECT--
[0,[],0,[],0]
[3,[-3,"08","last"],2,[null,9],24]
3
[1,3]
int
[]
float
[]
float
[1,2,"3"]
int
["4",true]
int
[1]
["4",true,false]
type error
[3,[0,2]]
203
203
