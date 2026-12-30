--TEST--
Native container locals support scoped initialization, same-type replacement and unset
--FILE--
<?php
#[Native]
class Entry {
    public int $id;
}

function makeEntry(int $id): Entry {
    if ($id < 0) { throw new RuntimeException('invalid'); }
    $item = new Entry();
    $item->id = $id;
    return $item;
}

#[Native]
function rows(int $id): std::vector<Entry> {
    return std::vector<Entry>([makeEntry($id)]);
}

#[Native]
function snapshot(std::vector<Entry> $items): std::vector<Entry> {
    return $items;
}

#[Native]
class Store {
    public function load(int $id): std::orderedMap<int, Entry> {
        $result = std::orderedMap<int, Entry>([1 => makeEntry($id)]);
        return $result;
    }
}

#[Native]
function grid(Entry $item): std::array<Entry, [2, 2]> {
    $result = std::array<Entry, [2, 2]>();
    $result[1][0] = $item;
    return $result;
}

function conditional(bool $set): void {
    if ($set) { $v = rows(1); }
    var_dump(isset($v), empty($v), isset($v[0]), empty($v[0]));
    if (isset($v)) { echo $v[0]->id, "\n"; }
    unset($v);
    try { echo count($v); } catch (Error $e) { echo $e->getMessage(), "\n"; }
    try { foreach ($v as $item) { echo $item->id; } } catch (Error $e) { echo "foreach\n"; }
    try { $v = snapshot($v); } catch (Error $e) { echo "argument\n"; }
    try { $v = rows(-1); } catch (RuntimeException $e) { var_dump(isset($v)); }
    $v = std::vector<Entry>(2);
    var_dump(count($v), isset($v[0]));
}

function main(): void {
    conditional(false);
    conditional(true);
    $v = rows(10);
    $v = snapshot($v);
    $v = std::vector<Entry>([$v[0], makeEntry(11)]);
    $v = $v->copy();
    try { $v = std::vector<Entry>([makeEntry(12), makeEntry(-1)]); }
    catch (RuntimeException $e) { echo $v[0]->id, ' ', $v[1]->id, "\n"; }
    try { $v = rows(-1); }
    catch (RuntimeException $e) { echo count($v), "\n"; }
    $v = $v->filter(fn(Entry $item): bool => $item->id > 10);
    echo count($v), ' ', $v[0]->id, "\n";
    foreach ([1, 2] as $i) {
        $v = rows($i);
        $v[] = makeEntry(88);
        $m = std::map<string, Entry>(['a' => $v[0]]);
        $o = std::orderedMap<int, Entry>();
        $o[$i] = $m['a'];
        if ($i === 1) {
            $a = grid($v[0]);
        } else {
            $a = std::array<Entry, [2, 2]>();
            var_dump(isset($a[1][0]));
            $a[1][0] = $o[$i];
        }
        echo count($v), ' ', count($m), ' ', count($o), ' ', $a[1][0]->id, "\n";
    }
    unset($m, $o, $a);
    var_dump(isset($m), empty($o), isset($a[1][0]));
    try { echo count($a[0]); } catch (Error $e) { echo "dimension\n"; }
    $a = grid($v[0]);
    echo $a[1][0]->id, "\n";
    $store = new Store();
    $o = $store->load(7);
    $a = std::array<Entry, [2, 2]>([[$o[1], $o[1]], [$v[0], $v[1]]]);
    echo $a[0][0]->id, ' ', $a[1][1]->id, "\n";
}
?>
--EXPECT--
bool(false)
bool(true)
bool(false)
bool(true)
Uninitialized Std container $v
foreach
argument
bool(false)
int(2)
bool(false)
bool(true)
bool(false)
bool(true)
bool(false)
1
Uninitialized Std container $v
foreach
argument
bool(false)
int(2)
bool(false)
10 11
2
1 11
2 1 1 1
bool(false)
2 1 1 2
bool(false)
bool(true)
bool(false)
dimension
2
7 88
