--TEST--
ReflectionClass across branches keeps the selected type, constructor and property offset
--FILE--
<?php
class FirstModel {
    public int $value = 1;
    public int $other = 7;
}
class SecondModel {
    public int $other = 11;
    public int $value = 0;
    public function __construct() { $this->value = 3; }
}
class FailingModel {
    public function __construct() { throw new RuntimeException('failed'); }
}
class PrivateModel {
    private function __construct() {}
}

function main(): void {
    $sum = 0;
    for ($i = 0; $i < 6; ++$i) {
        $rc = $i % 2 === 0 ? new ReflectionClass(FirstModel::class) : new ReflectionClass(SecondModel::class);
        $instance = $rc->newInstance();
        $sum += $instance->value;
        echo $rc->getName(), '/', $instance->value, "\n";
    }
    var_dump($sum);
    for ($j = 0; $j < 2; ++$j) {
        $bad = $j ? new ReflectionClass(FailingModel::class) : new ReflectionClass(PrivateModel::class);
        try {
            $bad->newInstance();
        } catch (ReflectionException $e) {
            echo "private\n";
        } catch (RuntimeException $e) {
            echo $e->getMessage(), "\n";
        }
    }
}
?>
--EXPECT--
FirstModel/1
SecondModel/3
FirstModel/1
SecondModel/3
FirstModel/1
SecondModel/3
int(12)
private
failed
