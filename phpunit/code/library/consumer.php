<?php
namespace LibraryLifecycle {
    class Worker implements Handler
    {
        public function act(): void { echo "hook\n"; }
    }

    class ConsumerDerived extends ConsumerBase
    {
        protected function hook(): void { $this->count += 1; }
    }
}

namespace {
    function exerciseLibrary(): void
    {
        $a = new \LibraryLifecycle\Derived();
        $a->run();
        $b = new \LibraryLifecycle\NonEmptyDerived();
        $b->run();
        echo 'overrides=', $a->getCount(), ',', $b->getCount(), "\n";
        $c = new \LibraryLifecycle\ConsumerDerived();
        $c->run();
        echo 'consumer-override=', $c->getCount(), "\n";
        $handler = new \LibraryLifecycle\Worker();
        \LibraryLifecycle\left($handler);
        \LibraryLifecycle\right($handler);
        \LibraryLifecycle\share();
        echo 'global=', $GLOBALS['libraryShared'], "\n";
        echo 'static=', \LibraryLifecycle\nextCount(), "\n";
    }

    function main(): void
    {
        exerciseLibrary();
    }
}
