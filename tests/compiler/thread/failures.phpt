--TEST--
Unserialization and entry failures do not run the worker body or prevent later launches
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
class BrokenThreadInput
{
    public function __wakeup(): void
    {
        ini_set('display_errors', '0');
        ini_set('log_errors', '0');
        throw new RuntimeException('input could not be restored');
    }
}

function main(): void
{
    $q = new Std\Thread\Queue();
    $bad = std::thread(function ($obj) use ($q) {
        $q->push('unexpected');
    }, new BrokenThreadInput());
    var_dump($bad->join(), $bad->getExitStatus() !== 0, $q->count());
    $fail = std::thread(static function () {
        ini_set('display_errors', '0');
        ini_set('log_errors', '0');
        throw new RuntimeException('worker failed');
    });
    var_dump($fail->join(), $fail->getExitStatus() !== 0);
    $return = std::thread(static function () {
        ini_set('display_errors', '0');
        ini_set('log_errors', '0');
        return new Std\Thread\Atomic();
    });
    var_dump($return->join(), $return->getExitStatus() !== 0);
    $ok = std::thread(fn() => 'ok');
    var_dump($ok->join(), $ok->getResult(), Std\Thread::activeCount());
}
?>
--EXPECT--
bool(true)
bool(true)
int(0)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
string(2) "ok"
int(1)
