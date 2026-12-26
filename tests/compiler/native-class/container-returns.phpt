--TEST--
Native container returns copy storage and keep typed element identities across calls and finally
--FILE--
<?php
#[Native]
class Record
{
    public int $value = 1;
}

#[Native]
function rows(Record $record): std::map<string, Record>
{
    $items = std::map<string, Record>();
    $items['user'] = $record;
    return $items;
}

#[Native]
function snapshot(std::map<string, Record> $items): std::map<string, Record>
{
    return $items;
}

#[Native]
class Store
{
    public static function build(Record $record): std::map<string, Record>
    {
        return rows($record);
    }

    public function duplicate(std::map<string, Record> $items): std::map<string, Record>
    {
        return snapshot($items);
    }
}

#[Native]
function drain(std::map<string, Record> $items): std::map<string, Record>
{
    try {
        return $items;
    } finally {
        $items->clear();
    }
}

#[Native]
function replaceResult(Record $record): std::map<string, Record>
{
    try {
        return incrementAndBuild($record);
    } finally {
        return std::map<string, Record>();
    }
}

#[Native]
function incrementAndBuild(Record $record): std::map<string, Record>
{
    $record->value++;
    return rows($record);
}

#[Native]
function abandoned(Record $record): std::map<string, Record>
{
    try {
        return rows($record);
    } finally {
        throw new RuntimeException("abandoned");
    }
}

#[Native]
function vectorOf(Record $record): std::vector<Record>
{
    return std::vector<Record>([$record]);
}

#[Native]
function gridOf(Record $record): std::array<Record, [2, 2]>
{
    $grid = std::array<Record, [2, 2]>();
    $grid[1][0] = $record;
    return $grid;
}

#[Native]
function orderedRows(Record $record): std::orderedMap<int, Record>
{
    $items = std::orderedMap<int, Record>();
    $items[3] = $record;
    return $items;
}

function main(): void
{
    $item = new Record();
    $store = new Store();
    $source = Store::build($item);
    $copy = $store->duplicate($source);
    $copy['extra'] = new Record();
    $copy['user']->value = 40;
    $copy['user']->value++;
    --$copy['user']->value;
    $copy['user']->value += 1;
    var_dump(count($source), count($copy), $source['user']->value);
    $copy['user'] = new Record();
    $saved = drain($source);
    $forwarded = snapshot(rows($item));
    $empty = replaceResult($item);
    var_dump(count($source), count($saved), count($empty), $copy['user']->value);
    $vector = vectorOf($item);
    $grid = gridOf($item);
    $ordered = orderedRows($item);
    var_dump($saved['user']->value, $forwarded['user']->value, $vector[0]->value);
    var_dump($grid[1][0]->value, $ordered[3]->value, rows($item)['user']->value);
    var_dump(count(rows($item)), function_exists('rows'));
    incrementAndBuild($item);
    try {
        abandoned($item);
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    }
    var_dump($item->value);
}
?>
--EXPECT--
int(1)
int(2)
int(41)
int(0)
int(1)
int(0)
int(1)
int(42)
int(42)
int(42)
int(42)
int(42)
int(42)
int(1)
bool(false)
abandoned
int(43)
