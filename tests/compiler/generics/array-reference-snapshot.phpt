--TEST--
List and Dict detach referenced elements during checked conversion
--FILE--
<?php
function main(): void {
    $x = std::any(7);
    $raw = [3 => &$x, 6 => &$x];
    $list = std::list<int>($raw);
    $dict = $raw->toStdDict<int, int>();
    $x = 'changed';
    $list[] = 9;
    var_dump($list[3], $list[7], $dict[6], $raw[3]);
    $input = [1];
    $ref =& $input[0];
    $copy = $input->toStdList<int>();
    $ref = 42;
    var_dump($copy[0], $input[0]);
}
?>
--EXPECT--
int(7)
int(9)
int(7)
string(7) "changed"
int(1)
int(42)
