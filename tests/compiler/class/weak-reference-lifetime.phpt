--TEST--
Weak references preserve identity, expire with the referent and check a rebound receiver
--FILE--
<?php
class Referent { public int $value = 0; }
class OtherReader { public function get() { return 'other'; } }
function main(): void {
    $o = new Referent();
    $first = WeakReference::create($o);
    for ($i = 0; $i < 3; $i++) {
        $o->value = $i;
        $weak = WeakReference::create($o);
        var_dump($weak === $first, $weak->get() !== null);
    }
    unset($o);
    var_dump($weak->get() === null);
    $weak = new OtherReader();
    var_dump($weak->get());
}
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
string(5) "other"
