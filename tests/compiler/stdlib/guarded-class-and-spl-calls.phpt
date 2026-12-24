--TEST--
Loop metadata lookups and internal methods preserve visibility, aliases, autoload misses and overrides
--FILE--
<?php
class MetaParent {
    private int $hidden = 1;
    protected int $other = 2;
}
class MetaChild extends MetaParent {
    public int $value = 0;
    public function read(): int { return $this->value; }
}
class OtherIterator extends ArrayIterator {
    public function current(): mixed { return 99; }
}
function inspectIterator(ArrayIterator $it): void {
    echo $it->current(), ':', $it->key(), ':', (int)$it->valid(), "\n";
}
function inspectProperty(ReflectionProperty $field, MetaChild $object): void {
    $field->setValue($object, 21);
    echo $field->getValue($object), "\n";
}
function main(): void {
    $object = new MetaChild();
    $keys = ['5' => null, '05' => 0];
    class_alias(MetaChild::class, 'MetaAlias');
    for ($i = 0; $i < 4; ++$i) {
        $name = ($i & 1) ? MetaParent::class : MetaChild::class;
        echo (int)property_exists($name, ($i & 2) ? 'other' : 'hidden'),
            (int)property_exists('MetaAlias', 'value'), (int)property_exists($name, 'Other'),
            (int)is_subclass_of($object, ($i & 1) ? MetaParent::class : MetaChild::class),
            (int)array_key_exists(($i & 1) ? '5' : '05', $keys), "\n";
    }
    spl_autoload_register(static function (string $name): void { echo 'load:', $name, "\n"; });
    for ($j = 0; $j < 2; ++$j) {
        var_dump(property_exists('UnloadedClassName', 'other'));
    }
    $method = new ReflectionMethod(MetaChild::class, 'read');
    inspectProperty(new ReflectionProperty(MetaChild::class, 'value'), $object);
    echo $method->invoke($object), ':', $method->getNumberOfParameters(), "\n";
    $fn = new ReflectionFunction('inspectProperty');
    echo $fn->getNumberOfParameters(), "\n";
    inspectIterator(new ArrayIterator([42]));
    inspectIterator(new OtherIterator([10]));
    $queue = new SplPriorityQueue();
    $queue->insert('first', 10);
    $queue->insert('second', 20);
    echo $queue->top(), "\n";
    $heap = new SplMinHeap();
    try { $heap->top(); } catch (RuntimeException $e) { echo "empty\n"; }
    $heap->insert(4);
    $heap->insert(2);
    echo $heap->top(), "\n";
}
?>
--EXPECT--
01001
11011
11001
11011
load:UnloadedClassName
bool(false)
load:UnloadedClassName
bool(false)
21
21:0
2
42:0:1
99:0:1
second
empty
2
