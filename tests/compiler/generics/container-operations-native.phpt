--TEST--
Native object container operations preserve pointer identity through typed returns and array rows
--FILE--
<?php
#[Native]
class Entry {
    public uint64 $key;
    public int $id = 1;
}
#[Native]
class Store {
    public std::vector<Entry> $rows;
    public static std::map<uint64, Entry> $items;

    public static function entries(): std::vector<Entry> {
        return self::$items->values();
    }
    public function first(): Entry {
        return $this->rows->first();
    }
}
#[Native]
function getFirst(std::vector<Entry> $items): Entry {
    return $items->first();
}
function main(): void {
    $a = new Entry();
    $a->key = -1;
    $b = new Entry();
    $store = new Store();
    $store->rows->push($b);
    $store->rows->insert(0, $a);
    var_dump($store->first() === $a, $store->rows->last() === $b);
    $store->rows->resize(3);
    var_dump($store->rows->last() === null);
    $store->rows->fill($a);
    $store->rows->last()->id = 8;
    var_dump($a->id, $store->rows[1] === $a);
    var_dump(Store::$items->insert($a->key, $a), Store::$items->insert(-1, $b));
    $keys = Store::$items->keys();
    $values = Store::entries();
    var_dump($keys->first(), getFirst(Store::$items->values()) === $a);
    var_dump(Store::$items->remove($a->key), $values->first() === $a);
    $tree = std::orderedMap<int16, Entry>();
    $tree->insert(5, $a);
    $tree->insert(-2, $b);
    $sorted = $tree->values();
    $tree->clear();
    var_dump($sorted->first() === $b, $sorted->last() === $a);
    $matrix = std::array<Entry, [2, 2]>();
    $matrix->fill($a);
    $row = $matrix->first();
    $matrix->fill($b);
    var_dump($row->last() === $a, $matrix[1][1] === $b);
}
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
int(8)
bool(true)
bool(true)
bool(false)
int(-1)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
