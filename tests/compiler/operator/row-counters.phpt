--TEST--
Row counters snapshot computed keys and preserve numeric keys, COW, references, warnings and overflow
--FILE--
<?php
declare(strict_types=1);

final class CounterRow implements ArrayAccess
{
    public string $key = 'a';
    public function offsetExists(mixed $offset): bool
    {
        echo "has($offset) ";
        return true;
    }
    public function offsetGet(mixed $offset): mixed
    {
        echo "get($offset) ";
        if ($offset === 'step') { $this->key = 'b'; return 4; }
        return $this->key;
    }
    public function offsetSet(mixed $offset, mixed $value): void {}
    public function offsetUnset(mixed $offset): void {}
}

function adjustCounters(array $out, array $rows): array
{
    foreach ($rows as $row) {
        $out[$row['key']]++;
        ++$out[$row['key']];
        $out[$row['meta']['key']]--;
        --$out[$row['other'] ?? 'b'];
        $out[$row['other'] ?? 'b'] += 3;
        $out[$row['key'] ?? 0] -= 2;
    }
    return $out;
}

function referenceCounter(mixed $n): void
{
    $initial = ['a' => &$n, 'b' => 7, 0 => 0, 1 => 1, '01' => 2, -2 => 3, "a\0b" => 4];
    $rows = [];
    foreach (['a', 'b', '1', true, false, '01', '-2', "a\0b"] as $key) {
        $rows[] = ['key' => $key, 'meta' => ['key' => $key], 'other' => null];
    }
    $changed = adjustCounters($initial, $rows);
    echo json_encode([$initial, $changed, $n]), "\n";
}

function main(): void
{
    referenceCounter(9);
    $out = ['a' => 0, 'b' => 0];
    foreach ([new CounterRow()] as $row) {
        $out[$row['key']]++;
        $out[$row['key'] ?? 'other'] += $row['step'];
        --$out[$row['key']];
    }
    echo json_encode($out), "\n";

    $notices = [];
    set_error_handler(function (int $level, string $message, string $file, int $line) use (&$notices): bool {
        if ($level === E_DEPRECATED) { $notices[] = $message; }
        if ($level === E_WARNING) { echo $message, "\n"; }
        return true;
    });
    $limits = [PHP_INT_MAX, PHP_INT_MIN, 'az', '11', 1.5];
    foreach ([['high' => 0, 'low' => 1, 'word' => 2, 'number' => 3, 'price' => 4]] as $row) {
        ++$limits[$row['high']];
        $limits[$row['low']]--;
        $limits[$row['word']]++;
        $limits[$row['number'] ?? 0] += 2;
        $limits[$row['price']]++;
    }
    var_dump(is_float($limits[0]), is_float($limits[1]), $limits[2], $limits[3], $limits[4]);

    $counts = [];
    foreach ([['key' => 'new'], ['key' => 'new'], ['key' => 5]] as $row) {
        $counts[$row['key']]++;
        $counts[$row['fallback'] ?? 'default'] += 2;
    }
    echo json_encode($counts), "\n";
    foreach ([['key' => []]] as $row) {
        try { $out[$row['key']]++; } catch (TypeError $e) { echo "invalid\n"; }
    }
    $alias = ['key' => 'key'];
    foreach ([0] as $unused) {
        ++$alias[$alias['key']];
    }
    echo json_encode($alias), "\n";
    restore_error_handler();
    var_dump(count($notices) === (PHP_VERSION_ID >= 80500 ? 2 : 0));
}
?>
--EXPECT--
[{"a":8,"b":7,"0":0,"1":1,"01":2,"-2":3,"a\u0000b":4},{"a":8,"b":22,"0":-1,"1":-1,"01":1,"-2":2,"a\u0000b":3},8]
get(key) has(key) get(key) get(step) get(key) {"a":5,"b":-1}
bool(true)
bool(true)
string(2) "ba"
int(13)
float(2.5)
Undefined array key "new"
Undefined array key "default"
Undefined array key 5
{"new":2,"default":6,"5":1}
invalid
{"key":"kez"}
bool(true)
