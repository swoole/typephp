--TEST--
Std\ReadBuffer and Std\WriteBuffer encode a packet, backfill the header and share immutable snapshots
--FILE--
<?php
use Std\Bin;
final class WriterOwner {
    public Std\WriteBuffer $target;
    public function rebind(): int {
        $this->target = std::writeBuffer();
        return 7;
    }
}
function main(): void {
    $w = std::writeBuffer(capacity: 64);
    $w->fill(0, 4);
    $w->writeInt(1001, Bin::UInt16BE);
    $w->writeByte(255);
    $w->writeFloat(1.5, Bin::Float32LE);
    $w->writeBytes("A\0B");
    $w->rewind();
    $w->writeInt($w->length() - 4, Bin::UInt32BE);
    echo get_class($w), '/', $w->tell(), '/', $w->length(), '/', $w->capacity(), "\n";
    $packet = $w->toString();
    $index = [$packet => 123];
    $r = std::readBuffer(str: $packet);
    $w->fill(1, 10);
    echo bin2hex($packet), '/', $index[$packet], "\n";
    echo get_class($r), '/', $r->readInt(Bin::UInt32BE), '/', $r->readInt(Bin::UInt16BE), "\n";
    echo $r->readByte(), '/', $r->readFloat(Bin::Float32LE), '/', $r->remaining(), "\n";
    $copy = clone $r;
    echo bin2hex($r->readBytes()), '/', $r->tell(), '/', (int) $r->eof(), '/', $copy->tell(), "\n";
    $copy->seek(-1, SEEK_END);
    echo $copy->readBytes(1), '/', bin2hex($copy->toString()), "\n";
    $r->rewind();
    $r->seek(4);
    $r->seek(2, SEEK_CUR);
    echo $r->readByte(), '/', $r->remaining(), "\n";
    $w->clear();
    echo $w->length(), '/', $w->tell(), '/', $w->capacity(), "\n";
    $owner = new WriterOwner();
    $owner->target = $w;
    $owner->target->writeInt($owner->rebind(), Bin::UInt16BE);
    echo bin2hex($w->toString()), '/', $owner->target->length(), "\n";
}
?>
--EXPECT--
Std\WriteBuffer/4/14/64
0000000a03e9ff0000c03f410042/123
Std\ReadBuffer/10/1001
255/1.5/3
410042/14/1/11
B/0000000a03e9ff0000c03f410042
255/7
0/0/64
0007/0
