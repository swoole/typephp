--TEST--
Length of substr_replace respects byte bounds, omitted length and effectful arguments
--FILE--
<?php
function checkLength(string $source, string $replacement, int $offset, int $length): void
{
    $full = substr_replace($source, $replacement, $offset, $length);
    $tail = substr_replace($source, $replacement, $offset);
    if (strlen($full) !== strlen(substr_replace($source, $replacement, $offset, $length))
        || strlen($tail) !== strlen(substr_replace($source, $replacement, $offset))) {
        echo "mismatch ", $offset, ' ', $length, "\n";
    }
}

function changeSource(string &$source): string
{
    $source = 'changed';
    return 'xx';
}

function main(): void
{
    foreach ([PHP_INT_MIN, -10, -2, 0, 2, 10, PHP_INT_MAX] as $offset) {
        foreach ([PHP_INT_MIN, -8, -1, 0, 1, 6, PHP_INT_MAX] as $length) {
            checkLength("a\0bcd", "x\0", $offset, $length);
        }
    }
    $source = 'abc';
    $number = -123;
    var_dump(strlen(substr_replace($source, 'X' . $number, 1, 1)));
    var_dump(strlen(substr_replace($source, changeSource($source), 0, 1)), $source);
}
?>
--EXPECT--
int(7)
int(4)
string(7) "changed"
