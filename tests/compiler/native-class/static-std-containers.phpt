--TEST--
Native static std containers share request storage and keep their elements alive
--FILE--
<?php
#[Native]
class Entry
{
    public int $id;

    public function __destruct()
    {
        global $collected;
        $collected = true;
    }
}

#[Native]
class Registry
{
    public static std::map<string, Entry> $map;

    public static ?Entry $single;

    protected static std::vector<Entry> $entries;

    private static std::array<Entry, [2, 3]> $grid;

    public function save(): void
    {
        self::$entries[] = self::$map['one'];
        self::$grid[1][2] = self::$entries[0];
    }

    public function read(): void
    {
        var_dump(isset(self::$grid[0][0]), count(self::$grid[1]), self::$grid[1][2]->id);
    }
}

#[Native]
class ChildRegistry extends Registry
{
    public static std::orderedMap<int, Entry> $ordered;

    public function transfer(): void
    {
        self::$ordered[3] = parent::$entries[0];
        unset(self::$entries[0]);
    }
}

function populate(std::map<string, Entry> $map): void
{
    $item = new Entry();
    $item->id = 42;
    $map['one'] = $item;
}

function fill(): void
{
    var_dump(count(Registry::$map), isset(ChildRegistry::$map['one']));
    Registry::$single = new Entry();
    Registry::$single->id = 99;
    populate(ChildRegistry::$map);
    $registry = new ChildRegistry();
    $registry->save();
    $registry->transfer();
    foreach (Registry::$map as $key => $entry) {
        echo $key, '=', $entry->id, "\n";
    }
    var_dump(ChildRegistry::$ordered[3]->id);
    unset(Registry::$map['one'], ChildRegistry::$ordered[3]);
    var_dump(count(ChildRegistry::$map), empty(ChildRegistry::$ordered[3]));
}

function main(): void
{
    global $collected;
    fill();
    // The grid and single are now the only roots for two distinct objects.
    $collected = false;
    for ($i = 0; $i < 1100000; $i++) {
        $temporary = new Entry();
    }
    var_dump($collected, Registry::$single->id);
    $registry = new Registry();
    $registry->read();
}
?>
--EXPECT--
int(0)
bool(false)
one=42
int(42)
int(0)
bool(true)
bool(true)
int(99)
bool(false)
int(3)
int(42)
