--TEST--
String tokenization shares PHP's cursor and local function references respect reassignment
--FILE--
<?php
function tokens(string $input, string $sep): void {
    $next = strtok(...);
    var_dump(strtok($input, $sep), $next(',;'), strtok($sep), strtok($sep));
}
function lengths(string $data): void {
    $length = strlen(...);
    $upper = strtoupper(...);
    echo $length($data), ' ', $length('p' . $data), ' ', $upper($data), "\n";
}
function main(): void {
    tokens(',,a,b;c', ',');
    tokens("a\0b;c", "\0");
    var_dump(strtok("a\0b\0c", "\0"), strtok("\0"), strtok("\0"));
    var_dump(strtok('a,b;c', ',;'), strtok(';'), strtok(','));
    var_dump(strtok('x,,', ','), strtok(','));
    set_error_handler(static function (int $level, string $msg, string $file, int $line): bool {
        echo "warning\n";
        return true;
    });
    var_dump(strtok(','));
    restore_error_handler();
    lengths('xyz');
    $f = strlen(...);
    var_dump($f('xy'));
    $f = strtoupper(...);
    var_dump($f('xy'));
}
?>
--EXPECT--
string(1) "a"
string(1) "b"
string(1) "c"
bool(false)
string(1) "a"
string(1) "b"
string(1) "c"
bool(false)
string(1) "a"
string(1) "b"
string(1) "c"
string(1) "a"
string(1) "b"
string(1) "c"
string(1) "x"
bool(false)
warning
bool(false)
3 4 XYZ
int(2)
string(2) "XY"
