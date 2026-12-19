<?php

namespace TypePhp\Tests\Backend;

use PHPUnit\Framework\TestCase;
use TypePhp\Backend\Clang;
use TypePhp\Backend\ClangCl;
use TypePhp\Backend\CompilerFactory;
use TypePhp\Backend\Gcc;
use TypePhp\Backend\Msvc;
use TypePhp\Build\CompilerToolchain;
use TypePhp\Platform\Linux;
use TypePhp\Platform\Windows;

final class ClangClBackendTest extends TestCase
{
    public function testFactoryRoutesClangClCommandsToDedicatedBackend(): void
    {
        $platform = new Windows();
        foreach ([
            'clang-cl',
            'clang-cl.exe',
            'clang-cl-22',
            'C:\\LLVM\\bin\\clang-cl.exe',
            'sccache clang-cl',
            'ccache clang-cl.exe',
            'sccache "C:\\Program Files\\LLVM\\bin\\clang-cl.exe" /nologo',
            '"C:\\Program Files\\LLVM\\bin\\clang-cl.exe"',
            'C:/LLVM/bin/clang-cl.exe',
        ] as $command) {
            $backend = CompilerFactory::createByName($command, $platform);
            self::assertInstanceOf(ClangCl::class, $backend, $command);
            self::assertSame('ClangCL', $backend->getName());
            self::assertSame($command, $backend->getCompilerCommand());
            self::assertSame('link', $backend->getLinkerCommand());
        }

        // The GNU driver and MSVC keep their existing backends.
        self::assertInstanceOf(Clang::class, CompilerFactory::createByName('clang++', $platform));
        self::assertInstanceOf(Msvc::class, CompilerFactory::createByName('cl', $platform));
        self::assertNotInstanceOf(ClangCl::class, CompilerFactory::createByName('cl', $platform));

        self::assertInstanceOf(Clang::class, CompilerFactory::createByName('clang-clang++', $platform));
        self::assertInstanceOf(Gcc::class, CompilerFactory::createByName('g++ -DNAME=clang-cl', new Linux()));

        $detected = CompilerFactory::autoDetect('clang-cl', $platform);
        self::assertInstanceOf(ClangCl::class, $detected['compiler']);
    }

    public function testFactoryRejectsClangClOffWindows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('clang-cl compiler is only supported on Windows');
        CompilerFactory::createByName('clang-cl', new Linux());
    }

    public function testCompileCommandUsesClangClCompatibleMsvcLayout(): void
    {
        $backend = new ClangCl(new Windows([], true), 'C:\\LLVM\\bin\\clang-cl.exe');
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
            '/clang:-std=c++2b',
            '/DFEATURE_X=1',
            '/wd4996',
            '/I "C:\\phpx\\include"',
        ] as $flag) {
            self::assertStringContainsString($flag, $command);
        }
        self::assertStringContainsString('/Fo' . escapeshellarg('out\\set.obj'), $command);

        foreach (['/GL', '/LTCG', '/Gy', '/Gw', '/Zc:inline', '/Zc:preprocessor', '/Fd', '/FS', '/ZI'] as $flag) {
            self::assertStringNotContainsString($flag, $command, $flag);
        }
    }

    public function testCompileOptionsOmitMsvcOnlyFlags(): void
    {
        $backend = new ClangCl(new Windows([], true));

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
        $backend = new ClangCl(new Windows());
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

    public function testUserFlagsArePassedThroughVerbatim(): void
    {
        $flags = "-I'/tmp/SDK - v2/include' -DANSWER='42 - 2' -DVALUE='x  y'";
        foreach ([new Gcc(new Linux()), new Clang(new Linux()), new Msvc(new Windows()), new ClangCl(new Windows())] as $backend) {
            self::assertStringContainsString($flags, $backend->buildCompileOptions(['cxxflags' => $flags]));
            self::assertStringContainsString($flags, $backend->buildCCompileCommand('a.c', 'a.obj', ['cflags' => $flags]));
        }
    }

    public function testDependencyFileUsesClangMakeFormatWithoutChangingTheCrt(): void
    {
        $backend = new ClangCl(new Windows());
        $options = ['dependency_file' => 'C:\\build dir\\input.obj.typephp-deps'];
        self::assertTrue($backend->supportsSourceDependencies());
        foreach (['buildCompileCommand' => 'input.cc', 'buildCCompileCommand' => 'input.c'] as $method => $file) {
            $command = $backend->$method($file, 'input.obj', $options);
            self::assertStringContainsString(' /MD ', $command);
            self::assertStringContainsString(
                ' /clang:-MD /clang:-MF ' . escapeshellarg('/clang:' . $options['dependency_file']),
                $command,
            );
            self::assertStringNotContainsString('/sourceDependencies', $command);
            $probe = $backend->$method($file, 'input.i', $options + ['preprocess_only' => true]);
            self::assertStringContainsString(' /P ', $probe);
            self::assertStringNotContainsString('/clang:-MD', $probe);
            self::assertStringNotContainsString('.typephp-deps', $probe);
        }
    }

    public function testStandardAliasesSelectTheRequestedRevision(): void
    {
        $backend = new ClangCl(new Windows());
        foreach ([
            'c++23preview' => '/clang:-std=c++2b',
            'c++23' => '/clang:-std=c++2b',
            'c++2b' => '/clang:-std=c++2b',
            'c++2c' => '/clang:-std=c++2c',
            'gnu++2c' => '/clang:-std=c++2c',
            'c++26' => '/clang:-std=c++2c',
            'c++latest' => '/std:c++latest',
            'gnu++20' => '/std:c++20',
            'c++17' => '/std:c++17',
        ] as $input => $expected) {
            $options = $backend->buildCompileOptions(['cpp_std' => $input]);
            self::assertStringContainsString(" $expected ", $options, $input);
        }
    }

    public function testUnsupportedStandardsFailBeforeCompilation(): void
    {
        $backend = new ClangCl(new Windows());
        foreach (['c++11', 'c++2d', 'c++unknown'] as $std) {
            try {
                $backend->buildCompileOptions(['cpp_std' => $std]);
                self::fail("Accepted unsupported standard $std");
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString($std, $error->getMessage());
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $backend->buildCCompileCommand('test.c', 'test.obj', ['c_std' => 'c99']);
    }

    public function testCCompileCommandUsesCStandardMappingAndKeepsCOnlyFlags(): void
    {
        $backend = new ClangCl(new Windows([], true));
        $command = $backend->buildCCompileCommand('misc.c', 'misc.obj', [
            'c_std' => 'c11',
            'cflags' => '/D_X',
            'is_zts' => true,
            'lto' => false,
        ]);

        self::assertStringContainsString('/TC', $command);
        self::assertStringContainsString('/std:c11', $command);
        self::assertStringContainsString('/D_X', $command);
        self::assertStringContainsString('/DZTS', $command);
        self::assertStringNotContainsString('/EHsc', $command);

        $gnu = $backend->buildCCompileCommand('misc.c', 'misc.obj', ['c_std' => 'gnu17']);
        self::assertStringContainsString('/std:c17', $gnu);
        $c23 = $backend->buildCCompileCommand('misc.c', 'misc.obj', ['c_std' => 'c23']);
        self::assertStringContainsString('/clang:-std=c2x', $c23);
    }

    public function testMarchFlagIsForwardedToClangClOnly(): void
    {
        $clangCl = new ClangCl(new Windows());
        self::assertStringContainsString(' -march=native', $clangCl->buildCompileOptions(['march' => 'native']));
        self::assertStringContainsString(
            ' -march=x86-64-v3',
            $clangCl->buildCCompileCommand('misc.c', 'misc.obj', ['march' => 'x86-64-v3']),
        );
        self::assertStringNotContainsString(
            '-march',
            (new Msvc(new Windows()))->buildCompileOptions(['march' => 'native']),
        );
    }

    public function testClangClLinksWithMsvcLinkerAndResponseFile(): void
    {
        $backend = new ClangCl(new Windows());
        $rsp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'typephp-clangcli-link-' . uniqid() . '.rsp';
        try {
            $command = $backend->buildLinkCommand(['a.obj', 'b c.obj'], 'out\\app.exe', [
                'response_file' => $rsp,
                'debug' => true,
                'no_console' => true,
                'library_paths' => ['C:\\phpx\\lib'],
                'libraries' => ['phpx', 'php8ts'],
                'ldflags' => '/INCREMENTAL:NO /MAP',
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
            self::assertFileExists($rsp);
            self::assertSame("a.obj\n\"b c.obj\"", file_get_contents($rsp));
        } finally {
            if (is_file($rsp)) {
                unlink($rsp);
            }
        }
    }

    public function testCompilerToolchainKeepsMsvcArchiverForClangCl(): void
    {
        $toolchain = CompilerToolchain::fromBackend(new ClangCl(new Windows()));
        self::assertSame('clang-cl', $toolchain->cCompiler);
        self::assertSame('clang-cl', $toolchain->cxxCompiler);
        self::assertSame(CompilerToolchain::ARCHIVER_MSVC, $toolchain->archiverStyle);
        self::assertStringContainsString(
            'lib',
            strtolower(basename(str_replace('\\', '/', $toolchain->archiver))),
        );
    }
}
