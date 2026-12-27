--TEST--
Copy a source range using independent read and write cursors
--FILE--
<?php
function main(): void {
    $r = std::readBuffer("X\0\xffYZ");
    $w = std::writeBuffer();
    $w->writeBytes('abcd');
    $w->seek(1);
    $r->seek(1);
    $w->writeBytes($r->readBytes(2));
    $w->seek(6);
    $w->writeBytes($r->readBytes());
    echo bin2hex($w->toString()), '/', $r->tell(), '/', $w->tell(), "\n";
    $r->rewind();
    $w->rewind();
    $w->writeBytes($r->readBytes(1));
    echo bin2hex($w->toString()), '/', $r->tell(), '/', $w->tell(), "\n";
}
?>
--EXPECT--
6100ff640000595a/5/8
5800ff640000595a/1/1
