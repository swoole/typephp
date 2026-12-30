--TEST--
Native temporary roots expire on exceptions and pending container returns stay alive only through finally
--FILE--
<?php
#[Native]
class Item {
    public int $id;
    public function __construct(int $id) { $this->id = $id; }
    public function __destruct() {
        global $freed;
        $freed += $this->id;
    }
}

#[Native]
class Temporary {
    public function __destruct() {}
}

function collect(): void {
    global $freed;
    for ($i = 0; $i < 1100000; $i++) {
        $tmp = new Temporary();
    }
    echo $freed, "\n";
}

function makeItem(int $id): Item {
    if ($id < 0) { throw new Exception('invalid'); }
    return new Item($id);
}

#[Native]
function items(int $id): std::vector<Item> {
    return std::vector<Item>([makeItem($id)]);
}

#[Native]
function reject(std::vector<Item> $input): std::vector<Item> {
    if (count($input)) { throw new Exception('rejected'); }
    return $input;
}

#[Native]
function abandoned(): std::vector<Item> {
    try {
        try { return items(8); }
        finally {
            try { throw new Exception('inner'); }
            catch (Exception $e) { collect(); }
            throw new Exception('aborted');
        }
    } catch (Exception $e) { collect(); }
    return items(16);
}

#[Native]
function abandonedArray(): std::array<Item, 1> {
    try {
        try { return std::array<Item, 1>([makeItem(32)]); }
        finally { throw new Exception('discard'); }
    } catch (Exception $e) { collect(); }
    return std::array<Item, 1>();
}

#[Native]
function nested(): std::vector<Item> {
    try {
        try { return items(64); }
        finally { collect(); }
    } finally { collect(); }
}

function main(): void {
    global $freed;
    $freed = 0;
    $v = items(1);
    try { $v = std::vector<Item>([makeItem(2), makeItem(-1)]); }
    catch (Exception $e) { collect(); }
    try { $v = reject(items(4)); }
    catch (Exception $e) { collect(); }
    try { $v = reject($v); }
    catch (Exception $e) { collect(); }
    echo $v[0]->id, "\n";
    $v = abandoned();
    collect();
    echo $v[0]->id, "\n";
    unset($v);
    collect();
    $a = abandonedArray();
    var_dump(isset($a[0]));
    $v = nested();
    echo $v[0]->id, "\n";
    unset($v);
    collect();
}
?>
--EXPECT--
2
6
6
1
6
14
15
16
31
63
bool(false)
63
63
64
127
