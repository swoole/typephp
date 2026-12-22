--TEST--
Flipping numeric strings, holes and references preserves key order and lets Zend report invalid entries once
--FILE--
<?php
function main(): void {
    $shared = std::any();
    $shared = "2";
    $values = ['first' => &$shared, -1 => '02', 9 => 'remove', 'last' => 2, 7 => '-3'];
    unset($values[9]);
    $flipped = array_flip($values);
    $shared = 'changed';
    var_dump($flipped);
    $invalid = ['ok' => 5, 'invalid' => false, 'also' => [], 8 => 5];
    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
        echo "warning\n";
        return true;
    });
    var_dump(array_flip($invalid));
    restore_error_handler();

    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
        throw new RuntimeException("caught");
    });
    try {
        array_flip($invalid);
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
    }
    restore_error_handler();
}
?>
--EXPECT--
array(3) {
  [2]=>
  string(4) "last"
  ["02"]=>
  int(-1)
  [-3]=>
  int(7)
}
warning
warning
array(1) {
  [5]=>
  int(8)
}
caught
