--TEST--
Dynamic string searches preserve binary strings, strict positions and argument effects
--FILE--
<?php
declare(strict_types=1);

final class SearchRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool
    {
        echo "has($key) ";
        return $key !== 'missing';
    }
    public function offsetGet(mixed $key): mixed
    {
        echo "get($key) ";
        if ($key === 'fail') {
            throw new RuntimeException('stop');
        }
        return $key === 'text' ? 'abc' : 'ab';
    }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function searchRows(array $rows): void
{
    foreach ($rows as $row) {
        $found = str_contains($row['text'], $row['key']);
        if ($found) { echo 'c'; }
        if (str_starts_with($row['text'], $row['key'])) { echo 'p'; }
        if (str_ends_with($row['text'], $row['key'])) { echo 's'; }
        if (strpos($row['text'], $row['key']) === 0) { echo 'z'; }
        if (strpos($row['text'], $row['key']) !== false) { echo 'f'; }
        if (false === strrpos($row['text'], $row['key'])) { echo 'r'; }
        if (strrpos($row['text'], $row['key']) === 0) { echo 'b'; }
        if (strstr($row['text'], $row['key']) !== false) { echo 't'; }
        if (stripos($row['text'], $row['key']) === 0) { echo 'i'; }
        if (stripos($row['text'], $row['key']) === false) { echo 'n'; }
        if (strcmp($row['text'], $row['key']) < 0) { echo 'l'; }
        if (strcasecmp($row['text'], $row['key']) === 0) { echo 'a'; }
        echo ".\n";
    }
}

function references(mixed $key): void
{
    $rows = [['text' => "a\0b\0c", 'key' => &$key]];
    searchRows($rows);
    $key = "\0C";
    searchRows($rows);
}

function effects(array $rows, string $key): void
{
    foreach ($rows as $row) {
        if (str_contains($row['text'], $row['key'])) { echo "yes "; }
        if (strpos($row['text'], $row['missing'] ?? 'b') !== false) { echo "default "; }
        if (strcmp($row['text'], $key) === 0) { echo "equal "; }
        try {
            if (stripos($row['fail'], $row['key']) === false) { echo 'unexpected'; }
        } catch (RuntimeException $e) {
            echo $e->getMessage(), "\n";
        }
    }
}

function main(): void
{
    searchRows([
        ['text' => 'abc', 'key' => 'a'],
        ['text' => 'abc', 'key' => 'bc'],
        ['text' => 'abc', 'key' => 'aBc'],
        ['text' => 'abc', 'key' => 'abcde'],
        ['text' => 'abc', 'key' => ''],
        ['text' => '', 'key' => ''],
        ['text' => '0', 'key' => '0'],
        ['text' => 'abcabc', 'key' => 'abc'],
        ['text' => "\xc3\xa9cole", 'key' => "\xc3\x89"],
    ]);
    references("\0b");
    effects([new SearchRow()], 'abc');
    foreach ([['text' => null, 'key' => 'b'], ['text' => 'abc', 'key' => []]] as $row) {
        try {
            var_dump(str_contains($row['text'], $row['key']));
        } catch (TypeError $e) {
            echo "invalid\n";
        }
    }
}
?>
--EXPECT--
cpzfbti.
csftl.
ria.
rnl.
cpszfti.
cpszfbtia.
cpszfbtia.
cpszfti.
rn.
cft.
r.
get(text) get(key) yes get(text) has(missing) default get(text) equal get(fail) stop
invalid
invalid
