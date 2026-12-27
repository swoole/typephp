--TEST--
Optional string consumers preserve defaults, binary data, overloaded offsets and type errors
--FILE--
<?php
declare(strict_types=1);

class NoteRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "?$key "; return $key !== 'missing'; }
    public function offsetGet(mixed $key): mixed { echo "+$key "; return $key === 'empty' ? null : 'Ab-1'; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function defaultNote(): string
{
    echo "default ";
    return ' abc ';
}

function checkNotes(array $rows): void
{
    foreach ($rows as $row) {
        echo json_encode([
            strlen(trim($row['note'] ?? ' na ')),
            strlen(rtrim($row['note'] ?? 'na-1', "0..9-\0")),
            strlen(substr($row['note'] ?? 'x', -2)),
            strtolower($row['note'] ?? 'Ab-1') === 'ab-1',
            str_contains($row['note'] ?? '-', '-'),
            strpos($row['note'] ?? '', 'A') === 0,
            strcspn($row['note'] ?? 'n-a', "-\0"),
            count(explode('-', $row['note'] ?? '-')),
            strlen(explode('-', $row['note'] ?? 'na-1')[0]),
            strlen(str_replace('-', '++', $row['note'] ?? '-')),
            strlen(trim($row['missing'] ?? '  x ')),
            strlen(str_replace('x', '', $row['empty'] ?? 'xx')),
            strlen(trim($row['note'] ?? defaultNote())),
        ]), "\n";
    }
}

function fromReference(mixed $note): void
{
    checkNotes([[], ['note' => null], ['note' => ''], ['note' => '0'],
        ['note' => "A\0b-\0"], ['note' => &$note], new NoteRow()]);
}

function invalidNotes(array $rows): void
{
    foreach ($rows as $row) {
        try { echo strlen(trim($row['note'] ?? '')); } catch (TypeError $e) { echo "trim "; }
        try { echo strlen(trim($row['note'] ?? '', ' ')); } catch (TypeError $e) { echo "mask "; }
        try { echo (int)str_starts_with($row['note'] ?? '', 'x'); } catch (TypeError $e) { echo "prefix "; }
        try { echo count(explode('-', $row['note'] ?? '')); } catch (TypeError $e) { echo "split "; }
        try { echo strlen(str_replace('-', '', $row['note'] ?? '')); } catch (TypeError $e) { echo "replace"; }
        echo "\n";
    }
}

function main(): void
{
    fromReference('Ab-1');
    invalidNotes([['note' => 12], ['note' => ['a-b']]]);
}
?>
--EXPECT--
default [2,2,1,true,true,false,1,2,2,2,1,0,3]
default [2,2,1,true,true,false,1,2,2,2,1,0,3]
[0,0,0,false,false,false,0,1,0,0,1,0,0]
[1,0,1,false,false,false,1,1,1,1,1,0,1]
[4,3,2,false,true,true,1,2,3,6,1,0,4]
[4,2,2,true,true,true,2,2,2,5,1,0,4]
?note +note ?note +note ?note +note ?note +note ?note +note ?note +note ?note +note ?note +note ?note +note ?note +note ?missing ?empty +empty ?note +note [4,2,2,true,true,true,2,2,2,5,1,0,4]
trim mask prefix split replace
trim mask prefix split replace
