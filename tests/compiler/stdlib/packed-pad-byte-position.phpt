--TEST--
Integer list padding and byte position searches retain binary data, strict false and offset errors
--FILE--
<?php
function positions(string $data, int $start): void
{
    for ($i = 0; $i < 1; ++$i) {
        try {
            var_dump(strpos($data, "\0", $start));
        } catch (ValueError $e) {
            echo "invalid\n";
        }
    }
}
function main(): void
{
    positions("\0a\0", 0);
    positions("\0a\0", -1);
    positions("\0a\0", -3);
    positions("\0a\0", 3);
    positions("\0a\0", 4);
    positions("\0a\0", -4);
    positions('', 0);
    for ($i = 0; $i < 2; ++$i) {
        $a = array_pad([$i & 3, 2], 4, 7);
        $b = array_pad(['n' => $i, 2], 4, 7);
        $c = array_pad([$i, 2], -4, 7);
        $d = array_pad([$i, 2], 1, 7);
        echo json_encode([$a, $b, $c, $d]), "\n";
    }
}
?>
--EXPECT--
int(0)
int(2)
int(0)
bool(false)
invalid
invalid
bool(false)
[[0,2,7,7],{"n":0,"0":2,"1":7,"2":7},[7,7,0,2],[0,2]]
[[1,2,7,7],{"n":1,"0":2,"1":7,"2":7},[7,7,1,2],[1,2]]
