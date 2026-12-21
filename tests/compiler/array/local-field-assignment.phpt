--TEST--
Local field assignments copy the value once, preserving mixed keys, callbacks and aliases
--FILE--
<?php
declare(strict_types=1);

final class LocalFieldRow
{
    public function __construct(public mixed $name) {}
}

final class LocalFieldReader implements ArrayAccess
{
    public string $trace = '';

    public function __get(string $name): mixed
    {
        $this->trace .= "get:$name ";
        if ($name === 'fail') {
            throw new RuntimeException('property');
        }
        return 'magic';
    }

    public function offsetGet(mixed $key): mixed
    {
        $this->trace .= "read:$key ";
        if ($key === 'fail') {
            throw new RuntimeException('offset');
        }
        return $key;
    }

    public function offsetExists(mixed $key): bool { throw new RuntimeException('isset'); }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function names(array $rows): void
{
    $out = [];
    foreach ($rows as $row) {
        $name = $row->name;
        $out[] = $name;
    }
    echo json_encode($out), "\n";
}

function readKeys(array $items, array $keys): void
{
    $out = [];
    foreach ($keys as $key) {
        $value = $items[$key];
        $out[] = $value;
    }
    echo json_encode($out), "\n";
}

function overwriteSource(mixed $row, mixed $key): void
{
    $row = $row[$key];
    echo json_encode($row), "\n";
}

function captureFields(mixed $row, mixed $key): void
{
    $items = [$key => &$row->name];
    $a = $row->name;
    $b = $items[$key];
    $row->name = 'after';
    $row = $row->name;
    echo json_encode([$a, $b, $row]), "\n";
}

function readErrors(mixed $row, mixed $key): void
{
    $saved = $row->name;
    try {
        $saved = $row->fail;
    } catch (RuntimeException $e) {
        echo $e->getMessage(), '|', $saved, "\n";
    }
    try {
        $saved = $row[$key];
    } catch (RuntimeException $e) {
        echo $e->getMessage(), '|', $saved, "\n";
    }
}

function main(): void
{
    $a = (object) ['name' => 'a', 'other' => 0];
    $b = (object) ['other' => 1, 'name' => 'b'];
    $c = new LocalFieldRow('c');
    $reader = new LocalFieldReader();
    names([$a, $b, $c, $reader, $a, $b]);
    readKeys(['zero', 'one', '01' => 'leading', '' => 'empty', -1 => 'neg', "a\0b" => 'binary'],
        [0, '0', '01', '1', '-1', true, false, '', "a\0b"]);
    overwriteSource(['v' => ['ok']], 'v');
    overwriteSource('abc', 1);
    overwriteSource($reader, '01');
    captureFields($c, 'k');
    readErrors($reader, 'fail');
    echo $reader->trace, "end\n";
}
?>
--EXPECT--
["a","b","c","magic","a","b"]
["zero","zero","leading","one","neg","one","zero","empty","binary"]
["ok"]
"b"
"01"
["c","c","after"]
property|magic
offset|magic
get:name read:01 get:name get:fail read:fail end
