--TEST--
Native class: iteration-local receivers preserve defaults, control flow, exceptions and escaped identities
--FILE--
<?php

#[Native]
class LoopItem
{
    public int $weight = 3;
    public int $id;

    public function __construct(int $id)
    {
        if ($id < 0) {
            throw new RuntimeException("negative");
        }
        $this->id = $id;
    }

    public function score(): int
    {
        return $this->id * $this->weight;
    }
}

function aggregate(array $ids): int
{
    $total = 0;
    foreach ($ids as $id) {
        try {
            $item = new LoopItem((int) $id);
            if ($item->id === 0) {
                $item->weight = 99;
                continue;
            }
            $total += $item->score();
            $item->weight++;
        } catch (RuntimeException $e) {
            echo $e->getMessage(), "\n";
        }
    }
    return $total;
}

function nested(int $n): int
{
    $sum = 0;
    while ($n > 0) {
        $outer = new LoopItem($n);
        $i = 0;
        do {
            $inner = new LoopItem($i);
            $sum += $outer->id + $inner->id;
            $i++;
        } while ($i < 2);
        $n--;
    }
    return $sum;
}

function retained(): void
{
    for ($i = 1; $i <= 3; $i++) {
        $value = new LoopItem($i);
        if ($i === 1) {
            $first = $value;
        }
        if ($i === 2) {
            break;
        }
    }
    var_dump($first->id, $value->id);
}

function failedReplacement(): void
{
    for ($i = 1; $i >= -1; $i--) {
        try {
            $current = new LoopItem($i);
            $current->weight += 10;
        } catch (RuntimeException $e) {
            var_dump($current->id, $current->weight);
        }
    }
}

function main(): void
{
    var_dump(aggregate([2, 0, -1, 4]));
    var_dump(aggregate([]));
    var_dump(nested(3));
    retained();
    failedReplacement();
}
?>
--EXPECT--
negative
int(18)
int(0)
int(15)
int(1)
int(2)
int(0)
int(13)
