--TEST--
strpbrk suffix length preserves binary sets, empty sets and strlen(false) behavior
--FILE--
<?php
function literalSet(string $text): int {
    try {
        return strlen(strpbrk($text, "a..z"));
    } catch (TypeError $e) {
        return -1;
    }
}
function runtimeSet(string $text, string $set): int {
    try {
        return strlen(strpbrk($text, $set));
    } catch (TypeError $e) {
        return -1;
    }
}
function main(): void {
    $binary = "X\0\xffYZ";
    echo strlen(strpbrk($binary, "\0")), '/', strlen(strpbrk($binary, "\xff")), "\n";
    echo strlen(strpbrk($binary . '123', "21")), "\n";
    echo literalSet('b.z'), '/', literalSet('za'), "\n";
    var_dump(literalSet('bc') === runtimeSet('bc', 'a..z'));
    try {
        echo strlen(strpbrk($binary, ''));
    } catch (ValueError $e) {
        echo "empty set\n";
    }
}
?>
--EXPECT--
4/3
3
2/2
bool(true)
empty set
