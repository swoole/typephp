--TEST--
Nested row probes preserve references, defaults, overflow and ordered ArrayAccess callbacks
--FILE--
<?php
declare(strict_types=1);

class NestedRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool
    {
        echo "isset($key) ";
        return $key !== 'nick';
    }

    public function offsetGet(mixed $key): mixed
    {
        echo "get($key) ";
        return match ($key) {
            'data' => new NestedRow(),
            'list' => [2, 7],
            'name' => 'ab-c',
            default => 7,
        };
    }

    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function inspectRows(array $rows): void
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += ($row['data']['n'] >> 1) & 3;
        $sum += count(array_keys($row['data']['list']));
        $sum += array_sum($row['data']['list']);
        $sum += (int)in_array($row['data']['n'], $row['data']['list'], true);
        $sum += strlen($row['data']['name']);
        $sum += count(explode('-', $row['data']['name']));
        $sum += (int)str_starts_with($row['data']['name'], 'ab');
        echo $sum, "\n";
    }
}

function defaults(array $rows): void
{
    foreach ($rows as $row) {
        echo strlen(trim($row['data']['nick'] ?? ' ab ')), ' ';
        echo (int)str_contains($row['data']['nick'] ?? 'ab', 'ab'), ' ';
        echo ($row['data']['n'] ?? 3) & 7, ' ';
        echo count($row['data']['list'] ?? []), "\n";
    }
}

function boundaries(array $rows): void
{
    foreach ($rows as $row) {
        echo (int)is_float(array_sum($row['a']['b']['list'])), ' ';
        try {
            echo strlen($row['a']['b']['name']);
        } catch (TypeError $e) {
            echo "type error";
        }
        echo "\n";
    }
}

function references(mixed $n, mixed $name, mixed $data): void
{
    $data = ['n' => &$n, 'name' => &$name, 'list' => [2, &$n]];
    inspectRows([['data' => &$data]]);
}

function main(): void
{
    references(7, 'ab-c', null);
    inspectRows([['data' => new NestedRow()], new NestedRow()]);
    defaults([[], ['data' => null], ['data' => ['nick' => null, 'n' => 0]],
        ['data' => ['nick' => ' x ', 'n' => 9, 'list' => [1]]],
        ['data' => new NestedRow()], new NestedRow()]);
    boundaries([['a' => ['b' => ['list' => [PHP_INT_MAX, 1], 'name' => 123]]],
        ['a' => ['b' => ['list' => [2, 3], 'name' => "ab\0cd"]]]]);
}
?>
--EXPECT--
22
get(n) get(list) get(list) get(n) get(list) get(name) get(name) get(name) 22
get(data) get(n) get(data) get(list) get(data) get(list) get(data) get(n) get(data) get(list) get(data) get(name) get(data) get(name) get(data) get(name) 44
2 1 3 0
2 1 3 0
2 1 0 0
1 0 1 1
isset(nick) 2 isset(nick) 1 isset(n) get(n) 7 isset(list) get(list) 2
isset(data) get(data) isset(nick) 2 isset(data) get(data) isset(nick) 1 isset(data) get(data) isset(n) get(n) 7 isset(data) get(data) isset(list) get(list) 2
1 type error
0 5
