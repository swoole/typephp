--TEST--
Ordered field snapshots preserve getter order, aliases, numeric coercions and builtin errors
--FILE--
<?php
declare(strict_types=1);

final class OrderedFields implements ArrayAccess
{
    public mixed $source;
    public string $trace = '';

    public function __get(string $name): mixed
    {
        $this->trace .= $name . ' ';
        if ($name === 'bad') {
            throw new RuntimeException('read failed');
        }
        if ($name === 'left') {
            return $this->source;
        }
        $this->source = 'changed';
        return $name === 'prefix' ? 'ab' : 'abc';
    }

    public function offsetGet(mixed $key): mixed
    {
        $this->trace .= "[$key] ";
        return $this->source;
    }

    public function offsetExists(mixed $key): bool { throw new RuntimeException('unexpected exists'); }
    public function offsetSet(mixed $key, mixed $value): void { throw new RuntimeException('unexpected set'); }
    public function offsetUnset(mixed $key): void { throw new RuntimeException('unexpected unset'); }
}

function pairOfValues(mixed $a, mixed $b): array
{
    return [$a, $b];
}

function readPairs(mixed $row, mixed $value, mixed $key): void
{
    $row->source =& $value;
    $values = ['01' => &$value];
    var_dump($values[$key] === $row->right);
    $value = 'aa';
    var_dump($row->right > $value);
    $value = 'abc';
    var_dump(str_starts_with($row->left, $row->prefix));
    $value = 'abc';
    echo json_encode(pairOfValues($row[$key], $row->right)), "\n";
    $value = ['label' => 'ABC', 'values' => [1, 2]];
    echo strtolower($row[$key]['label']), ' ', count($row[$key]['values']), "\n";
    try {
        var_dump($row->bad === $row->never);
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    }
    echo $row->trace, "end\n";
}

function numericPairs(mixed $a, mixed $b): array
{
    return [
        $a->x + $b['y'], $a->x - $b['y'], $a->x * $b['y'],
        $a->x < $b['y'], $a->x >= $b['y'], $a->x == $b['y'], $a->x === $b['y'],
    ];
}

function stringPairs(mixed $a, mixed $b): void
{
    try {
        var_dump(str_contains($a->x, $b['y']), str_ends_with($a->x, $b['y']));
    } catch (TypeError $e) {
        echo "type error\n";
    }
}

function main(): void
{
    readPairs(new OrderedFields(), 'abc', '01');
    $results = [];
    foreach ([PHP_INT_MAX, PHP_INT_MIN, 3, -2, 1.25, '02', '2.5', null, false] as $x) {
        foreach ([-1, 0, 2, 1.5, '03'] as $y) {
            $results[] = numericPairs((object) ['x' => $x], ['y' => $y]);
        }
    }
    echo md5(serialize($results)), "\n";
    stringPairs((object) ['x' => "a\0b"], ['y' => "\0b"]);
    stringPairs((object) ['x' => 'a'], ['y' => []]);
    stringPairs((object) ['x' => []], ['y' => 'a']);
}
?>
--EXPECT--
bool(true)
bool(false)
bool(true)
["abc","abc"]
abc 2
read failed
right right left prefix [01] right [01] [01] bad end
d0d41bc722ca76d8196b59586bac5b89
bool(true)
bool(true)
type error
type error
