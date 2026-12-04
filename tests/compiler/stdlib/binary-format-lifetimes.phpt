--TEST--
Constant pack fallback releases temporary Stringable arguments before the next concat operand
--FILE--
<?php
class PackTrace
{
    public function __toString(): string { echo "cast\n"; return 'x'; }
    public function __destruct() { echo "destroy\n"; }
}
function packSuffix(): string { echo "suffix\n"; return 'y'; }
function main(): void { echo pack('a*', new PackTrace()) . packSuffix(), "\n"; }
?>
--EXPECT--
cast
destroy
suffix
xy
