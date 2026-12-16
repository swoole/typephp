<?php
function main(): void {
    $vec = \std::vector<int>();
    $vec[] = 7;
    var_dump(\Incremental\answer($vec));
}
