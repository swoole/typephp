--TEST--
ArrayIterator positional construction preserves flags, array snapshots and constructor errors
--FILE--
<?php
function main(): void
{
    $data = ['first' => 1, 'last' => 2];
    $iterator = new ArrayIterator($data, ArrayIterator::ARRAY_AS_PROPS);
    $data['first'] = 3;
    $iterator['last'] = 4;
    var_dump($iterator->first, $data['last'], iterator_count($iterator), $iterator->valid());
    try {
        $invalid = std::any(123);
        new ArrayIterator($invalid);
    } catch (TypeError $e) {
        echo "invalid\n";
    }
}
?>
--EXPECT--
int(1)
int(2)
int(2)
bool(false)
invalid
