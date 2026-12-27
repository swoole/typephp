--TEST--
Switch keeps overloaded offset results alive until the selected body exits
--FILE--
<?php
declare(strict_types=1);

final class SwitchToken
{
    public function __toString(): string
    {
        echo "cast ";
        return 'selected';
    }
    public function __destruct()
    {
        echo "drop ";
    }
}

final class SwitchSource implements ArrayAccess
{
    public function offsetGet(mixed $key): mixed
    {
        echo "read ";
        return new SwitchToken();
    }
    public function offsetExists(mixed $key): bool { return false; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function consumeSwitchRows(array $rows): void
{
    foreach ($rows as $index => $row) {
        try {
            switch ($row[0]) {
                case 'selected':
                    echo "body ";
                    if ($index === 1) {
                        throw new RuntimeException('caught');
                    }
                    break;
                default:
                    echo "unexpected ";
                    break;
            }
        } catch (RuntimeException $e) {
            echo $e->getMessage(), ' ';
        }
        echo "done\n";
    }
}

function main(): void
{
    consumeSwitchRows([new SwitchSource(), new SwitchSource(), ['selected']]);
}
?>
--EXPECT--
read cast body drop done
read cast body drop caught done
body done
