--TEST--
Buffer rejects invalid byte ranges and preserves its contents on failure
--FILE--
<?php
function dynamicBufferWrite(mixed $b, int $offset, int $length): void {
    $b->write($offset, 'xy', $length);
}
function main(): void {
    $b = std::buffer("abc");
    foreach ([-1, 3] as $n) {
        try { $b->write(1, 'xy', $n); } catch (ValueError $e) { echo "length\n"; }
        try { dynamicBufferWrite($b, 1, $n); } catch (ValueError $e) { echo "dynamic\n"; }
    }
    $offset = -1;
    try { $b->write($offset, 'xy', 0); } catch (ValueError $e) { echo "offset\n"; }
    try { dynamicBufferWrite($b, -1, 0); } catch (ValueError $e) { echo "negative\n"; }
    try { $b->write(PHP_INT_MAX, 'xy'); } catch (ValueError $e) { echo "overflow\n"; }
    try { $b->read(2, 2); } catch (ValueError $e) { echo "read\n"; }
    try { $b->resize(-1); } catch (ValueError $e) { echo "resize\n"; }
    try { $b->reserve($offset); } catch (ValueError $e) { echo "reserve\n"; }
    try { $b[1] = 'xx'; } catch (ValueError $e) { echo "byte\n"; }
    try { $b[1] = ''; } catch (ValueError $e) { echo "empty\n"; }
    try { $b[1] = 2; } catch (TypeError $e) { echo "type\n"; }
    try { echo $b[3]; } catch (ValueError $e) { echo "bounds\n"; }
    try { unset($b[0]); } catch (Error $e) { echo "unset\n"; }
    echo $b->toString(), "\n";
}
?>
--EXPECT--
length
dynamic
length
dynamic
offset
negative
overflow
read
resize
reserve
byte
empty
type
bounds
unset
abc
