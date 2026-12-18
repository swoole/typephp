--TEST--
Std constructors release partially initialized containers, reject mismatched Boxes and check actual list keys
--FILE--
<?php
class CountedEntry
{
    public static int $live = 0;
    public function __construct() { self::$live++; }
    public function __destruct() { self::$live--; }
}

function fail_late(): void
{
    $data = [new CountedEntry(), new CountedEntry(), null];
    try {
        std::vector<CountedEntry>($data);
    } catch (TypeError $e) {}
    try {
        std::array<CountedEntry, 3>($data);
    } catch (TypeError $e) {}
    try {
        std::map<int, CountedEntry>($data);
    } catch (TypeError $e) {}
    try {
        std::orderedMap<int, CountedEntry>($data);
    } catch (TypeError $e) {}
}

function as_map($box): void
{
    try {
        std::map<int, int>($box);
        echo "accepted\n";
    } catch (TypeError $e) { echo "rejected\n"; }
}

function send(array $boxes): void
{
    $values = std::vector<int>($boxes['items']);
    $boxes['items'] = null;
    $values[] = 7;
    var_dump($values[0], $values[1]);
}

function main(): void
{
    for ($i = 0; $i < 100; ++$i) {
        fail_late();
    }
    var_dump(CountedEntry::$live);
    $map = std::map<int, int>();
    $ordered = std::orderedMap<int, int>();
    $other = std::map<int, string>();
    as_map($map);
    as_map($ordered);
    as_map($other);
    $numbers = std::vector<int>([1]);
    send(['items' => $numbers]);
    var_dump(count($numbers));
    $list = std::list<int>([10, 20]);
    $vector = std::vector<int>($list);
    $list[7] = 30;
    var_dump(count($vector));
    try {
        std::vector<int>($list);
    } catch (ValueError $e) { echo "sparse\n"; }
    $dict = std::dict<string, int>(['key' => 40]);
    $counts = std::map<string, int>($dict);
    var_dump($counts['key']);
    $dynamic = std::any(['x' => 'y']);
    $assoc = std::orderedMap<string, string>($dynamic);
    var_dump($assoc['x']);
}
?>
--EXPECT--
int(0)
accepted
rejected
rejected
int(1)
int(7)
int(1)
int(2)
sparse
int(40)
string(1) "y"
