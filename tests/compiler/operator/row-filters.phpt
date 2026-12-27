--TEST--
Optional scalar filters distinguish null, false, numeric strings and overloaded offsets
--FILE--
<?php
declare(strict_types=1);

final class FilterRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool
    {
        echo "has($key) ";
        return $key !== 'absent';
    }
    public function offsetGet(mixed $key): mixed
    {
        echo "get($key) ";
        if ($key === 'fail') {
            throw new RuntimeException('stop');
        }
        return '01';
    }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function compareRows(array $rows, string $wanted): void
{
    foreach ($rows as $row) {
        if ($row['a'] === $row['b']) { echo 's'; }
        if ($row['a'] == $row['b']) { echo 'l'; }
        if (($row['a'] ?? '') !== ($row['b'] ?? '')) { echo 'd'; }
        if (($row['a'] ?? '') == '1') { echo 'n'; }
        if ('01' === ($row['a'] ?? '')) { echo 'r'; }
        if (($row['a'] ?? '') === $wanted) { echo 'w'; }
        if (($row['a'] ?? true) === true) { echo 't'; }
        if (($row['meta']['id'] ?? '') === ($row['a'] ?? '')) { echo 'm'; }
        if (in_array($row['a'] ?? null, [null, '1', false, 2], true)) { echo 'a'; }
        if (!in_array($row['absent'] ?? 'other', ['01', '1'], true)) { echo 'x'; }
        echo ".\n";
    }
}

function referenced(mixed $value): void
{
    $rows = [['a' => &$value, 'b' => 1, 'meta' => ['id' => &$value]]];
    compareRows($rows, '01');
    $value = false;
    compareRows($rows, '01');
}

function main(): void
{
    referenced('01');
    compareRows([
        ['a' => 0, 'b' => '0'],
        ['a' => null, 'b' => false],
        ['a' => true, 'b' => 'yes'],
        ['a' => '1', 'b' => 1],
        ['a' => '1e0', 'b' => '01'],
        ['a' => 1.0, 'b' => 1],
        ['a' => "a\0b", 'b' => 'a'],
        ['a' => [1], 'b' => [1]],
    ], "a\0b");
    foreach ([0, null, 1, '1', '01', 2, false, true, '2', 2.0, "a\0b"] as $value) {
        if (($value ?? 0) >= 2) { echo 'g'; }
        if (($value ?? '') !== '') { echo 'p'; }
        if (in_array($value ?? 0, [0, '1', 2, "a\0b"], true)) { echo 'y'; }
        echo ".\n";
    }
    foreach ([new FilterRow()] as $row) {
        if (($row['a'] ?? '') === '01') { echo "yes "; }
        if (in_array($row['absent'] ?? 'none', ['none', '1'], true)) { echo "default "; }
        try {
            if (($row['fail'] ?? '') !== ($row['b'] ?? '')) { echo 'unexpected'; }
        } catch (RuntimeException $e) {
            echo $e->getMessage(), "\n";
        }
    }
}
?>
--EXPECT--
ldnrwmx.
dmax.
ldx.
ldtmax.
ldntx.
ldnax.
ldnx.
ldnx.
dwx.
slx.
py.
y.
p.
py.
p.
gpy.
p.
gp.
gp.
gp.
gpy.
has(a) get(a) yes has(absent) default has(fail) get(fail) stop
