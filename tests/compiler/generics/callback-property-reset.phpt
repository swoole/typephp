--TEST--
Empty callbacks are null slots and reset without losing the declared signature
--FILE--
<?php
class Handlers
{
    public std::func<(int): int> $fn;
    public static std::func<(int): int> $shared;

    public function reset(): void
    {
        unset($this->fn, self::$shared);
    }
}

#[Native]
class NativeHandlers
{
    public std::func<(int): int> $fn;
    public static std::func<(int): int> $shared;
    public std::func<(NativeHandlers): int> $read;
    public static std::func<(NativeHandlers): int> $other;

    public function reset(): void
    {
        unset($this->fn, self::$shared, $this->read, self::$other);
    }
}

function forward(std::func<(NativeHandlers): int> $cb, NativeHandlers $h): int
{
    return $cb($h);
}

function probe(Handlers $z, NativeHandlers $n): void
{
    var_dump(isset($z->fn), empty(Handlers::$shared), isset($n->fn), empty(NativeHandlers::$shared));
    var_dump(isset($n->read), empty(NativeHandlers::$other));
    $fallback = fn(int $i): int => $i + 10;
    $a = $z->fn ?? $fallback;
    $b = Handlers::$shared ?? $fallback;
    $c = $n->fn ?? $fallback;
    $d = NativeHandlers::$shared ?? $fallback;
    var_dump($a(1), $b(2), $c(3), $d(4));
    try { ($z->fn)(1); } catch (Error $e) { echo get_class($e), ' ', $e->getMessage(), "\n"; }
    try { (Handlers::$shared)(1); } catch (Error $e) { echo get_class($e), ' ', $e->getMessage(), "\n"; }
    try { ($n->fn)(1); } catch (Error $e) { echo get_class($e), ' ', $e->getMessage(), "\n"; }
    try { (NativeHandlers::$shared)(1); } catch (Error $e) { echo get_class($e), ' ', $e->getMessage(), "\n"; }
    try { ($n->read)($n); } catch (Error $e) { echo get_class($e), ' ', $e->getMessage(), "\n"; }
    try { (NativeHandlers::$other)($n); } catch (Error $e) { echo get_class($e), ' ', $e->getMessage(), "\n"; }
    try { forward($n->read, $n); } catch (Error $e) { echo get_class($e), ' ', $e->getMessage(), "\n"; }
}

function main(): void
{
    $z = new Handlers();
    $n = new NativeHandlers();
    $p = new ReflectionProperty(Handlers::class, 'fn');
    $s = new ReflectionProperty(Handlers::class, 'shared');
    var_dump($p->isInitialized($z), $s->isInitialized(), $p->getValue($z), $s->getValue());
    probe($z, $n);
    $z->fn = fn(int $i): int => $i + 1;
    Handlers::$shared = $z->fn;
    $n->fn = $z->fn;
    NativeHandlers::$shared = $n->fn;
    $n->read = fn(NativeHandlers $h): int => 5;
    NativeHandlers::$other = $n->read;
    var_dump(isset($z->fn, Handlers::$shared, $n->fn, NativeHandlers::$shared, $n->read, NativeHandlers::$other));
    $saved = $z->fn;
    $nativeSaved = $n->read;
    $z->reset();
    $n->reset();
    var_dump($p->isInitialized($z), $s->isInitialized(), $p->getValue($z), $s->getValue());
    probe($z, $n);
    $z->fn = $saved;
    $n->read = $nativeSaved;
    var_dump(($z->fn)(5), ($n->read)($n));
    $name = 'fn';
    unset($z->$name);
    var_dump($p->isInitialized($z), $p->getValue($z));
    $z->fn = $saved;
    $z->fn = null;
    $n->read = null;
    var_dump(isset($z->fn), isset($n->read));
}
?>
--EXPECT--
bool(true)
bool(true)
NULL
NULL
bool(false)
bool(true)
bool(false)
bool(true)
bool(false)
bool(true)
int(11)
int(12)
int(13)
int(14)
Error Cannot call empty std::func property $fn
Error Cannot call empty std::func property $shared
Error Cannot call empty std::func property $fn
Error Cannot call empty std::func property $shared
Error Cannot call empty std::func property $read
Error Cannot call empty std::func property $other
Error Cannot call empty std::func
bool(true)
bool(true)
bool(true)
NULL
NULL
bool(false)
bool(true)
bool(false)
bool(true)
bool(false)
bool(true)
int(11)
int(12)
int(13)
int(14)
Error Cannot call empty std::func property $fn
Error Cannot call empty std::func property $shared
Error Cannot call empty std::func property $fn
Error Cannot call empty std::func property $shared
Error Cannot call empty std::func property $read
Error Cannot call empty std::func property $other
Error Cannot call empty std::func
int(6)
int(5)
bool(true)
NULL
bool(false)
bool(false)
