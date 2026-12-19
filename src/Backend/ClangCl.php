<?php

namespace TypePhp\Backend;

use TypePhp\Platform\Windows;

/** LLVM's MSVC-compatible driver uses the Windows SDK, dynamic CRT and link.exe. */
final class ClangCl extends Msvc
{
    private const LTO_UNSUPPORTED_MESSAGE = 'The clang-cl backend does not support --lto with link.exe. '
        . 'Disable LTO or select the MSVC cl backend.';

    public function __construct(Windows $platform, string $compilerCommand = 'clang-cl', string $linkerCommand = 'link')
    {
        parent::__construct($platform, $compilerCommand, $linkerCommand);
    }

    public function getName(): string
    {
        return 'ClangCL';
    }

    protected function formatDependencyFlags(string $file): string
    {
        // /MD selects the dynamic CRT. Forward -MD to Clang explicitly so
        // the external object cache receives a Make depfile, also under /WX.
        return ' /clang:-MD /clang:-MF ' . escapeshellarg('/clang:' . $file);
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
        return '';
    }

    protected function getMarchFlag(array $config): string
    {
        return empty($config['march']) ? '' : ' -march=' . $config['march'];
    }

    protected function formatCppStandardFlag(string $standard): string
    {
        // Request the chosen standard even on drivers where /std:c++latest
        // selects a different revision. Unknown /std: values can be ignored.
        return match (strtolower(trim($standard))) {
            'c++17', 'gnu++17' => '/std:c++17',
            'c++20', 'gnu++20' => '/std:c++20',
            'c++23', 'c++2b', 'c++23preview', 'gnu++23', 'gnu++2b' => '/clang:-std=c++2b',
            'c++26', 'c++2c', 'gnu++26', 'gnu++2c' => '/clang:-std=c++2c',
            'c++latest', 'gnu++latest' => '/std:c++latest',
            default => throw new \InvalidArgumentException("Unsupported clang-cl C++ standard: {$standard}"),
        };
    }

    protected function formatCStandardFlag(string $standard): string
    {
        return match (strtolower(trim($standard))) {
            'c11', 'gnu11' => '/std:c11',
            'c17', 'gnu17' => '/std:c17',
            'c23', 'c2x', 'gnu23', 'gnu2x' => '/clang:-std=c2x',
            'clatest' => '/std:clatest',
            default => throw new \InvalidArgumentException("Unsupported clang-cl C standard: {$standard}"),
        };
    }
}
