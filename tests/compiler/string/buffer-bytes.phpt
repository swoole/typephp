--TEST--
Buffer cursors support sparse writes, clones, aliases, zero-length transfers and signed bytes
--FILE--
<?php
use Std\Bin;
function main(): void {
    $w = std::writeBuffer(0);
    $w->seek(1024);
    $w->fill(255, 0);
    $w->writeBytes('');
    echo $w->tell(), '/', $w->length(), '/', $w->capacity(), "\n";
    $w->writeByte(255);
    $r = std::readBuffer($w->toString());
    echo $w->tell(), '/', $w->length(), '/', (int) ($r->readBytes(1024) === str_repeat("\0", 1024)), '/', $r->readInt(Bin::Int8), "\n";
    $w->clear();
    $w->writeBytes("abc");
    $w->seek(1);
    $clone = clone $w;
    $alias = $w;
    $alias->writeByte(88);
    $clone->writeBytes($clone->toString());
    echo $w->toString(), '/', $w->tell(), '/', $clone->toString(), '/', $clone->tell(), "\n";
    $w->seek(0, SEEK_END);
    $w->fill(0x80, 2);
    $w->seek(-1, SEEK_CUR);
    $w->writeByte(0);
    echo bin2hex((string) $w), "\n";
    $empty = std::readBuffer('');
    var_dump($empty->eof(), $empty->readBytes(), $empty->readBytes(0), $empty->tell());
}
?>
--EXPECT--
1024/0/0
1025/1025/1/-1
aXc/2/aabc/4
6158638000
bool(true)
string(0) ""
string(0) ""
int(0)
