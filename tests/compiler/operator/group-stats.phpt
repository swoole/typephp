--TEST--
Grouped fields preserve default values, operand snapshots, references and overloaded group access
--FILE--
<?php
declare(strict_types=1);

final class StatsOffsets implements ArrayAccess
{
    public mixed $value = null;
    public string $key = 'a';
    public function offsetExists(mixed $offset): bool
    {
        echo "has($offset) ";
        return true;
    }
    public function offsetGet(mixed $offset): mixed
    {
        echo "get($offset) ";
        if ($offset === 'key') { return $this->key; }
        if ($offset === 'qty') { $this->key = 'b'; return 4; }
        return $this->value;
    }
    public function offsetSet(mixed $offset, mixed $value): void
    {
        echo "set($offset,$value) ";
        $this->value = $value;
    }
    public function offsetUnset(mixed $offset): void {}
}

function addStats(array $out, array $rows): array
{
    foreach ($rows as $row) {
        $out[$row['key']]['sum'] = ($out[$row['key']]['sum'] ?? 2) + $row['qty'];
    }
    return $out;
}

function updateStats(array $out, array $rows): array
{
    foreach ($rows as $row) {
        $out[$row['key']]['sum'] ??= 5;
        $out[$row['key']]['sum'] += $row['qty'];
    }
    return $out;
}

function referenceStats(mixed $sum): void
{
    $input = ['a' => ['sum' => &$sum]];
    $rows = [['key' => 'a', 'qty' => 4]];
    echo json_encode(updateStats($input, $rows)), " $sum\n";
    echo json_encode(addStats($input, $rows)), " $sum\n";
}

function sharedGroup(mixed $group): void
{
    $input = ['a' => &$group];
    $rows = [['key' => 'a', 'qty' => 4]];
    updateStats($input, $rows);
    echo json_encode($group), "\n";
    addStats($input, $rows);
    echo json_encode($group), "\n";
}

function main(): void
{
    $rows = [
        ['key' => 'a', 'qty' => '3'], ['key' => 'b', 'qty' => 1.5],
        ['key' => 'c', 'qty' => 7], ['key' => 'd', 'qty' => 2],
        ['key' => '3', 'qty' => 4], ['key' => 3, 'qty' => -1],
        ['key' => '03', 'qty' => 6], ['key' => "a\0b", 'qty' => 9],
    ];
    $original = ['a' => ['sum' => null], 'b' => ['sum' => false], 'c' => null, 'd' => []];
    echo json_encode(addStats($original, $rows)), "\n";
    echo json_encode(updateStats($original, $rows)), "\n";
    echo json_encode($original), "\n";
    referenceStats(null);
    sharedGroup(['sum' => 1]);
    sharedGroup(null);
    $max = ['a' => ['sum' => PHP_INT_MAX]];
    $more = [['key' => 'a', 'qty' => 1]];
    var_dump(is_float(addStats($max, $more)['a']['sum']), is_float(updateStats($max, $more)['a']['sum']));
    $out = [];
    foreach ([[], ['tag' => null], ['tag' => '0'], ['tag' => '01']] as $row) {
        $out[$row['tag'] ?? '0'][0] = ($out[$row['tag'] ?? '0'][0] ?? 1) - 2;
    }
    echo json_encode($out), "\n";
    $groups = [];
    foreach ($rows as $row) {
        $key = $row['key'];
        $groups[$key] ??= ['sum' => 1];
        $groups[$key]['sum'] += $row['qty'];
    }
    echo json_encode($groups), "\n";
    $group = new StatsOffsets();
    updateStats(['a' => $group], $more);
    echo "done\n";
    addStats(['a' => $group], $more);
    echo "done\n";
    echo json_encode(addStats([], [new StatsOffsets()])), "\n";
    echo json_encode(updateStats([], [new StatsOffsets()])), "\n";
}
?>
--EXPECT--
{"a":{"sum":5},"b":{"sum":1.5},"c":{"sum":9},"d":{"sum":4},"3":{"sum":5},"03":{"sum":8},"a\u0000b":{"sum":11}}
{"a":{"sum":8},"b":{"sum":1.5},"c":{"sum":12},"d":{"sum":7},"3":{"sum":8},"03":{"sum":11},"a\u0000b":{"sum":14}}
{"a":{"sum":null},"b":{"sum":false},"c":null,"d":[]}
{"a":{"sum":9}} 9
{"a":{"sum":13}} 13
{"sum":5}
{"sum":9}
{"sum":9}
{"sum":13}
bool(true)
bool(true)
{"0":[-5],"01":[-1]}
{"a":{"sum":4},"b":{"sum":2.5},"c":{"sum":8},"d":{"sum":3},"3":{"sum":4},"03":{"sum":7},"a\u0000b":{"sum":10}}
has(sum) get(sum) set(sum,5) get(sum) set(sum,6) done
has(sum) get(sum) set(sum,7) done
get(key) get(key) get(qty) {"a":{"sum":6}}
get(key) get(key) get(qty) {"a":{"sum":9}}
