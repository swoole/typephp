--TEST--
Array properties and object projections retain COW, last binding, overrides and lookup errors
--FILE--
<?php
declare(strict_types=1);

class CollectionEntry
{
    public int $id = 0;
    public int $value = 2;
    public array $config = ['db' => ['n' => 9]];
    public array $items = [4, 7];

    public function values(): array { return $this->items; }
}

class SpecialEntry extends CollectionEntry
{
    public int $calls = 0;

    public function values(): array
    {
        $this->calls++;
        return [11, 12];
    }
}

function lookupNumber(array $items, string $key, int $default): int
{
    return $items[$key] ?? $default;
}

function visitEntry(CollectionEntry $entry): void
{
    $saved = $entry->config;
    $items = $entry->items;
    $sum = 0;
    for ($i = 0; $i < 3; $i++) {
        $key = $i & 1;
        $entry->items[$key] = $i + 1;
        $entry->config['db']['n'] = $i + 3;
        $sum += $entry->config['db']['n'];
        $sum += $entry?->items[1] ?? 20;
        $sum += $entry->values()[$key];
        $name = ($i & 1) ? '1' : '01';
        $sum += isset($entry->items[$name]) ? 2 : 3;
        $sum += lookupNumber($entry->items, $name, 6);
        foreach ($entry->items as $v) {
            $sum += $v;
        }
    }
    echo json_encode([$saved, $entry->config, $items, $entry->items, $sum, $v]), "\n";
}

function projectEntries(array $items): void
{
    $row = new CollectionEntry();
    $row->id = 42;
    for ($i = 0; $i < 2; $i++) {
        $output = [];
        $index = [];
        $n = 1;
        foreach ($items as $row) {
            $output[] = $row->value;
        }
        foreach ($items as $row) {
            $index[$row->id] = $row->value;
        }
        foreach ($items as $row) {
            if ($row->value > 3) {
                ++$n;
            }
        }
        echo json_encode([$output, $index, $n, $row->id]), "\n";
        $items = [];
    }
}

function main(): void
{
    $entry = new CollectionEntry();
    $child = new SpecialEntry();
    visitEntry($entry);
    visitEntry($child);
    echo $child->calls, "\n";
    $second = new CollectionEntry();
    $second->value = 9;
    $child->value = 7;
    $child->id = 5;
    projectEntries([$entry, $second]);
    projectEntries([$entry, $second, $child]);
    projectEntries([]);
    $external = std::any(4);
    $config = ['db' => ['n' => &$external]];
    $entry->config = $config;
    $total = 0;
    for ($i = 0; $i < 2; $i++) {
        $entry->config['db']['n'] = $i + 10;
        $total += $entry->config['db']['n'];
    }
    echo $total, '/', $external, '/', $config['db']['n'], "\n";
    $data = ['3' => 9, 'bad' => 'hello', 'nil' => null];
    for ($i = 0; $i < 2; $i++) {
        echo lookupNumber($data, ($i & 1) ? 'nil' : 'missing', 8), "\n";
        try {
            echo lookupNumber($data, 'bad', 1);
        } catch (TypeError $e) {
            echo "bad type\n";
        }
    }
}
?>
--EXPECT--
[{"db":{"n":9}},{"db":{"n":5}},[4,7],[3,2],67,2]
[{"db":{"n":9}},{"db":{"n":5}},[4,7],[3,2],95,2]
3
[[2,9],[9],2,0]
[[],[],1,0]
[[2,9,7],{"0":9,"5":7},3,5]
[[],[],1,5]
[[],[],1,42]
[[],[],1,42]
21/11/11
8
bad type
8
bad type
