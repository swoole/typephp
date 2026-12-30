--TEST--
Property searches preserve comparison mode, coalesced defaults and changes to static arrays
--FILE--
<?php
class SearchRows {
    public array $data = [];
    public static array $registry = [1, '0'];
}

function main(): void {
    $rows = new SearchRows();
    $rows->data = ['n' => '1', 'f' => false, 7 => 1, 'z' => 0];
    for ($i = 0; $i < 3; $i++) {
        $key = array_search($i & 1, $rows->data ?? [], true);
        $loose = array_keys($rows->data ?? [], $i & 1);
        $strict = array_keys($rows->data ?? [], $i & 1, true);
        $found = in_array($i & 1, SearchRows::$registry ?? [], true);
        echo json_encode([$key, $loose, $strict, $found]), "\n";
        if ($i === 1) {
            unset($rows->data);
            SearchRows::$registry = [0];
        }
    }
}
?>
--EXPECT--
["z",["f","z"],["z"],false]
[7,["n",7],[7],true]
[false,[],[],true]
