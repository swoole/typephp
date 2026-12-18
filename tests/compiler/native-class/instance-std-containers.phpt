--TEST--
Native fields own C++ containers and keep Native and Zend elements distinct
--FILE--
<?php
class Label
{
    public string $text = 'ok';
}

#[Native]
class Item
{
    public int $id;
    public std::vector<Item> $children;
}

#[Native]
class BaseStore
{
    private std::map<string, Item> $index;
    public std::vector<string> $names;

    public function put(Item $item): void
    {
        $this->index['one'] = $item;
        $this->names[] = 'one';
    }

    public function first(): Item
    {
        return $this->index['one'];
    }
}

#[Native]
class Store extends BaseStore
{
    public std::vector<Item> $items;
    public std::array<Item, [2, 3]> $grid;
    public std::orderedMap<int, Item> $byId;
    public std::map<string, int> $counts;
    public std::array<int, 2> $numbers;
    public Label $label;
    public std::vector<Label> $labels;
}

function fill(std::vector<Item> $items, Item $item): void
{
    $items[] = $item;
}

function pick(Store $store): Store
{
    echo "pick\n";
    return $store;
}

function main(): void
{
    $s = new Store();
    $item = new Item();
    $item->id = 17;
    $s->put($item);
    fill($s->items, $s->first());
    $s->grid[1][2] = $s->items[0];
    $s->byId[1] = $s->grid[1][2];
    $s->byId[1]->children[] = $item;
    $s->counts['one'] = 3;
    $s->counts['one'] += 2;
    var_dump(isset($s->counts), empty($s->names), isset($s->counts['missing']), empty($s->counts['one']));
    $s->numbers[1] = $s->counts['one'];
    $s->label = new Label();
    $s->labels[] = $s->label;
    var_dump(isset($s->labels[0]), empty($s->labels[1]));
    $s->label->text = 'hello';
    var_dump($s->labels[0]->text, $s->numbers[0], $s->numbers[1], $s->names[0]);
    var_dump(isset($s->grid[0][0]), $s->byId[1]->children[0]->id);
    $copy = clone $s;
    $s->items->clear();
    unset(pick($s)->grid[1][2]);
    $s->grid->clear();
    unset($s->byId[1]);
    var_dump(count($s->items), count($s->byId), isset($s->grid[1][2]));
    var_dump(pick($copy)->items[0]->id, count(pick($copy)->grid[1]));
    foreach (pick($copy)->byId as $key => $entry) {
        var_dump($key, $entry->id);
    }
    $copy->items[] = $item;
    foreach ($copy->items as $entry2) {
        $copy = new Store();
        echo $entry2->id, "\n";
    }
}
?>
--EXPECT--
bool(true)
bool(false)
bool(false)
bool(false)
bool(true)
bool(true)
string(5) "hello"
int(0)
int(5)
string(3) "one"
bool(false)
int(17)
pick
int(0)
int(0)
bool(false)
pick
pick
int(17)
int(3)
pick
int(1)
int(17)
17
17
