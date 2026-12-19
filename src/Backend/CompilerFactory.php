<?php

namespace TypePhp\Backend;

use TypePhp\Build\ExecutableLocator;
use TypePhp\Installer\PhpBuildConfiguration;
use TypePhp\Platform\Linux;
use TypePhp\Platform\Macos;
use TypePhp\Platform\PlatformBase;
use TypePhp\Platform\Windows;

/**
 * Compiler factory.
 * Automatically creates the appropriate compiler backend based on the platform.
 */
class CompilerFactory
{
    /**
     * Create the default compiler backend.
     */
    public static function create(PlatformBase $platform): CompilerBackend
    {
        if ($platform instanceof Windows) {
            // Windows uses MSVC by default.
            return new Msvc($platform, $platform->getDefaultCompiler());
        } elseif ($platform instanceof Linux) {
            // Linux uses GCC by default.
            return new Gcc($platform, $platform->getDefaultCompiler());
        } elseif ($platform instanceof Macos) {
            // macOS uses Clang by default.
            return new Clang($platform, $platform->getDefaultCompiler());
        } else {
            throw new \RuntimeException("Unsupported platform: " . $platform->getName());
        }
    }

    /**
     * Resolve the compiler command from an explicit selection, falling back to the platform default.
     */
    public static function detectCompilerName(PlatformBase $platform, string $configuredCompiler = ''): string
    {
        return $configuredCompiler !== '' ? $configuredCompiler : $platform->getDefaultCompiler();
    }

    /**
     * Create a compiler backend of the specified type.
     */
    public static function createByName(string $compilerName, PlatformBase $platform): CompilerBackend
    {
        [$words, $index] = self::compilerWords($compilerName, $platform);
        $normalized = self::normalizeCompilerName($words[$index]);

        // clang-cl is the MSVC-compatible clang driver, not the GNU-style
        // clang++ driver handled by the Clang backend below.
        if (preg_match('/(?:^|-)clang-cl(?:-\d+)?$/', $normalized) === 1) {
            if (!$platform instanceof Windows) {
                throw new \RuntimeException("clang-cl compiler is only supported on Windows");
            }
            return new ClangCl($platform, $compilerName);
        }

        if (str_contains($normalized, 'clang')) {
            $linker = $platform instanceof Windows ? Clang::detectWindowsLinker($compilerName) : null;
            return new Clang($platform, $compilerName, $linker);
        }

        if (str_contains($normalized, 'g++') || str_contains($normalized, 'c++') || str_contains($normalized, 'gcc')) {
            return new Gcc($platform, $compilerName);
        }

        if ($normalized === 'msvc' || $normalized === 'cl') {
            if (!$platform instanceof Windows) {
                throw new \RuntimeException("MSVC compiler is only supported on Windows");
            }
            return new Msvc($platform, $compilerName);
        }

        throw new \RuntimeException("Unsupported compiler: {$compilerName}");
    }

    /**
     * Auto-detect and create the compiler and platform.
     */
    public static function autoDetect(string $compilerName = '', ?PlatformBase $platform = null): array
    {
        // Create the platform.
        $platform ??= \TypePhp\Platform\PlatformFactory::create();

        // Create the compiler.
        $compilerName = self::detectCompilerName($platform, $compilerName);
        $compiler = self::createByName($compilerName, $platform);

        return [
            'platform' => $platform,
            'compiler' => $compiler,
        ];
    }

    public static function isCommandExecutable(string $command): bool
    {
        $program = self::getCommandProgram($command);
        if ($program === '') {
            return false;
        }

        return ExecutableLocator::resolve($program) !== null;
    }

    /**
     * Whether a compiler can actually build code for the given target triple.
     *
     * gcc rejects --target outright, and a wasm-only clang (wasi-sdk is often
     * first on PATH in this project) accepts the flag but only fails once it
     * has to create a target machine, so the probe must reach code generation.
     */
    public static function supportsTarget(string $compilerName, string $target): bool
    {
        if (!self::isCommandExecutable($compilerName)) {
            return false;
        }

        $token = @tempnam(sys_get_temp_dir(), 'tpc_target_probe');
        if ($token === false) {
            return false;
        }
        $source = $token . '.c';
        $object = $token . '.o';
        if (@file_put_contents($source, "int main(void) { return 0; }\n") === false) {
            @unlink($token);
            return false;
        }

        $nullDevice = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $command = escapeshellcmd($compilerName)
            . ' ' . escapeshellarg('--target=' . $target)
            . ' -c ' . escapeshellarg($source)
            . ' -o ' . escapeshellarg($object)
            . ' >' . $nullDevice . ' 2>&1';

        $status = 0;
        @exec($command, $output, $status);

        @unlink($source);
        @unlink($object);
        @unlink($token);

        return $status === 0;
    }

    public static function getCommandProgram(string $command): string
    {
        $command = trim($command);
        if ($command === '') {
            return '';
        }

        if ($command[0] === '"' || $command[0] === "'") {
            $quote = $command[0];
            $end = strpos($command, $quote, 1);
            if ($end !== false) {
                return substr($command, 1, $end - 1);
            }
        }

        return strtok($command, " \t\r\n");
    }

    /** @return array{list<string>, int} */
    public static function compilerWords(string $command, PlatformBase $platform): array
    {
        // Split only for detection. Keep Windows path separators from being
        // interpreted as shell escapes and pass the original command to the driver.
        $words = PhpBuildConfiguration::parseShellWords(
            $platform instanceof Windows ? str_replace('\\', '/', $command) : $command,
        );
        if ($words === []) {
            throw new \RuntimeException('The compiler command is empty');
        }
        foreach ($words as $index => $word) {
            if (str_starts_with($word, '-')) {
                continue;
            }
            $name = self::normalizeCompilerName($word);
            if (preg_match('/(?:^|-)(?:clang(?:\+\+|-cl)?|g\+\+|gcc|c\+\+|cl|msvc)(?:-\d+)?$/', $name) === 1) {
                return [$words, $index];
            }
        }
        return [$words, 0];
    }

    private static function normalizeCompilerName(string $program): string
    {
        return preg_replace('/\.exe$/i', '', strtolower(basename($program)));
    }
}
