--TEST--
Reading a literal key into a local preserves snapshots, reference writes and overloaded offsets
--FILE--
<?php

class LocalOffsetReader extends ArrayObject
{
    public int $reads = 0;

    public function offsetGet(mixed $key): mixed
    {
        ++$this->reads;
        return parent::offsetGet($key);
    }
}

function readOffsets(mixed $row): void
{
    $first = $row[0];
    $last = $row['last'];
    echo $first, ':', $last, "\n";
}

function replaceContainer(mixed $row): void
{
    $row = $row['child'];
    echo $row['name'], "\n";
}

function readReference(mixed $row): void
{
    $first = $row[0];
    $row[0] = 'changed';
    echo $first, ':', $row[0], "\n";
}

function referenceRow(mixed $cell): void
{
    $row = [&$cell];
    readReference($row);
    echo $cell, "\n";
}

function main(): void
{
    readOffsets(['first', 'last' => 'end']);
    $object = new LocalOffsetReader(['a', 'last' => 'b']);
    readOffsets($object);
    var_dump($object->reads);
    replaceContainer(['child' => ['name' => 'safe']]);
    referenceRow('initial');
}
?>
--EXPECT--
first:end
a:b
int(2)
safe
initial:changed
changed
