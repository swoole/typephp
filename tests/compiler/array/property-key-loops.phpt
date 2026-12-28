--TEST--
Property key loops preserve copies, references, numeric keys and missing values
--FILE--
<?php
declare(strict_types=1);

class KeyedData
{
    public array $values = ['x' => 1, 'keep' => 42];
}

function exerciseKeys(KeyedData $obj): void
{
    $saved = $obj->values;
    $sum = 0;
    for ($i = 0; $i < 8; ++$i) {
        $obj->values['x'] = $i & 3;
        $sum += $obj->values['x'];
        if ($i & 2) {
            $obj->values['z'] = $i & 7;
        } else {
            unset($obj->values['z']);
        }
        $sum += $obj->values['z'] ?? 7;
    }
    echo $sum, '/', json_encode($obj->values), '/', json_encode($saved), "\n";

    $alias =& $obj->values['x'];
    for ($i = 5; $i < 8; ++$i) {
        $obj->values['x'] = $i;
        $sum += $obj->values['x'];
        $obj->values['01'] = $i;
        $obj->values['1'] = $i & 3;
    }
    echo $alias, '/', $sum, '/', json_encode($obj->values), "\n";
    $copy = $obj->values;
    for ($j = 0; $j < 2; ++$j) {
        unset($obj->values['x']);
        $sum += $obj->values['x'] ?? 10;
        $obj->values['x'] = $j;
    }
    echo $alias, '/', $copy['x'], '/', $obj->values['x'], '/', $sum, "\n";
}

function main(): void
{
    exerciseKeys(new KeyedData());
}
?>
--EXPECT--
58/{"x":3,"keep":42,"z":7}/{"x":1,"keep":42}
7/76/{"x":7,"keep":42,"z":7,"01":7,"1":3}
7/7/1/96
