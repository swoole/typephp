--TEST--
Text fields in loops preserve binary offsets, missing values, split limits and overloaded reads
--FILE--
<?php
declare(strict_types=1);

final class TextRecord implements ArrayAccess
{
    public function offsetGet(mixed $key): mixed { echo "get\n"; return '0:AB'; }
    public function offsetExists(mixed $key): bool { echo "exists\n"; return true; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function checkBytes(array $rows, int $index): void
{
    foreach ($rows as $row) {
        echo json_encode([
            isset($row['s'][$index]), isset($row['s'][-1]),
            empty($row['s'][0]), empty($row['s'][-1]),
            strlen($row['s'][2] ?? 'no'), bin2hex($row['s'][0] ?? '?'),
        ]), "\n";
    }
}

function scanFields(array $rows): void
{
    foreach ($rows as $row) {
        echo json_encode([
            ord($row['s'][0]), ord($row['s'][-1]), $row['s'][0] === "\0", $row['s'][-1] !== '0',
            strcmp($row['s'], 'a') <=> 0, strcasecmp($row['s'], 'A') <=> 0,
            strspn($row['s'], "0\0"), strcspn($row['s'], '0:'), strpbrk($row['s'], '0:') !== false,
            count(explode('::', $row['s'])), count(explode(':', $row['s'], 2)),
            strlen(explode(':', $row['s'])[0]), strlen(explode('::', $row['s'], 2)[1] ?? 'na'),
        ]), "\n";
    }
}

function testErrors(array $rows): void
{
    foreach ($rows as $row) {
        try { var_dump(count(explode('', $row['s']))); } catch (ValueError $e) { echo "bad separator\n"; }
        try { var_dump(strpbrk($row['s'], '') !== false); } catch (ValueError $e) { echo "bad mask\n"; }
        try { var_dump(strspn($row['bad'], '0:')); } catch (TypeError $e) { echo "bad type\n"; }
        try { var_dump(count(explode(':', $row['bad']))); } catch (TypeError $e) { echo "bad split\n"; }
        try { var_dump(strpbrk($row['bad'], ':') !== false); } catch (TypeError $e) { echo "bad search\n"; }
    }
}

function checkReference(mixed $s): void
{
    checkBytes([['s' => &$s], ['s' => '0'], ['s' => ''], [], ['s' => null], ['s' => ['A', 'B', 'xyz']],
        new TextRecord()], 1);
    scanFields([['s' => &$s], ['s' => '0::abc::def'], ['s' => 'A'], ['s' => 'xyz::'], new TextRecord()]);
}

function main(): void
{
    checkReference("\0A\xff");
    testErrors([['s' => '0::1', 'bad' => []]]);
}
?>
--EXPECT--
[true,true,false,false,1,"00"]
[false,true,true,true,2,"30"]
[false,false,true,true,2,"3f"]
[false,false,true,true,2,"3f"]
[false,false,true,true,2,"3f"]
[true,false,false,true,3,"41"]
exists
get
exists
get
exists
get
exists
get
exists
get
exists
get
[true,true,true,false,1,"30"]
[0,255,true,true,-1,-1,1,3,false,1,1,3,2]
[48,102,false,true,-1,-1,1,0,true,3,2,1,8]
[65,65,false,true,-1,0,0,1,false,1,1,1,2]
[120,58,false,true,1,1,0,3,true,2,2,3,0]
get
get
get
get
get
get
get
get
get
get
get
get
get
[48,66,false,true,-1,-1,1,0,true,1,2,1,2]
bad separator
bad mask
bad type
bad split
bad search
