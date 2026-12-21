--TEST--
Discarded array writes capture mixed fields once before append or late key resolution
--FILE--
<?php
declare(strict_types=1);

final class FieldWriteSource implements ArrayAccess
{
    public string $trace = '';
    public mixed $key = 'old';

    public function __get(string $name): mixed
    {
        $this->trace .= $name;
        $this->key = 'new';
        return 'property';
    }

    public function offsetGet(mixed $key): mixed
    {
        $this->trace .= $key;
        if ($key === 'fail') {
            throw new RuntimeException('stop');
        }
        $this->key = 'later';
        return 'offset';
    }

    public function offsetExists(mixed $key): bool { throw new RuntimeException('unexpected isset'); }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function collectFields(mixed $source): void
{
    $key =& $source->key;
    $out = ['keep'];
    $copy = $out;
    $out[$key] = $source->first;
    $out[$key] = $source['second'];
    $out[] = $source[2];
    $out[] = $source->last;
    try {
        $out[] = $source['fail'];
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    }
    echo json_encode([$out, $copy, $source->trace]), "\n";
}

function collectReferences(mixed $row, mixed &$target): array
{
    $out = [&$target];
    $out[] = $row[0];
    $out['1'] = $row['text'];
    $out['01'] = $row[0];
    $out[0] = $row['text'];
    $result = ($out[] = $row[0]);
    return [$out, $result];
}

function collectByKey(array $rows): array
{
    $out = [];
    foreach ($rows as $key => $row) {
        $out[$key] = $row->field;
    }
    return $out;
}

function main(): void
{
    collectFields(new FieldWriteSource());
    $value = std::any('before');
    $target = std::any(null);
    $rows = collectReferences([&$value, 'text' => 'copied'], $target);
    $value = 'after';
    echo json_encode([$rows, $target]), "\n";
    $obj = (object) ['field' => 'ok'];
    $input = [3 => $obj, '01' => $obj, -5 => $obj, 6 => $obj, 7 => $obj,
        20 => $obj, 'name' => $obj, 8 => $obj, 4 => $obj];
    $fields = collectByKey($input);
    $fields[] = 'next';
    echo json_encode($fields), "\n";
}
?>
--EXPECT--
stop
[{"0":"keep","new":"property","later":"offset","1":"offset","2":"property"},["keep"],"firstsecond2lastfail"]
[[{"0":"copied","1":"copied","01":"before","2":"before"},"before"],"copied"]
{"3":"ok","01":"ok","-5":"ok","6":"ok","7":"ok","20":"ok","name":"ok","8":"ok","4":"ok","21":"next"}
