--TEST--
Loop-local closures retain the captured object across rebinding and loop exit
--FILE--
<?php
class Reading {
    public int $value = 0;
}
class Sample extends Reading {}
class Holder {
    public ?Sample $child = null;
}
function main(): void {
    $holder = new Holder();
    $holder->child = new Sample();
    $o = new Reading();
    for ($i = 0; $i < 3; ++$i) {
        $o->value = $i;
        $weak = WeakReference::create($o);
        $fn = function () use ($o): int { return $o->value + 1; };
        $o->value += 2;
        $o = new Reading();
        $holder->child->value = $i & 1;
        echo $fn(), ' ', $holder->child->value, "\n";
    }
    var_dump($weak->get() !== null);
    $o->value = 10;
    for ($j = 0; $j < 2; ++$j) {
        $read = fn(): int => $o->value;
        $o = new Reading();
        echo $read(), "\n";
    }
    $o->value = 10;
    $saved = [];
    for ($i = 0; $i < 2; ++$i) {
        $f = fn(): int => $o->value;
        $saved[] = $f;
        $o = new Reading();
    }
    echo $saved[0](), ' ', $saved[1](), "\n";
}
?>
--EXPECT--
3 0
4 1
5 0
bool(true)
10
0
10 0
