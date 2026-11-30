<?php

namespace TypePhp\Tests;

use PHPUnit\Framework\TestCase;
use TypePhp\Config\ProjectYamlLoader;

final class CompilerProjectConfigurationTest extends TestCase
{
    public function testReleaseCompilerUsesProductionSettings(): void
    {
        $root = dirname(__DIR__, 2);
        $loader = new ProjectYamlLoader(
            PHP_VERSION,
            static fn(string $message): never => throw new \RuntimeException($message),
        );
        $development = $loader->load($root . '/project.yml');
        $release = $loader->load($root . '/project-release.yml');

        $this->assertSame(['./native/embedded_opcode_compiler.cc'], $development['embedded-files'] ?? null);
        $this->assertArrayNotHasKey('optimize', $development);
        $this->assertSame(['./native/embedded_opcode_compiler.cc', './vendor'], $release['embedded-files'] ?? null);
        $this->assertSame(2, $release['optimize'] ?? null);

        unset($release['embedded-files'], $release['optimize'], $development['embedded-files']);
        $this->assertSame($development, $release);
    }
}
