--TEST--
String chains preserve byte boundaries, literal case, defaults and overloaded reads
--FILE--
<?php
declare(strict_types=1);

final class ChainRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "isset($key) "; return false; }
    public function offsetGet(mixed $key): mixed { echo "get($key) "; return ' Admin '; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function compareChains(array $rows): void
{
    foreach ($rows as $row) {
        echo (int)(strtolower(trim($row['s'])) === 'admin'), ' ';
        echo (int)(strtoupper(trim($row['s'])) !== 'ADMIN'), ' ';
        echo (int)('admin' === trim(strtolower($row['s']))), ' ';
        echo (int)(strpos(strtolower(trim($row['s'])), 'dm') !== false), ' ';
        echo (int)str_starts_with(strtoupper(trim($row['s'])), 'AD'), ' ';
        echo (int)str_ends_with(strtolower(trim($row['s'])), 'in'), ' ';
        echo (int)str_contains(strtolower(trim($row['s'])), 'A'), ' ';
        echo strlen(strtolower(trim($row['note'] ?? ' hi '))), "\n";
    }
}

function nativeRows(array $rows): void
{
    $row = [];
    foreach ($rows as $row) {
        echo strlen(substr(trim($row['s']), -5, -1)), ' ';
        echo strlen(trim(substr($row['s'], 1, 4))), ' ';
        echo strlen(ucfirst(strtolower(trim($row['s'])))), ' ';
        echo (int)str_contains(strtoupper(trim($row['s'])), "B\0C"), ' ';
        echo (int)str_ends_with(trim($row['s']), ''), ' ';
        echo (int)(strcasecmp(trim($row['s']), 'ADMIN') === 0), ' ';
        echo substr_count(trim($row['s']), 'aa'), ' ';
        echo count(explode('::', trim($row['s']))), "\n";
    }
}

function boundaries(array $rows): void
{
    foreach ($rows as $row) {
        try {
            echo strlen(strtolower(trim($row['s'])));
        } catch (TypeError $e) {
            echo "type error";
        }
        try {
            echo substr_count(trim($row['text']), '');
        } catch (ValueError $e) {
            echo " empty needle\n";
        }
    }
}

function checkReference(mixed $text): void
{
    compareChains([['s' => &$text, 'note' => null], new ChainRow()]);
}

function main(): void
{
    $rows = [['s' => "\tAdmin\n"], ['s' => ''], ['s' => " \0b\0c \0"], ['s' => " \xff "],
        ['s' => "\fAdmin\f", 'note' => ' User '], ['s' => ' aaa::aa:: '], ['s' => '0']];
    compareChains($rows);
    nativeRows($rows);
    checkReference(' Admin ');
    boundaries([['s' => 7, 'text' => 'a'], ['s' => [], 'text' => 'b']]);
}
?>
--EXPECT--
1 0 1 1 1 1 0 2
0 1 0 0 0 0 0 2
0 1 0 0 0 0 0 2
0 1 0 0 0 0 0 2
0 1 0 1 0 0 0 4
0 1 0 0 0 0 0 2
0 1 0 0 0 0 0 2
4 4 5 0 1 1 0 1
0 0 0 0 1 0 0 1
2 3 3 1 1 0 0 1
0 1 1 0 1 0 0 1
4 4 7 0 1 0 0 1
4 4 9 0 1 0 2 3
0 0 1 0 1 0 0 1
1 0 1 1 1 1 0 2
get(s) 1 get(s) 0 get(s) 1 get(s) 1 get(s) 1 get(s) 1 get(s) 0 isset(note) 2
type error empty needle
type error empty needle
