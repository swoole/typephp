--TEST--
Later array literal elements cannot change previously evaluated values
--FILE--
<?php
function main(): void
{
    $x = 3;
    $pair = [$x, ++$x];
    $v = 'old';
    $data = ['first' => $v, 'text' => "[$v]", 'last' => $v = 'new'];
    var_dump($pair, $data);
}
?>
--EXPECT--
array(2) {
  [0]=>
  int(3)
  [1]=>
  int(4)
}
array(3) {
  ["first"]=>
  string(3) "old"
  ["text"]=>
  string(5) "[old]"
  ["last"]=>
  string(3) "new"
}
