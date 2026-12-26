<?php

namespace TypePhp\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TypePhp\CompilerTest;
use TypePhp\Exception\TestError;

final class ThreadTest extends TestCase
{
    public static function invalidEntries(): array
    {
        return [
            ['std::thread($f);', 'literal closure'],
            ['std::thread(...[$f]);', 'literal closure'],
            ['std::thread(...);', 'literal closure'],
            ['std::thread(strlen(...));', 'literal closure'],
            ['std::thread("worker");', 'literal closure'],
            ['std::thread(makeWorker());', 'literal closure'],
            ['std::thread(fn() => 1, n: 1);', 'positional arguments'],
            ['std::thread(fn() => 1, ...["key" => 1]);', 'requires integer keys'],
            ['std::thread(fn() => 1, std::thread(fn() => 2));', 'serializable PHP values'],
            ['if (false) { std::thread(function () use (&$v) {}); }', 'capture $v by reference'],
            ['$q = new \Std\Thread\Queue(); std::thread(function () use (&$q) {});', 'capture $q by reference'],
            ['std::thread(function (&$x) {});', 'by reference'],
            ['std::thread(fn(&...$xs) => 1);', 'by reference'],
            ['std::thread(function &() {});', 'return by reference'],
            ['std::thread(fn() => 1, std::ref($v));', 'by reference'],
            ['std::thread(static fn() => $this->n);', 'cannot capture $this'],
            ['std::thread(static function () { $f = fn() => $this->n; });', 'cannot capture $this'],
            ['std::thread(fn() => $this);', 'instance method'],
            ['std::thread(function () { yield 1; });', 'cannot use yield'],
            ['std::thread(fn() => 1, fn() => 2);', 'serializable PHP values'],
            ['std::thread(fn() => 1);', 'bin mode', 'ext'],
            ['new \Std\Thread\Queue();', 'bin mode', 'lib'],
        ];
    }

    #[DataProvider('invalidEntries')]
    public function testRejectsInvalidEntry(string $body, string $message, string $mode = 'bin'): void
    {
        $this->expectException(TestError::class);
        $this->expectExceptionMessage($message);
        $this->generate('function main(): void { ' . $body . ' }', $mode);
    }

    public function testRegistrationAndIsolation(): void
    {
        [$code, $module] = $this->generate(<<<'PHP'
class Counter {
    private int $n = 0;
    public function run(): void {
        std::thread(fn() => ++$this->n)->join();
        std::thread(static fn(int $i) => $i, $this->n)->join();
        std::thread(function () {})->join();
    }
}
function main(): void { (new Counter())->run(); }
PHP);
        self::assertSame(1, substr_count($code, 'capture $this'));
        self::assertStringNotContainsString('php::newCompiledClosure(', $code);
        self::assertStringNotContainsString('runMain(', $module);
        self::assertStringContainsString('ZEND_MOD_REQUIRED("swoole")', $module);
        self::assertSame(3, preg_match_all('/ZEND_FUNCTION\((typephp_thread_[a-f0-9]+)\) \{/', $code, $symbols));
        foreach ($symbols[1] as $symbol) {
            self::assertStringContainsString('ZEND_RAW_FENTRY("' . $symbol . '", ZEND_FN(' . $symbol . ')', $module);
        }
    }

    public function testAliasOnlyRequiresSwoole(): void
    {
        [, $module] = $this->generate('use Std\Thread\Queue; function main(): void { $q = new Queue(); }');
        self::assertStringContainsString('typephp_thread::startup()', $module);
        self::assertStringContainsString('ZEND_MOD_REQUIRED("swoole")', $module);
    }

    public function testOrdinaryClosuresStayIndependent(): void
    {
        [, $module] = $this->generate('function main(): void { $n = 1; $f = fn() => $n; echo $f(); }');
        self::assertStringNotContainsString('typephp_thread::startup()', $module);
        self::assertStringNotContainsString('ZEND_MOD_REQUIRED("swoole")', $module);
    }

    private function generate(string $body, string $mode = 'bin'): array
    {
        global $translator;
        $directory = sys_get_temp_dir() . '/typephp_thread_' . bin2hex(random_bytes(8));
        mkdir($directory);
        try {
            $file = $directory . '/main.php';
            file_put_contents($file, "<?php\n" . $body);
            $translator = CompilerTest::create($directory);
            $translator->setBuildMode($mode);
            $translator->addFiles([$file]);
            $translator->prepareFile($file);
            $cpp = $translator->convertFile($file);
            return [file_get_contents($cpp), file_get_contents($translator->genExtension())];
        } finally {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($iterator as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($directory);
        }
    }
}
