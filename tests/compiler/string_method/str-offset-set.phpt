--TEST--
Buffer byte writes preserve chained assignment and negative indexing
--FILE--
<?php
$s1 = std::buffer("hello world");
$s2 = std::buffer("php");
$s1[1] = $s2[1] = '_';
$last = -1;
$s1[$last] = '!';
var_dump($s1->toString(), $s2->toString());
?>
--EXPECT--
string(11) "h_llo worl!"
string(3) "p_p"
