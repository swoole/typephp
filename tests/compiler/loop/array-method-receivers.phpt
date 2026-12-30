--TEST--
Method calls on array elements pin the receiver across argument evaluation and respect magic dispatch
--FILE--
<?php
class ReceiverA {
    public int $value = 0;
    public function compute(int $delta): int {
        return $this->value + $delta;
    }
}
class ReceiverB {
    public function compute(int $delta): int {
        return 20 + $delta;
    }
}
class ReceiverMagic {
    public function __call(string $name, array $args): int {
        return 40 + $args[0];
    }
}

function replaceReceiver(array &$items): int {
    $items[0] = new ReceiverB();
    return 5;
}

function main(): void {
    $first = new ReceiverA();
    $items = [$first, new ReceiverB(), new ReceiverMagic()];
    for ($i = 0; $i < 6; $i++) {
        $first->value = $i & 3;
        echo $items[$i % 3]->compute($i & 7), "\n";
    }
    for ($i = 0; $i < 2; $i++) {
        echo $items[0]->compute(replaceReceiver($items)), "\n";
    }
}
?>
--EXPECT--
0
21
42
6
24
45
6
25
