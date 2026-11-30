<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace TypePhp\Tests\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TypePhp\CompilerTest;
use TypePhp\Exception\TestError;
use TypePhp\Generator\ResourceFileGenerator;

/**
 * @internal
 * @coversNothing
 */
final class ResourcePathsTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/typephp-resource-paths-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/project directory/assets', 0777, true);
        mkdir($this->directory . '/shared assets', 0777, true);
        file_put_contents($this->directory . '/project directory/main.php', '<?php function main(): void {}');
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    private function load(array $config): array
    {
        $project = $this->directory . '/project directory/project.yml';
        file_put_contents($project, json_encode(['sources' => ['main.php']] + $config, JSON_THROW_ON_ERROR));
        $compiler = CompilerTest::create($this->directory);
        $files = (new \ReflectionMethod($compiler, 'parseProjectYaml'))->invoke($compiler, $project);
        self::assertSame([realpath(dirname($project) . '/main.php')], $files);
        return (new \ReflectionProperty($compiler, 'resourceConfig'))->getValue($compiler);
    }

    public function testAbsoluteIconOutsideProjectIsAccepted(): void
    {
        $icon = $this->directory . '/shared assets/application.ico';
        file_put_contents($icon, 'configuration fixture; no icon decoding is performed');
        $config = $this->load(['resource' => ['icon' => $icon]]);

        self::assertSame($icon, $config['icon']);
        self::assertSame($icon, (new ResourceFileGenerator($config, $config['_projectDir']))->getIconPath());
    }

    public function testAbsoluteManifestOutsideProjectIsAccepted(): void
    {
        $manifest = $this->directory . '/shared assets/application.manifest';
        file_put_contents($manifest, '<assembly/>');
        $config = $this->load(['manifest' => $manifest]);

        self::assertSame($manifest, $config['manifest']);
        self::assertSame($manifest, (new ResourceFileGenerator($config, $config['_projectDir']))->getManifestPath());
    }

    public function testRelativeResourcesStillResolveAgainstProject(): void
    {
        $project = $this->directory . '/project directory';
        file_put_contents($project . '/assets/application.ico', 'configuration fixture');
        file_put_contents($project . '/assets/application.manifest', '<assembly/>');
        $config = $this->load(['resource' => ['icon' => 'assets/application.ico'], 'manifest' => 'assets/application.manifest']);
        $generator = new ResourceFileGenerator($config, $project);

        self::assertSame($project . DIRECTORY_SEPARATOR . 'assets/application.ico', $generator->getIconPath());
        self::assertSame($project . DIRECTORY_SEPARATOR . 'assets/application.manifest', $generator->getManifestPath());
    }

    #[DataProvider('resourceKinds')]
    public function testMissingAbsoluteResourceIsRejected(string $kind): void
    {
        $path = $this->directory . '/shared assets/missing.' . $kind;
        $this->expectException(TestError::class);
        $this->expectExceptionMessage($kind === 'icon' ? 'Icon file not exists' : 'Manifest file not exists');
        $this->load($kind === 'icon' ? ['resource' => ['icon' => $path]] : ['manifest' => $path]);
    }

    public static function resourceKinds(): array
    {
        return [['icon'], ['manifest']];
    }

    #[DataProvider('generatorPaths')]
    public function testGeneratorPreservesAbsolutePaths(string $path, bool $absolute): void
    {
        $generator = new ResourceFileGenerator(['icon' => $path, 'manifest' => $path], $this->directory);
        $expected = $absolute ? $path : $this->directory . DIRECTORY_SEPARATOR . $path;
        self::assertSame($expected, $generator->getIconPath());
        self::assertSame($expected, $generator->getManifestPath());
    }

    public static function generatorPaths(): array
    {
        return [
            'unix' => ['/shared assets/application.ico', true],
            'drive backslash' => ['C:\shared assets\application.ico', true],
            'drive slash' => ['C:/shared assets/application.ico', true],
            'UNC backslash' => ['\\\server\share\application.ico', true],
            'UNC slash' => ['//server/share/application.ico', true],
            'relative' => ['assets/application.ico', false],
            'drive relative' => ['C:application.ico', false],
        ];
    }
}
