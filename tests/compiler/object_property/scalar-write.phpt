--TEST--
Native counter writes retain property hooks, magic methods, type errors and single increments
--FILE--
<?php
final class WriteHook {
    public int $score { set { echo 'hook', $value, "\n"; $this->score = 2 * $value; } }
}
final class WriteMagic {
    public function __set(string $name, mixed $value): void {
        echo $name, '=', $value, "\n";
        throw new Exception('magic');
    }
}
final class WriteArray {
    public array $score = [];
}
final class WriteInt {
    public int $score = 0;
}
function writeScores(array $rows): void {
    $i = 10;
    foreach ($rows as $row) {
        try {
            $row->score = $i++;
            echo $row->score, "\n";
        } catch (TypeError $error) { echo "typed\n"; }
        catch (Exception $error) { echo $error->getMessage(), "\n"; }
    }
    echo $i, "\n";
}
function main(): void {
    writeScores([new WriteInt(), new WriteHook(), new WriteArray(), new WriteMagic(),
        (object)['score'=>1], new WriteInt()]);
}
?>
--EXPECT--
10
hook11
22
typed
score=13
magic
14
15
16
