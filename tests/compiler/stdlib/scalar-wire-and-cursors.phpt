--TEST--
Literal repeats, binary concatenation, scalar serialization and separated array cursors
--FILE--
<?php
function main(): void {
    $n = 9;
    echo bin2hex(str_repeat("p\0", 2) . chr($n) . "\0"), "\n";
    echo bin2hex(chr(0) . str_repeat('ab', 2)), "\n";
    try {
        str_repeat('x', -1);
    } catch (ValueError $e) {
        echo "negative\n";
    }
    $s = serialize(['id' => $n, 'label' => "a\0b", $n - 12, 'z']);
    $a = ['id' => $n, 'label' => "a\0b", $n - 12, 'z'];
    var_dump($s === serialize($a), unserialize($s) === $a);
    $b = ['0' => $n, 'v' => 3, 'v' => $n];
    var_dump(serialize(['0' => $n, 'v' => 3, 'v' => $n]) === serialize($b));
    $source = ['z' => 1, 'b' => 2, 'a' => 3];
    $sorted = $source;
    ksort($sorted);
    var_dump(reset($sorted), end($sorted), key($sorted), key($source));
    $holes = [1, 2, 3, 4];
    unset($holes[0], $holes[3]);
    var_dump(reset($holes), end($holes), key($holes));
}
?>
--EXPECT--
700070000900
0061626162
negative
bool(true)
bool(true)
bool(true)
int(3)
int(1)
string(1) "z"
string(1) "z"
int(2)
int(3)
int(2)
