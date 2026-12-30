--TEST--
Native container replacement keeps both roots live and releases abandoned bindings before function exit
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
    for ($i = 0; $i < 1100000; $i++) {
        $tmp = new Temporary();
    }
}

#[Native]
function table(int $id): std::map<string, Item> {
    $values = std::map<string, Item>();
    $values['x'] = new Item($id);
    return $values;
}

#[Native]
function fail(): std::map<string, Item> {
    try {
        return table(4);
    } finally {
        collect();
        throw new RuntimeException('failed');
    }
}

function main(): void {
    global $freed;
    $freed = 0;
    $v = table(1);
    $other = table(2);
    try { $v = fail(); } catch (RuntimeException $e) { echo $freed, "\n"; }
    collect();
    echo $freed, ' ', $v['x']->id, ' ', $other['x']->id, "\n";
    $alias = $v;
    $v = table(8);
    collect();
    echo $freed, ' ', $alias['x']->id, ' ', $v['x']->id, "\n";
    unset($alias);
    collect();
    echo $freed, ' ', $v['x']->id, "\n";
    unset($other);
    collect();
    echo $freed, ' ', $v['x']->id, "\n";
    unset($v);
    collect();
    echo $freed, "\n";
}
?>
--EXPECT--
0
4 1 2
4 1 8
5 8
7 8
15
