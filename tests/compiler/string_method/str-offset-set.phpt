--TEST--
Std\WriteBuffer overwrites individual string bytes with absolute and end-relative seeks
--FILE--
<?php
$s1 = std::writeBuffer();
$s2 = std::writeBuffer();
$s1->writeBytes("hello world");
$s2->writeBytes("php");
$s1->seek(1);
$s2->seek(1);
$s1->writeByte(ord('_'));
$s2->writeByte(ord('_'));
$s1->seek(-1, SEEK_END);
$s1->writeByte(ord('!'));
var_dump($s1->toString(), $s2->toString());
?>
--EXPECT--
string(11) "h_llo worl!"
string(3) "p_p"
