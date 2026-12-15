--TEST--
Mixed foreach snapshots survive source replacement and evaluate field reads once
--FILE--
<?php

class MixedItems
{
    public int $reads = 0;

    public function __get(string $name): mixed
    {
        ++$this->reads;
        return new ArrayIterator(['a' => 7, 'b' => 8]);
    }
}

function fields(mixed $row): void
{
    foreach ($row['items'] as $key => $value) {
        echo $key, '=', $value, '|';
        $row = null;
    }
    echo "\n";
}

function properties(mixed $row): void
{
    foreach ($row->items as $value) {
        echo $value, '|';
    }
    echo "\n";
}

function replaceSource(mixed $source): void
{
    foreach ($source as $source) {
        echo $source, '|';
    }
    echo "\n";
}

function main(): void
{
    $items = [1, 2, 3, 4];
    unset($items[1]);
    fields(['items' => $items]);
    fields(new ArrayObject(['items' => new ArrayIterator(['one' => 1, 'two' => 2])]));
    fields(['items' => (object) ['x' => 3, 'y' => 4]]);
    properties((object) ['items' => $items]);
    $magic = new MixedItems();
    properties($magic);
    var_dump($magic->reads);
    replaceSource($items);
    replaceSource(new ArrayIterator([5, 6]));
    replaceSource((object) ['x' => 7, 'y' => 8]);
}
?>
--EXPECT--
0=1|2=3|3=4|
one=1|two=2|
x=3|y=4|
1|3|4|
7|8|
int(1)
1|3|4|
5|6|
7|8|
