--TEST--
Direct __isset respects Zend recursion guards, exceptions and dynamic properties
--FILE--
<?php
#[AllowDynamicProperties]
final class MagicProbe {
    public int $calls = 0;
    public function __isset(string $name): bool {
        $this->calls++;
        if ($this->calls === 1) {
            throw new RuntimeException('first');
        }
        return !isset($this->key);
    }
    public function __get(string $name): int {
        echo "get\n";
        return 42;
    }
}
function probe(MagicProbe $o): bool {
    return isset($o->key);
}
function main(): void {
    $o = new MagicProbe();
    try { probe($o); } catch (RuntimeException $e) { echo $e->getMessage(), "\n"; }
    var_dump(probe($o));
    var_dump($o->key ?? 0);
    $o->key = null;
    var_dump(probe($o));
    $o->key = 0;
    var_dump(probe($o));
    var_dump($o->calls);
}
?>
--EXPECT--
first
bool(true)
get
int(42)
bool(false)
bool(true)
int(3)
