--TEST--
Linked list calls preserve overrides, exceptions and object lifetimes
--FILE--
<?php
class CustomStack extends SplStack {
    public function isEmpty(): bool { return false; }
    public function pop(): mixed { return 42; }
    public function count(): int { return 23; }
}
function inspectStack(SplStack $stack): void {
    var_dump($stack->isEmpty(), $stack->count(), $stack->pop());
}
function main(): void {
    $s = new SplStack();
    $s->push(5);
    inspectStack($s);
    inspectStack(new CustomStack());
    try {
        $s->pop();
    } catch (RuntimeException $e) {
        echo "empty\n";
    }
    $q = new SplQueue();
    $q->enqueue('first');
    $q->enqueue('second');
    echo $q->dequeue(), ' ', $q->dequeue(), "\n";
    $list = new SplDoublyLinkedList();
    $list->unshift(1);
    $list->push(9);
    var_dump($list->bottom(), $list->top(), $list->shift());
    $map = new WeakMap();
    for ($i = 0; $i < 5; ++$i) {
        $key = new stdClass();
        $map[$key] = $i;
    }
    var_dump(count($map), $map[$key]);
    unset($key);
    var_dump(count($map));
}
?>
--EXPECT--
bool(false)
int(1)
int(5)
bool(false)
int(23)
int(42)
empty
first second
int(1)
int(9)
int(1)
int(1)
int(4)
int(0)
