--TEST--
Vector insertion, capacity, resize and endpoints, including fixed-width and bool storage
--FILE--
<?php
function changeIndex(int &$index): int {
    $index = 0;
    return 20;
}
function main(): void {
    $v = std::vector<uint8>();
    try { $v->first(); } catch (UnderflowException $e) { echo "first\n"; }
    try { $v->last(); } catch (UnderflowException $e) { echo "last\n"; }
    $v->reserve(8);
    $v->push(266);
    $v->insert(1, 30);
    $index = 1;
    $v->insert($index, changeIndex($index));
    var_dump($v->capacity() >= 8, $v->first(), $v[1], $v->last(), $index);
    try { $v->insert(-1, 0); } catch (OutOfBoundsException $e) { echo "negative\n"; }
    try { $v->insert(4, 0); } catch (OutOfBoundsException $e) { echo "end\n"; }
    try { $v->resize(-1); } catch (ValueError $e) { echo "size\n"; }
    $v->resize(5);
    var_dump($v[3], $v->last());
    $v->fill(257);
    $v->resize(2);
    var_dump($v->count(), $v->first(), $v->last(), $v->capacity() >= 8);
    $bits = std::vector<bool>();
    $bits->push(false);
    $bits->insert(0, true);
    var_dump($bits->first(), $bits->last());
    $bits->fill(false);
    var_dump($bits->first());
    $a = std::array<float32, [2, 3]>();
    $a->fill(1.25);
    $a[1]->fill(2.5);
    $row = $a->last();
    var_dump($a->first()->first(), $row->last(), $a[0][2], $a[1][0]);
    $alias = $v->toStdVector<uint8>();
    foreach ($v as $x) {
        try { $alias->push(4); } catch (Error $e) { echo "push\n"; }
        try { $alias->insert(0, 0); } catch (Error $e) { echo "insert\n"; }
        try { $alias->resize(0); } catch (Error $e) { echo "resize\n"; }
        break;
    }
}
?>
--EXPECT--
first
last
bool(true)
int(10)
int(20)
int(30)
int(0)
negative
end
size
int(0)
int(0)
int(2)
int(1)
int(1)
bool(true)
bool(true)
bool(false)
bool(false)
float(1.25)
float(2.5)
float(1.25)
float(2.5)
push
insert
resize
