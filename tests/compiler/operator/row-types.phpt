--TEST--
Loop type predicates preserve nested defaults, references, object tests and short-circuit reads
--FILE--
<?php
declare(strict_types=1);

final class TypeRow implements ArrayAccess, Countable
{
    public function offsetExists(mixed $key): bool
    {
        echo "has($key) ";
        return $key !== 'absent';
    }
    public function offsetGet(mixed $key): mixed
    {
        echo "get($key) ";
        if ($key === 'bad') { throw new RuntimeException('stop'); }
        return $key === 'meta' ? ['v' => 7] : '7';
    }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
    public function count(): int { echo "count "; return 1; }
}

function typeChecks(array $rows): void
{
    foreach ($rows as $row) {
        if (is_string($row['meta']['v'])) { echo 's'; }
        if (is_int($row['meta']['v'])) { echo 'i'; }
        if (is_numeric($row['meta']['v'] ?? '')) { echo 'n'; }
        if (is_scalar($row['meta']['v'])) { echo 'p'; }
        if (is_array($row['meta']['v'] ?? null)) { echo 'a'; }
        if (is_null($row['meta']['v'] ?? null)) { echo 'z'; }
        if (is_countable($row['meta']['v'])) { echo 'c'; }
        if (is_iterable($row['meta']['v'])) { echo 't'; }
        if (is_bool($row['meta']['v'] ?? false)) { echo 'b'; }
        if (is_object($row['meta']['v'])) { echo 'o'; }
        if (is_int($row['absent'] ?? 0)) { echo 'd'; }
        echo ".\n";
    }
}

function byReference(mixed $value): void
{
    $rows = [['meta' => ['v' => &$value]]];
    typeChecks($rows);
    $value = ' -2.3e+4 ';
    countKeys([0, false, &$value], null);
    typeChecks($rows);
}

function countKeys(array $values, mixed $value): void
{
    if ($value === false) { $value = new LastTarget(); }
    $count = 2;
    foreach ($values as $value) {
        if (is_int($value) || is_string($value)) { $count++; }
    }
    echo $count, ' ', gettype($value), "\n";
    foreach ($values as $value) {
        if (is_numeric($value)) { ++$count; }
    }
    echo $count, ' ', gettype($value), "\n";
}

final class LastTarget
{
    public function __destruct() { echo "drop "; }
}

function main(): void
{
    byReference(false);
    countKeys([], 'keep');
    countKeys([1, 'x', '23', [], true, null, ['id' => 3]], null);
    countKeys([1, 'x', false, '23'], false);
    countKeys(['k' => '3', 'a' => false], 0);
    $items = [1, 2, '3', 4];
    unset($items[1]);
    countKeys($items, null);
    $values = [0, 3, -1.5, '0', '2x', '', '01', false, true, [], [1], null, new TypeRow(), new stdClass()];
    $rows = [];
    foreach ($values as $value) {
        $rows[] = ['meta' => ['v' => $value]];
        if (is_countable($value)) { echo 'c'; }
        if (is_iterable($value)) { echo 't'; }
        if (is_int($value) || is_string($value)) { echo 'k'; }
        echo ".\n";
    }
    typeChecks($rows);
    typeChecks([new TypeRow()]);
    foreach ([new TypeRow()] as $row) {
        if (is_string($row['v']) || is_int($row['bad'])) { echo "ok "; }
        try {
            if (is_int($row['bad'] ?? 0)) { echo 'unexpected'; }
        } catch (RuntimeException $e) {
            echo $e->getMessage(), "\n";
        }
    }
}
?>
--EXPECT--
pbd.
4 string
6 string
snpd.
2 string
2 string
5 array
7 array
drop 5 string
7 string
3 boolean
4 boolean
5 integer
8 integer
k.
k.
.
k.
k.
k.
k.
.
.
ct.
ct.
.
c.
.
inpd.
inpd.
npd.
snpd.
spd.
spd.
snpd.
pbd.
pbd.
actd.
actd.
zbd.
cod.
od.
get(meta) get(meta) ihas(meta) get(meta) nget(meta) phas(meta) get(meta) has(meta) get(meta) get(meta) get(meta) has(meta) get(meta) get(meta) has(absent) d.
get(v) ok has(bad) get(bad) stop
