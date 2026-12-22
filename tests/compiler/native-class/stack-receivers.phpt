--TEST--
Native class: borrowed receivers, aliases and temporaries keep identity, evaluation order and heap escape boundaries
--FILE--
<?php
#[Native]
class LocalItem
{
    public int $value;

    public function __construct(int $value)
    {
        if ($value < 0) {
            throw new RuntimeException("negative");
        }
        $this->value = $value;
    }

    public function read(): int
    {
        return $this->value;
    }

    public function add(int $offset): int
    {
        return $this->value + $offset;
    }

    public function publish(): LocalItem
    {
        return $this;
    }
}

function readItem(LocalItem $item): int
{
    return $item->value + 1;
}

function readNumber(int $n): int
{
    return $n;
}

function bumpNumber(int &$n): void
{
    $n++;
}

function retainItem(LocalItem $item): LocalItem
{
    return $item;
}

function exercise(int $n): int
{
    $sum = 0;
    for ($i = 1; $i <= $n; $i++) {
        $p = new LocalItem($i);
        $alias = $p;
        $alias->value++;
        $sum += readItem($p);
        $sum += readNumber($alias->value);
        $sum += (new LocalItem($i))->read();
        $sum += (new LocalItem($i))->value;
    }
    return $sum;
}

function number(): int
{
    $p = new LocalItem(17);
    return $p->value;
}

function main(): void
{
    var_dump(exercise(3), number());
    $i = 10;
    $value = (new LocalItem($i++))->add($i++);
    var_dump($value, $i);
    try {
        $bad = (new LocalItem(-1))->read();
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    }

    $published = (new LocalItem(42))->publish();
    for ($j = 0; $j < 100000; $j++) {
        $source = new LocalItem($j);
        $borrowed = $source;
        $saved = retainItem($borrowed);
        if ($j === 0) {
            $first = $saved;
        }
        $other = new LocalItem($j);
        bumpNumber($other->value);
    }
    var_dump($published->value, $first->value, $saved->value, $other->value);
}
?>
--EXPECT--
int(33)
int(17)
int(21)
int(12)
negative
int(42)
int(0)
int(99999)
int(100000)
