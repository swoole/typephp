--TEST--
A dynamic member site follows changes in class, name, references and magic access
--FILE--
<?php
class PointA {
    public int $x = 0;
    public int $y = 0;
}
class PointB {
    public int $y = 0;
    public int $x = 0;
}
class MagicPoint {
    public int $stored = 0;
    public function __set(string $name, mixed $value): void { $this->stored = $value + 20; }
    public function __get(string $name): mixed { return $this->stored; }
}
function main(): void {
    $first = new PointA();
    $second = new PointB();
    $magic = new MagicPoint();
    $objects = [$first, $second, $first, $second, $first, $magic, $first];
    $sum = 0;
    for ($i = 0; $i < 7; $i++) {
        $o = $objects[$i];
        $p = ($i % 3 === 0) ? 'x' : 'y';
        $o->$p = $i;
        $sum += $o->$p;
    }
    echo $sum, '/', $first->x, '/', $first->y, '/', $second->x, '/', $second->y, "\n";
    $alias =& $first->x;
    $name = 'x';
    for ($j = 0; $j < 3; $j++) {
        $first->$name = $j;
        $sum += $first->$name;
    }
    echo $alias, '/', $sum, "\n";
}
?>
--EXPECT--
41/6/4/3/1
2/44
