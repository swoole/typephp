--TEST--
Row lookup keys preserve numeric strings, nulls, references, defaults and offset effects
--FILE--
<?php
declare(strict_types=1);

final class LookupRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "exists($key) "; return true; }
    public function offsetGet(mixed $key): mixed
    {
        echo "get($key) ";
        if ($key === 'fail') {
            throw new RuntimeException('offset');
        }
        return '01';
    }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function lookups(array $rows, array $map): void
{
    $total = 0;
    foreach ($rows as $row) {
        $total += $map[$row['id']] ?? 7;
        $total += ($map[$row['id']] ?? 1) * $row['qty'];
        $total += ['01' => 3, 1 => 9][$row['id']] ?? 2;
        if (isset($map[$row['id']])) { echo 's'; }
        if (array_key_exists($row['id'], $map)) { echo 'k'; }
        if (empty($map[$row['id']])) { echo 'e'; }
        if (($map[$row['id']] ?? 0) === 5) { echo 'i'; }
        if (($map[$row['id']] ?? 0) >= 5) { echo 'g'; }
        if ($map[$row['id']] ?? false) { echo 't'; }
        echo " ", $total, "\n";
    }
}

function withReferences(mixed $key, mixed $entry): void
{
    $map = ['01' => &$entry, 1 => '5', -1 => null, 2 => 0, 'x' => false];
    $rows = [['id' => &$key, 'qty' => 2], ['id' => '1', 'qty' => 4], ['id' => true, 'qty' => 3],
        ['id' => '-1', 'qty' => 5], ['id' => 2, 'qty' => 6], ['id' => 'x', 'qty' => 1], ['id' => 9, 'qty' => 1]];
    lookups($rows, $map);
    $entry = 8;
    $sum = 0;
    foreach ([$key, 1, '1', '-1', 9] as $value) {
        $sum += $map[$value] ?? 3;
    }
    echo $sum, "\n";
}

function offsets(array $rows, array $map): void
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += $map[$row['id']] ?? 3;
        $sum += $map[$row['id']];
        if (isset($map[$row['id']])) { echo "set "; }
        if (empty($map[$row['id']])) { echo "empty "; }
        if (array_key_exists($row['id'], $map)) { echo "key "; }
        echo $sum, "\n";
    }
}

function main(): void
{
    withReferences('01', 5);
    offsets([new LookupRow(), ['id' => '01']], ['01' => 4]);
    $map = ['01' => 3];
    $sum = 0;
    $rows = [
        ['id' => '01', 'price' => 99, 'fail' => 'missing'],
        ['id' => 'other', 'price' => 7, 'fail' => 'missing'],
        new LookupRow(),
    ];
    foreach ($rows as $row) {
        $sum += $map[$row['id']] ?? $row['price'];
        try {
            $sum += $map[$row['fail']] ?? 1;
        } catch (RuntimeException $e) {
            echo $e->getMessage(), " ";
        }
    }
    echo $sum, "\n";
}
?>
--EXPECT--
skigt 18
skgt 52
skgt 81
ke 95
ske 97
ske 99
e 109
24
get(id) get(id) get(id) set get(id) get(id) key 8
set key 16
get(id) get(fail) offset 15
