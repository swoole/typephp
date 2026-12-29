--TEST--
Foreach over optional dimensions snapshots the selected value before binding targets
--FILE--
<?php
class OptionalOffsets implements ArrayAccess
{
    public function offsetExists(mixed $key): bool
    {
        echo "check-", $key, "|";
        return $key !== 'missing';
    }
    public function offsetGet(mixed $key): mixed
    {
        echo "read-", $key, "|";
        if ($key === 'error') {
            throw new RuntimeException('stopped');
        }
        return $key === 'null' ? null : new ArrayIterator(['x' => 7, 4 => 8]);
    }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function readOptional(mixed $row, string $field): void
{
    foreach ($row[$field] ?? [] as $k => $v) {
        echo $k, '=', $v, '|';
        $row = null;
    }
    echo "end\n";
}

function sameTarget(mixed $row): void
{
    foreach ($row['data']['items'] ?? [] as $row) {
        echo $row, '|';
    }
    echo "\n";
}

function optionalSum(array $row): void
{
    $sum = 0;
    foreach ($row['items'] ?? [] as $k => $v) {
        $sum += $v;
    }
    echo $sum, '/', $k, '/', $v, "\n";
}

function checkDimensionReference(mixed $a): void
{
    unset($a[1]);
    $row = ['items' => &$a];
    foreach ($row['items'] ?? [] as $k => $value) {
        echo $k, '=', $value, '|';
        $a = [42];
    }
    echo "\n";
}

function main(): void
{
    foreach ([[], ['items' => null], ['items' => []], ['items' => [4, 5]]] as $row) {
        $v = 99;
        foreach ($row['items'] ?? [] as $v) {}
        echo $v, '|';
    }
    echo "\n";
    readOptional([2 => [8, 9], '02' => [3]], '2');
    readOptional([2 => [8, 9], '02' => [3]], '02');
    sameTarget(['data' => ['items' => [10, 11]]]);
    optionalSum(['items' => [2, 3, 4]]);
    optionalSum(['items' => [2, 3, 'last' => 5]]);
    checkDimensionReference([1, 2, 3]);
    $source = new OptionalOffsets();
    foreach (['missing', 'null', 'found', 'error'] as $field) {
        try {
            readOptional($source, $field);
        } catch (RuntimeException $e) {
            echo $e->getMessage(), "\n";
        }
    }
}
?>
--EXPECT--
99|99|99|5|
0=8|1=9|end
0=3|end
10|11|
9/2/4
10/last/5
0=1|2=3|
check-missing|end
check-null|read-null|end
check-found|read-found|x=7|4=8|end
check-error|read-error|stopped
