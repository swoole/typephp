<?php

namespace TypePhp\Backend;

use TypePhp\Platform\Windows;

/**
 * MSVC compiler backend implementation.
 */
class Msvc extends CompilerBackend
{
    private string $compilerCommand;
    private string $linkerCommand;

    public function __construct(Windows $platform, string $compilerCommand = 'cl', string $linkerCommand = 'link')
    {
        parent::__construct($platform);
        $this->compilerCommand = $compilerCommand;
        $this->linkerCommand = $linkerCommand;
    }

    public function getName(): string
    {
        return 'MSVC';
    }

    public function supportsSourceDependencies(): bool
    {
        return true;
    }

    private function appendDependencyFlags(string $cmd, array $options): string
    {
        if (empty($options['preprocess_only']) && !empty($options['dependency_file'])) {
            $cmd .= ' /sourceDependencies ' . escapeshellarg($options['dependency_file']);
        }
        return $cmd;
    }

    public function getCompilerCommand(): string
    {
        return $this->compilerCommand;
    }

    public function getLinkerCommand(): string
    {
        return $this->linkerCommand;
    }

    protected function buildCommonCompileFlags(array $config, bool $includeCppOptions = true): string
    {
        // Generated code/templates can exceed ordinary COFF section limits.
        $cmd = ' /bigobj';

        $cmd .= ' /utf-8' . $this->getPreprocessorCompatibilityFlag()
            . ' /DZEND_WIN32 /DPHP_WIN32 /DZEND_DEBUG=0 /DENABLE_INTSAFE_SIGNED_FUNCTIONS';

        if (!empty($config['is_zts'])) {
            $cmd .= ' /DZTS';
        }

        if (!empty($config['sanitize'])) {
            if ($config['sanitize'] === 'address' || $config['sanitize'] === 'addr') {
                $cmd .= ' /fsanitize=address';
            }
        }

        if (!empty($config['debug'])) {
            $cmd .= $this->getDebugCompileFlags($config);
        } else {
            $optimizeLevel = $config['optimize'] ?? 2;
            $optMap = [0 => '/Od', 1 => '/O1', 2 => '/O2', 3 => '/Ox'];
            $cmd .= ' ' . ($optMap[$optimizeLevel] ?? '/O2');
        }

        $cmd .= ' /W3';

        if (!empty($config['suppressed_warnings'])) {
            foreach ($config['suppressed_warnings'] as $code => $description) {
                $code = is_int($code) && $code < 100 ? $description : $code;
                $cmd .= " /wd{$code}";
            }
        }

        if (!empty($config['enable_profiler'])) {
            $cmd .= ' ' . $this->formatDefineFlag('PPROF_ON=1', '/D');
            if (!empty($config['prof_output'])) {
                $profOutput = addcslashes($config['prof_output'], "\\\"");
                $cmd .= ' ' . $this->formatDefineFlag('PROF_OUTPUT_FILE="' . $profOutput . '"', '/D');
            }
        }

        if (!empty($config['user_defines'])) {
            foreach ($config['user_defines'] as $define) {
                $cmd .= ' ' . $this->formatDefineFlag($define, '/D');
            }
        }

        if (!empty($config['lto'])) {
            $cmd .= ' ' . $this->getLtoCompileFlag();
        }

        // Match -ffunction-sections/-fdata-sections used by the other Nano
        // backends. /OPT:REF can discard an unused runtime function only when
        // MSVC emitted it as an individual COMDAT.
        if (!empty($config['section_gc'])) {
            $sectionGcFlags = $this->getSectionGcCompileFlags();
            if ($sectionGcFlags !== '') {
                $cmd .= ' ' . $sectionGcFlags;
            }
        }

        // Keep every translation unit on the same dynamic CRT. In particular,
        // source-composed Nano mixes PHP C sources with PHPX/TypePHP C++.
        $cmd .= ' /MD';

        $cmd .= $this->getMarchFlag($config);

        if ($includeCppOptions) {
            $cmd .= ' /EHsc';
            if (!empty($config['cpp_std'])) {
                $cmd .= ' ' . $this->formatCppStandardFlag($config['cpp_std']);
            }

            if (!empty($config['cxxflags'])) {
                $cxxflags = $this->sanitizeUserFlags($config['cxxflags']);
                if ($cxxflags !== '') {
                    $cmd .= ' ' . $cxxflags;
                }
            }

            if (!empty($config['forced_include'])) {
                $cmd .= ' /FI' . escapeshellarg($config['forced_include']);
            }
        } else {
            if (!empty($config['c_std'])) {
                $cmd .= ' ' . $this->formatCStandardFlag($config['c_std']);
            }
            if (!empty($config['cflags'])) {
                $cflags = $this->sanitizeUserFlags($config['cflags']);
                if ($cflags !== '') {
                    $cmd .= ' ' . $cflags;
                }
            }
        }

        $cmd .= ' /nologo';

        return $cmd;
    }

    /** Compiler flag for the conforming preprocessor; empty when it is implicit. */
    protected function getPreprocessorCompatibilityFlag(): string
    {
        return ' /Zc:preprocessor';
    }

    /** Compiler flags that emit debug information. */
    protected function getDebugCompileFlags(array $config): string
    {
        $flags = ' /Od /Zi';
        if (!empty($config['compiler_pdb'])) {
            $flags .= ' /Fd' . escapeshellarg($config['compiler_pdb']);
            // All translation units of one target share this compiler PDB.
            // Serialize writes within the target while /Fd isolates apps.
            $flags .= ' /FS';
        }
        return $flags;
    }

    /** Compiler flag enabling link-time code generation; backends without LTO throw. */
    protected function getLtoCompileFlag(): string
    {
        return '/GL';
    }

    /** Compiler flags for function/data section garbage collection (Nano). */
    protected function getSectionGcCompileFlags(): string
    {
        return '/Gy /Gw /Zc:inline';
    }

    /** Optional target CPU flag; cl.exe selects the target through its environment. */
    protected function getMarchFlag(array $config): string
    {
        return '';
    }

    /** Format a C++ standard name for this compiler driver. */
    protected function formatCppStandardFlag(string $standard): string
    {
        return '/std:' . $standard;
    }

    /** Format a C standard name for this compiler driver. */
    protected function formatCStandardFlag(string $standard): string
    {
        return '/std:' . $standard;
    }

    /** Linker flag enabling LTCG; backends without LTO throw. */
    protected function getLtoLinkFlag(): string
    {
        return '/LTCG';
    }

    public function buildCompileCommand(string $sourceFile, string $outputFile, array $options = []): string
    {
        $cmd = $this->getCompilerCommand();
        $cmd .= !empty($options['preprocess_only']) ? ' /P' : ' /c';
        $cmd .= ' ' . escapeshellarg($sourceFile);
        $cmd .= (!empty($options['preprocess_only']) ? ' /Fi' : ' /Fo') . escapeshellarg($outputFile);

        if (!empty($options['include_paths'])) {
            $cmd .= ' ' . $this->formatIncludePaths($options['include_paths']);
        }

        $cmd = $this->appendDependencyFlags($cmd, $options);
        $options['is_zts'] ??= $this->platform instanceof Windows && $this->platform->isZts();
        $cmd .= $this->buildCompileOptions($options);

        return $cmd;
    }

    /**
     * Build the compile command for C files (excludes C++-specific options).
     */
    public function buildCCompileCommand(string $sourceFile, string $outputFile, array $options = []): string
    {
        $cmd = $this->getCompilerCommand();
        $cmd .= !empty($options['preprocess_only']) ? ' /P' : ' /c';
        $cmd .= ' /TC';
        $cmd .= ' ' . escapeshellarg($sourceFile);
        $cmd .= (!empty($options['preprocess_only']) ? ' /Fi' : ' /Fo') . escapeshellarg($outputFile);

        if (!empty($options['include_paths'])) {
            $cmd .= ' ' . $this->formatIncludePaths($options['include_paths']);
        }

        // Platform macro definitions.
        $cmd = $this->appendDependencyFlags($cmd, $options);
        $cmd .= $this->buildCommonCompileFlags($options, false);

        // Note: C files do not use C++-specific options such as /EHsc or /std:c++17.

        return $cmd;
    }

    /**
     * Build the compile command for native source files.
     *
     * MSVC only supports C files (/TC); assembly and ObjC files are not supported.
     *
     * @param string $language Language identifier.
     */
    public function buildNativeCompileCommand(string $sourceFile, string $outputFile, array $options = [], string $language = ''): string
    {
        if ($language === 'c') {
            return $this->buildCCompileCommand($sourceFile, $outputFile, $options);
        }

        throw new \RuntimeException(
            "MSVC does not support compiling source file of language '{$language}': {$sourceFile}"
        );
    }

    public function buildLinkCommand(array $objectFiles, string $outputFile, array $options = []): string
    {
        $cmd = $this->getLinkerCommand();
        $cmd .= ' ' . $this->createResponseFile(
            $objectFiles,
            $outputFile,
            $options['response_file'] ?? null,
        );
        $cmd .= ' /OUT:' . escapeshellarg($outputFile);

        if (!empty($options['debug'])) {
            $cmd .= ' /PDB:' . escapeshellarg($this->getLinkPdbFile($outputFile));
        }

        if (!empty($options['library_paths'])) {
            $cmd .= ' ' . $this->formatLibraryPaths($options['library_paths']);
        }

        if (!empty($options['ldflags'])) {
            $ldflags = $this->sanitizeUserFlags($options['ldflags']);
            if ($ldflags !== '') {
                $cmd .= ' ' . $ldflags;
            }
        }

        $cmd .= $this->buildLinkOptions($options);

        if (!empty($options['libraries'])) {
            $cmd .= ' ' . $this->formatLibraries($options['libraries']);
        }

        return $cmd;
    }

    private function getLinkPdbFile(string $outputFile): string
    {
        $forwardSlash = strrpos($outputFile, '/');
        $backslash = strrpos($outputFile, '\\');
        $lastSlash = max(
            $forwardSlash === false ? -1 : $forwardSlash,
            $backslash === false ? -1 : $backslash,
        );
        $lastDot = strrpos($outputFile, '.');
        $base = $lastDot !== false && $lastDot > $lastSlash
            ? substr($outputFile, 0, $lastDot)
            : $outputFile;
        return $base . '.pdb';
    }

    /**
     * Build compile options (implements the abstract method).
     */
    public function buildCompileOptions(array $config = []): string
    {
        return $this->buildCommonCompileFlags($config, true);
    }

    /**
     * Build link options (implements the abstract method).
     */
    public function buildLinkOptions(array $config = []): string
    {
        $cmd = '';

        // Debug.
        if (!empty($config['debug'])) {
            $cmd .= ' /DEBUG';
        }

        // Windows subsystem.
        if (!empty($config['no_console'])) {
            $cmd .= ' ' . $this->platform->getSubsystemOptions(true);
        }

        // CRT configuration.
        $cmd .= ' ' . $this->platform->getCrtConfig();

        // Extension module options.
        if (!empty($config['build_mode']) && ($config['build_mode'] === 'ext' || $config['build_mode'] === 'lib')) {
            $cmd .= ' /DLL';
        }

        // nologo.
        $cmd .= ' /nologo';

        // LTO (Link Time Code Generation).
        if (!empty($config['lto'])) {
            $cmd .= ' ' . $this->getLtoLinkFlag();
        }

        if (!empty($config['section_gc'])) {
            $cmd .= ' /OPT:REF /OPT:ICF';
        }

        return $cmd;
    }

    /**
     * Compile a Windows resource file (.rc) into an object file (.res).
     *
     * Uses rc.exe (the MSVC resource compiler) to compile a .rc file into a .res file.
     * The .res file can be passed directly to link.exe as input.
     *
     * @param string $rcFile  Resource file path (.rc).
     * @param string $resFile Output resource file path (.res).
     * @return string The compile command.
     */
    public function compileResourceFile(string $rcFile, string $resFile): string
    {
        // rc.exe is the resource compiler bundled with MSVC.
        // /nologo: suppress the copyright banner.
        // /fo: specify the output file.
        $cmd = 'rc.exe /nologo';
        $cmd .= ' /fo ' . escapeshellarg($resFile);
        $cmd .= ' ' . escapeshellarg($rcFile);

        return $cmd;
    }
}
