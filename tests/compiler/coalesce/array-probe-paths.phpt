--TEST--
Local offset probes preserve key normalization, references, callbacks and strict conversions
--FILE--
<?php
declare(strict_types=1);

final class ProbeOffsets implements ArrayAccess
{
    public function offsetExists(mixed $offset): bool {
        echo "exists ", $offset, "\n";
        return $offset !== 'missing';
    }
    public function offsetGet(mixed $offset): mixed {
        echo "get ", $offset, "\n";
        if ($offset === 'fail') {
            throw new RuntimeException('read');
        }
        return $offset === 'score' ? null : 'abc';
    }
    public function offsetSet(mixed $offset, mixed $value): void {}
    public function offsetUnset(mixed $offset): void {}
}

function probeNested(mixed $row): void {
    var_dump(isset($row['sub']['name']), empty($row['sub']['name']));
    var_dump($row['sub']['name'] ?? 'default');
    var_dump(strlen($row['sub']['name'] ?? "a\0b"), (int) ($row['sub']['score'] ?? 7));
}

function probeKeys(mixed $row, string $key): void {
    var_dump(isset($row['1']), empty($row['01']), $row[$key] ?? 'fallback', $row['-1'] ?? 0);
}

function probeObject(mixed $row): void {
    var_dump($row['name'] === 'abc', strlen($row['missing'] ?? 'x'));
    try {
        var_dump(strlen($row['fail'] ?? ''));
    } catch (RuntimeException $error) {
        echo "caught\n";
    }
}

function main(): void {
    probeNested([]);
    $data = ['name' => '0'];
    $data['sub'] = ['name' => &$data['name'], 'score' => false];
    probeNested(['sub' => &$data['sub']]);
    $data['name'] = null;
    probeNested(['sub' => &$data['sub']]);
    probeKeys([1 => 'one', '01' => '0', -1 => 42], '1');
    probeKeys('abc', '1');
    $obj = new ProbeOffsets();
    probeNested(['sub' => $obj]);
    probeObject($obj);
    try {
        probeNested(['sub' => ['name' => 42]]);
    } catch (TypeError $error) {
        echo "strict\n";
    }
}
?>
--EXPECT--
bool(false)
bool(true)
string(7) "default"
int(3)
int(7)
bool(true)
bool(true)
string(1) "0"
int(1)
int(0)
bool(false)
bool(true)
string(7) "default"
int(3)
int(0)
bool(true)
bool(true)
string(3) "one"
int(42)
bool(true)
bool(false)
string(1) "b"
string(1) "c"
exists name
exists name
get name
bool(true)
bool(false)
exists name
get name
string(3) "abc"
exists name
get name
exists score
get score
int(3)
int(7)
get name
exists missing
bool(true)
int(1)
exists fail
get fail
caught
bool(true)
bool(false)
int(42)
strict
