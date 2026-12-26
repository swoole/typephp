--TEST--
Native object container methods preserve identity, null slots and independent storage
--FILE--
<?php
#[Native]
class Entry {
    public uint16 $key = 7;
    public uint64 $wide;
    public int $id = 10;
}

#[Native]
class Store {
    public std::vector<Entry> $items;
    public static std::map<uint16, Entry> $index;

    public function take(): Entry {
        return $this->items->remove(0);
    }
    public static function snapshot(): std::map<uint16, Entry> {
        return self::$index->copy();
    }
}

#[Native]
function duplicate(std::vector<Entry> $items): std::vector<Entry> {
    return $items->copy();
}

#[Native]
function identical(Entry $left, Entry $right): bool {
    return $left === $right;
}

function main(): void {
    $a = new Entry();
    $b = new Entry();
    $a->wide = -1;
    $wide = std::map<uint64, uint64>();
    $wide[$a->wide] = $a->wide;
    var_dump($wide->keyExists($a->wide), $wide->contains($a->wide), $wide->getOrDefault($a->wide, 0));
    $v = std::vector<Entry>();
    $v[] = $a;
    var_dump(identical($v[0], $v->pop()));
    $store = new Store();
    $store->items[] = $a;
    $store->items[] = $b;
    $items = duplicate($store->items->copy());
    var_dump($items->count(), $items->contains($a), $items->contains(new Entry()));
    var_dump($store->take() === $a, $store->items->pop() === $b, $store->items->isEmpty());
    $item = $items->pop();
    $item->id = 20;
    var_dump($b->id, $items->remove(0) === $a, $items->isEmpty());

    Store::$index[$a->key] = $a;
    $saved = Store::snapshot();
    Store::$index->clear();
    var_dump($saved->getOrDefault(7, $b) === $a, $saved->getOrDefault(8, $b) === $b);
    var_dump($saved->keyExists(8), Store::$index->count());
    $slots = std::array<Entry, 2>();
    $slots[1] = $a;
    var_dump($slots->keyExists(0), $slots->getOrDefault(0, $b) === null);
    var_dump($slots->getOrDefault(2, $b) === $b, $slots->contains(null));
    $tree = std::orderedMap<string, Entry>();
    $tree['k'] = $a;
    $snapshot = $tree->copy();
    $tree->clear();
    var_dump($snapshot->contains($a), $snapshot->getOrDefault('k', $b)->id);
}
?>
--EXPECT--
bool(true)
bool(true)
int(-1)
bool(true)
int(2)
bool(true)
bool(false)
bool(true)
bool(true)
bool(true)
int(20)
bool(true)
bool(true)
bool(true)
bool(true)
bool(false)
int(0)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
int(10)
