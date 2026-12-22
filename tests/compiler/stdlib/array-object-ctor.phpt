--TEST--
ArrayObject positional construction preserves copy-on-write, flags and constructor errors
--FILE--
<?php
function main(): void {
    $input = ['a' => 1];
    $object = new ArrayObject($input, ArrayObject::ARRAY_AS_PROPS, ArrayIterator::class);
    $input['a'] = 2;
    echo $object['a'], ' ', $object->a, ' ', $object->getIteratorClass(), "\n";
    $object['a'] = 3;
    echo $input['a'], ' ', $object['a'], "\n";
    try {
        new ArrayObject([], 0, stdClass::class);
    } catch (TypeError $e) {
        echo "invalid\n";
    }
}
?>
--EXPECT--
1 1 ArrayIterator
2 3
invalid
