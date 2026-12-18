--TEST--
Dynamic callback property writes validate before replacing the old value
--FILE--
<?php
class Holder
{
    public std::func<(int): int> $fn;
    public static std::func<(int): int> $shared;
}

#[Native]
class NativeHolder
{
    public std::func<(int): int> $fn;
    public static std::func<(int): int> $shared;
}

function replace(Holder $h, NativeHolder $n, mixed $value): void
{
    try { $h->fn = $value; } catch (TypeError $e) { echo "instance\n"; }
    try { Holder::$shared = $value; } catch (TypeError $e) { echo "static\n"; }
    try { $n->fn = $value; } catch (TypeError $e) { echo "native instance\n"; }
    try { NativeHolder::$shared = $value; } catch (TypeError $e) { echo "native static\n"; }
}

function main(): void
{
    $h = new Holder();
    $n = new NativeHolder();
    $add = 10;
    $values = [fn(int $i): int => $i + $add, fn(int &$i): int => $i];
    replace($h, $n, $values[0]);
    replace($h, $n, $values[1]);
    replace($h, $n, 'abs');
    var_dump(($h->fn)(1), (Holder::$shared)(2), ($n->fn)(3), (NativeHolder::$shared)(4));
}
?>
--EXPECT--
instance
static
native instance
native static
instance
static
native instance
native static
int(11)
int(12)
int(13)
int(14)
