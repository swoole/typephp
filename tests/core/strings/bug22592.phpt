--TEST--
Cascading assignments preserve byte values across independent buffer writes
--FILE--
<?php
$correct = std::writeBuffer();
$correct->writeBytes('abcdef');
$wrong = clone $correct;

$t = $x[] = 'x';

var_dump($correct->toString());
var_dump($wrong->toString());

$correct->seek(1);
$correct->writeByte(42);
$correct->seek(3);
$correct->writeByte(42);
$correct->seek(5);
$correct->writeByte(42);

$bytes[1] = $bytes[3] = $bytes[5] = '*';
foreach ($bytes as $offset => $value) {
    $wrong->seek($offset);
    $wrong->writeBytes($value);
}

var_dump($correct->toString());
var_dump($wrong->toString());
?>
--EXPECT--
string(6) "abcdef"
string(6) "abcdef"
string(6) "a*c*e*"
string(6) "a*c*e*"
