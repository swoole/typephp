--TEST--
Literal binding elimination keeps compact and its imported alias able to read local arrays
--FILE--
<?php
namespace LiteralAlias {
use function compact as pack;
function capture(): array {
    $values = ['north' => [1, 2]];
    return pack('values');
}
}
namespace {
function captureLiteral(): array {
    $values = ['north' => [1, 2]];
    return compact('values');
}
function main(): void {
    echo json_encode(captureLiteral()), "\n";
    echo json_encode(\LiteralAlias\capture()), "\n";
}
}
?>
--EXPECT--
{"values":{"north":[1,2]}}
{"values":{"north":[1,2]}}
