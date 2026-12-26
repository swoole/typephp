--TEST--
Typed PHP arrays use checked lookups and copy-on-write, Std array rows retain their shape
--FILE--
<?php
class Tables {
    public std::list<string> $names = ['Joe'];
    public static std::dict<string, int> $ids = ['Ann' => 12];
}
function fallback(int &$calls): int {
    $calls++;
    return 42;
}
function main(): void {
    $names = std::list<string>(['a', 'b']);
    $names[5] = 'q';
    $copy = $names->copy();
    $names->clear();
    var_dump($names->isEmpty(), $copy->count(), $copy->keyExists(5), $copy->keyExists(3));
    var_dump($copy->contains('q'), $copy->getOrDefault(3, 'absent'));
    $scores = std::dict<string, int>(['a' => 1]);
    $backup = $scores->copy();
    $scores['a'] = 9;
    $calls = 0;
    var_dump($backup->getOrDefault('a', fallback($calls)), $backup->getOrDefault('z', fallback($calls)));
    var_dump($calls, $backup->contains(1), $scores->count(), $scores->keyExists('z'));
    $table = new Tables();
    $another = $table->names->copy();
    $table->names->clear();
    var_dump($another->getOrDefault(0, 'X'), Tables::$ids->getOrDefault('Ann', 0));

    $grid = std::array<int16, [2, 2]>([[1, 2], [3, 4]]);
    $row = std::array<int16, 2>([3, 4]);
    $selected = $grid->getOrDefault(0, $row);
    var_dump($grid[1]->count(), $grid[0]->copy()->contains(2), $grid->contains($row->copy()));
    var_dump($grid->contains($row), $grid->count(), $grid->keyExists(-1));
    var_dump($selected[0], $grid->getOrDefault(5, $row)[1], $grid->copy()[1][0]);
}
?>
--EXPECT--
bool(true)
int(3)
bool(true)
bool(false)
bool(true)
string(6) "absent"
int(1)
int(42)
int(2)
bool(true)
int(1)
bool(false)
string(3) "Joe"
int(12)
int(2)
bool(true)
bool(true)
bool(true)
int(2)
bool(false)
int(1)
int(4)
int(3)
