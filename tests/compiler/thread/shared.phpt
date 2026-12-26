--TEST--
Swoole thread aliases share resources across concurrent worker requests
--SKIPIF--
<?php require __DIR__ . '/skipif.inc'; ?>
--FILE--
<?php
use Std\Thread\Atomic;
use Std\Thread\ArrayList;
use Std\Thread\Barrier;
use Std\Thread\Lock;
use Std\Thread\Map;
use Std\Thread\Queue;

function main(): void
{
    $atomic = new Atomic();
    $long = new Atomic\Long();
    $list = new ArrayList();
    $map = new Map(['hits' => 0, 'sum' => 0]);
    $mutex = new Lock();
    $gate = new Barrier(2);
    $q = new Queue();
    $threads = [];
    for ($i = 1; $i <= 2; $i++) {
        $threads[] = std::thread(static function ($gate, $long, $map, $id) use ($mutex, $atomic, $list, $q) {
            static $calls = 0;
            $gate->wait();
            $atomic->add();
            $long->add($id);
            $map->incr('hits');
            if ($mutex->lock()) {
                try {
                    $map['sum'] = $map['sum'] + $id;
                    $list[] = $id;
                } finally {
                    $mutex->unlock();
                }
            }
            $q->push(++$calls, Queue::NOTIFY_ONE);
        }, $gate, $long, $map, $i);
    }
    foreach ($threads as $thread) {
        var_dump($thread->join(), $thread->getExitStatus());
    }
    var_dump($atomic->get(), $long->get(), $map['hits'], $map['sum'], $list->count(), $q->pop(1.0), $q->pop(1.0));
}
?>
--EXPECT--
bool(true)
int(0)
bool(true)
int(0)
int(2)
int(3)
int(2)
int(3)
int(2)
int(1)
int(1)
