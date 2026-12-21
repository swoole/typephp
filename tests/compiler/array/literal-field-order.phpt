--TEST--
String-key records snapshot property and offset reads in order and release partial results on throw
--FILE--
<?php
declare(strict_types=1);

final class RecordToken {
    public static int $drops = 0;
    public function __destruct() { ++self::$drops; }
}

final class RecordFields implements ArrayAccess {
    public string $name = 'before';
    public string $trace = '';

    public function __get(string $key): mixed {
        $this->trace .= $key;
        if ($key === 'fail') { throw new RuntimeException('stop'); }
        if ($key === 'token') { return new RecordToken(); }
        $this->name = 'after';
        return $this->name;
    }

    public function offsetGet(mixed $key): mixed {
        $this->trace .= $key;
        $this->name = 'middle';
        return $this->name;
    }

    public function offsetExists(mixed $key): bool { throw new RuntimeException('unexpected isset'); }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function fieldRecords(array $rows): array {
    $out = [];
    foreach ($rows as $row) {
        $out[] = [
            'name' => $row->name,
            'label' => 'entry',
            'offset' => $row['read'],
            'middle' => $row->name,
            'value' => $row->set,
            'after' => $row->name,
        ];
    }
    return $out;
}

function failedRecord(mixed $row): array {
    return ['a' => $row->token, 'b' => $row->fail, 'c' => $row->later];
}

function recordKeys(mixed $row): void {
    $keys = ['0' => $row->name, '01' => $row->name, '-2' => $row->name];
    $keys[] = 'next';
    echo json_encode(array_keys($keys)), "\n";
    $record = ['' => $row->name, "a\0b" => $row->name, '01' => $row->name];
    $copy = $record;
    $record['01'] = 'changed';
    echo json_encode($copy), "\n";
}

function main(): void {
    $row = new RecordFields();
    echo json_encode(fieldRecords([$row])), "\n";
    try { failedRecord($row); }
    catch (RuntimeException $e) { echo $e->getMessage(), "\n"; }
    echo $row->trace, ' ', RecordToken::$drops, "\n";
    recordKeys($row);
}
?>
--EXPECT--
[{"name":"before","label":"entry","offset":"middle","middle":"middle","value":"after","after":"after"}]
stop
readsettokenfail 1
[0,"01",-2,1]
{"":"after","a\u0000b":"after","01":"after"}
