--TEST--
Local scalar clones have independent storage, escaped clones and clone hooks retain their lifetime
--FILE--
<?php
#[Native]
class ScalarSource {
    public int $value = 3;
}
#[Native]
class HookSource {
    public int $value = 1;
    public function __clone() { $this->value += 10; }
}
function copyOut(): ScalarSource {
    $value = new ScalarSource();
    $copy = clone $value;
    $copy->value = 12;
    return $copy;
}
function main(): void {
    $source = new ScalarSource();
    $hook = new HookSource();
    for ($i = 0; $i < 3; $i++) {
        $copy = clone $source;
        $copy->value += $i;
        $hooked = clone $hook;
        echo $source->value, '/', $copy->value, '/', $hooked->value, "\n";
        $source->value++;
    }
    $result = copyOut();
    echo $result->value, "\n";
}
?>
--EXPECT--
3/3/11
4/5/11
5/7/11
12
