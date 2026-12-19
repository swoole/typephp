<?php

namespace TypePhp\Backend;

use TypePhp\Platform\Windows;

/**
 * clang-cl compiler backend for Windows.
 *
 * clang-cl is the MSVC-compatible clang driver: it uses the Microsoft ABI,
 * the MSVC-style option syntax and the MSVC linker, but it is not cl.exe.
 * Compile commands therefore reuse the MSVC layout while omitting flags that
 * only MSVC implements (/GL, /LTCG, /Gy, /Gw, /Zc:preprocessor, /Fd, /FS).
 * Linking stays on link.exe with the existing response-file flow; clang-cl
 * objects are COFF/CodeView and can be linked together with MSVC objects.
 *
 * LTO is rejected instead of being silently ignored: clang-cl treats /GL as
 * an unused argument, and link.exe does not accept /LTCG for clang-cl output.
 */
class ClangCli extends Msvc
{
    private const LTO_UNSUPPORTED_MESSAGE = 'The clang-cl backend does not support --lto (or `lto: true`): '
        . 'clang-cl ignores /GL and MSVC link.exe does not accept /LTCG for clang-cl output. '
        . 'Disable LTO or use the MSVC cl backend.';

    /**
     * GNU-style C++ standard names accepted by --cxx-std, mapped to the
     * values clang-cl understands. clang-cl silently ignores unknown /std:
     * values (for example /std:c++2c), so aliases must be resolved here.
     */
    private const CPP_STANDARD_MAP = [
        'c++98' => 'c++98',
        'c++03' => 'c++03',
        'c++11' => 'c++11',
        'c++14' => 'c++14',
        'c++17' => 'c++17',
        'c++20' => 'c++20',
        'c++23' => 'c++23preview',
        'c++2b' => 'c++23preview',
        'c++2c' => 'c++23preview',
        'c++26' => 'c++latest',
        'c++2d' => 'c++latest',
        'c++latest' => 'c++latest',
        'gnu++11' => 'c++11',
        'gnu++14' => 'c++14',
        'gnu++17' => 'c++17',
        'gnu++20' => 'c++20',
        'gnu++23' => 'c++23preview',
        'gnu++2b' => 'c++23preview',
        'gnu++2c' => 'c++23preview',
        'gnu++26' => 'c++latest',
        'gnu++latest' => 'c++latest',
    ];

    private const C_STANDARD_MAP = [
        'c11' => 'c11',
        'c17' => 'c17',
        'c23' => 'clatest',
        'c2x' => 'clatest',
        'gnu11' => 'c11',
        'gnu17' => 'c17',
        'gnu23' => 'clatest',
        'gnu2x' => 'clatest',
    ];

    public function __construct(Windows $platform, string $compilerCommand = 'clang-cl', string $linkerCommand = 'link')
    {
        parent::__construct($platform, $compilerCommand, $linkerCommand);
    }

    public function getName(): string
    {
        return 'ClangCL';
    }

    protected function getPreprocessorCompatibilityFlag(): string
    {
        // clang-cl always uses a conforming preprocessor; /Zc:preprocessor is
        // reported as an unused argument.
        return '';
    }

    protected function getDebugCompileFlags(array $config): string
    {
        // clang-cl supports /Zi but does not share the MSVC compiler PDB, so
        // /Fd and /FS are not emitted. Debug information stays in each object.
        return ' /Od /Zi';
    }

    protected function getLtoCompileFlag(): string
    {
        throw new \RuntimeException(self::LTO_UNSUPPORTED_MESSAGE);
    }

    protected function getLtoLinkFlag(): string
    {
        throw new \RuntimeException(self::LTO_UNSUPPORTED_MESSAGE);
    }

    protected function getSectionGcCompileFlags(): string
    {
        // clang-cl emits COMDAT sections itself; /Gy and /Gw are cl.exe
        // switches with no useful clang-cl equivalent here.
        return '';
    }

    protected function getMarchFlag(array $config): string
    {
        if (empty($config['march'])) {
            return '';
        }
        // clang-cl accepts the GNU driver spelling for micro-architecture
        // tuning (native, x86-64-v3, ...), matching the Clang backend.
        return ' -march=' . $config['march'];
    }

    protected function formatCppStandardFlag(string $standard): string
    {
        $normalized = strtolower(trim($standard));
        return '/std:' . (self::CPP_STANDARD_MAP[$normalized] ?? $standard);
    }

    protected function formatCStandardFlag(string $standard): string
    {
        $normalized = strtolower(trim($standard));
        return '/std:' . (self::C_STANDARD_MAP[$normalized] ?? $standard);
    }
}
