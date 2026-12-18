--TEST--
Named Zend classes in std::func declarations, contextual parameters and erased closures
--FILE--
<?php
namespace Model {
    class Value { public int $id = 42; public function label(): string { return "base"; } }
    class Child extends Value { public function label(): string { return "child"; } }
    class Other {}
}
namespace {
    use Model\Value as Item;
    class Holder {
        public std::func<(Item): \Model\Value> $read;
    }
    #[Native]
    class NativeHolder {
        public std::func<(Item): Item> $read;
        public function init(): void {
            $this->read = fn(Item $v): Item => $v;
        }
    }
    function apply(std::func<(Item): Item> $fn, Item $v): Item {
        return $fn($v);
    }
    function main(): void {
        $holder = new Holder();
        $holder->read = fn($v) => $v;
        $child = new Model\Child();
        var_dump(apply($holder->read, $child)->id);
        $callbacks = [$holder->read];
        $read = $callbacks[0]->toStdFunc<(Model\Value): Item>();
        var_dump($read($child)->id);
        $native = new NativeHolder();
        $native->init();
        echo ($native->read)($child)->label(), "\n";
        $native->read = $read;
        var_dump(($native->read)($child)->id);
        try {
            $callbacks[0]->toStdFunc<(Model\Other): Item>();
        } catch (TypeError $e) { echo "parameter\n"; }
        try {
            $callbacks[0]->toStdFunc<(Item): object>();
        } catch (TypeError $e) { echo "result\n"; }
        $key = 'read';
        try {
            $holder->$key = fn(Item $v): Model\Other => new Model\Other();
        } catch (TypeError $e) { echo "property\n"; }
        var_dump(($holder->read)($child)->id);
    }
}
?>
--EXPECT--
int(42)
int(42)
child
int(42)
parameter
result
property
int(42)
