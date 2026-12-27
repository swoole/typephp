--TEST--
String offset checks in loops preserve missing defaults, binary bytes, non-string offsets and callback order
--FILE--
<?php
declare(strict_types=1);

final class PathOffsets implements ArrayAccess
{
    public function offsetExists(mixed $key): bool
    {
        echo "has($key) ";
        return $key !== -1;
    }
    public function offsetGet(mixed $key): mixed
    {
        echo "get($key) ";
        if ($key === 2) { throw new RuntimeException('stop'); }
        return '/';
    }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function testPaths(array $values, int $pos): void
{
    $row = [];
    foreach ($values as $value) {
        $row = ['text' => $value, 'meta' => ['path' => $value]];
        if (isset($row['text'][0])) { echo 'i'; }
        if (!empty($row['text'][0])) { echo 'e'; }
        if (empty($value[-1])) { echo 'z'; }
        if (($value[0] ?? '') === '/') { echo 's'; }
        if ('x' === ($value[-1] ?? 'x')) { echo 'x'; }
        if (($value[$pos] ?? 'ab') !== 'ab') { echo 'b'; }
        if (($row['text'][0] ?? '') === "\0") { echo 'n'; }
        if (($row['text'][-1] ?? '') === "\xff") { echo 'f'; }
        if (($row['meta']['path'][0] ?? '') === '/') { echo 'm'; }
        if (($row['absent'][0] ?? 'a') === 'a') { echo 'a'; }
        if (isset($row['text'][0]) && $row['text'][0] === '/') { echo 'g'; }
        echo ".\n";
    }
}

function testReference(mixed $text): void
{
    $row = ['text' => &$text];
    foreach (['a', '/', '0', ''] as $item) {
        $text = $item;
        if (($row['text'][0] ?? '') === '/') { echo 's'; }
        if (!empty($row['text'][0])) { echo 'e'; }
        echo ".\n";
    }
}

function main(): void
{
    testPaths(['', '0', 'x', '/', "/\0", "\0\xff", ['/', 'x'], [-1 => 'x'], null, new PathOffsets()], 0);
    testReference('initial');
    foreach ([new PathOffsets()] as $value) {
        try {
            if (($value[2] ?? '') === '/') { echo 'unexpected'; }
        } catch (RuntimeException $e) {
            echo $e->getMessage(), "\n";
        }
    }
    foreach (['admin', 'Admin', "adm\0in", '', 3] as $value) {
        try {
            if (strcasecmp($value, 'admin') === 0) { echo 'i'; }
            if (strcmp($value, 'admin') === 0) { echo 's'; }
            echo strspn($value, 'ad'), '/', strcspn($value, "\0i"), "\n";
        } catch (TypeError $e) {
            echo "type\n";
        }
    }
}
?>
--EXPECT--
zxa.
izba.
iexba.
iesbmag.
iesbmag.
iebnfa.
iezsxbmag.
xa.
zxa.
has(0) ihas(0) get(0) ehas(-1) zhas(0) get(0) shas(-1) xhas(0) get(0) bhas(0) get(0) has(-1) has(0) get(0) mahas(0) get(0) g.
e.
se.
.
.
has(2) get(2) stop
is2/3
i0/3
2/3
0/0
type
