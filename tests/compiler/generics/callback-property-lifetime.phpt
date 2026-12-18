--TEST--
Empty and bound callback copies survive reset and retain their signature
--FILE--
<?php
class Handler {
    public std::func<(int): int> $cb;

    public function clear(): int {
        unset($this->cb);
        return 10;
    }

    public function current(): std::func<(int): int> {
        return $this->cb;
    }
}
#[Native]
class Reader {
    public std::func<(Reader): int> $cb;

    public function current(): std::func<(Reader): int> {
        return $this->cb;
    }
}
function clearReader(Reader $r): Reader {
    unset($r->cb);
    return $r;
}
function main(): void {
    $h = new Handler();
    $r = new Reader();
    $php = $h->current();
    $native = $r->current();
    var_dump(isset($php), empty($php), isset($native), empty($native));
    try { $php(1); } catch (Error $e) { echo $e->getMessage(), "\n"; }
    try { $native($r); } catch (Error $e) { echo $e->getMessage(), "\n"; }

    // Snapshot the callee before an argument clears its property.
    $h->cb = fn(int $i): int => $i + 2;
    $r->cb = fn(Reader $v): int => 13;
    var_dump(($h->cb)($h->clear()), ($r->cb)(clearReader($r)));
    var_dump(isset($h->cb), isset($r->cb));

    $h->cb = fn(int $i): int => $i;
    $weak = WeakReference::create($h->cb);
    var_dump(($h->cb)(42));
    unset($h->cb);
    var_dump($weak->get());
}
?>
--EXPECT--
bool(false)
bool(true)
bool(false)
bool(true)
Cannot call empty std::func
Cannot call empty std::func
int(12)
int(13)
bool(false)
bool(false)
int(42)
NULL
