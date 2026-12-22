--TEST--
Conditions and comparisons read nested fields once and release intermediate objects before consuming the value
--FILE--
<?php
declare(strict_types=1);

final class FieldTemporary
{
    public string $value = 'after';

    public function __construct(public FieldSource $owner) {}

    public function __destruct()
    {
        $this->owner->expected = 'after';
        $this->owner->trace .= 'D';
    }
}

final class FieldSource implements ArrayAccess
{
    public string $trace = '';
    public mixed $expected;

    public function __isset(string $name): bool { throw new RuntimeException('unexpected isset'); }

    public function __get(string $name): mixed
    {
        $this->trace .= "P$name ";
        if ($name === 'temp') {
            return new FieldTemporary($this);
        }
        if ($name === 'child') {
            return $this;
        }
        if ($name === 'bad') {
            throw new RuntimeException('getter');
        }
        return '07';
    }

    public function offsetGet(mixed $key): mixed
    {
        $this->trace .= "A$key ";
        if ($key === 'child') {
            return $this;
        }
        if ($key === 'bad') {
            throw new RuntimeException('offset');
        }
        return ['key' => 'a'];
    }

    public function offsetExists(mixed $key): bool { throw new RuntimeException('unexpected exists'); }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function compareTemporary(mixed $row, mixed $expected): void
{
    $row->expected =& $expected;
    var_dump($row->temp->value === $expected);
    echo $row->trace, '|', $expected, "\n";
}

function compareCallbacks(mixed $row, mixed $key): void
{
    $out = [];
    $out[] = $row->child->value == 7;
    $out[] = 7 === $row[$key]->value;
    $out[] = is_array($row->child['items']);
    $out[] = is_string($row[$key]['items']);
    $out[] = (int) $row[$key]->value;
    if ($row->child->name) {
        $out[] = 'yes';
    }
    try {
        $out[] = $row->child->bad === null;
    } catch (RuntimeException $e) {
        $out[] = $e->getMessage();
    }
    try {
        $out[] = is_array($row[$key]['bad']);
    } catch (RuntimeException $e) {
        $out[] = $e->getMessage();
    }
    echo json_encode($out), '|', $row->trace, "end\n";
}

function checkOffsets(mixed $row, mixed $key): void
{
    echo json_encode([
        is_string($row[$key]), $row[$key] === null, $row[$key] == 7,
        (bool) $row[$key], (int) $row[$key],
    ]), "\n";
}

function checkNested(mixed $row, mixed $key): void
{
    echo json_encode([
        $row[$key]['value'] === true, $row[$key]['value'] == 1,
        $row['data'][0] === "\xff", $row['data'][1] === "\0", $row['data'][2] === '0',
        (bool) $row['data'][2], $row['nested'][0] === 'abc',
        $row['nested'][0] == 'abc', $row['nested'][1] == '01', $row['nested'][2] == 'yes',
    ]), "\n";
}

function checkReference(mixed $flag): void
{
    $row = ['01' => ['value' => &$flag], 'data' => "\xff\0".'0', 'nested' => ['abc', '1', true]];
    checkNested($row, '01');
    $flag = false;
    checkNested($row, '01');
}

function main(): void
{
    compareTemporary(new FieldSource(), 'before');
    compareCallbacks(new FieldSource(), 'child');
    $values = ['07', '01' => false, 1 => null, '' => '42'];
    foreach (['0', '01', 1, true, ''] as $key) {
        checkOffsets($values, $key);
    }
    checkReference(true);
}
?>
--EXPECT--
bool(true)
Ptemp D|after
[true,false,true,false,7,"yes","getter","offset"]|Pchild Pvalue Achild Pvalue Pchild Aitems Achild Aitems Achild Pvalue Pchild Pname Pchild Pbad Achild Abad end
[true,false,true,true,7]
[false,false,false,false,0]
[false,true,false,false,0]
[false,true,false,false,0]
[true,false,false,true,42]
[true,true,true,true,true,false,true,true,true,true]
[false,false,true,true,true,false,true,true,true,true]
