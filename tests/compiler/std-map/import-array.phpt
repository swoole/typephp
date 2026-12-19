--TEST--
Array imports keep string and integer keys, scalar snapshots and owning Map aliases
--FILE--
<?php
function localIndex(array $input): int {
    $index = std::map<string, int>($input);
    $sum = 0;
    foreach ($index as $value) {
        $sum += $value;
    }
    $index["a\0b"] += 1;
    return count($index) + $sum + $index["a\0b"] + $index['01'];
}
function makeShared(array $input): std::map<string, int> {
    $shared = std::map<string, int>($input);
    return $shared;
}
function replaceEntry(std::map<string, int> $items): int {
    $items->reserve(1024);
    $items['01'] = 5;
    return 7;
}
function main(): void {
    $input = ["a\0b" => 4, '01' => 9, 'skip' => 88];
    unset($input['skip']);
    var_dump(localIndex($input), $input["a\0b"]);
    $out = makeShared($input);
    var_dump($out['01'] + replaceEntry($out), $out['01']);
    $passed = std::map<string, int>($input);
    replaceEntry($passed);
    var_dump($passed['01'], $input['01']);
    $ints = [-9 => 9, 308 => 44];
    $nums = std::map<int, float>($ints);
    var_dump($nums[-9] + $nums[308]);
    $bad = ["a\0b" => 2, '01' => 'wrong'];
    try {
        localIndex($bad);
    } catch (TypeError $e) {
        echo "bad value\n";
    }
    $badKey = ["a\0b" => 2, 13 => 4];
    try {
        localIndex($badKey);
    } catch (TypeError $e) {
        echo "bad key\n";
    }
}
?>
--EXPECT--
int(29)
int(4)
int(16)
int(5)
int(5)
int(9)
float(53)
bad value
bad key
