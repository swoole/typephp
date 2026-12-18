--TEST--
Native callback presence, initialization and lazy selection
--FILE--
<?php
#[Native]
class Entry {
    public int $id = 42;
}
#[Native]
class Handler {
    public std::func<(Entry): int> $read;
    public static std::func<(Entry): int> $other;
}
function choose(Handler $h, bool $first): std::func<(Entry): int> {
    return $first ? $h->read : Handler::$other;
}
function main(): void {
    $h = new Handler();
    $entry = new Entry();
    var_dump(isset($h->read), empty($h->read), isset(Handler::$other));
    $h->read = fn(Entry $e): int => $e->id;
    var_dump(isset($h->read), empty($h->read));
    $cb = choose($h, true);
    var_dump($cb($entry));
    $cb = Handler::$other ?? $h->read;
    var_dump($cb($entry));
    $cb = match ($entry->id) { 42 => $h->read, default => Handler::$other };
    var_dump($cb($entry));
    Handler::$other = fn(Entry $e): int => 7;
    $cb = Handler::$other ?? $h->read;
    var_dump($cb($entry));
    if ($entry->id > 0) {
        $local = $h->read;
    } else {
        $local = Handler::$other;
    }
    var_dump($local($entry));
}
?>
--EXPECT--
bool(false)
bool(true)
bool(false)
bool(true)
bool(false)
int(42)
int(42)
int(42)
int(7)
int(42)
