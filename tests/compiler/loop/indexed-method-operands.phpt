--TEST--
Indexed receivers retain evaluation order across replacement, nullsafe reads and exceptions
--FILE--
<?php
class Calls {
    public int $n = 1;
    public array $table = ['x' => 8];
    public ?Calls $next = null;
    public function read(string $k): int {
        return $this->table[$k] ?? 9;
    }
    public function add(int $v): int {
        return $this->n + $v;
    }
}
class OtherCalls extends Calls {
    public function read(string $k): int {
        return 40;
    }
}
class Chain {
    public array $objects = [];
}
class SwitchCalls extends Calls {
    public Chain $owner;
    public function add(int $v): int {
        $this->n++;
        $this->owner->objects[0] = new OtherCalls();
        if ($v === 1) {
            throw new RuntimeException('failed');
        }
        return 2;
    }
}
function main(): void {
    $obj = new Chain();
    $a = new Calls();
    $a->next = new Calls();
    $b = new OtherCalls();
    $b->next = $a;
    $obj->objects = [$a, $b, null];
    $sum = 0;
    for ($i = 0; $i < 4; $i++) {
        $obj->objects[$i & 1]->next->n = $i & 3;
        $sum += $obj->objects[$i & 1]->next->n ?? 6;
    }
    for ($i = 0; $i < 4; $i++) {
        $obj->objects[$i & 1]->n += $i & 3;
        $sum += $obj->objects[$i & 1]->n;
        $sum += $obj->objects[$i & 1]->next->add($i & 1);
        $key = ($i & 1) ? 'x' : 'missing';
        $sum += $obj->objects[$i % 3]?->table[$key] ?? 11;
    }
    for ($i = 0; $i < 4; $i++) {
        $sum += $obj->objects[$i & 1]->add($obj->objects[$i & 1]->n ?? 0);
        $sum += isset($obj->objects[$i & 1]->n) ? $obj->objects[$i & 1]->n : 99;
    }
    for ($i = 0; $i < 4; $i++) {
        $key = ($i & 1) ? 'x' : 'missing';
        $sum += $obj->objects[$i & 1]->add($i) + $obj->objects[$i & 1]->read($key);
    }
    $change = new SwitchCalls();
    $change->owner = $obj;
    $k = 'x';
    for ($i = 0; $i < 3; $i++) {
        $obj->objects[0] = $change;
        try {
            $sum += $obj->objects[0]->add($i) + $obj->objects[0]->read($k);
        } catch (RuntimeException $e) {
            echo $e->getMessage(), "\n";
        }
        echo $sum, " ", $change->n, "\n";
    }
}
?>
--EXPECT--
299 2
failed
299 3
341 4
