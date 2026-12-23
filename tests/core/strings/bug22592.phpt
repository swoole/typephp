--TEST--
Cascading assignments to buffer offsets
--FILE--
<?php
$correct = std::buffer('abcdef');
$wrong = clone $correct;

$t = $x[] = 'x';

var_dump($correct->toString());
var_dump($wrong->toString());

$correct[1] = '*';
$correct[3] = '*';
$correct[5] = '*';

$wrong[1] = $wrong[3] = $wrong[5] = '*';

var_dump($correct->toString());
var_dump($wrong->toString());

?>
--EXPECT--
string(6) "abcdef"
string(6) "abcdef"
string(6) "a*c*e*"
string(6) "a*c*e*"
