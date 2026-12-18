--TEST--
Typed foreach destinations check each source value and evaluate the key once per iteration
--FILE--
<?php
function collect(array $rows): void {
    $keys = std::list<string>();
    $dest = std::list<int>();
    $i = 0;
    try {
        foreach ($rows as $keys[] => $dest[$i++]) {}
    } catch (TypeError $e) {
        echo "rejected\n";
    }
    var_dump($i, $keys[0], $dest[0], count($dest));
    $typed = std::list<int>([42]);
    $dict = std::dict<string, int>();
    foreach ($typed as $dict['id']) {}
    var_dump($dict['id']);
    $source = std::map<string, int>(['first' => 5]);
    foreach ($source as $keys[] => $dest[]) {}
    foreach ([[8]] as [$dest[]]) {}
    var_dump($dest[1], $dest[2]);
}
function main(): void { collect(['a' => 1, 'b' => '2']); }
?>
--EXPECT--
rejected
int(2)
string(1) "a"
int(1)
int(1)
int(42)
int(5)
int(8)
