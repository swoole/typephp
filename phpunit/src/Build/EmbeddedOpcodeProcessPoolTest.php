<?php

namespace TypePhp\Tests\Build;

use PHPUnit\Framework\TestCase;
use TypePhp\Build\EmbeddedOpcodeProcessPool;

/** @internal @coversNothing */
final class EmbeddedOpcodeProcessPoolTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/typephp-opcode-pool-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->directory);
    }

    private function driver(string $body): array
    {
        $path = $this->directory . '/coordinator.php';
        file_put_contents($path, '<?php $directory = $argv[array_search("--results", $argv) + 1]; ' . $body);
        return [PHP_BINARY, '-n', $path];
    }

    public function testSuccessfulExitWithoutAllResultsFailsAndPreservesLogs(): void
    {
        $command = $this->driver('echo "coordinator incomplete";');
        try {
            (new EmbeddedOpcodeProcessPool($this->directory))->run($command, getenv(), ['missing.php'], 1,
                static function (): void { self::fail('No completion should be published'); });
            self::fail('An incomplete batch must fail even when the coordinator exits zero');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('0/1 completed', $error->getMessage());
            self::assertStringContainsString('coordinator incomplete', $error->getMessage());
        }
        self::assertCount(1, glob($this->directory . '/cache/opcache/jobs-*/coordinator.log'));
    }

    public function testMalformedResultFailsBeforePublication(): void
    {
        $command = $this->driver('file_put_contents($directory . "/0.pending", "256\\n"); '
            . 'rename($directory . "/0.pending", $directory . "/0.status");');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid OPcache worker result');
        (new EmbeddedOpcodeProcessPool($this->directory))->run($command, getenv(), ['invalid.php'], 1,
            static function (): void { self::fail('Malformed results must not reach publication'); });
    }

    public function testManifestPreservesPathsAndJobCountIsBoundedByPendingFiles(): void
    {
        $command = $this->driver(<<<'SOURCE'
$manifest = file_get_contents($argv[array_search('--manifest', $argv) + 1]);
$count = unpack('V', substr($manifest, 8, 4))[1];
$offset = 12;
for ($index = 0; $index < $count; ++$index) {
    $length = unpack('V', substr($manifest, $offset, 4))[1];
    $offset += 4;
    $file = substr($manifest, $offset, $length);
    $offset += $length;
    file_put_contents($directory . '/' . $index . '.out', $file);
    file_put_contents($directory . '/' . $index . '.err', $argv[array_search('--job', $argv) + 1]);
    file_put_contents($directory . '/' . $index . '.pending', "0\n");
    rename($directory . '/' . $index . '.pending', $directory . '/' . $index . '.status');
}
SOURCE);
        $files = ["space ' 雪.php", "newline\nname.php"];
        $seen = [];
        (new EmbeddedOpcodeProcessPool($this->directory))->run($command, getenv(), $files, 99,
            static function (string $file, int $status, string $stdout, string $stderr) use (&$seen): void {
                self::assertSame(0, $status);
                self::assertSame($file, $stdout);
                self::assertSame('2', $stderr);
                $seen[] = $file;
            });
        self::assertSame($files, $seen);
        self::assertSame([], glob($this->directory . '/cache/opcache/jobs-*'));
    }
}
