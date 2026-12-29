--TEST--
By-reference foreach writes a typed array parameter back through the original property reference
--FILE--
<?php
class ForeachReferenceHolder
{
    public array $data = ['a' => 1, 'b' => 2];
}

function addToEach(array &$items, int $delta, bool $stop): void
{
    foreach ($items as &$value) {
        $value += $delta;
        if ($stop) {
            throw new RuntimeException('stop');
        }
    }
    unset($value);
}

function main(): void
{
    $holder = new ForeachReferenceHolder();
    $snapshot = $holder->data;
    $alias =& $holder->data;
    addToEach($holder->data, 3, false);
    echo $holder->data['a'], ',', $alias['b'], "\n";
    echo $snapshot['a'], ',', $snapshot['b'], "\n";

    $element =& $holder->data['b'];
    addToEach($holder->data, 2, false);
    echo $alias['a'], ',', $element, "\n";
    try {
        addToEach($holder->data, 10, true);
    } catch (RuntimeException $error) {
        echo $error->getMessage(), "\n";
    }
    echo $holder->data['a'], ',', $alias['b'], "\n";
    $alias['a'] = 20;
    $element = 30;
    echo $holder->data['a'], ',', $holder->data['b'], "\n";
}
?>
--EXPECT--
4,5
1,2
6,7
stop
16,7
20,30
