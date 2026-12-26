--TEST--
Loop predicates read offsets once and preserve short-circuiting, references and mixed values
--FILE--
<?php
declare(strict_types=1);

final class PredicateRow implements ArrayAccess
{
    public string $log = '';
    public int $qty = 3;

    public function offsetExists(mixed $key): bool
    {
        $this->log .= "?$key ";
        return $key !== 'missing';
    }

    public function offsetGet(mixed $key): mixed
    {
        $this->log .= "$key ";
        if ($key === 'price') {
            $this->qty = 0;
            return '2';
        }
        return match ($key) {
            'qty' => $this->qty, 'kind' => 'red', 'code' => '1',
            'discount' => null, 'meta' => ['id' => '6'], 'key' => '1',
            'fail' => throw new RuntimeException('failed'),
            default => throw new RuntimeException('unexpected read'),
        };
    }

    public function __get(string $name): mixed
    {
        $this->log .= "->$name ";
        return 1;
    }

    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function filterRows(array $rows): void
{
    $allowed = [1 => true, '01' => null];
    foreach ($rows as $row) {
        $flags = '';
        if ($row['qty'] >= $row['price']) {
            $flags .= 'a';
        }
        if (($row['missing'] ?? 2) > 1) {
            $flags .= 'b';
        }
        if (($row['discount'] ?? 4) <= 3) {
            $flags .= 'c';
        }
        if (($row['meta']['id'] ?? 0) > 5) {
            $flags .= 'd';
        }
        if (in_array($row['code'], [1, 2], true)) {
            $flags .= 'e';
        }
        if (in_array($row['code'], ['1', 2], true)) {
            $flags .= 'f';
        }
        if (in_array($row['kind'], ['red', 'blue'], true)) {
            $flags .= 'g';
        }
        if ($row['kind'] === 'red' || $row['kind'] === 'blue') {
            $flags .= 'h';
        }
        if (isset($allowed[$row['key']])) {
            $flags .= 'i';
        }
        echo $flags, "\n";
    }
}

function callbacks(array $rows): void
{
    foreach ($rows as $row) {
        var_dump(in_array($row->value, [1, 'two'], true));
        try {
            if ($row['fail'] < $row['never']) {
                echo "unreachable\n";
            }
        } catch (RuntimeException $e) {
            echo $e->getMessage(), "\n";
        }
    }
}

function rowsWithReference(mixed $value): void
{
    $a = ['qty' => 2, 'price' => 3, 'kind' => 'blue', 'code' => &$value,
        'discount' => 0, 'meta' => [], 'key' => '01'];
    $b = ['qty' => 4.5, 'price' => '3', 'kind' => 'gray', 'code' => true,
        'discount' => false, 'meta' => ['id' => 7], 'key' => 1, 'missing' => 0];
    $probe = new PredicateRow();
    filterRows([$a, $b, $probe]);
    callbacks([$probe]);
    echo $probe->log, "end\n";
}

function boundaryKeys(array $rows): void
{
    foreach ($rows as $row) {
        try {
            $first = array_key_first($row) === '01';
            $last = 'end' === array_key_last($row);
            $numeric = array_key_first($row) !== '0';
            echo json_encode([$first, $last, $numeric, key($row)]), "\n";
        } catch (TypeError $e) {
            echo $e->getMessage(), "\n";
        }
    }
}

function main(): void
{
    rowsWithReference(1);
    $holes = ['gone' => 1, '01' => 2, 'mid' => 3, 'end' => 4, 'remove' => 5];
    unset($holes['gone'], $holes['remove']);
    next($holes);
    boundaryKeys([$holes, [], [0 => 'zero'], [4 => 2, 'end' => 5], 'invalid']);
}
?>
--EXPECT--
bcegh
acdi
abdfghi
bool(true)
failed
qty price ?missing ?discount discount ?meta meta code code kind kind key ->value fail end
[true,true,true,"mid"]
[false,false,true,null]
[false,false,true,0]
[false,true,true,4]
array_key_first(): Argument #1 ($array) must be of type array, string given
