--TEST--
Fixed builtin arguments preserve order, result ownership and Zend fallback semantics
--FILE--
<?php
declare(strict_types=1);

function dispatchPart(string $part): string {
    echo $part, "\n";
    return $part;
}

function dispatchBoundary(string $format): void {
    echo pack($format, 65, 66, 67, 68, 69, 70, 71, 72, 73, 74, 75), "\n";
    echo pack($format, 65, 66, 67, 68, 69, 70, 71, 72, 73, 74, 75, 76), "\n";
}

function main(): void {
    dispatchBoundary('C*');
    echo substr_replace(dispatchPart('abc'), dispatchPart('X'), 1, 1), "\n";
    $text = 'abc';
    $alias = &$text;
    $result = str_split(strrev($alias), 1);
    $text = 'changed';
    echo implode(':', $result), "\n";
    echo strrev(string: $result[0] . $result[1]), "\n";
    echo strrev(...['abc']), "\n";
    $count = 0;
    echo str_replace('a', 'z', 'aba', $count), ' ', $count, "\n";
    $args = ['strrev', 'strtoupper'];
    foreach ($args as $fn) {
        echo $fn('abc'), "\n";
    }
    echo strlen(php_sapi_name()) > 0 ? "sapi\n" : "empty\n";
}
?>
--EXPECT--
ABCDEFGHIJK
ABCDEFGHIJKL
abc
X
aXc
c:b:a
bc
cba
zbz 2
cba
ABC
sapi
