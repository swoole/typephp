--TEST--
Std aggregates, stable unique, typed merges and self append preserve storage and keys
--FILE--
<?php
function extra(): std::vector<uint8> {
    $v = std::vector<uint8>([5, 6]);
    return $v;
}
function main(): void {
    $a = std::array<uint8, 3>([200, 2, 200]);
    $b = $a->unique();
    var_dump($a->sum(), $a->min(), $a->max(), $b->count(), $b[0], $b[1]);
    $c = $a->merge($b);
    $c->appendAll(extra());
    $b->appendAll($a);
    var_dump($c->count(), $c->sum(), $b->count(), $b->sum());
    $v = extra();
    $alias = $v->toStdVector<uint8>();
    $v->appendAll($alias);
    var_dump($alias->count(), $alias[2], extra()->merge(extra())->sum());
    $names = std::vector<string>(['2', '10', '2', '02']);
    var_dump($names->min(), $names->max(), $names->unique()->count());
    $m = std::orderedMap<string, int>();
    $m['b'] = 3;
    $m['a'] = 3;
    $m['c'] = 1;
    $u = $m->unique();
    var_dump($u->keyExists('a'), $u->keyExists('b'), $u->sum());
    $left = std::map<int, float>();
    $left[4] = 1.25;
    $right = std::map<int, float>();
    $right[4] = 1.5;
    $right[10] = 2.25;
    $result = $left->merge($right);
    var_dump($result->sum(), $result->min(), $result->max(), $result[4], $left[4]);
    $empty = std::vector<int>();
    var_dump($empty->sum(), $empty->unique()->count());
    try { $empty->min(); } catch (ValueError $e) { echo "empty\n"; }
    $empty->push(PHP_INT_MAX);
    $empty->push(1);
    try { $empty->sum(); } catch (ArithmeticError $e) { echo "overflow\n"; }
}
?>
--EXPECT--
int(402)
int(2)
int(200)
int(2)
int(200)
int(2)
int(7)
int(615)
int(5)
int(604)
int(4)
int(5)
int(22)
string(2) "02"
string(1) "2"
int(3)
bool(true)
bool(false)
int(4)
float(3.75)
float(1.5)
float(2.25)
float(1.5)
float(1.25)
int(0)
int(0)
empty
overflow
