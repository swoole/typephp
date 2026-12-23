--TEST--
Global buffer shares immutable snapshots, detaches on write and zero fills newly visible bytes
--FILE--
<?php
function editBuffer(\buffer $b): void {
    $b->write(1, "abc", 2);
}
function dynamicWrite(mixed $b, string $method, int $start, string $data, ?int $n): void {
    $b->$method($start, $data, $n);
}
function main(): void {
    $source = strtolower('HELLO');
    $b = std::buffer(str: $source);
    $b->reserve(64);
    $copy = clone $b;
    $alias = $b;
    $before = $b->toString();
    $index = [$before => 1];
    editBuffer($alias);
    $b[-1] = '!';
    echo $source, '/', $before, '/', $copy->toString(), '/', $b->toString(), '/', $index[$before], "\n";
    echo get_class($b), '/', $b->length(), '/', $b->capacity(), '/', $b->read(1, 2), '/', $b[4], "\n";
    $copy->write(0, 'X');
    echo (string)$copy, '/', $before, "\n";
    $b->resize(2);
    $b->resize(4);
    $b->write(6, "\0Xab", 2);
    $snap = $b->toString();
    $b->write(50, 'xyz', 0);
    $b->append($snap);
    echo bin2hex($snap), '/', bin2hex($b->toString()), "\n";
    $b->clear();
    $reserved = std::buffer();
    $reserved->reserve(64);
    $reserved->append('abc');
    $reserved->clear();
    echo $b->length(), '/', $reserved->capacity(), "\n";
    $b->append('ab');
    $b->append($b->toString());
    $b->write(1, $b->toString(), 3);
    echo $b->toString(), "\n";
    $objects = [$b];
    dynamicWrite($objects[0], 'write', 1, 'ABC', 2);
    dynamicWrite($objects[0], 'write', 3, 'xy', null);
    echo $b->toString(), "\n";
    $empty = std::buffer();
    var_dump($empty->length(), $empty->capacity(), $empty->toString());
    $empty->write(2, 'z');
    var_dump(bin2hex($empty->toString()), isset($empty[2]), isset($empty[3]));
    $empty[0] = "\xff";
    echo bin2hex($empty[0]), '/', bin2hex($empty[1]), "\n";
}
?>
--EXPECT--
hello/hello/hello/habl!/1
buffer/5/64/ab/!
Xello/hello
6861000000000058/68610000000000586861000000000058
0/64
aaba
aABxy
int(0)
int(0)
string(0) ""
string(6) "00007a"
bool(true)
bool(false)
ff/00
