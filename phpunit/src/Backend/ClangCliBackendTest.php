<?php

namespace TypePhp\Tests\Backend;

use PHPUnit\Framework\TestCase;
use TypePhp\Backend\Clang;
use TypePhp\Backend\ClangCli;
use TypePhp\Backend\CompilerFactory;
use TypePhp\Backend\Gcc;
use TypePhp\Backend\Msvc;
use TypePhp\Build\CompilerToolchain;
use TypePhp\Platform\Linux;
use TypePhp\Platform\Windows;

final class ClangCliBackendTest extends TestCase
{
    /** @return list<string> */
    private function commandTokens(string $command): array
    {
        $tokens = preg_split('/\s+(?=(?:[^"]*"[^"]*")*[^"]*$)/', trim($command));
        self::assertIsArray($tokens);
        return array_values(array_filter($tokens, static fn (string $token): bool => $token !== ''));
    }

    public function testFactoryRoutesClangCliCommandsToDedicatedBackend(): void
    {
        $platform = new Windows();
        foreach ([
            'clang-cl',
            'clang-cl.exe',
            'clang-cl-22',
            '"C:\\Program Files\\LLVM\\bin\\clang-cl.exe"',
            'C:/LLVM/bin/clang-cl.exe',
        ] as $command) {
            $backend = CompilerFactory::createByName($command, $platform);
            self::assertInstanceOf(ClangCli::class, $backend, $command);
            self::assertSame('ClangCL', $backend->getName());
            self::assertSame($command, $backend->getCompilerCommand());
            self::assertSame('link', $backend->getLinkerCommand());
        }

        // The GNU driver and MSVC keep their existing backends.
        self::assertInstanceOf(Clang::class, CompilerFactory::createByName('clang++', $platform));
        self::assertInstanceOf(Msvc::class, CompilerFactory::createByName('cl', $platform));
        self::assertNotInstanceOf(ClangCli::class, CompilerFactory::createByName('cl', $platform));

        $detected = CompilerFactory::autoDetect('clang-cl', $platform);
        self::assertInstanceOf(ClangCli::class, $detected['compiler']);
    }

    public function testFactoryRejectsClangCliOffWindows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('clang-cl compiler is only supported on Windows');
        CompilerFactory::createByName('clang-cl', new Linux());
    }

    public function testCompileCommandUsesClangCliCompatibleMsvcLayout(): void
    {
        $backend = new ClangCli(new Windows([], true), 'C:\\LLVM\\bin\\clang-cl.exe');
        $command = $backend->buildCompileCommand('cpp\\set.cc', 'out\\set.obj', [
            'optimize' => 2,
            'debug' => false,
            'cpp_std' => 'c++23preview',
            'is_zts' => true,
            'include_paths' => ['C:\\phpx\\include'],
            'user_defines' => ['FEATURE_X=1'],
            'suppressed_warnings' => [4996 => 'deprecated function'],
        ]);

        self::assertStringStartsWith('C:\\LLVM\\bin\\clang-cl.exe /c', $command);
        foreach ([
            '/nologo',
            '/bigobj',
            '/utf-8',
            '/DZEND_WIN32',
            '/DPHP_WIN32',
            '/DZEND_DEBUG=0',
            '/DENABLE_INTSAFE_SIGNED_FUNCTIONS',
            '/DZTS',
            '/O2',
            '/W3',
            '/MD',
            '/EHsc',
            '/std:c++23preview',
            '/DFEATURE_X=1',
            '/wd4996',
            '/I "C:\\phpx\\include"',
        ] as $flag) {
            self::assertStringContainsString($flag, $command);
        }
        self::assertStringContainsString('/Fo"out\\set.obj"', $command);
        self::assertNotContains('-', $this->commandTokens($command));

        foreach (['/GL', '/LTCG', '/Gy', '/Gw', '/Zc:inline', '/Zc:preprocessor', '/Fd', '/FS', '/ZI'] as $flag) {
            self::assertStringNotContainsString($flag, $command, $flag);
        }
    }

    public function testCompileOptionsOmitMsvcOnlyFlags(): void
    {
        $backend = new ClangCli(new Windows([], true));

        $debug = $backend->buildCompileOptions([
            'debug' => true,
            'compiler_pdb' => 'C:\\build\\cache\\msvc\\app.compile.pdb',
            'section_gc' => true,
            'cpp_std' => 'c++20',
        ]);
        self::assertStringContainsString('/Od /Zi', $debug);
        self::assertStringContainsString('/std:c++20', $debug);
        foreach (['/GL', '/LTCG', '/Gy', '/Gw', '/Zc:inline', '/Zc:preprocessor', '/Fd', '/FS', '/ZI'] as $flag) {
            self::assertStringNotContainsString($flag, $debug, $flag);
        }

        $release = $backend->buildCompileOptions(['section_gc' => true]);
        self::assertStringContainsString('/O2', $release);
        self::assertStringNotContainsString('/Gy', $release);
        self::assertStringNotContainsString('/Gw', $release);
        self::assertStringNotContainsString('/GL', $release);
    }

    public function testLtoIsRejectedAtCompileAndLinkTime(): void
    {
        $backend = new ClangCli(new Windows());
        $calls = [
            'compile options' => static fn () => $backend->buildCompileOptions(['lto' => true]),
            'cpp compile' => static fn () => $backend->buildCompileCommand('app.cc', 'app.obj', ['lto' => true]),
            'c compile' => static fn () => $backend->buildCCompileCommand('misc.c', 'misc.obj', ['lto' => true]),
            'link options' => static fn () => $backend->buildLinkOptions(['lto' => true]),
        ];
        foreach ($calls as $label => $call) {
            try {
                $call();
                self::fail("LTO must be rejected ({$label})");
            } catch (\RuntimeException $exception) {
                self::assertStringContainsString('does not support --lto', $exception->getMessage(), $label);
            }
        }

        // The MSVC cl backend keeps LTCG.
        $msvc = new Msvc(new Windows());
        self::assertStringContainsString('/GL', $msvc->buildCompileOptions(['lto' => true]));
        self::assertStringContainsString('/LTCG', $msvc->buildLinkOptions(['lto' => true]));
    }

    public function testBareDashTokensAreRemovedFromUserFlagsInEveryBackend(): void
    {
        $cases = [
            [new Msvc(new Windows()), '/MD - /DNOMINMAX', ['/MD', '/DNOMINMAX']],
            [new ClangCli(new Windows()), '/MD - /DNOMINMAX', ['/MD', '/DNOMINMAX']],
            [new Gcc(new Linux()), '-O2 - -fno-rtti', ['-O2', '-fno-rtti']],
            [new Clang(new Linux()), '-O2 - -fno-rtti', ['-O2', '-fno-rtti']],
        ];
        foreach ($cases as [$backend, $flags, $expected]) {
            $command = $backend->buildCompileCommand('src/main.cc', 'obj/main.obj', ['cxxflags' => $flags]);
            $tokens = $this->commandTokens($command);
            self::assertNotContains('-', $tokens, get_class($backend));
            foreach ($expected as $token) {
                self::assertContains($token, $tokens, get_class($backend));
            }
        }

        // C flags and linker flags go through the same sanitizer.
        $msvc = new Msvc(new Windows());
        $cCommand = $msvc->buildCCompileCommand('misc.c', 'misc.obj', ['cflags' => '/TC - /D_X']);
        self::assertNotContains('-', $this->commandTokens($cCommand));
        self::assertStringContainsString('/D_X', $cCommand);

        $rsp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'typephp-clangcli-link-' . uniqid() . '.rsp';
        try {
            $linkCommand = $msvc->buildLinkCommand(['a.obj'], 'out\\app.exe', [
                'response_file' => $rsp,
                'ldflags' => '/DEBUG - /INCREMENTAL:NO',
            ]);
            $tokens = $this->commandTokens($linkCommand);
            self::assertNotContains('-', $tokens);
            self::assertStringContainsString('/DEBUG', $linkCommand);
            self::assertStringContainsString('/INCREMENTAL:NO', $linkCommand);
        } finally {
            if (is_file($rsp)) {
                unlink($rsp);
            }
        }
    }

    public function testBareDashSanitizerKeepsQuotedFlagValues(): void
    {
        $backend = new ClangCli(new Windows());
        $command = $backend->buildCompileCommand('app.cc', 'app.obj', [
            'cxxflags' => '/DNAME="hello world" - /DNOMINMAX',
        ]);

        self::assertStringContainsString('/DNAME="hello world"', $command);
        self::assertStringContainsString('/DNOMINMAX', $command);
        self::assertNotContains('-', $this->commandTokens($command));
    }

    public function testCxxStandardAliasesAreMappedForClangCli(): void
    {
        $backend = new ClangCli(new Windows());
        foreach ([
            'c++23preview' => 'c++23preview',
            'c++23' => 'c++23preview',
            'c++2b' => 'c++23preview',
            'c++2c' => 'c++23preview',
            'c++26' => 'c++latest',
            'c++2d' => 'c++latest',
            'c++latest' => 'c++latest',
            'c++20' => 'c++20',
            'c++17' => 'c++17',
            'gnu++20' => 'c++20',
            'gnu++2c' => 'c++23preview',
        ] as $input => $expected) {
            $options = $backend->buildCompileOptions(['cpp_std' => $input]);
            self::assertSame(1, preg_match('/\/std:([^\s]+)/', $options, $match), $input);
            self::assertSame($expected, $match[1], $input);
        }
    }

    public function testCCompileCommandUsesCStandardMappingAndKeepsCOnlyFlags(): void
    {
        $backend = new ClangCli(new Windows([], true));
        $command = $backend->buildCCompileCommand('misc.c', 'misc.obj', [
            'c_std' => 'c11',
            'cflags' => '/TC - /D_X',
            'is_zts' => true,
            'lto' => false,
        ]);

        self::assertStringContainsString('/TC', $command);
        self::assertStringContainsString('/std:c11', $command);
        self::assertStringContainsString('/D_X', $command);
        self::assertStringContainsString('/DZTS', $command);
        self::assertStringNotContainsString('/EHsc', $command);
        self::assertNotContains('-', $this->commandTokens($command));

        $gnu = $backend->buildCCompileCommand('misc.c', 'misc.obj', ['c_std' => 'gnu17']);
        self::assertStringContainsString('/std:c17', $gnu);
        $c23 = $backend->buildCCompileCommand('misc.c', 'misc.obj', ['c_std' => 'c23']);
        self::assertStringContainsString('/std:clatest', $c23);
    }

    public function testMarchFlagIsForwardedToClangCliOnly(): void
    {
        $clangCli = new ClangCli(new Windows());
        self::assertStringContainsString(' -march=native', $clangCli->buildCompileOptions(['march' => 'native']));
        self::assertStringContainsString(
            ' -march=x86-64-v3',
            $clangCli->buildCCompileCommand('misc.c', 'misc.obj', ['march' => 'x86-64-v3']),
        );
        self::assertStringNotContainsString(
            '-march',
            (new Msvc(new Windows()))->buildCompileOptions(['march' => 'native']),
        );
    }

    public function testClangCliLinksWithMsvcLinkerAndResponseFile(): void
    {
        $backend = new ClangCli(new Windows());
        $rsp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'typephp-clangcli-link-' . uniqid() . '.rsp';
        try {
            $command = $backend->buildLinkCommand(['a.obj', 'b c.obj'], 'out\\app.exe', [
                'response_file' => $rsp,
                'debug' => true,
                'no_console' => true,
                'library_paths' => ['C:\\phpx\\lib'],
                'libraries' => ['phpx', 'php8ts'],
                'ldflags' => '/INCREMENTAL:NO - /MAP',
                'section_gc' => true,
                'build_mode' => 'ext',
            ]);

            self::assertStringStartsWith('link ', $command);
            self::assertStringContainsString(escapeshellarg('@' . $rsp), $command);
            foreach ([
                '/OUT:',
                '/PDB:',
                '/LIBPATH:"C:\\phpx\\lib"',
                '/DLL',
                '/DEBUG',
                '/OPT:REF /OPT:ICF',
                '/NODEFAULTLIB:LIBCMT',
                '/nologo',
                '"phpx.lib"',
                '"php8ts.lib"',
                '/INCREMENTAL:NO',
                '/MAP',
            ] as $flag) {
                self::assertStringContainsString($flag, $command, $flag);
            }
            self::assertStringNotContainsString('/LTCG', $command);
            self::assertNotContains('-', $this->commandTokens($command));
            self::assertFileExists($rsp);
            self::assertSame("a.obj\n\"b c.obj\"", file_get_contents($rsp));
        } finally {
            if (is_file($rsp)) {
                unlink($rsp);
            }
        }
    }

    public function testCompilerToolchainKeepsMsvcArchiverForClangCli(): void
    {
        $toolchain = CompilerToolchain::fromBackend(new ClangCli(new Windows()));
        self::assertSame('clang-cl', $toolchain->cCompiler);
        self::assertSame('clang-cl', $toolchain->cxxCompiler);
        self::assertSame(CompilerToolchain::ARCHIVER_MSVC, $toolchain->archiverStyle);
        self::assertStringContainsString(
            'lib',
            strtolower(basename(str_replace('\\', '/', $toolchain->archiver))),
        );
    }
}
