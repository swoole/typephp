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
    $w->clear();
    $w->writeBytes('abcdef');
    $alias = std::readBuffer($w->toString());
    $alias->seek(1);
    $part = $alias->slice(3);
    $w->seek(2);
    $w->writeBytes($part->readBytes());
    echo $w->toString(), '/', $part->toString(), '/', $part->tell(), "\n";
    try { $w->writeBytes($part->readBytes(1)); } catch (UnderflowException $e) { echo "short/", $w->tell(), "\n"; }
    $w->seek(PHP_INT_MAX);
    $w->writeBytes($part->readBytes(0));
    $part->rewind();
    try { $w->writeBytes($part->readBytes(2)); } catch (ValueError $e) { echo "write/", $part->tell(), "\n"; }
    $w->clear();
    $n = 1;
    $w->writeBytes($part->readBytes($n++));
    echo $w->toString(), '/', $n, "\n";
}
?>
--EXPECT--
6100ff640000595a/5/8
5800ff640000595a/1/1
abbcdf/bcd/3
short/5
write/2
d/2
