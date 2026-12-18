--TEST--
Generic properties and Native class static containers keep their existing storage
--FILE--
<?php
#[Native]
class Entry
{
    public int $id;
}

#[Native]
class Registry
{
    public static std::map<string, Entry> $items;
    public static std::array<Entry, [2, 3]> $grid;
}

class State
{
    public std::list<int> $ids = [];
    public std::dict<string, int> $counts = [];
}

function populate(std::map<string, Entry> $map): void
{
    $entry = new Entry();
    $entry->id = 42;
    $map['one'] = $entry;
}

function main(): void
{
    populate(Registry::$items);
    Registry::$grid[1][2] = Registry::$items['one'];
    $state = new State();
    $state->ids[] = 3;
    $state->counts['k'] = 4;
    var_dump(Registry::$grid[1][2]->id, $state->ids[0], $state->counts['k']);
}
?>
--EXPECT--
int(42)
int(3)
int(4)
