--TEST--
Property array searches, flip and filter preserve keys, loose comparison and references
--FILE--
<?php
class LookupData {
    public array $values = [1, '2', 2, 'last' => 4];
    public static array $items = ['first' => 1, 4 => '2', 'last' => 2];
}

function main(): void {
    $o = new LookupData();
    unset($o->values[0]);
    $keys = ['2', '02', '4'];
    for ($i = 0; $i < 3; $i++) {
        $key = array_search($i, $o->values ?? [], false);
        $pos = array_search($i, array_values($o->values ?? []), true);
        $text = array_search($keys[$i], $o->values ?? [], true);
        $found = in_array($i, $o->values, false);
        $static = array_search($i, LookupData::$items ?? [], true);
        $all = array_keys(LookupData::$items ?? [], $i);
        $exists = in_array($keys[$i], LookupData::$items ?? [], true);
        $size = strlen((string)(array_key_first($o->values ?? []) ?? 'none'));
        echo json_encode([$key, $pos, $text, $found, $static, $all, $exists, $size]), "\n";
        LookupData::$items['5'] = $i;
        if ($i === 1) {
            $flip = array_flip($o->values ?? []);
            echo json_encode($flip), "\n";
            $o->values = [];
        }
    }
    $o->values = [0, 1, false, '0', new stdClass(), 'ok'];
    $alias =& $o->values[1];
    for ($i = 0; $i < 2; $i++) {
        $r = array_filter($o->values ?? []);
        $r[1] = 10 + $i;
        echo json_encode([$r, $alias]), "\n";
        unset($o->values[4]);
    }
}
?>
--EXPECT--
[false,false,1,false,false,[],true,1]
[false,false,false,false,"first",["first"],false,1]
{"2":2,"4":"last"}
[false,false,false,false,"last",[4,"last"],false,4]
[{"1":10,"4":{},"5":"ok"},10]
[{"1":11,"5":"ok"},11]
