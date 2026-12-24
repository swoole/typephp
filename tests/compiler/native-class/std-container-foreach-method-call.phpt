--TEST--
Native class: std container foreach elements can call instance methods
--FILE--
<?php

#[Native]
final class StdForeachMethodEntry
{
    public int $value = 1;

    public function __construct(int $value)
    {
        $this->value = $value;
    }

    public function scaled(int $factor): int
    {
        return $this->value * $factor;
    }

    public function bump(int $delta): int
    {
        $this->value += $delta;
        return $this->value;
    }
}

function main(): void
{
    $vector = std::vector<StdForeachMethodEntry>();
    $vector[] = new StdForeachMethodEntry(3);
    $vector[] = new StdForeachMethodEntry(5);

    $sum = 0;
    foreach ($vector as $entry) {
        $sum += $entry->scaled(2);
        $sum += $entry->bump(1);
        $sum += $entry->value;
    }
    var_dump($sum);

    $map = std::map<string, StdForeachMethodEntry>();
    $map['a'] = new StdForeachMethodEntry(7);
    foreach ($map as $mapKey => $mapEntry) {
        echo $mapKey, ':', $mapEntry->scaled(3), "\n";
    }

    $ordered = std::orderedMap<int, StdForeachMethodEntry>();
    $ordered[10] = new StdForeachMethodEntry(4);
    foreach ($ordered as $orderKey => $orderEntry) {
        echo $orderKey, ':', $orderEntry->bump(2), "\n";
    }

    $fixed = std::array<StdForeachMethodEntry, 2>();
    $fixed[0] = new StdForeachMethodEntry(9);
    $fixed[1] = new StdForeachMethodEntry(1);
    foreach ($fixed as $fixedEntry) {
        echo $fixedEntry->scaled(4), "\n";
    }
}
?>
--EXPECT--
int(36)
a:21
10:6
36
4
