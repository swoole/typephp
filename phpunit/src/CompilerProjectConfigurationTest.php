<?php

namespace TypePhp\Tests;

use PhpParser\ParserFactory;
use PhpParser\PhpVersion;
use PHPUnit\Framework\TestCase;
use TypePhp\Build\AstCache;
use TypePhp\Config\ProjectYamlLoader;

final class CompilerProjectConfigurationTest extends TestCase
{
    public function testCompilerUsesBundledParser(): void
    {
        $root = dirname(__DIR__, 2);
        $composer = json_decode(file_get_contents($root . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        [$tag] = explode(' ', trim(file_get_contents($root . '/parser/UPSTREAM_VERSION')));
        self::assertSame('v' . AstCache::PARSER_VERSION, $tag);
        self::assertSame(AstCache::PARSER_VERSION, $composer['replace']['nikic/php-parser']);
        $factory = new ParserFactory();
        foreach (['8.4', '8.5'] as $version) {
            $parser = $factory->createForVersion(PhpVersion::fromString($version));
            self::assertSame(
                realpath($root . '/parser/upstream/lib/PhpParser/Parser/Php8.php'),
                (new \ReflectionClass($parser))->getFileName(),
            );
            self::assertCount(1, $parser->parse('<?php echo 42;'));
        }
    }

    public function testParserUpstreamMetadataDoesNotCollideWithDirectory(): void
    {
        $parserDir = dirname(__DIR__, 2) . '/parser';
        self::assertFileExists($parserDir . '/UPSTREAM_VERSION');
        self::assertFileDoesNotExist($parserDir . '/UPSTREAM');
        self::assertDirectoryExists($parserDir . '/upstream');
        $names = array_map('strtolower', array_diff(scandir($parserDir), ['.', '..']));
        self::assertSame(
            count($names),
            count(array_unique($names)),
            'parser/ must not contain case-insensitive name collisions (issue #216)',
        );
    }

    public function testReleaseCompilerUsesProductionSettings(): void
    {
        $root = dirname(__DIR__, 2);
        $loader = new ProjectYamlLoader(
            PHP_VERSION,
            static fn(string $message): never => throw new \RuntimeException($message),
        );
        $development = $loader->load($root . '/project.yml');
        $release = $loader->load($root . '/project-release.yml');

        $embedded = [
            './native/embedded_opcode_compiler.cc',
            './native/async_runtime.inc',
            './native/thread_runtime.inc',
            './native/async',
        ];
        $this->assertSame($embedded, $development['embedded-files'] ?? null);
        $this->assertArrayNotHasKey('optimize', $development);
        $this->assertSame([...$embedded, './vendor', './parser/upstream/lib', './parser/src'], $release['embedded-files'] ?? null);
        $this->assertSame(2, $release['optimize'] ?? null);

        unset($release['embedded-files'], $release['optimize'], $development['embedded-files']);
        $this->assertSame($development, $release);
    }
}
