--TEST--
Strict column lookup checks later getters after a match and skips missing entries
--FILE--
<?php
class SearchRow {
    public array $rows = [];
    public int $id = 7;
}
class SearchGetter {
    public int $calls = 0;
    public function __isset(string $key): bool {
        return true;
    }
    public function __get(string $key): int {
        $this->calls++;
        return 9;
    }
}
function main(): void {
    $o = new SearchRow();
    $a = new SearchRow();
    $b = new SearchGetter();
    $o->rows = [12 => $a, 'empty' => [], ['id' => 9], ['id' => '7']];
    for ($i = 0; $i < 3; ++$i) {
        $first = array_search(7, array_column($o->rows, 'id'), true);
        $second = array_search(9, array_column($o->rows, 'id'), true);
        $found = in_array(8, array_column($o->rows, 'id'), true);
        echo json_encode([$first, $second, $found, $b->calls]), "\n";
        $o->rows[] = $b;
        $a->id = 8;
    }
}
?>
--EXPECT--
[0,1,false,0]
[false,1,true,3]
[false,1,true,9]
