<?php
// Keep the caller valid as the provider changes its element type.
function consume($box): void {
    var_dump(\Incremental\answer($box));
}

function main(): void {
    $vec = \std::vector<int>([7]);
    consume($vec);
}
