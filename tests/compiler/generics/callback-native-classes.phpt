--TEST--
Native std::func callbacks pass Native objects directly and accept Zend class parameters
--FILE--
<?php
#[Native]
class Handler {
    public std::func<(Item): Item> $copy;
    public static std::func<(Item, Options): int> $read;
    public std::func<(Item, int &): void> $update;
    public std::func<(Item): Options> $options;

    public function swap(std::func<(Item): Item> $cb): std::func<(Item): Item> {
        $previous = $this->copy;
        $this->copy = $cb;
        return $previous;
    }
}
#[Native]
class Item {
    public int $id = 41;
}
class Options {
    public int $offset = 1;
}
function copyItem(std::func<(Item): Item> $cb, Item $item): Item {
    return $cb($item);
}
function factory(): std::func<(Item): Item> {
    return static fn(Item $item): Item => $item;
}
function main(): void {
    $handler = new Handler();
    $input = new Item();
    try {
        ($handler->copy)($input);
    } catch (Error $e) { echo "uninitialized\n"; }
    $handler->copy = fn($x) => $x;
    $copy = $handler->copy;
    $result = $copy($input);
    var_dump($result->id);
    $handler->copy = factory();
    var_dump(copyItem($handler->copy, $input)->id);
    $old = $handler->swap(fn(Item $it): Item => new Item());
    var_dump($old($input)->id);
    $handler->update = function (Item $it, int &$n): void { $n += $it->id; };
    $n = 1;
    ($handler->update)($input, $n);
    var_dump($n);
    $handler->options = fn(Item $it): Options => new Options();
    $opts = ($handler->options)($input);
    var_dump($opts->offset);
    $offset = 10;
    Handler::$read = static function (Item $v, Options $opts) use ($offset): int {
        return $v->id + $opts->offset + $offset;
    };
    var_dump((Handler::$read)(($handler->copy)($input), new Options()));
}
?>
--EXPECT--
uninitialized
int(41)
int(41)
int(41)
int(42)
int(1)
int(52)
