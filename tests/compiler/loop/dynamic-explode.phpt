--TEST--
Array separators for explode preserve binary data, limits and separator errors
--FILE--
<?php
function main(): void {
    $separators = [':', '::', "\0", '', []];
    $source = "a::b\0c:";
    for ($i = 0; $i < 5; $i++) {
        try {
            $parts = explode($separators[$i], $source);
            echo json_encode($parts), "\n";
        } catch (ValueError $e) {
            echo "empty separator\n";
        } catch (TypeError $e) {
            echo "invalid separator\n";
        }
    }
    for ($limit = -1; $limit <= 2; $limit++) {
        $parts = explode($separators[0], $source, $limit);
        $empty = explode($separators[1], '', $limit);
        echo json_encode([$parts, $empty]), "\n";
    }
}
?>
--EXPECT--
["a","","b\u0000c",""]
["a","b\u0000c:"]
["a::b","c:"]
empty separator
invalid separator
[["a","","b\u0000c"],[]]
[["a::b\u0000c:"],[""]]
[["a::b\u0000c:"],[""]]
[["a",":b\u0000c:"],[""]]
