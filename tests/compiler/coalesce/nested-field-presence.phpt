--TEST--
Nested isset, empty and coalesce preserve property and ArrayAccess callbacks and lexical scope
--FILE--
<?php
declare(strict_types=1);

final class PresenceReader implements ArrayAccess
{
    public string $trace = '';
    public mixed $value;

    public function __isset(string $name): bool
    {
        $this->trace .= "i$name ";
        return $name !== 'no';
    }

    public function __get(string $name): mixed
    {
        $this->trace .= "g$name ";
        if ($name === 'bad') {
            throw new RuntimeException('getter');
        }
        return $name === 'child' ? $this : $this->value;
    }

    public function offsetExists(mixed $key): bool
    {
        $this->trace .= "e$key ";
        return $key !== 'no';
    }

    public function offsetGet(mixed $key): mixed
    {
        $this->trace .= "r$key ";
        if ($key === 'bad') {
            throw new RuntimeException('offset');
        }
        return $key === 'child' ? $this : $this->value;
    }

    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

final class PresencePrivate
{
    private string $name = 'private';

    public function inspect(mixed $row): void
    {
        echo json_encode([isset($row->child->name), empty($row->child->name), $row->child->name ?? '-']), "\n";
    }
}

function fallbackValue(): string
{
    echo 'fallback|';
    return '-';
}

function checkReader(mixed $row, mixed $key): void
{
    $out = [];
    $out[] = isset($row->child->name);
    $out[] = empty($row['child']->name);
    $out[] = $row->child->name ?? fallbackValue();
    $out[] = isset($row->child[$key]);
    $out[] = empty($row->child[$key]);
    $out[] = $row->child[$key] ?? fallbackValue();
    $out[] = $row['no']->name ?? '-';
    $out[] = isset($row->no->name);
    $out[] = empty($row->child->no);
    echo json_encode($out), '|', $row->trace, "end\n";
}

function checkThrows(mixed $row): void
{
    try {
        echo $row['child']->bad ?? fallbackValue();
    } catch (RuntimeException $e) {
        echo $e->getMessage(), '|';
    }
    try {
        echo $row->child['bad'] ?? fallbackValue();
    } catch (RuntimeException $e) {
        echo $e->getMessage(), '|';
    }
    echo $row->trace, "end\n";
}

function checkRows(array $rows): void
{
    foreach ($rows as $row) {
        $out = [];
        $out[] = isset($row->child->name);
        $out[] = empty($row->child->name);
        $out[] = $row->child->name ?? '-';
        echo json_encode($out), "\n";
    }
}

function checkOffsets(mixed $row, array $keys): void
{
    foreach ($keys as $key) {
        $out = [];
        $out[] = isset($row->data[$key]);
        $out[] = empty($row->data[$key]);
        $out[] = $row->data[$key] ?? '-';
        echo json_encode($out), "\n";
    }
}

function checkTruth(mixed $row): void
{
    $out = [];
    $out[] = (bool) ($row->child->value ?? '0');
    $out[] = (bool) ($row->child->value ?? 'fallback');
    $out[] = (bool) ($row->child->value ?? null);
    $out[] = (bool) ($row->child->value ?? 42);
    $out[] = (bool) ($row->child->value ?? []);
    $out[] = (bool) ($row->child->value ?? false);
    $out[] = (bool) ($row->child->value ?? 0);
    $out[] = (bool) ($row->value ?? 'fallback');
    echo json_encode($out), "\n";
}

function main(): void
{
    $reader = new PresenceReader();
    $reader->value = '0';
    checkTruth($reader);
    $reader->trace = '';
    checkReader($reader, 'x');
    $reader->trace = '';
    $reader->value = null;
    checkTruth($reader);
    $reader->trace = '';
    checkReader($reader, 'no');
    $reader->trace = '';
    checkThrows($reader);
    $first = (object) ['child' => (object) ['name' => 'a', 'other' => 1]];
    $second = (object) ['other' => 2, 'child' => (object) ['other' => 3, 'name' => '0']];
    $private = new PresencePrivate();
    $hidden = (object) ['child' => $private];
    checkRows([$first, $second, $first, $hidden, (object) [], null, $second]);
    $private->inspect($hidden);
    checkOffsets((object) ['data' => [0 => 'zero', '01' => 'leading', 1 => null]], ['0', '01', 1, 2]);
    checkOffsets((object) ['data' => 'a0'], [0, 1, 2]);
}
?>
--EXPECT--
[false,false,false,false,false,false,false,false]
[true,true,"0",true,true,"0","-",false,true]|ichild gchild iname echild rchild iname gname ichild gchild iname gname ichild gchild ex ichild gchild ex rx ichild gchild ex rx eno ino ichild gchild ino end
[false,true,false,true,false,false,false,true]
fallback|fallback|[true,true,"-",false,true,"-","-",false,true]|ichild gchild iname echild rchild iname gname ichild gchild iname gname ichild gchild eno ichild gchild eno ichild gchild eno eno ino ichild gchild ino end
getter|offset|echild rchild ibad gbad ichild gchild ebad rbad end
[true,false,"a"]
[true,true,"0"]
[true,false,"a"]
[false,true,"-"]
[false,true,"-"]
[false,true,"-"]
[true,true,"0"]
[true,false,"private"]
[true,false,"zero"]
[true,false,"leading"]
[false,true,"-"]
[false,true,"-"]
[true,false,"a"]
[true,true,"0"]
[false,true,"-"]
