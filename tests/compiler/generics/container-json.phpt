--TEST--
Std jsonEncode writes typed sequences and maps directly with PHP JSON options and errors
--FILE--
<?php
function values(): std::vector<int> {
    return std::vector<int>([1, 2]);
}
function main(): void {
    $v = std::vector<int>([1, 2]);
    echo $v->jsonEncode(), "\n", values()->jsonEncode(JSON_FORCE_OBJECT), "\n";
    $large = std::vector<int>();
    for ($i = 0; $i < 4096; ++$i) {
        $large[] = $i;
    }
    var_dump($large->jsonEncode() === json_encode((array)$large));
    $flags = JSON_UNESCAPED_SLASHES | JSON_NUMERIC_CHECK;
    $names = std::vector<string>(['a/b', '42', "a\nb"]);
    echo $names->jsonEncode($flags), "\n";
    $grid = std::array<int16, [2, 2]>([[1, 2], [3, 4]]);
    echo $grid->jsonEncode(), "\n", $grid[1]->jsonEncode(), "\n";
    var_dump($grid->jsonEncode(JSON_PRETTY_PRINT) === json_encode([[1, 2], [3, 4]], JSON_PRETTY_PRINT));
    $dict = std::orderedMap<string, bool>(['c' => true, 'a' => false]);
    echo $dict->jsonEncode(), "\n";
    $map = std::map<string, int>();
    echo $map->jsonEncode(), "\n", $map->jsonEncode(JSON_FORCE_OBJECT), "\n";
    $map['0'] = 7;
    echo $map->jsonEncode(), "\n";
    $map['a"b'] = 5;
    var_dump($map->jsonEncode() === json_encode((array)$map));
    $ordered = std::orderedMap<int, int>([1 => 20, 0 => 10]);
    echo $ordered->jsonEncode(), "\n";
    $bool = std::vector<bool>([true, false]);
    echo $bool->jsonEncode(), "\n";
    $f = std::vector<float>([0.0, 1.25]);
    echo $f->jsonEncode(JSON_PRESERVE_ZERO_FRACTION), "\n";
    try { $grid->jsonEncode(0, 1); } catch (TypeError $e) { echo json_last_error(), "\n"; }
    $bad = std::vector<string>(["\xff", 'ok']);
    try { $bad->jsonEncode(JSON_THROW_ON_ERROR); } catch (JsonException $e) { echo $e->getCode(), "\n"; }
    echo json_last_error(), "\n";
    echo $bad->jsonEncode(JSON_PARTIAL_OUTPUT_ON_ERROR), "\n", json_last_error(), "\n";
    echo $bad->jsonEncode(JSON_INVALID_UTF8_SUBSTITUTE), "\n", json_last_error(), "\n";
}
?>
--EXPECT--
[1,2]
{"0":1,"1":2}
bool(true)
["a/b",42,"a\nb"]
[[1,2],[3,4]]
[3,4]
bool(true)
{"a":false,"c":true}
[]
{}
[7]
bool(true)
[10,20]
[true,false]
[0.0,1.25]
1
5
1
[null,"ok"]
5
["\ufffd","ok"]
0
