--TEST--
Unsupported row predicates, lookups and arithmetic keep their original operands
--FILE--
<?php
declare(strict_types=1);

function oddCount(array $values): int
{
    $count = 0;
    foreach ($values as $value) {
        if ($value % 2) {
            ++$count;
        }
    }
    return $count;
}

function consumeRows(array $rows, int $needle, int $first): void
{
    $matches = 0;
    $sum = 0.0;
    $selected = 0;
    foreach ($rows as $row) {
        $matches += (int) in_array($needle, $row['values'], true);
        $sum += $row['n'] + abs($row['m']);
        $sum += abs($row['m']) + $row['n'];
        $selected += [$first, 2][$row['key']] ?? 0;
    }
    var_dump($matches, $sum, $selected);
}

function main(): void
{
    var_dump(oddCount([1, 2, 3]), oddCount([2, 4]));
    consumeRows([
        ['values' => [1], 'n' => 1.0, 'm' => -0.5, 'key' => 0],
        ['values' => ['1'], 'n' => 2.0, 'm' => 0.25, 'key' => 1],
    ], 1, 4);
}
?>
--EXPECT--
int(2)
int(0)
int(1)
float(7.5)
int(6)
