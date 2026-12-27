--TEST--
Strict null tests on missing keys must keep diagnostics
--FILE--
<?php
declare(strict_types=1);

function missingChoices(array $rows): void
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += $row['off'] === null ? $row['price'] : $row['other'];
        $sum += $row['off'] !== null ? $row['other'] : 1;
        $sum += $row[3] ?: 2;
        echo $sum, "\n";
    }
}

function main(): void
{
    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
        echo $message, "\n";
        return true;
    });
    missingChoices([['price' => 5, 'other' => 100], ['off' => null, 'price' => 7, 'other' => 100]]);
    restore_error_handler();
}
?>
--EXPECT--
Undefined array key "off"
Undefined array key "off"
Undefined array key 3
8
Undefined array key 3
18
