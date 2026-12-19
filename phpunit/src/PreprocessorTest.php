<?php

namespace TypePhp\Tests;

use PHPUnit\Framework\TestCase;
use TypePhp\CompilerTest;
use TypePhp\Entity\ArgInfo;
use TypePhp\Exception\SyntaxError;
use TypePhp\Exception\TestError;
use PhpParser\Node;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Modifiers;
use PhpParser\ParserFactory;

class PreprocessorTest extends TestCase
{
    private string $testDir;
    private CompilerTest $compiler;
    private \ReflectionClass $ref;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDir = sys_get_temp_dir() . '/preprocessor_test_' . uniqid();
        mkdir($this->testDir, 0777, true);
        $this->compiler = CompilerTest::create($this->testDir);
        $this->ref = new \ReflectionClass($this->compiler);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if (is_dir($this->testDir)) {
            $this->removeDirectory($this->testDir);
        }
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . DIRECTORY_SEPARATOR . $file;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function invokeMethod(string $method, ...$args): mixed
    {
        $m = $this->ref->getMethod($method);
        return $m->invoke($this->compiler, ...$args);
    }

    private function setProperty(string $name, mixed $value): void
    {
        if (in_array($name, ['classes', 'interfaces', 'functions', 'classExtends'], true)) {
            $symbols = $this->getProperty('symbols');
            $method = match ($name) {
                'classes' => 'replaceClasses',
                'interfaces' => 'replaceInterfaces',
                'functions' => 'replaceFunctions',
                'classExtends' => 'replaceParents',
            };
            $symbols->{$method}($value);
            return;
        }
        $prop = $this->ref->getProperty($name);
        $prop->setValue($this->compiler, $value);
    }

    private function getProperty(string $name): mixed
    {
        if (in_array($name, ['classes', 'interfaces', 'functions'], true)) {
            $symbols = $this->getProperty('symbols');
            return $symbols->{$name}();
        }
        $prop = $this->ref->getProperty($name);
        return $prop->getValue($this->compiler);
    }

    private function parseFunctionNode(string $code): Function_
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $stmts = $parser->parse($code);
        $this->assertNotNull($stmts);
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Function_) {
                return $stmt;
            }
        }
        $this->fail('No function node found');
    }

    // ========================================================================
    // genArgumentDeclaration
    // ========================================================================

    public function testGenArgumentDeclarationSimple(): void
    {
        $arg = new ArgInfo();
        $arg->name = 'count';
        $arg->type = 'php::Int';
        $result = $this->invokeMethod('genArgumentDeclaration', $arg);
        $this->assertEquals('php::Int count', $result);
    }

    public function testGenArgumentDeclarationString(): void
    {
        $arg = new ArgInfo();
        $arg->name = 'name';
        $arg->type = 'php::Str';
        $result = $this->invokeMethod('genArgumentDeclaration', $arg);
        $this->assertEquals('php::Str name', $result);
    }

    public function testGenArgumentDeclarationObject(): void
    {
        $arg = new ArgInfo();
        $arg->name = 'obj';
        $arg->type = 'php::Object';
        $result = $this->invokeMethod('genArgumentDeclaration', $arg);
        $this->assertEquals('php::Object obj', $result);
    }

    public function testGenArgumentDeclarationVar(): void
    {
        $arg = new ArgInfo();
        $arg->name = 'container';
        $arg->type = 'php::Var';
        $result = $this->invokeMethod('genArgumentDeclaration', $arg);
        $this->assertEquals('php::Var container', $result);
    }

    // ========================================================================
    // getCppFile
    // ========================================================================

    public function testGetCppFile(): void
    {
        $phpFile = '/home/user/project/src/app.php';
        $result = $this->compiler->getCppFile($phpFile);

        $this->assertStringEndsWith('.cc', $result);
        $this->assertStringStartsWith($this->compiler->getBuildDir(), $result);
        $this->assertStringContainsString('app', $result);
    }

    public function testGetCppFilePreservesRelativePath(): void
    {
        $phpFile = '/var/www/myapp/controllers/UserController.php';
        $result = $this->compiler->getCppFile($phpFile);

        $this->assertStringEndsWith('UserController.cc', $result);
        $this->assertStringStartsWith($this->compiler->getBuildDir(), $result);
    }

    public function testGetCppFileDoesNotTrimSiblingDirectoryByCharacterPrefix(): void
    {
        $this->setProperty('buildDir', '/tmp/project/build');

        $result = $this->compiler->getCppFile('/tmp/project2/src/app.php');

        $this->assertSame('/tmp/project/build/project2/src/app.cc', $result);
    }

    public function testGetCppFileDotPhpReplaced(): void
    {
        $phpFile = '/tmp/test_file.php';
        $result = $this->compiler->getCppFile($phpFile);

        $this->assertStringEndsWith('test_file.cc', $result);
        $this->assertStringNotContainsString('.php', basename($result));
    }

    // ========================================================================
    // getObjectFile
    // ========================================================================

    public function testGetObjectFile(): void
    {
        $cppFile = $this->compiler->getBuildDir() . '/include/test.cc';
        $result = $this->compiler->getObjectFile($cppFile);

        $this->assertSame(
            $this->compiler->getBuildDir() . '/cache/objects/generated/include/test.o',
            $result,
        );
    }

    public function testGetObjectFileDifferentObjectExtension(): void
    {
        // On Linux the object extension is .o
        $path = '/some/path/file.cc';
        $result = $this->compiler->getObjectFile($path);
        $this->assertStringEndsWith('file.cc.o', $result);
    }

    public function testGetObjectFileKeepsNativeSourceExtensionsDistinct(): void
    {
        $cObject = $this->compiler->getObjectFile('/some/path/foo.c');
        $cppObject = $this->compiler->getObjectFile('/some/path/foo.cpp');
        $ccObject = $this->compiler->getObjectFile('/some/path/foo.cc');

        $this->assertSame(dirname($cObject), dirname($cppObject));
        $this->assertSame(dirname($cObject), dirname($ccObject));
        $this->assertStringStartsWith($this->compiler->getBuildDir() . '/cache/objects/external/', $cObject);
        $this->assertSame('foo.c.o', basename($cObject));
        $this->assertSame('foo.cpp.o', basename($cppObject));
        $this->assertSame('foo.cc.o', basename($ccObject));
    }

    public function testExternalSourceCacheUsesCompilerDependencyReport(): void
    {
        $source = $this->testDir . '/plugin.cc';
        $header = $this->testDir . '/plugin.h';
        file_put_contents($header, '#pragma once' . PHP_EOL . 'int plug();');
        file_put_contents($source, '#include "plugin.h"' . PHP_EOL . 'int plug() { return 1; }');
        $object = $this->compiler->getObjectFile($source);

        $this->simulateExternalCompile($source, $object, [$header]);
        self::assertTrue($this->hasExternalObjectCache($source, $object));

        // Changing only the header must invalidate the cached object.
        file_put_contents($header, '#pragma once' . PHP_EOL . 'int plug(); int extra();');
        self::assertFalse($this->hasExternalObjectCache($source, $object));

        // Recompiling records fresh inputs; changing the source then misses.
        $this->simulateExternalCompile($source, $object, [$header]);
        self::assertTrue($this->hasExternalObjectCache($source, $object));
        file_put_contents($source, '#include "plugin.h"' . PHP_EOL . 'int plug() { return 2; }');
        self::assertFalse($this->hasExternalObjectCache($source, $object));
    }

    public function testExternalSourceCacheTracksAbsoluteAndCommentSeparatedIncludes(): void
    {
        $header = $this->testDir . '/version.h';
        file_put_contents($header, '#define VERSION 1');
        $absolute = $this->testDir . '/absolute.cc';
        file_put_contents($absolute, '#include "' . str_replace('\\', '/', $header) . '"' . PHP_EOL);
        $absoluteObject = $this->compiler->getObjectFile($absolute);
        $this->simulateExternalCompile($absolute, $absoluteObject, [$header]);
        self::assertTrue($this->hasExternalObjectCache($absolute, $absoluteObject));

        $commented = $this->testDir . '/commented.cc';
        file_put_contents($commented, '#include/**/"config.h"' . PHP_EOL);
        $commentedHeader = $this->testDir . '/config.h';
        file_put_contents($commentedHeader, '#define CONFIG 1');
        $commentedObject = $this->compiler->getObjectFile($commented);
        $this->simulateExternalCompile($commented, $commentedObject, [$commentedHeader]);
        self::assertTrue($this->hasExternalObjectCache($commented, $commentedObject));

        // The compiler report is authoritative, so changing either header
        // invalidates even though the include spellings are unusual.
        file_put_contents($header, '#define VERSION 2');
        file_put_contents($commentedHeader, '#define CONFIG 2');
        self::assertFalse($this->hasExternalObjectCache($absolute, $absoluteObject));
        self::assertFalse($this->hasExternalObjectCache($commented, $commentedObject));
    }

    public function testExternalSourceCacheIsDisabledWithoutReliableDependencyReport(): void
    {
        $source = $this->testDir . '/unreliable.cc';
        file_put_contents($source, 'int impl() { return 1; }');
        $object = $this->compiler->getObjectFile($source);

        // A compile that produced no dependency report must stay uncached.
        $this->simulateExternalCompile($source, $object, null);
        self::assertFalse($this->hasExternalObjectCache($source, $object));
        self::assertFileDoesNotExist($this->metadataFile($object));

        // Malformed reports are equally unusable.
        $this->simulateExternalCompile($source, $object, null, 'not a dependency file');
        self::assertFalse($this->hasExternalObjectCache($source, $object));
    }

    public function testExternalSourceCacheRejectsInputsChangedDuringCompile(): void
    {
        $source = $this->testDir . '/race.cc';
        $header = $this->testDir . '/race.h';
        file_put_contents($header, '#pragma once' . PHP_EOL . 'int race();');
        file_put_contents($source, '#include "race.h"' . PHP_EOL . 'int race() { return 1; }');
        $object = $this->compiler->getObjectFile($source);
        $this->writeObject($object);

        $task = $this->translatorMethod('prepareCompileFileTask')
            ->invoke($this->compiler, $source, $object, true);
        self::assertIsArray($task);
        // The compiler read V1, but the source is V2 before finalization.
        file_put_contents($source, '#include "race.h"' . PHP_EOL . 'int race() { return 2; }');
        $this->writeDependencyReport($object, [$header]);
        $this->translatorMethod('finalizeCompileFileTask')->invoke($this->compiler, $source, $object, $task);
        self::assertFalse($this->hasExternalObjectCache($source, $object));
        self::assertFileDoesNotExist($this->metadataFile($object));
    }

    public function testExternalSourceCacheRejectsHeaderChangedDuringCompile(): void
    {
        $source = $this->testDir . '/race-header.cc';
        $header = $this->testDir . '/race-header.h';
        file_put_contents($header, '#pragma once' . PHP_EOL . 'int header_race();');
        file_put_contents($source, '#include "race-header.h"' . PHP_EOL . 'int header_race() { return 1; }');
        $object = $this->compiler->getObjectFile($source);
        $this->simulateExternalCompile($source, $object, [$header]);
        self::assertTrue($this->hasExternalObjectCache($source, $object));

        // Changing the header makes the task a cache miss and snapshots V2.
        file_put_contents($header, '#pragma once' . PHP_EOL . 'int header_race(); int v2();');
        $task = $this->translatorMethod('prepareCompileFileTask')
            ->invoke($this->compiler, $source, $object, true);
        self::assertIsArray($task);
        // V3 arrives before finalization; metadata must not describe V3.
        file_put_contents($header, '#pragma once' . PHP_EOL . 'int header_race(); int v3();');
        $this->writeDependencyReport($object, [$header]);
        $this->translatorMethod('finalizeCompileFileTask')->invoke($this->compiler, $source, $object, $task);
        self::assertFalse($this->hasExternalObjectCache($source, $object));
        self::assertFileDoesNotExist($this->metadataFile($object));
    }

    public function testFirstUseOfHeaderCannotPublishAnObjectForNewerContents(): void
    {
        foreach (['cold', 'new-include'] as $scenario) {
            $source = $this->testDir . "/$scenario.cc";
            $header = $this->testDir . "/$scenario.h";
            $object = $this->compiler->getObjectFile($source);
            if ($scenario === 'new-include') {
                file_put_contents($source, 'int version() { return 0; }');
                $this->simulateExternalCompile($source, $object, [$source]);
                self::assertTrue($this->hasExternalObjectCache($source, $object));
            }
            file_put_contents($header, '#define VERSION 1');
            file_put_contents($source, "#include \"$scenario.h\"\nint version() { return VERSION; }");
            $task = $this->translatorMethod('prepareCompileFileTask')->invoke($this->compiler, $source, $object, true);
            self::assertIsArray($task);
            self::assertNotNull($task['input_fingerprint']);
            $this->writeObject($object);
            $this->writeDependencyReport($object, [$source, $header]);
            file_put_contents($header, '#define VERSION 2');
            $this->translatorMethod('finalizeCompileFileTask')->invoke($this->compiler, $source, $object, $task);
            self::assertFileDoesNotExist($this->metadataFile($object));
        }
    }

    public function testOptionalHeaderAppearingInvalidatesExternalObject(): void
    {
        $source = $this->testDir . '/optional.c';
        file_put_contents($source, <<<'C'
#if __has_include("optional.h")
#include "optional.h"
#else
#define VERSION 1
#endif
int version(void) { return VERSION; }
C);
        $object = $this->compiler->getObjectFile($source);
        $this->simulateExternalCompile($source, $object, [$source]);
        self::assertTrue($this->hasExternalObjectCache($source, $object));
        file_put_contents($this->testDir . '/optional.h', '#define VERSION 2');
        self::assertFalse($this->hasExternalObjectCache($source, $object));
    }

    public function testHeaderSymlinkRetargetInvalidatesExternalObject(): void
    {
        $header = $this->testDir . '/selected.h';
        $first = $this->testDir . '/first.h';
        $second = $this->testDir . '/second.h';
        file_put_contents($first, '#define VERSION 1');
        file_put_contents($second, '#define VERSION 2');
        if (!@symlink($first, $header)) {
            self::markTestSkipped('Symlink creation is unavailable');
        }
        $source = $this->testDir . '/selector.cc';
        file_put_contents($source, "#include \"selected.h\"\nint version() { return VERSION; }");
        $object = $this->compiler->getObjectFile($source);
        $this->simulateExternalCompile($source, $object, [$header]);
        self::assertTrue($this->hasExternalObjectCache($source, $object));
        unlink($header);
        self::assertTrue(symlink($second, $header));
        self::assertFalse($this->hasExternalObjectCache($source, $object));
    }

    public function testExternalSourceCompileRequestsDependencyReport(): void
    {
        $source = $this->testDir . '/native-request.cc';
        file_put_contents($source, 'int native_fn() { return 1; }');
        $command = $this->translatorMethod('buildCompileFileCommand')
            ->invoke($this->compiler, $source, $this->compiler->getObjectFile($source));
        $backend = $this->translatorMethod('getCompilerBackend')->invoke($this->compiler);
        if ($backend instanceof \TypePhp\Backend\Msvc) {
            self::assertStringContainsString('/sourceDependencies', $command);
        } else {
            self::assertStringContainsString('-MD -MF', $command);
        }
        self::assertStringContainsString('.typephp-deps', $command);
    }

    public function testExternalDependencyReportParsers(): void
    {
        $parseReport = $this->translatorMethod('parseExternalDependencyReport');
        $parseMsvc = $this->translatorMethod('parseMsvcSourceDependencies');
        $parseGcc = $this->translatorMethod('parseGccDependencyFile');

        $json = "\xEF\xBB\xBF" . json_encode([
            'Version' => '1.2',
            'Data' => [
                'Source' => 'C:\\proj\\main.cpp',
                'Includes' => ['C:\\proj\\a b.h', 'C:\\proj\\config.h'],
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        self::assertSame(
            ['C:\\proj\\a b.h', 'C:\\proj\\config.h'],
            $parseMsvc->invoke($this->compiler, $json),
        );

        $gcc = "C:/build/main.o: C:/src/main.cpp C:/src/my\\ header.h \\\n  C:/src/config.h\n";
        self::assertSame(
            ['C:/src/main.cpp', 'C:/src/my header.h', 'C:/src/config.h'],
            $parseGcc->invoke($this->compiler, $gcc),
        );

        $gccWindows = "C:\\build\\main.obj: C:\\src\\main.cpp C:\\src\\inc\\a.h\n";
        self::assertSame(
            ['C:\\src\\main.cpp', 'C:\\src\\inc\\a.h'],
            $parseGcc->invoke($this->compiler, $gccWindows),
        );

        self::assertNull($parseReport->invoke($this->compiler, $this->testDir . '/missing.d'));
        self::assertNull($parseMsvc->invoke($this->compiler, '{"Version":"1.2","Data":[]}'));
        self::assertNull($parseGcc->invoke($this->compiler, 'garbage without a target'));
    }

    public function testExternalSourceClassificationLeavesObjectiveCAndAssemblyUncached(): void
    {
        $method = $this->translatorMethod('isExternalNativeSource');

        foreach (['plugin.mm', 'plugin.s'] as $name) {
            $path = $this->testDir . '/' . $name;
            file_put_contents($path, '');
            $this->assertFalse($method->invoke($this->compiler, $path), $name);
        }
    }

    public function testExternalSourceClassificationExcludesGeneratedUnits(): void
    {
        $source = $this->testDir . '/native.c';
        file_put_contents($source, 'int native_fn(void) { return 0; }');

        $method = $this->translatorMethod('isExternalNativeSource');
        $this->assertTrue($method->invoke($this->compiler, $source));
        $this->assertFalse($method->invoke($this->compiler, $this->testDir . '/notes.txt'));
    }

    private function translatorMethod(string $method): \ReflectionMethod
    {
        $ref = $this->ref;
        while ($ref && !$ref->hasMethod($method)) {
            $ref = $ref->getParentClass();
        }
        $this->assertInstanceOf(\ReflectionClass::class, $ref, $method);
        return $ref->getMethod($method);
    }

    private function hasExternalObjectCache(string $source, string $object): bool
    {
        $fingerprint = $this->translatorMethod('computeExternalInputFingerprint')->invoke($this->compiler, $source);
        return (bool) $this->translatorMethod('hasExternalObjectFileCache')
            ->invoke($this->compiler, $source, $object, $fingerprint);
    }

    private function metadataFile(string $object): string
    {
        return (string) $this->translatorMethod('getMiscObjectCacheMetadataFile')
            ->invoke($this->compiler, $object);
    }

    private function writeObject(string $object): void
    {
        $directory = dirname($object);
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            self::fail('Cannot create object directory: ' . $directory);
        }
        file_put_contents($object, 'object');
    }

    /** @param list<string>|null $headers */
    private function simulateExternalCompile(
        string $source,
        string $object,
        ?array $headers,
        ?string $rawReport = null,
    ): void {
        $this->writeObject($object);
        $task = $this->translatorMethod('prepareCompileFileTask')
            ->invoke($this->compiler, $source, $object, true);
        self::assertIsArray($task);
        self::assertTrue($task['external_source']);
        if ($rawReport !== null) {
            file_put_contents(
                $this->translatorMethod('getExternalDependencyFile')->invoke($this->compiler, $object),
                $rawReport,
            );
        } elseif ($headers !== null) {
            $this->writeDependencyReport($object, $headers);
        }
        $this->translatorMethod('finalizeCompileFileTask')->invoke($this->compiler, $source, $object, $task);
    }

    /** @param list<string> $headers */
    private function writeDependencyReport(string $object, array $headers): void
    {
        $reportFile = (string) $this->translatorMethod('getExternalDependencyFile')
            ->invoke($this->compiler, $object);
        $backend = $this->translatorMethod('getCompilerBackend')->invoke($this->compiler);
        if ($backend instanceof \TypePhp\Backend\Msvc) {
            file_put_contents($reportFile, json_encode([
                'Version' => '1.2',
                'Data' => [
                    'Source' => '',
                    'Includes' => array_values($headers),
                ],
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            return;
        }
        $escaped = array_map(
            static fn (string $path): string => str_replace(['\\', ' '], ['/', '\\ '], $path),
            $headers,
        );
        file_put_contents($reportFile, $object . ': ' . implode(' ', $escaped) . PHP_EOL);
    }

    // ========================================================================
    // getMethodName
    // ========================================================================

    public function testGetMethodName(): void
    {
        $method = new Node\Stmt\ClassMethod('handle');
        $result = $this->invokeMethod('getMethodName', $method);
        $this->assertEquals('handle', $result);
    }

    public function testGetMethodNameConstructor(): void
    {
        $method = new Node\Stmt\ClassMethod('__construct');
        $result = $this->invokeMethod('getMethodName', $method);
        $this->assertEquals('__construct', $result);
    }

    // ========================================================================
    // getParentClass
    // ========================================================================

    public function testGetParentClassWithNamespace(): void
    {
        $this->setProperty('classExtends', [
            'app\\controllers\\homecontroller' => 'app\\controllers\\basecontroller',
        ]);
        $result = $this->compiler->getParentClass('App\\Controllers\\HomeController');
        $this->assertEquals('app\\controllers\\basecontroller', $result);
    }

    public function testGetParentClassFullyQualified(): void
    {
        $this->setProperty('classExtends', [
            'app\\entity\\user' => 'app\\entity\\base',
        ]);
        $result = $this->compiler->getParentClass('\\App\\Entity\\User');
        $this->assertEquals('app\\entity\\base', $result);
    }

    // ========================================================================
    // getSortedFiles
    // ========================================================================

    public function testSortFilesPreservesOrderForUnrelatedFiles(): void
    {
        $files = ['/a/file1.php', '/a/file2.php', '/a/file3.php'];
        $files = $this->invokeMethod('getSortedFiles', $files);
        // All original files must still be present
        $this->assertContains('/a/file1.php', $files);
        $this->assertContains('/a/file2.php', $files);
        $this->assertContains('/a/file3.php', $files);
        // Original files are preserved (sorting may append, not remove)
        $this->assertGreaterThanOrEqual(3, count($files));
    }

    public function testSortFilesEmpty(): void
    {
        $files = $this->invokeMethod('getSortedFiles', []);
        // Empty array stays empty or nearly empty
        $this->assertIsArray($files);
    }

    public function testSortFilesAllowsCircularFunctionDependencies(): void
    {
        $this->invokeMethod('restoreSymbolDependencyState', ['symbolDeclInFile' => [
            'function:a' => '/a.php',
            'function:b' => '/b.php',
        ], 'symbolCallInFile' => [
            '/a.php' => ['function:b'],
            '/b.php' => ['function:a'],
            '/consumer.php' => ['function:a'],
        ], 'globalVarDeclInFile' => []]);

        $files = $this->invokeMethod('getSortedFiles', ['/consumer.php', '/a.php', '/b.php']);

        $this->assertSame(['/b.php', '/a.php', '/consumer.php'], $files);
    }

    public function testFunctionDependenciesRetainOnlyUnqualifiedGlobalFallback(): void
    {
        $file = $this->testDir . '/namespace-fallback.php';
        file_put_contents($file, <<<'PHP'
<?php
namespace DependencyConsumer;
use function Vendor\provider as imported;
function invoke(): void {
    bridge();
    bridge();
    \explicit();
    namespace\relative();
    Other\qualified();
    imported();
    strlen('x');
}
PHP);
        // Providers may be prepared later; collect lookup candidates from the
        // resolved AST without depending on the current symbol table.
        $this->compiler->prepareFile($file);
        $this->assertSame([
            'function:dependencyconsumer\\bridge',
            'function:bridge',
            'function:explicit',
            'function:dependencyconsumer\\relative',
            'function:dependencyconsumer\\other\\qualified',
            'function:vendor\\provider',
            'function:dependencyconsumer\\strlen',
        ], $this->invokeMethod('getFileSymbolUses', $file));
    }

    public function testPrepareFileParsesInterfaceMembersAndTypeChecks(): void
    {
        $file = __DIR__ . '/../code/preprocessor/interface_members.php';

        $this->compiler->prepareFile($file);

        $interfaces = $this->getProperty('interfaces');
        $this->assertArrayHasKey('demo', $interfaces);

        $iface = $interfaces['demo'];
        $this->assertSame(['ParentA', 'ParentB'], $iface->extendsList);
        $this->assertSame('ParentA', $iface->extends);
        $this->assertArrayHasKey('VERSION', $iface->constants);
        $this->assertTrue($iface->hasMethod('run'));

        $functionDef = $iface->methods['run']->functionDef;
        $this->assertTrue($functionDef->method);
        $this->assertSame('php::Int', $functionDef->argInfoList[0]->type);
        $this->assertNull($functionDef->argInfoList[0]->typeCheck);
        $this->assertSame('php::Var', $functionDef->argInfoList[1]->type);
        $this->assertNotEmpty($functionDef->argInfoList[1]->typeCheck);
        $this->assertSame('php::Object', $functionDef->returnType);
        $this->assertNotEmpty($functionDef->returnTypeCheck);
    }

    public function testInterfaceArrayConstantIsLoweredOnlyDuringConvert(): void
    {
        $file = __DIR__ . '/../code/interface_array_constant.php';

        $this->compiler->prepareFile($file);

        $interfaces = $this->getProperty('interfaces');
        $this->assertArrayHasKey('interfacearrayconstant', $interfaces);
        $constant = $interfaces['interfacearrayconstant']->constants['ITEMS'];

        $this->assertSame('php::Array', $constant->type);
        $this->assertInstanceOf(\PhpParser\Node\Expr\Array_::class, $constant->valueExpr);
        $this->assertSame('', $constant->value);
        $this->assertSame([], $this->getProperty('classMap'));
        $this->assertSame([], $this->getProperty('persistentClassMap'));
        $this->assertSame([], $this->getProperty('funcMap'));
        $this->assertSame([], $this->getProperty('persistentFuncMap'));

        $this->setProperty('compilerPhase', 'convert');
        $this->compiler->finalizeDeclarationExpressions([$file]);
        $this->assertStringContainsString('php::Array', $constant->value);
    }

    public function testPrepareFileRejectsNamespacedDuplicateClassAndInterface(): void
    {
        $this->expectException(TestError::class);
        $this->expectExceptionMessage('Duplicate class `App\\Demo`');

        $file = __DIR__ . '/../code/preprocessor/duplicate_namespaced_class_interface.php';
        $this->compiler->prepareFile($file);
    }

    public function testPrepareFileParsesNamespacedConstants(): void
    {
        $file = __DIR__ . '/../code/preprocessor/namespaced_const.php';

        $this->compiler->prepareFile($file);

        $constants = $this->getProperty('constants');
        $this->assertArrayHasKey('_const_var_App__VERSION', $constants);
        $this->assertSame('App\\VERSION', $constants['_const_var_App__VERSION']->name);
    }

    public function testNamespaceEndingCommentWithUnbracketedSyntaxIsIgnored(): void
    {
        global $translator;
        $file = __DIR__ . '/../code/preprocessor/namespace_ending_comment_unbracketed.php';
        $previousTranslator = $translator ?? null;
        $translator = $this->compiler;

        try {
            $this->compiler->addFiles([$file]);
            $this->compiler->prepareFile($file);
            $this->compiler->convertFile($file);
        } finally {
            $translator = $previousTranslator;
        }

        $constants = $this->getProperty('constants');
        $this->assertArrayHasKey('_const_var_NamespaceEndingComment__VALUE', $constants);
    }

    public function testSortFilesUsesImplementsAndTraitDependencies(): void
    {
        $classFile = realpath(__DIR__ . '/../code/preprocessor/deps_class_implements.php');
        $interfaceFile = realpath(__DIR__ . '/../code/preprocessor/deps_interface.php');
        $traitUserFile = realpath(__DIR__ . '/../code/preprocessor/deps_class_uses_trait.php');
        $traitFile = realpath(__DIR__ . '/../code/preprocessor/deps_trait.php');

        $this->compiler->prepareFile($classFile);
        $this->compiler->prepareFile($interfaceFile);
        $this->compiler->prepareFile($traitUserFile);
        $this->compiler->prepareFile($traitFile);

        $files = [$classFile, $interfaceFile, $traitUserFile, $traitFile];
        $files = $this->invokeMethod('getSortedFiles', $files);

        $this->assertLessThan(array_search($classFile, $files, true), array_search($interfaceFile, $files, true));
        $this->assertLessThan(array_search($traitUserFile, $files, true), array_search($traitFile, $files, true));
    }

    public function testPrepareFileParsesTraitAliasModifierWithoutNewName(): void
    {
        $file = __DIR__ . '/../code/preprocessor/trait_alias_modifier.php';

        $this->compiler->prepareFile($file);

        $classes = $this->getProperty('classes');
        $this->assertArrayHasKey('aliasmodifieruser', $classes);
        $aliases = $classes['aliasmodifieruser']->traitAliases;
        $this->assertArrayHasKey('aliasmodifiertrait::hello', $aliases);
        $this->assertNull($aliases['aliasmodifiertrait::hello'][0]['trait']);
        $this->assertSame('hello', $aliases['aliasmodifiertrait::hello'][0]['method']);
        $this->assertSame('hello', $aliases['aliasmodifiertrait::hello'][0]['newName']);
        $this->assertSame(Modifiers::PRIVATE, $aliases['aliasmodifiertrait::hello'][0]['newModifier']);
    }

    public function testPrepareFileInfersEachClassConstantTypeIndependently(): void
    {
        $file = __DIR__ . '/../code/preprocessor/class_constants.php';

        $this->compiler->prepareFile($file);

        $classes = $this->getProperty('classes');
        $this->assertArrayHasKey('preprocessorclassconstants', $classes);
        $constants = $classes['preprocessorclassconstants']->constants;
        $this->assertSame('php::Str', $constants['TEXT']->type);
        $this->assertSame('php::Array', $constants['ITEMS']->type);
    }

    public function testPrepareFileRejectsDuplicateClassConstants(): void
    {
        $this->expectException(TestError::class);
        $this->expectExceptionMessage('Duplicate constant `VALUE`');

        $file = __DIR__ . '/../code/preprocessor/duplicate_class_constant.php';
        $this->compiler->prepareFile($file);
    }

    public function testPrepareFileParsesAbstractMethodSignatures(): void
    {
        $file = __DIR__ . '/../code/preprocessor/abstract_method_signature.php';

        $this->compiler->prepareFile($file);

        $classes = $this->getProperty('classes');
        $this->assertArrayHasKey('preprocessorabstractsignature', $classes);
        $methodDef = $classes['preprocessorabstractsignature']->abstractMethodDefs['load'];
        $functionDef = $methodDef->functionDef;
        $this->assertTrue($functionDef->method);
        $this->assertSame('php::Int', $functionDef->argInfoList[0]->type);
        $this->assertSame('php::Var', $functionDef->argInfoList[1]->type);
        $this->assertNotEmpty($functionDef->argInfoList[1]->typeCheck);
        $this->assertSame('php::Object', $functionDef->returnType);
        $this->assertSame('PreprocessorAbstractSignature', $functionDef->returnClass);
    }

    public function testPrepareFileRejectsDuplicateAbstractMethods(): void
    {
        $this->expectException(TestError::class);
        $this->expectExceptionMessage('Duplicate method `load`');

        $file = __DIR__ . '/../code/preprocessor/duplicate_abstract_method.php';
        $this->compiler->prepareFile($file);
    }

    public function testPrepareFileAcceptsAttributeArrayArguments(): void
    {
        $file = __DIR__ . '/../code/preprocessor/attribute_array_argument.php';
        $this->compiler->prepareFile($file);

        $classes = $this->getProperty('classes');
        $this->assertArrayHasKey('preprocessorattributearrayargumentcontroller', $classes);
    }

    public function testPrepareFileAcceptsAttributeNewExpressionArguments(): void
    {
        $file = __DIR__ . '/../code/preprocessor/attribute_new_expression_argument.php';
        $this->compiler->prepareFile($file);

        $classes = $this->getProperty('classes');
        $this->assertArrayHasKey('preprocessorattributesubscriber', $classes);
    }

    public function testPrepareFileRejectsInvalidNestedAttributeExpression(): void
    {
        $this->expectException(SyntaxError::class);
        $this->expectExceptionMessage('Constant expression contains invalid operations');

        $file = __DIR__ . '/../code/preprocessor/attribute_invalid_expression.php';
        $this->compiler->prepareFile($file);
    }

    public function testIntersectionParamDeclUsesObjectWithRuntimeCheck(): void
    {
        $fn = $this->parseFunctionNode('<?php interface A {} interface B {} function demo(A&B $value): void {}');
        $functionDef = $this->invokeMethod('parseFunctionDecl', $fn);

        $this->assertSame('php::Object', $functionDef->argInfoList[0]->type);
        $this->assertNotEmpty($functionDef->argInfoList[0]->typeCheck);
        $this->assertSame('A&B', $functionDef->argInfoList[0]->typeStr);
    }

    public function testIntersectionReturnDeclUsesObjectWithRuntimeCheck(): void
    {
        $fn = $this->parseFunctionNode('<?php interface A {} interface B {} function demo(): A&B { throw new \Exception(); }');
        $functionDef = $this->invokeMethod('parseFunctionDecl', $fn);

        $this->assertSame('php::Object', $functionDef->returnType);
        $this->assertNotEmpty($functionDef->returnTypeCheck);
        $this->assertSame('A&B', $functionDef->returnTypeStr);
    }

    public function testNullableReturnDeclFallsBackToVarWithRuntimeCheck(): void
    {
        $fn = $this->parseFunctionNode('<?php function demo(): ?int { return null; }');
        $functionDef = $this->invokeMethod('parseFunctionDecl', $fn);

        $this->assertSame('php::Var', $functionDef->returnType);
        $this->assertNotEmpty($functionDef->returnTypeCheck);
        $this->assertSame('?int', $functionDef->returnTypeStr);
    }
}
