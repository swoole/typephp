--TEST--
array_combine handles duplicate normalized keys, references, holes and unequal lengths
--FILE--
<?php
function main(): void {
    $keys = ['7', 7, '07', 'label'];
    $values = ['one', 'two', 'three', 'four'];
    $pairs = array_combine($keys, $values);
    echo json_encode($pairs), "\n";
    $v = std::any(5);
    $linked = [&$v, 'x', 2, 'last'];
    $names = ['n','x','y','z'];
    $copied = array_combine($names, $linked);
    $v = 12;
    var_dump($copied['n']);
    unset($names[1], $linked[2]);
    echo json_encode(array_combine($names, $linked)), "\n";
    try {
        array_combine($keys, $linked);
    } catch (ValueError $e) {
        echo "length\n";
    }
}
?>
--EXPECT--
{"7":"two","07":"three","label":"four"}
int(12)
{"n":12,"y":"x","z":"last"}
length
