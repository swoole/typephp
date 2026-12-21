--TEST--
Nested reads capture the leaf once and revalidate both property caches
--FILE--
<?php
declare(strict_types=1);

final class NestedGetter implements ArrayAccess
{
    public string $trace = '';
    public mixed $key = 'old';

    public function __get(string $name): mixed
    {
        $this->trace .= "p$name ";
        if ($name === 'fail') {
            throw new RuntimeException('stop');
        }
        if ($name === 'child') {
            return $this;
        }
        $this->key = 'new';
        return 'leaf';
    }

    public function offsetGet(mixed $key): mixed
    {
        $this->trace .= "a$key ";
        if ($key === 'child') {
            return $this;
        }
        return 'item';
    }

    public function offsetExists(mixed $key): bool { throw new RuntimeException('unexpected isset'); }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

final class NestedDeclared
{
    public function __construct(public mixed $child, public string $name) {}
}

function readNested(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        $name = $row->child->name;
        $out[] = $name;
        $out[] = $row->child->name;
    }
    return $out;
}

function readCallbacks(mixed $row): void
{
    $out = [];
    $key =& $row->key;
    $out[$key] = $row['child']->name;
    $out[] = $row->child['x'];
    $out[] = $row['child']['y'];
    $saved = $row->child->name;
    try {
        $saved = $row->child->fail;
    } catch (RuntimeException $e) {
        echo $e->getMessage(), '|';
    }
    echo json_encode([$out, $saved, $row->trace]), "\n";
}

function readAliases(mixed $row): void
{
    $out = [];
    $out[] = $row['0']['01'];
    $out[] = $row[0][1];
    $row[0][1] = 'updated';
    $row = $row[0]['01'];
    echo json_encode([$out, $row]), "\n";
}

function main(): void
{
    $first = (object) ['child' => (object) ['name' => 'a', 'wrong' => 'bad'], 'wrong' => 1];
    $second = (object) ['wrong' => 2, 'child' => (object) ['wrong' => 'bad', 'name' => 'b']];
    $third = new NestedDeclared(new NestedDeclared(null, 'c'), 'other');
    echo json_encode(readNested([$first, $second, $third, $second, $first])), "\n";
    readCallbacks(new NestedGetter());
    checkReference('before');
}

function checkReference(mixed $shared): void
{
    readAliases([['01' => 'leading', 1 => &$shared]]);
    echo $shared, "\n";
}
?>
--EXPECT--
["a","a","b","b","c","c","b","b","a","a"]
stop|[{"new":"leaf","0":"item","1":"item"},"leaf","achild pname pchild ax achild ay pchild pname pchild pfail "]
[["leading","before"],"leading"]
updated
