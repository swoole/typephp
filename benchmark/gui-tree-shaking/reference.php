<?php

// Run the same application with Zend PHP, outside the compiler's sources.
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Gui\\')) {
        require __DIR__ . '/framework/' . substr($class, 4) . '.php';
    }
});
require __DIR__ . '/app/Counter.php';
require __DIR__ . '/app/main.php';
main($argc, $argv);
