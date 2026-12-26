--TEST--
Std methods preserve lookup order, check dynamic arguments and guard aliases during iteration
--FILE--
<?php
function changeKey(int &$key): string {
    $key = 2;
    return 'absent';
}
function pair(int $a, int $b): void {
    var_dump($a, $b);
}
function lookup(std::map<int, string> $m): std::map<int, string> {
    return $m->copy();
}
function main(): void {
    $m = std::map<int, string>();
    $m[1] = 'one';
    $m[2] = 'two';
    $key = 1;
    var_dump($m->getOrDefault($key, changeKey($key)), $key);
    var_dump(lookup($m)->contains('one'), lookup($m)->copy()->count());
    try { $m->keyExists(std::any('1')); } catch (TypeError $e) { echo "key\n"; }
    try { $m->getOrDefault(1, std::any(1)); } catch (TypeError $e) { echo "fallback\n"; }
    $v = std::vector<int>([1, 2]);
    $alias = $v->toStdVector<int>();
    foreach ($v as $item) {
        try { $alias->remove(0); } catch (Error $e) { echo "remove\n"; }
        try { $alias->pop(); } catch (Error $e) { echo "pop\n"; }
        break;
    }
    pair($v[1], $v->pop());
    var_dump($alias->count());
    $strings = std::vector<string>(['01', '02']);
    var_dump($strings->contains('1'), $strings->remove(0), $strings->pop());
}
?>
--EXPECT--
string(3) "one"
int(2)
bool(true)
int(2)
key
fallback
remove
pop
int(2)
int(2)
int(1)
bool(false)
string(2) "01"
string(2) "02"
