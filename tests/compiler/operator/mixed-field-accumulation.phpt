--TEST--
Mixed numeric accumulation preserves value types, callbacks and errors
--FILE--
<?php
declare(strict_types=1);

final class AccumulationSource implements ArrayAccess
{
    public string $log = '';
    public function __get(string $key): mixed
    {
        $this->log .= $key;
        if ($key === 'fail') {
            throw new RuntimeException('getter failed');
        }
        return '2.5';
    }
    public function offsetGet(mixed $key): mixed
    {
        $this->log .= $key;
        return ' 1e1 ';
    }
    public function offsetExists(mixed $key): bool { throw new RuntimeException('unexpected isset'); }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function addValues(array $items): float
{
    $sum = 0.5;
    foreach ($items as $item) {
        try {
            $sum += $item;
        } catch (Throwable $error) {
            echo $error->getMessage(), "\n";
        }
    }
    return $sum;
}

function addFields(mixed $source): void
{
    $sum = 0.25;
    $current = ($sum += $source->first);
    $sum += $source['second'];
    try {
        $sum += $source->fail;
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    }
    var_dump($current, $sum, $source->log);
}

function addRows(array $rows): void
{
    $sum = 0;
    $amount = 0.0;
    foreach ($rows as $row) {
        $sum += $row->count;
        $amount += $row->amount;
    }
    var_dump($sum, $amount);
}

function main(): void
{
    set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
        throw new RuntimeException($message);
    });
    var_dump(addValues([1, 0.25, '2', ' 3.25 ', '-1e0', null, true, false, '4tail', 'word', [], new stdClass(), 1]));
    restore_error_handler();
    var_dump(is_infinite(addValues(['1e400'])), is_nan(addValues([NAN])));
    addFields(new AccumulationSource());
    addRows([(object)['count' => 3, 'amount' => 1.5], (object)['amount' => '2.75', 'count' => '2']]);
}
?>
--EXPECT--
A non-numeric value encountered
Unsupported operand types: float + string
Unsupported operand types: float + array
Unsupported operand types: float + stdClass
float(8)
bool(true)
bool(true)
getter failed
float(2.75)
float(12.75)
string(15) "firstsecondfail"
int(5)
float(4.25)
