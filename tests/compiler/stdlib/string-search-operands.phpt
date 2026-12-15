--TEST--
String searches on mixed locals, fields and properties preserve offsets, keys and errors
--FILE--
<?php
declare(strict_types=1);

function searchText(mixed $s, string $needle, int $offset): void {
    $out = [];
    $out[] = strpos($s, $needle, $offset);
    $out[] = strrpos($s, $needle, $offset);
    $out[] = stripos($s, $needle, $offset);
    $out[] = strstr($s, $needle);
    $out[] = strstr($s, $needle, true);
    echo json_encode($out), "\n";
}

function countText(mixed $s, string $needle, string $replacement): void {
    echo substr_count($s, $needle), " ", json_encode(str_replace($needle, $replacement, $s)), "\n";
}

function countBoundaries(): void {
    $errors = 0;
    foreach ([0, 1, 15, 16, 17, 31, 32, 33, 63, 64, 65, 255, 256, 257, 4097] as $length) {
        $s = str_repeat("\xff", $length);
        if (substr_count($s, "\xff") !== $length || substr_count($s, "\0") !== 0) { ++$errors; }
        $pairs = $s . "\0" . $s . "\0";
        if (str_replace("\xff", "a\0b", $s) !== str_repeat("a\0b", $length)
            || str_replace("\0", "xxx", $s) !== $s
            || str_replace("\0", "XY", $pairs) !== $s . "XY" . $s . "XY") {
            ++$errors;
        }
        if (substr_count($pairs, "\0") !== 2 || substr_count($pairs, "\xff\xff") !== 2 * intdiv($length, 2)) {
            ++$errors;
        }
    }
    echo "boundary errors ", $errors, "\n";
}

class SearchReader {
    public function __get(string $name): string {
        echo "get ";
        return "a\0Bb";
    }
}

function searchFields(mixed $obj, mixed $row): void {
    echo strpos($obj->name, "\0"), " ", strrpos($row['name'], "b"), " ", substr_count($row['name'], "bb"), "\n";
}

function checkErrors(mixed $s, int $offset): void {
    try { var_dump(strpos($s, 'a', $offset)); } catch (Throwable $e) { echo get_class($e), " "; }
    try { var_dump(strrpos($s, 'a', $offset)); } catch (Throwable $e) { echo get_class($e), " "; }
    try { var_dump(stripos($s, 'a', $offset)); } catch (Throwable $e) { echo get_class($e), " "; }
    try { var_dump(substr_count($s, '')); } catch (Throwable $e) { echo get_class($e), "\n"; }
}

function replaceAny(mixed $s, string $needle): void {
    echo json_encode(str_replace($needle, 'y', $s)), "\n";
    try { var_dump(strstr($s, 'a')); } catch (TypeError $e) { echo "type\n"; }
}

function main(): void {
    searchText("A\0a\0", "a\0", 0);
    searchText("abaaba", "aba", -3);
    searchText("abc", "", -1);
    searchText("abc", "xyz", 3);
    searchText("", "", 0);
    countText("aaaaa", "aa", "-");
    countText("a\0b\0", "\0", "xy");
    countText("a", "aa", "");
    countText("abcabcab", "abc", "0");
    countText("000", "0", "00");
    countBoundaries();
    searchFields(new SearchReader(), ['name' => 'abbbb']);
    checkErrors("ab", PHP_INT_MIN);
    checkErrors("ab", PHP_INT_MAX);
    checkErrors([], 0);
    replaceAny(['k'=>'xx', 4=>'ax'], 'x');
}
?>
--EXPECT--
[2,2,0,"a\u0000","A\u0000"]
[3,3,3,"abaaba",""]
[2,2,2,"abc",""]
[false,false,false,false,false]
[0,0,0,"",""]
2 "--a"
2 "axybxy"
0 "a"
2 "00ab"
3 "000000"
boundary errors 0
get 1 4 2
ValueError ValueError ValueError ValueError
ValueError ValueError ValueError ValueError
TypeError TypeError TypeError TypeError
{"k":"yy","4":"ay"}
type
