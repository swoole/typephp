--TEST--
Cached enum cases retain identity, backing values and exceptions
--FILE--
<?php
enum Label: string { case EmptyText = ''; case Text = "a\0b"; }
enum Number: int { case A = -1; case B = 2; }
function cloneUnknown(mixed $value): void { clone $value; }
function main(): void {
    for ($i = 0; $i < 4; ++$i) {
        $case = $i % 2 === 0 ? Label::Text : Label::EmptyText;
        $s = $i % 2 === 0 ? "a\0b" : '';
        echo $case->name, '/', strlen($case->value), '/', strlen(Label::from($s)->value), "\n";
        var_dump(Label::from($s) === $case);
    }
    try {
        cloneUnknown($case);
    } catch (Error $e) {
        echo $e->getMessage(), "\n";
    }
    foreach ([-1, 2, 0, -1] as $key) {
        $id = (int) $key;
        try {
            echo Number::from($id)->name, "\n";
        } catch (ValueError $e) {
            echo "invalid number\n";
        }
    }
    try {
        echo strlen(Label::from('not-found')->value);
    } catch (ValueError $e) {
        echo "invalid text\n";
    }
}
?>
--EXPECT--
Text/3/3
bool(true)
EmptyText/0/0
bool(true)
Text/3/3
bool(true)
EmptyText/0/0
bool(true)
Trying to clone an uncloneable object of class Label
A
B
invalid number
A
invalid text
