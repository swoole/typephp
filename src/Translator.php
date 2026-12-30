<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace TypePhp;

use Ajaxray\AnsiKit\AnsiTerminal;
use Ajaxray\AnsiKit\Components\Progressbar;
use MJS\TopSort\Implementations\StringSort;
use PhpParser\BuilderHelpers;
use PhpParser\ConstExprEvaluator;
use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeAbstract;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use TypePhp\Syntax\NameResolver;
use TypePhp\Transform\KeywordMethodNameNormalizer;
use TypePhp\Analysis\CompilationStatistics;
use TypePhp\Analysis\LocalClosureAnalyzer;
use TypePhp\Analysis\SsaBuilder;
use TypePhp\Optimizer\IntegerRecursion;
use TypePhp\Backend\CompilerFactory;
use TypePhp\Build\CompileOptions;
use TypePhp\Build\CompilerRuntime;
use TypePhp\Build\FileScanner;
use TypePhp\Build\IncrementalCompilationTrait;
use TypePhp\Build\NanoBuildBackend;
use TypePhp\Build\NanoSourceComposer;
use TypePhp\Build\NativeBuilder;
use TypePhp\Build\NativeCommandOptionsTrait;
use TypePhp\Build\NativeDependencyAuditor;
use TypePhp\Build\PhpBuilderConfiguration;
use TypePhp\Build\PhpSourceExtensionIndex;
use TypePhp\Build\PrecompiledHeaderManager;
use TypePhp\Build\ResourceCompilationTrait;
use TypePhp\Build\SapiApplicationLinker;
use TypePhp\Build\SapiBuildConfiguration;
use TypePhp\Build\SourceCompileQueue;
use TypePhp\Build\SourcePipelineTrait;
use TypePhp\Build\TranslationUnitSplitTrait;
use TypePhp\Build\WasmInterfaceGenerator;
use TypePhp\Config\ProjectYamlLoader;
use TypePhp\Diagnostics\CompileTimeAttributeDiagnostic;
use TypePhp\Entity\ArgInfo;
use TypePhp\Entity\ArrayInitPlan;
use TypePhp\Entity\ClassDef;
use TypePhp\Entity\ClassLikeDef;
use TypePhp\Entity\ConstantDef;
use TypePhp\Entity\EnumCaseRef;
use TypePhp\Entity\FunctionDef;
use TypePhp\Entity\InterfaceDef;
use TypePhp\Entity\InterfacePropertyDef;
use TypePhp\Entity\MethodDef;
use TypePhp\Entity\PropertyDef;
use TypePhp\Exception\Redo;
use TypePhp\Exception\Skip;
use TypePhp\Exception\SyntaxError;
use TypePhp\Exception\TestError;
use TypePhp\Generator\DefaultArgumentGenerator;
use TypePhp\Generator\LibraryImportStubGenerator;
use TypePhp\Generator\StringLiteralGenerator;
use TypePhp\Generator\Symbol;
use TypePhp\Metadata\Constants;
use TypePhp\Platform\Android;
use TypePhp\Platform\Ios;
use TypePhp\Platform\PlatformFactory;
use TypePhp\Platform\Wasi;
use TypePhp\Platform\Windows;
use TypePhp\Resolver\ClassConstantValueTrait;
use TypePhp\Resolver\Reflection;
use TypePhp\Transform\ConstantExpressionValidationVisitor;
use TypePhp\Transform\ConstructorLowering;
use TypePhp\Transform\NanoSyntaxValidationVisitor;
use TypePhp\Transform\PropertyHookLowering;
use TypePhp\Transform\RuntimeAttributeFactoryLowering;
use TypePhp\Transform\Visitor;
use TypePhp\Transform\VoidCastValidationVisitor;

use function TypePhp\StubGenerator\generateStubFile;

class Translator extends Preprocessor
{
    /** Active compiler used by the upstream-derived stub generator. */
    private static ?Translator $instance = null;

    private const string TRAIT_ORIGIN_ATTRIBUTE = 'typephp_trait_origin';
    private const string TRAIT_METHOD_ATTRIBUTE = 'typephp_trait_method';
    use DefaultArgumentGenerator;
    use IncrementalCompilationTrait;
    use NativeCommandOptionsTrait;
    use SourcePipelineTrait;
    use TranslationUnitSplitTrait;
    use ResourceCompilationTrait;
    use ClassConstantValueTrait;

    public const string VERSION = '0.12.0';
    public const string APP_NAME = 'TypePHP Compiler (AOT)';
    protected bool $hasExplicitOutput = false;

    /** Exact output stem; generated C/C++ identifiers still use targetName. */
    protected ?string $explicitOutputBasename = null;
    protected ?string $explicitOutputExtension = null;
    protected array $sourceDirs = [];
    private ?ProjectYamlLoader $projectYamlLoader = null;
    private ?NativeBuilder $nativeBuilder = null;
    protected array $ignorePaths = [];
    protected array $argInfoHeaderFiles = [];
    protected array $registerSymbols = [];

    /** Generated per-file teardown functions for persistent AST class constants. */
    protected array $releaseAstConstantFns = [];

    /** @var list<string> Cross-TU helpers called by module_init(). */
    private array $classArrayConstantInitCalls = [];

    /** @var list<string> Cross-TU helpers called by module_clean(). */
    private array $classArrayConstantCleanCalls = [];

    /** @var list<string> Forward declarations for split request-lifecycle helpers. */
    private array $classArrayConstantLifecycleDeclarations = [];
    private bool $classArrayConstantLifecycleSplit = false;

    // Windows resource file configuration (icon, version info, etc.)
    protected array $resourceConfig = [];

    /**
     * Memoized effective constant tables (constant name => constant and its
     * original declaring class/interface), keyed by lowercased class-like
     * name. See getEffectiveConstantTable().
     *
     * @var array<string, array<string, array{const: ConstantDef, origin: string}>>
     */
    private array $effectiveConstantTables = [];

    /** @var array<string, true> Class-like constants tables being constructed. */
    private array $effectiveConstantTableVisiting = [];
    protected array $globalHeaders = [
        'cstring',
        'phpx.h',
        'phpx_helper.h',
        'phpx_big_int.h',
        'phpx_big_float.h',
        'phpx_decimal.h',
        'phpx_python.h',
        'typephp_helper.h',
        'typephp_fiber_generator.h',
        'phpx_std.h',
    ];

    /**
     * @var array<string>
     */
    protected array $classCeList = [];
    protected array $classCeInfo = [];

    protected function isConstructorNativeFunction(FunctionDef $func): bool
    {
        return $func->method && str_ends_with($func->name, self::NAMESPACE_SEPARATOR . '__construct');
    }

    public function __construct(string $rootPath, ?CompilerRuntime $compilerRuntime = null)
    {
        parent::__construct($rootPath, $compilerRuntime);
        $this->climate->arguments->add(Constants::COMPILER_OPTIONS);
        $this->preprocessArgvAdvanced();
        $this->climate->arguments->parse();

        // Only read the command-line arguments here; do not apply them yet
        // (they are applied after YAML parsing). This preserves the priority:
        // command line > YAML > defaults.
        $this->internalFunctions = [];
        foreach (get_defined_functions()['internal'] as $functionName) {
            $function = Reflection::getFunction($functionName);
            if ($function !== null && Reflection::isTypePhpExtension($function->getExtensionName())) {
                continue;
            }
            $this->internalFunctions[$functionName] = true;
        }
        foreach ($this->getFuncCallConfig() as $functionName => $config) {
            if (is_array($config) && ($config['intrinsic'] ?? false)) {
                $this->internalFunctions[$functionName] = true;
            }
        }
        unset($this->internalFunctions[self::ENTRY_FUNCTION]);
        $this->internalConstants = $this->loadInternalConstants();

        // Apply this before --help/--version so informational output also
        // honours an explicitly requested plain-text mode.
        if ($this->climate->arguments->defined('no-color')) {
            $this->climate->forceAnsiOff();
        }
        if ($this->climate->arguments->defined('help')) {
            $this->showUsage();
            exit(0);
        }
        if ($this->climate->arguments->defined('version')) {
            $this->showVersion();
            exit(0);
        }

        // Detect the OS, the compiler, and (on Windows) the PHP lib files.
        $this->detectPlatform();
        self::$instance = $this;
    }

    public static function getInstance(?CompilerRuntime $runtime = null): Translator
    {
        if (self::$instance === null) {
            if ($runtime === null) {
                throw new \LogicException('The compiler runtime has not been initialized');
            }
            self::$instance = new self($runtime->installationRoot, $runtime);
        }
        return self::$instance;
    }

    protected function loadInternalConstants(): array
    {
        $groups = get_defined_constants(true);
        if (!is_array($groups)) {
            return get_defined_constants();
        }

        $constants = [];
        foreach ($groups as $groupName => $group) {
            // User constants in the compiler process belong to the compiled
            // program's runtime state and must not be expanded in the static phase.
            if (strcasecmp((string) $groupName, 'user') === 0
                || Reflection::isTypePhpExtension($groupName)
                || !is_array($group)) {
                continue;
            }
            foreach ($group as $name => $value) {
                $constants[$name] = $value;
            }
        }
        return $constants;
    }

    /**
     * Detect the OS, the compiler, and (on Windows) the PHP lib files.
     */
    protected function detectPlatform(): void
    {
        try {
            $targetPlatform = $this->climate->arguments->defined('target-platform')
                ? (string) $this->climate->arguments->get('target-platform')
                : '';
            if ($targetPlatform === 'wasm32-wasip1' || $targetPlatform === 'wasm32-wasi') {
                throw new \RuntimeException('WASI Preview 1 is not supported; use wasm32-wasip2');
            }
            if (Ios::supportsTarget($targetPlatform)) {
                if (strtoupper(substr(PHP_OS, 0, 6)) !== 'DARWIN') {
                    throw new \RuntimeException('The iOS target requires a macOS build host with Xcode');
                }
                $this->platform = new Ios();
            } elseif (Android::supportsTarget($targetPlatform)) {
                $this->platform = new Android();
            } elseif ($targetPlatform === 'wasm32-wasip2' || $targetPlatform === 'wasm32-unknown-wasip2') {
                $detectedTarget = getenv('TYPEPHP_WASI_TARGET');
                $this->platform = new Wasi(
                    is_string($detectedTarget) && $detectedTarget !== '' ? $detectedTarget : $targetPlatform,
                );
            } else {
                $this->platform = PlatformFactory::create();
            }
            // --compiler wins over the platform default; WASI keeps its own
            // default because that platform also drives --sysroot and friends.
            $this->cppCompiler = $this->platform instanceof Wasi
                ? $this->platform->getDefaultCompiler()
                : CompilerFactory::detectCompilerName($this->platform, $this->getCommandLineCompiler());

            // --full-static: libphp.a embeds musl libc, so the link must produce a
            // musl binary. That is driven by clang's --target=<arch>-unknown-linux-musl
            // plus -static -B <musl dir>, which gcc does not accept; a glibc link
            // would let musl's __libc_start_main install a thread pointer whose
            // layout does not match the linker's TLS offsets, corrupting every
            // thread-local read in PHP's ZTS globals.
            if ($this->climate->arguments->defined('full-static')) {
                $this->fullStatic = true;
                $this->cppCompiler = $this->detectFullStaticCompiler();
            }

            if ($this->platform instanceof Windows) {
                $libInfo = $this->platform->detectPhpLibs($this->getPhpDir());
                $this->windowsPhpEmbedLib = $libInfo['embed'];
                $this->windowsPhpCoreLib = $libInfo['core'];
                $this->isPhpZts = $libInfo['is_zts'];

                $this->platform = new Windows(
                    phpLibs: [$this->windowsPhpCoreLib, $this->windowsPhpEmbedLib],
                    isZts: $this->isPhpZts,
                    phpSdkPath: $this->getPhpDir() . '\SDK'
                );
            }

            $this->compilerBackend = CompilerFactory::createByName($this->cppCompiler, $this->platform);
            $backendName = $this->compilerBackend->getName();
            if ($this->platform instanceof Wasi) {
                $clangVersion = getenv('TYPEPHP_WASI_CLANG_VERSION');
                $backendName = 'LLVM Clang'
                    . (is_string($clangVersion) && $clangVersion !== '' ? " {$clangVersion}" : '');
            }
            $label = $this->platform instanceof Wasi ? 'Initialized target/toolchain' : 'Initialized platform/backend';
            $this->climate->info(
                "{$label}: {$this->platform->getName()} + {$backendName} ({$this->compilerBackend->getCompilerCommand()})"
            );
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
        }
    }

    /**
     * The compiler requested with --compiler, or '' when the flag was not given.
     */
    protected function getCommandLineCompiler(): string
    {
        if (!$this->climate->arguments->defined('compiler')) {
            return '';
        }
        return trim((string) $this->climate->arguments->get('compiler'));
    }

    /**
     * Resolve a compiler able to build the fully-static musl target.
     *
     * Only a native clang can drive --target=<arch>-unknown-linux-musl, so the
     * platform default (g++ on Linux) is never usable. --compiler is honoured
     * but never silently replaced; otherwise PATH's first clang is tried and a
     * standard location is used as a fallback — a wasm-only clang such as
     * wasi-sdk sits first on PATH in this project and would otherwise fail
     * halfway through the build with an opaque "no available targets" error.
     */
    protected function detectFullStaticCompiler(): string
    {
        $target = $this->getFullStaticTargetTriple();

        $explicit = $this->getCommandLineCompiler();
        if ($explicit !== '') {
            if (!CompilerFactory::supportsTarget($explicit, $target)) {
                $this->error(
                    "--full-static requires a clang that can target {$target}, but {$explicit} cannot.\n"
                    . '  Pass a native clang, for example: --compiler=/usr/bin/clang'
                );
            }
            return $explicit;
        }

        foreach (['clang', '/usr/bin/clang'] as $candidate) {
            if (CompilerFactory::supportsTarget($candidate, $target)) {
                return $candidate;
            }
        }

        $this->error(
            "--full-static requires a clang that can target {$target}; none was found.\n"
            . '  Install clang, or pass it explicitly, for example: --compiler=/usr/bin/clang'
        );
    }

    public function parseArgv(array $argv)
    {
        $path = null;
        for ($i = 1; $i < count($argv); $i++) {
            if ($argv[$i] === '--proxy' || $argv[$i] === '--entry') {
                ++$i;
                continue;
            }
            if (str_starts_with($argv[$i], '--proxy=')
                || str_starts_with($argv[$i], '--entry=')) {
                continue;
            }
            if ($argv[$i] !== '' && $argv[$i][0] !== '-') {
                $path = $argv[$i];
                break;
            }
        }
        if (empty($path)) {
            $this->showUsage();
            exit(1);
        }
        return $path;
    }

    public function showUsage(): void
    {
        $climate = $this->climate;
        $this->showVersion();
        $climate->br();

        global $argv;
        $cmd = $argv[0];

        $printEntries = static function (array $entries) use ($climate): void {
            $width = max(array_map(
                static fn (array $entry): int => strlen($entry[0]),
                $entries,
            ));
            foreach ($entries as [$syntax, $description]) {
                $climate->tab()->out(str_pad($syntax, $width + 2) . $description);
            }
        };

        $climate->bold('USAGE:');
        $climate->tab()->out($cmd . ' <input> [compilation options] [-- <program arguments...>]');
        $climate->tab()->out($cmd . ' <subcommand> [arguments]');
        $climate->br();

        $climate->bold('ARGUMENTS:');
        $printEntries([
            ['<input>', 'PHP file, source directory, YAML config, or native project.xml'],
            ['-- <arguments...>', 'Arguments passed to the program when used with --run'],
        ]);
        $climate->br();

        $climate->bold('SUBCOMMANDS:');
        $printEntries([
            ['--gen-python-helper <module> [--output-dir <dir>]', 'Generate a Python namespace IDE helper'],
            ['--convert-python-to-php <file.py>', 'Convert Python source to TypePHP source'],
            ['--generate-completion=bash', 'Generate a Bash completion script'],
        ]);
        $climate->br();

        $climate->bold('EXAMPLES:');
        $climate->tab()->out($cmd . ' hello.php');
        $climate->tab()->out($cmd . ' bench.php -O2');
        $climate->tab()->out($cmd . ' project/config.yml -O2');
        $climate->tab()->out($cmd . ' my-ext/ -O2 -o myapp -m ext');
        $climate->tab()->out($cmd . ' app.php -r -O2 -- --flag1 value1');
        $climate->tab()->out($cmd . ' --gen-python-helper builtins');
        $climate->br();

        $climate->bold('COMPILATION OPTIONS:');
        $printEntries([
            ['-O, --optimize <level>', 'Optimization level (0-3, default: 0)'],
            ['--profile', 'Enable performance profiling (adds -lprofiler, forces recompile)'],
            ['-d, --debug', 'Enable debug mode (disables optimizations and adds debug symbols)'],
            ['-o, --output <file>', 'Output name or path (default: input basename)'],
            ['-f, --force', 'Clear incremental caches and force a full rebuild'],
            ['-m, --mode <mode>', 'Build mode: bin, lib, or ext (default: bin)'],
            ['--sapi <target>', 'PHP SAPI target: embed (default), CLI, and/or FPM'],
            ['--entry <file>', 'PHP entry file executed by the CLI SAPI'],
            ['--php-builder[=<config>]', 'Build a private PHP runtime from source (default: {})'],
            ['-r, --run', 'Run the compiled binary after a successful build'],
            ['-j, --job <num>', 'Number of parallel compilation jobs (default: 4)'],
            ['--cxx-std <ver>', 'C++ standard version (default: c++17)'],
            ['--compiler <cmd>', 'C++ compiler command (for example /usr/bin/clang)'],
            ['--march <arch>', 'Target CPU instruction set (for example native or armv8-a)'],
            ['--target-platform <triple>', 'Cross-compilation target triple'],
            ['--wasm[=browser|component]', 'Build WASI component (default) or browser output'],
            ['--nano', 'Build a source-composed Nano application'],
            ['--full-static', 'Link fully statically against the bundled SDK'],
            ['--lto', 'Enable Link Time Optimization (-flto)'],
            ['--no-literal-strings', 'Disable literal string optimization'],
            ['--php-version <ver>', 'Accepted PHP language version (8.4-8.5, default: 8.5)'],
            ['--proxy <url>', 'Proxy URL used for network transfers'],
            ['--tree-shaking', 'Prune unreachable PHP files (bin with embed only, off by default)'],
            ['--no-progress', 'Print one compilation line per file instead of a progress bar'],
            ['--stack-size <size>', 'Windows executable stack reserve in bytes, K or M (e.g. 32M)'],
            ['--no-console', 'Hide the console window (Windows GUI applications only)'],
            ['--sanitize <type>', 'Enable a sanitizer such as address or undefined'],
            ['--build-dir <dir>', 'Directory for generated C++ and build files'],
            ['--dry', 'Generate C++ code without compiling or linking'],
            ['-I, --include-path <dir>', 'Add a C++ include directory (repeatable)'],
            ['-D, --define <macro>', 'Define a preprocessor macro (repeatable)'],
            ['--format', 'Format generated C++ code with clang-format'],
            ['-l, --link-lib <lib>', 'Link against a library (repeatable)'],
            ['-L, --link-path <dir>', 'Add a library search path (repeatable)'],
        ]);
        $climate->br();

        $climate->bold('GENERAL OPTIONS:');
        $printEntries([
            ['-h, --help', 'Show this help message'],
            ['-v, --version', 'Show the compiler version'],
            ['--no-color', 'Disable ANSI color output'],
        ]);
        $climate->br();
    }

    /**
     * Apply command-line arguments (called after YAML parsing so command-line
     * arguments take the highest priority).
     */
    protected function applyCommandLineArguments(): void
    {
        $this->applyPhpVersionCommandLineArgument();

        if ($this->climate->arguments->defined('proxy')) {
            $proxy = trim((string) $this->climate->arguments->get('proxy'));
            if ($proxy === '') {
                $this->error('Option --proxy requires a non-empty URL');
            }
            $this->downloadProxy = $proxy;
        }

        // Every native platform composes the same php-nano and PHPX runtime
        // sources directly into the output artifact.
        if ($this->climate->arguments->defined('nano')) {
            $this->nanoPolicyMode = true;
            if (NanoBuildBackend::composesRuntimeSources($this->getPlatform()->getName())) {
                $this->nanoMode = true;
                $this->noLiteralStrings = true;
                // Nano is source-composed as NTS on every native host. Do not
                // fold the build-host PHP_ZTS value into generated programs.
                $this->internalConstants['PHP_ZTS'] = false;
            }
        }

        // Optimization level
        if ($this->climate->arguments->defined('optimize')) {
            $this->optimizeLevel = $this->climate->arguments->get('optimize');
        }

        // Build mode
        if ($this->climate->arguments->defined('mode')) {
            $this->setBuildMode($this->climate->arguments->get('mode'));
        }
        if ($this->climate->arguments->defined('sapi')) {
            $this->configureSapiTargets((string) $this->climate->arguments->get('sapi'));
        }
        if ($this->climate->arguments->defined('entry')) {
            $this->configureSapiEntry(
                (string) $this->climate->arguments->get('entry'),
                getcwd() ?: $this->rootPath,
            );
        }
        if ($this->climate->arguments->defined('php-builder')) {
            try {
                $this->configurePhpBuilder(PhpBuilderConfiguration::fromCommandLine(
                    (string) $this->climate->arguments->get('php-builder'),
                ));
            } catch (\InvalidArgumentException $exception) {
                $this->error($exception->getMessage());
            }
        }

        // --full-static links the whole musl C runtime into the artifact, so it
        // only makes sense for a self-contained executable. A shared object
        // would drag a second, incompatible libc into the host process.
        if ($this->fullStatic && !$this->isBuildModeBin()) {
            $this->error(
                '--full-static is only supported in bin mode (-m bin); '
                . 'shared libraries and extensions cannot embed a C runtime.'
            );
        }

        // Debug line number
        if ($this->climate->arguments->defined('debug-line')) {
            $this->debugLine = intval($this->climate->arguments->get('debug-line'));
        }

        // Maximum number of parallel jobs
        if ($this->climate->arguments->defined('job')) {
            $this->maxJob = intval($this->climate->arguments->get('job'));
        }

        // Debug mode
        if ($this->climate->arguments->defined('debug')) {
            $this->debug = true;
        }

        // Disable literal string optimization
        if ($this->climate->arguments->defined('no-literal-strings')) {
            $this->noLiteralStrings = true;
        }

        // Enable profiling (forces recompilation of misc files so the PPROF_ON
        // macro takes effect; Linux only)
        if ($this->climate->arguments->defined('profile')) {
            if (!$this->isLinux()) {
                $this->climate->error('--profile is only supported on Linux (requires gperftools)');
                exit(1);
            }
            $this->enableProfiler = true;
        }

        // Disable the progress bar
        if ($this->climate->arguments->defined('no-progress')) {
            $this->noProgress = true;
        }

        if ($this->climate->arguments->defined('stack-size')) {
            $this->setStackSize($this->climate->arguments->get('stack-size'));
        }

        // Hide the console window
        if ($this->climate->arguments->defined('no-console')) {
            $this->noConsole = true;
        }

        // Sanitizer
        if ($this->climate->arguments->defined('sanitize')) {
            $this->sanitize = $this->climate->arguments->get('sanitize');
        }

        // C++ standard version
        if ($this->climate->arguments->defined('cxx-std')) {
            $this->cxxStd = $this->climate->arguments->get('cxx-std');
        }

        // Target CPU instruction set
        if ($this->climate->arguments->defined('march')) {
            $this->march = $this->climate->arguments->get('march');
        }

        // Cross-compilation target platform
        if ($this->climate->arguments->defined('target-platform')) {
            $this->targetPlatform = $this->climate->arguments->get('target-platform');
        }

        // Output file name/path
        if ($this->climate->arguments->defined('output')) {
            $this->setOutputPath($this->climate->arguments->get('output'));
        }

        // Build directory
        if ($this->climate->arguments->defined('build-dir')) {
            $buildDir = $this->climate->arguments->get('build-dir');
            if (!empty($buildDir)) {
                $this->setBuildDir($buildDir);
            }
        }

        // Dry-run mode
        if ($this->climate->arguments->defined('dry')) {
            $this->dryRun = true;
        }

        // User-defined C++ include paths (parsed directly from argv to support
        // multiple values)
        if ($this->hasRepeatableArgvFlag(['-I', '--include-path'])) {
            $this->userIncludePaths = $this->parseRepeatableArgv(['-I', '--include-path']);
        }
        // User-defined preprocessor macros (parsed directly from argv to support
        // multiple values)
        if ($this->hasRepeatableArgvFlag(['-D', '--define'])) {
            $this->userDefines = $this->parseRepeatableArgv(['-D', '--define']);
        }

        // Link-time optimization
        if ($this->climate->arguments->defined('lto')) {
            $this->enableLto = true;
        }

        // clang-format code formatting (disabled by default; requires explicit --format)
        if ($this->climate->arguments->defined('format')) {
            $this->enableCodeFormattingIfAvailable('--format');
        }

        // User-defined link libraries (parsed directly from argv to support
        // multiple values)
        if ($this->hasRepeatableArgvFlag(['-l', '--link-lib'])) {
            $this->linkLibs = $this->parseRepeatableArgv(['-l', '--link-lib']);
        }
        // User-defined library search paths (parsed directly from argv to support
        // multiple values)
        if ($this->hasRepeatableArgvFlag(['-L', '--link-path'])) {
            $this->linkPaths = $this->parseRepeatableArgv(['-L', '--link-path']);
        }

        if ($this->isNanoPolicyMode()) {
            if ($this->isBuildModeExt()) {
                $this->error('--nano does not support extension mode (-m ext)');
            }
            if ($this->cxxStd !== 'c++17') {
                $this->error('--nano requires the C++17 language standard');
            }
            if ($this->fullStatic) {
                $this->error('--nano already composes its runtime sources; --full-static is not applicable');
            }
            // Nano applications may consume target-owned static libraries.
            // The final executable dependency audit remains the authority on
            // whether those archives introduced an unsupported host import.
        }
    }

    protected function setStackSize(mixed $value): void
    {
        $size = is_int($value) || is_string($value) ? strtoupper(trim((string) $value)) : '';
        if (!preg_match('/^[1-9][0-9]*[KM]?$/D', $size)) {
            $this->error('stack-size must be a positive byte count or a size such as 512K or 32M');
        }
        $multiplier = str_ends_with($size, 'M') ? 1048576 : (str_ends_with($size, 'K') ? 1024 : 1);
        $digits = rtrim($size, 'KM');
        $number = (int) $digits;
        if ((string) $number !== $digits || $number > intdiv(PHP_INT_MAX, $multiplier)) {
            $this->error('stack-size is too large');
        }
        $this->stackSize = $number * $multiplier;
    }

    /** Apply this option early because YAML source conditions depend on it. */
    protected function applyPhpVersionCommandLineArgument(): void
    {
        if ($this->climate->arguments->defined('php-version')) {
            $this->setPhpVersion((string) $this->climate->arguments->get('php-version'));
        }
    }

    /**
     * Parse repeatable arguments from the raw $argv, supporting both the
     * "-X val" and "--long val" forms. CLImate's "multiple" option only keeps
     * the last value, so these must be parsed manually.
     *
     * @param string[] $flags Flags to match, e.g. ['-I', '--include-path']
     * @return string[] All collected values
     */
    protected function parseRepeatableArgv(array $flags): array
    {
        global $argv;
        $values = [];
        for ($i = 1; $i < count($argv); $i++) {
            // Exact flag match (e.g. -I, --include-path)
            if (in_array($argv[$i], $flags, true) && isset($argv[$i + 1]) && $argv[$i + 1] !== '' && $argv[$i + 1][0] !== '-') {
                $values[] = $argv[$i + 1];
                $i++; // Skip the value
            }
            // Combined form: -I/path or --include-path=/path
            elseif (!$this->isLongFlagWithEquals($argv[$i], $flags, $values)) {
                // Check short-flag combined form: -I/path
                foreach ($flags as $flag) {
                    if (strlen($flag) === 2 && $flag[0] === '-') {
                        $short = substr($flag, 1);
                        if (preg_match('/^-' . preg_quote($short, '/') . '(.+)$/', $argv[$i], $m)) {
                            $values[] = $m[1];
                        }
                    }
                }
            }
        }
        return $values;
    }

    protected function hasRepeatableArgvFlag(array $flags): bool
    {
        global $argv;

        for ($i = 1; $i < count($argv); $i++) {
            $arg = $argv[$i];
            if (in_array($arg, $flags, true)) {
                return true;
            }

            foreach ($flags as $flag) {
                if (str_starts_with($arg, $flag . '=')) {
                    return true;
                }
                if (strlen($flag) === 2 && $flag[0] === '-') {
                    $short = substr($flag, 1);
                    if (preg_match('/^-' . preg_quote($short, '/') . '(.+)$/', $arg)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Handle long flags in the --flag=value form.
     */
    private function isLongFlagWithEquals(string $arg, array $flags, array &$values): bool
    {
        foreach ($flags as $flag) {
            if (str_starts_with($flag, '--') && preg_match('/^' . preg_quote($flag, '/') . '=(.+)$/', $arg, $m)) {
                $values[] = $m[1];
                return true;
            }
        }
        return false;
    }

    private function showVersion(): void
    {
        $this->climate->bold()->out(self::APP_NAME . ' v' . self::VERSION);
    }

    private function enableCodeFormattingIfAvailable(string $source): void
    {
        $clangFormatVersion = shell_exec('clang-format --version');
        if (!empty($clangFormatVersion)) {
            $this->formatCode = true;
            return;
        }

        $this->climate->out($source . ' requested but clang-format not found, skipping formatting');
    }

    protected function formatCppCode(string $file): void
    {
        if (!$this->formatCode) {
            return;
        }

        $cmd = 'cd ' . escapeshellarg($this->rootPath) . ' && clang-format -i ' . escapeshellarg($file);
        $this->climate->info('format: ' . $this->getRelativePath($file));
        $this->climate->comment($cmd);
        shell_exec($cmd);
    }

    public function save(string $code, string $file, bool $force = false): void
    {
        $this->writeFile($file, $code, $force);
        $this->formatCppCode($file);
    }

    public function convertFile(string $file, bool $forceWrite = false): ?string
    {
        $ownsStatisticsSession = !$this->compilationStatistics->isCollecting();
        if ($ownsStatisticsSession) {
            $this->compilationStatistics->begin();
        }
        // Public embedding/test callers may prepare files directly instead of
        // using SourcePipelineTrait::prepare(). Preserve the same explicit
        // prepare -> Trait composition -> convert ordering for that API.
        $previousPhase = null;
        try {
            $this->composeTraitDeclarations(array_keys($this->preparedFileAsts));
            $this->validateNativeObjectMemberNames();
            $previousPhase = $this->enterCompilerPhase(self::PHASE_CONVERT);
            if (!$this->declarationExpressionsFinalized) {
                $this->finalizeDeclarationExpressions(array_keys($this->preparedFileAsts));
            }
            $this->finalizeMethodOverrideFlags();
            $file = realpath($file);
            $phpCode = $this->loadFile($file);
            $this->localHeaders = [];
            while (true) {
                try {
                    $cppCode = $this->doConvert($phpCode);
                    $cppFile = $this->getCppFile($file);
                    if ($this->isIncludeOnlyTranslationUnit($cppCode)) {
                        $cppCode = '';
                    }
                    $this->recordEmittedTypes($cppCode);
                    $cppCode = $this->splitLargeTranslationUnit($cppCode, $cppFile, $forceWrite);
                    if ($cppCode === '') {
                        $this->removeEmptyTranslationUnitArtifacts($cppFile);
                    } else {
                        $this->generatedProjectSources[$cppFile] = true;
                        $this->save($cppCode, $cppFile, $forceWrite);
                    }
                    // Generate the stub file, which depends on the use statements
                    // and other info collected during the convert phase.
                    $this->genStubFile($this->file);
                    return $cppCode === '' ? null : $cppFile;
                } catch (Redo $e) {
                    continue;
                }
            }
        } finally {
            if ($previousPhase !== null) {
                $this->restoreCompilerPhase($previousPhase);
            }
            if ($ownsStatisticsSession) {
                $this->compilationStatistics->finish();
            }
        }
    }

    private function isIncludeOnlyTranslationUnit(string $code): bool
    {
        foreach (preg_split('/\R/', $code) as $line) {
            $line = trim($line);
            if ($line !== '' && !str_starts_with($line, '#include ')) {
                return false;
            }
        }
        return true;
    }

    /**
     * Remove artifacts left by an earlier build when a PHP source no longer
     * emits a C++ translation unit. Trait-only files are the common case.
     */
    private function removeEmptyTranslationUnitArtifacts(string $cppFile): void
    {
        unset($this->generatedProjectSources[$cppFile]);
        $objectFile = $this->getObjectFile($cppFile);
        foreach ([$cppFile, $objectFile, $this->getMiscObjectCacheMetadataFile($objectFile)] as $artifact) {
            if (is_file($artifact) && !unlink($artifact)) {
                throw new \RuntimeException("Unable to remove stale generated artifact: {$artifact}");
            }
        }
    }

    public function getRegisterClassFunctionArgs(ClassDef|InterfaceDef $classDef): string
    {
        return implode(', ', $this->getRegisterClassFunctionCeList($classDef));
    }

    /**
     * Initialize the new Platform and Backend abstraction layers.
     * This is an incremental migration that preserves backward compatibility.
     */
    protected function initializeNewArchitecture(): void
    {
        try {
            $platform = $this->platform ?? PlatformFactory::create();
            $this->platform = $platform;

            // Auto-detect the platform and compiler
            $result = CompilerFactory::autoDetect($this->cppCompiler, $platform);
            $this->platform = $result['platform'];
            $this->compilerBackend = $result['compiler'];

            $this->climate->info(
                "Initialized new architecture: {$this->platform->getName()} + {$this->compilerBackend->getName()}"
            );
        } catch (\Exception $e) {
            // Fall back to the legacy logic if initialization fails
            $this->climate->out(
                "Failed to initialize new architecture: {$e->getMessage()}. Using legacy mode."
            );
            $this->platform = null;
            $this->compilerBackend = null;
        }
    }

    /**
     * Set the C++ compiler (read from the config file).
     */
    public function setCppCompiler(string $compiler): void
    {
        $this->cppCompiler = $compiler;
        $this->climate->info("Using compiler from config: {$this->cppCompiler}");

        // Re-initialize the Backend
        $this->initializeNewArchitecture();
    }

    public function setBuildMode(string $mode): void
    {
        $mode = strtolower(trim($mode));
        $mode = match ($mode) {
            'binary' => self::BUILD_MODE_BIN,
            'extension' => self::BUILD_MODE_EXT,
            'library', 'shared', 'dll', 'dylib', 'so' => self::BUILD_MODE_LIB,
            default => $mode,
        };

        if (!in_array($mode, [self::BUILD_MODE_BIN, self::BUILD_MODE_EXT, self::BUILD_MODE_LIB], true)) {
            $this->error("Invalid build mode `{$mode}`. Expected bin, lib, or ext.");
        }

        $this->buildMode = $mode;
    }

    public function setTargetName(string $name): void
    {
        // If a path was given (contains a directory separator), split it into
        // directory and file name.
        if (str_contains($name, '/') || str_contains($name, '\\')) {
            $this->outputDir = dirname($name);
            $name = basename($name);
        }
        $name = str_replace(['-', '*'], '_', $name);
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $name)) {
            $this->climate->red('The target name `' . $name . '` must be a valid identifier');
            exit(1);
        }
        $realTargetPath = $this->rootPath . '/' . $name;
        if (is_dir($realTargetPath)) {
            $this->climate->red('The target name `' . $name . '` must not be a directory');
            exit(1);
        }
        $this->targetName = $name;
        $this->stableIdRegistry = null;
    }

    /**
     * Set an explicit output path without using its extension in generated symbols.
     */
    public function setOutputPath(string $path): void
    {
        if (str_contains($path, '/') || str_contains($path, '\\')) {
            $this->outputDir = dirname($path);
            $path = basename($path);
        }

        $extension = pathinfo($path, PATHINFO_EXTENSION);
        if ($extension !== '') {
            $this->explicitOutputExtension = '.' . $extension;
            $path = substr($path, 0, -strlen($this->explicitOutputExtension));
        } else {
            $this->explicitOutputExtension = null;
        }

        $this->hasExplicitOutput = true;
        $this->explicitOutputBasename = $path;
        $this->setTargetName($path);
    }

    protected function getTargetFileName(): string
    {
        $targetFile = $this->explicitOutputBasename ?? $this->targetName;
        if ($this->isBuildModeLib() && !$this->isWindows() && !$this->hasExplicitOutput) {
            $targetFile = 'lib' . $targetFile;
        }

        $extension = $this->explicitOutputExtension ?? $this->getPlatform()->getTargetExtension($this->buildMode);
        if ($extension !== '' && !str_ends_with($targetFile, $extension)) {
            $targetFile .= $extension;
        }

        if ($this->outputDir !== '') {
            $targetFile = rtrim($this->outputDir, '/\\') . '/' . $targetFile;
        }

        return $targetFile;
    }

    /** @return array<string, string> */
    public function getSapiOutputFiles(): array
    {
        $base = $this->explicitOutputBasename ?? $this->targetName;
        $extension = $this->explicitOutputExtension ?? '';
        $directory = $this->outputDir === '' ? '' : rtrim($this->outputDir, '/\\') . '/';
        $multipleTargets = count($this->sapiTargets) > 1;
        $outputs = [];
        foreach ($this->sapiTargets as $target) {
            $suffix = $multipleTargets ? '-' . $target : '';
            $outputs[$target] = $directory . $base . $suffix . $extension;
        }
        return $outputs;
    }

    public function getLibraryImportStubFile(): string
    {
        $directory = $this->outputDir !== '' ? $this->outputDir : (getcwd() ?: $this->rootPath);
        return rtrim($directory, '/\\') . '/' . $this->targetName . '.stub.php';
    }

    /** @param array<string> $files */
    public function genLibraryImportStub(array $files): string
    {
        $file = $this->getLibraryImportStubFile();
        $generator = new LibraryImportStubGenerator($this->parser, $this->printer);
        $this->writeFile($file, $generator->generate($files, $this->externalImportStubFiles));
        $this->climate->info('generate library import stub: ' . $this->getRelativePath($file));
        return $file;
    }

    public function preprocessArgvAdvanced(): void
    {
        global $argv;
        $processed = [$argv[0]];

        for ($i = 1; $i < count($argv); $i++) {
            $arg = $argv[$i];
            if ($arg === '--php-builder') {
                // The configuration is optional, but CLImate otherwise treats
                // the following positional source as this option's value.
                // Explicit configurations use --php-builder="...".
                $processed[] = '--php-builder={}';
            } elseif (preg_match('/^-([a-zA-Z])(.+)$/', $arg, $matches)) {
                $option = $matches[1];
                $value = $matches[2];
                $processed[] = "-{$option}";
                $processed[] = $value;
            } elseif (preg_match('/^-([a-zA-Z]{2,})$/', $arg, $matches)) {
                $options = str_split($matches[1]);
                foreach ($options as $opt) {
                    $processed[] = "-{$opt}";
                }
            } else {
                $processed[] = $arg;
            }
        }
        $argv = $processed;
    }

    public function genDataDeclarations(string $file): void
    {
        $this->writeFile($file, $this->renderDataDeclarations());
    }

    protected function renderDataDeclarations(
        ?string $sourceFile = null,
        bool $commonOnly = false,
        bool $includeGlobals = true,
    ): string {
        $includeCommon = $sourceFile === null;
        $projectNamespace = $this->getProjectNamespace();
        $lines[] = '#include <phpx.h>';
        $lines[] = '#include <typephp_helper.h>';
        $lines[] = PHP_EOL;
        $lines[] = 'namespace ' . $projectNamespace . ' {';

        // Embedded binaries populate the CLI script fields in $_SERVER at
        // request startup, even when the source does not reference $_SERVER.
        if ($includeGlobals && $includeCommon
            && !$this->isNanoMode()
            && $this->isBuildModeBin()
            && !$this->hasGlobalVar('_SERVER')) {
            // Runtime-provided storage has no declaring PHP source.
            $this->globalVars['_SERVER'] = Type::ARRAY;
        }

        foreach ($includeGlobals ? $this->globalVars : [] as $name => $type) {
            if ($sourceFile !== null
                && $this->getGlobalDeclarationFile($name) !== $sourceFile) {
                continue;
            }
            if ($commonOnly && $this->getGlobalDeclarationFile($name) !== null) {
                continue;
            }
            $cppType = isset($this->nativeGlobalObjects[$name])
                ? $this->getNativeStorageType($this->nativeGlobalObjects[$name])
                : Type::VAR;
            $lines[] = 'extern THREAD_LOCAL ' . $cppType . ' ' . $this->escapeGlobalVar($name) . ';';
        }
        foreach ($includeGlobals ? $this->nativeStaticInitializers : [] as $name => $_) {
            if ($sourceFile !== null
                && ($this->nativeStaticInitializerDeclInFile[$name] ?? null) !== $sourceFile) {
                continue;
            }
            if ($commonOnly && isset($this->nativeStaticInitializerDeclInFile[$name])) {
                continue;
            }
            $lines[] = 'extern THREAD_LOCAL bool ' . $this->escapeGlobalVar($name) . ';';
        }

        if (!$commonOnly) {
            foreach ($this->constants as $name => $constant) {
                if ($sourceFile !== null && ($constant->sourceFile ?? '') !== $sourceFile) {
                    continue;
                }
                $lines[] = 'extern ' . $constant->type . ' ' . $name . ';';
            }
        }

        if ($includeCommon) {
            $pythonModuleDeclarations = $this->genPythonModuleDataDeclarations();
            if ($pythonModuleDeclarations !== '') {
                $lines[] = $pythonModuleDeclarations;
            }

            $lines[] = 'enum class RequestClassId : uint32_t {};';
            $lines[] = 'enum class PersistentClassId : uint32_t {};';
            $lines[] = 'enum class RequestFuncId : uint32_t {};';
            $lines[] = 'enum class PersistentFuncId : uint32_t {};';
            $lines[] = 'enum class PersistentPropertyId : uint32_t {};';
            $lines[] = 'enum class PropertyCacheId : uint32_t {};';
            $lines[] = 'enum class MethodCallCacheId : uint32_t {};';
            $lines[] = 'enum class FunctionCallCacheId : uint32_t {};';
            $lines[] = 'enum class FunctionResolutionCacheId : uint32_t {};';

            $lines[] = 'zend_class_entry *get_class(RequestClassId class_id, const php::Str &class_name);';
            $lines[] = 'zend_function *get_func(RequestFuncId func_id, const php::Str &func_name);';
            $lines[] = 'zend_function *get_method(RequestFuncId func_id, const php::Str &method_name, RequestClassId class_id, const php::Str &class_name);';
            $lines[] = 'zend_class_entry *get_persistent_class(PersistentClassId class_id, const php::Str &class_name);';
            $lines[] = 'zend_function *get_persistent_func(PersistentFuncId func_id, const php::Str &func_name);';
            $lines[] = 'zend_function *get_persistent_method(PersistentFuncId func_id, const php::Str &method_name, PersistentClassId class_id, const php::Str &class_name);';
            $lines[] = 'uint32_t get_persistent_prop(PersistentPropertyId prop_id, const php::Str &prop_name, const php::Str &class_name);';
            $lines[] = 'php::PropertyCacheSlot &get_property_cache(PropertyCacheId cache_id) noexcept;';
            $lines[] = 'php::MethodCallCacheSlot &get_method_call_cache(MethodCallCacheId cache_id) noexcept;';
            $lines[] = 'php::FunctionCallCacheSlot &get_function_call_cache(FunctionCallCacheId cache_id) noexcept;';
            $lines[] = 'uint8_t &get_function_resolution_cache(FunctionResolutionCacheId cache_id) noexcept;';
            $lines[] = 'php::Var *get_literal_array(uint32_t index) noexcept;';
        }

        if ($includeCommon && $this->literalStrings) {
            $lines[] = 'ZEND_ATTRIBUTE_CONST ' . Type::STR . ' &'
                . self::LITERAL_STRING_GETTER . '(uint32_t index) noexcept;';
        }

        if (!$commonOnly) {
            foreach ($this->getClassLikesWithConstants() as $classDef) {
                if ($sourceFile !== null && $classDef->sourceFile !== $sourceFile) {
                    continue;
                }
                foreach ($classDef->constants as $constant) {
                    if ($constant->type === Type::ARRAY) {
                        $constName = $this->getNativeClassConstName($constant->name, $classDef->namespace, $classDef->name);
                        $lines[] = 'extern THREAD_LOCAL ' . Type::VAR . ' ' . $constName . ';' . PHP_EOL;
                    }
                }
            }
        }

        $lines[] = '}  // namespace ' . $projectNamespace;
        $lines[] = 'using namespace ' . $projectNamespace . ';';

        return implode(PHP_EOL, $lines) . PHP_EOL . PHP_EOL;
    }

    public function genExtension(): string
    {
        $previousPhase = $this->enterCompilerPhase(self::PHASE_CONVERT);
        try {
            return $this->doGenExtension();
        } finally {
            $this->restoreCompilerPhase($previousPhase);
        }
    }

    /** Generate the VM-less executable entry used by the Composer php-nano runtime. */
    public function genNanoEntrypoint(): string
    {
        if (!$this->isNanoMode()) {
            throw new \LogicException('Nano entry generation requires Nano mode');
        }
        if (!$this->hasFunction(self::ENTRY_FUNCTION)) {
            throw new \RuntimeException('A Nano executable must define main()');
        }

        $entry = $this->getFunction(self::ENTRY_FUNCTION);
        if (count($entry->argInfoList) !== 0 && count($entry->argInfoList) !== 2) {
            throw new \RuntimeException('Nano main() accepts either no parameters or (int $argc, array $argv)');
        }
        if (!in_array($entry->returnType, [Type::INT, Type::VOID], true)) {
            throw new \RuntimeException('Nano main() must return int or void');
        }
        $file = $this->getBuildDir() . '/nano-entry-' . $this->targetName . '.cc';
        $call = count($entry->argInfoList) === 2
            ? 'php_main(php::global("argc").toInt(), php::global("argv").toArray())'
            : 'php_main()';
        $entryCall = $entry->returnType === Type::VOID
            ? $call . ';' . PHP_EOL . '    return 0;'
            : 'return static_cast<int>(' . $call . ');';
        $entryHeader = $this->declarationHeaderFiles[$entry->sourceFile]
            ?? 'php_' . $this->targetName . '_func_decl.h';
        $code = '#include <' . $entryHeader . '>' . PHP_EOL . PHP_EOL;
        $code .= 'extern "C" int typephp_nano_project_main() {' . PHP_EOL;
        $code .= '    ' . $entryCall . PHP_EOL;
        $code .= '}' . PHP_EOL;

        $this->writeFile($file, $code);
        $this->generatedProjectSources[$file] = true;
        return $file;
    }

    public function genSapiInternalFunctions(): string
    {
        if (!$this->isSapiBuild() || $this->sapiPhpBuildDirectory === null) {
            throw new \LogicException('SAPI internal module generation requires a prepared PHP build');
        }
        $source = $this->sapiPhpBuildDirectory . '/main/internal_functions_cli.c';
        $code = is_file($source) ? file_get_contents($source) : false;
        if (!is_string($code)) {
            throw new \RuntimeException("Private PHP build did not generate {$source}");
        }

        $table = 'static zend_module_entry * const php_builtin_extensions[] = {';
        if (substr_count($code, $table) !== 1) {
            throw new \RuntimeException('Cannot locate PHP built-in extension table in ' . $source);
        }
        $modulePointer = $this->getSapiModulePointerName();
        $code = str_replace(
            $table,
            'extern zend_module_entry *' . $modulePointer . ';' . PHP_EOL . PHP_EOL . $table,
            $code,
        );
        $registration = 'return php_register_extensions(php_builtin_extensions, EXTCOUNT);';
        $replacement = 'if (php_register_extensions(php_builtin_extensions, EXTCOUNT) != SUCCESS) {' . PHP_EOL
            . "\t\treturn FAILURE;" . PHP_EOL
            . "\t}" . PHP_EOL
            . "\treturn zend_register_internal_module({$modulePointer}) == NULL ? FAILURE : SUCCESS;";
        if (substr_count($code, $registration) !== 1) {
            throw new \RuntimeException('Cannot adapt PHP internal extension registration in ' . $source);
        }
        $code = str_replace($registration, $replacement, $code);

        $output = $this->getBuildDir() . '/sapi-internal-functions-' . $this->targetName . '.c';
        $this->writeFile($output, $code);
        $this->generatedProjectSources[$output] = true;
        return $output;
    }

    private function getSapiModulePointerName(): string
    {
        return 'typephp_sapi_module_' . $this->getModuleName();
    }

    /** @return array{declarations: string, registration: string} */
    private function genTraitMetadataCode(): array
    {
        if ($this->isWasiTarget()) {
            return ['declarations' => '', 'registration' => ''];
        }

        $entries = [];
        foreach ($this->symbols->classes() as $classDef) {
            $isTrait = $classDef->trait !== null;
            if (!$isTrait && ($classDef->nativeObject || $classDef->usedTraits === [])) {
                continue;
            }
            $entries[] = [
                'name' => $classDef->getNamespacedName(false),
                'traits' => array_values(array_unique($classDef->usedTraits)),
                'isTrait' => $isTrait,
            ];
        }
        if ($entries === []) {
            return ['declarations' => '', 'registration' => ''];
        }

        $code = '// TypePHP compile-time trait-use metadata' . PHP_EOL;
        foreach ($entries as $index => $entry) {
            if ($entry['traits'] === []) {
                continue;
            }
            $traits = array_map(
                fn (string $trait): string => 'std::string_view{"' . $this->escapeString($trait) . '"}',
                $entry['traits'],
            );
            $code .= 'static constexpr std::string_view php_trait_metadata_traits_' . $index . '[] = {'
                . implode(', ', $traits) . '};' . PHP_EOL;
        }
        $code .= 'static constexpr typephp_trait_metadata_entry php_trait_metadata[] = {' . PHP_EOL;
        foreach ($entries as $index => $entry) {
            $traitPointer = $entry['traits'] === [] ? 'nullptr' : 'php_trait_metadata_traits_' . $index;
            $code .= $this->getIndent() . '{std::string_view{"' . $this->escapeString($entry['name']) . '"}, '
                . $traitPointer . ', ' . count($entry['traits']) . ', '
                . ($entry['isTrait'] ? 'true' : 'false') . '},' . PHP_EOL;
        }
        $code .= '};' . PHP_EOL . PHP_EOL;

        return [
            'declarations' => $code,
            'registration' => 'typephp_register_trait_metadata(module_number, php_trait_metadata, '
                . count($entries) . ')',
        ];
    }

    private function doGenExtension(): string
    {
        if ($this->isBuildModeBin() && $this->hasSapi('embed')) {
            if (!$this->hasFunction(self::ENTRY_FUNCTION)) {
                $this->climate->red('The Embed SAPI requires a global `main()` function');
                exit(1);
            }
        }
        $file = $this->getBuildDir() . '/extension-' . $this->targetName . '.cc';
        sort($this->argInfoHeaderFiles, SORT_STRING);
        sort($this->registerSymbols, SORT_STRING);
        sort($this->releaseAstConstantFns, SORT_STRING);
        $this->localHeaders = $this->argInfoHeaderFiles;
        // Stubs have native implementations, but still need local Zend
        // callbacks. Generate these before sizing caches/rendering literals:
        // parameter validation may allocate additional stable cache IDs.
        $stubWrapperCode = $this->genStubWrappers();
        $importLibraries = [];
        foreach (array_keys($this->externalImportStubFiles) as $stubFile) {
            $importLibraries[$this->getExternalImportLibraryName($stubFile)] = true;
        }
        $importLibraries = array_keys($importLibraries);
        sort($importLibraries, SORT_STRING);
        // genExtension() is also a public code-generation entry used directly
        // by tooling and tests, outside SourcePipelineTrait::convert(). Keep the
        // whole-program property-default invariant local to the consumer too.
        $this->finalizeRuntimePropertyDefaults();
        $this->genClassCeList();
        // Clean incremental metadata is restored in source-path order, while a
        // full conversion discovers globals in dependency order. Definitions,
        // request registration and cleanup have no ordering dependency, so use
        // one canonical order and keep extension-*.cc byte-stable across both.
        $extensionGlobalVars = $this->globalVars;
        ksort($extensionGlobalVars, SORT_STRING);
        $this->indentLevel++;

        $code = $this->genExtensionIncludeHeaderFiles();
        // Only the generated module entry allocates request-cache storage.
        // Keep <new> out of the shared PCH dependency set used by every source.
        $code .= '#include <new>' . PHP_EOL;
        $nativeStatics = $this->nativeStaticProperties($this->getNativeObjectClassesInDeclarationOrder());
        $staticContainers = array_filter(
            $nativeStatics,
            fn (PropertyDef $property): bool => $this->isNativePointerClass($property->stdContainer['class'] ?? ''),
        );
        if ($staticContainers !== []) {
            $code .= '#include <typephp_native_static.h>' . PHP_EOL;
        }

        if ($this->isSapiBuild()) {
            $code .= '#include <typephp_opcode_table.h>' . PHP_EOL;
        }
        if ($this->isBuildModeEmbed() && !$this->isNanoMode()
            && (!$this->isSapiBuild() || $this->hasSapi('embed'))) {
            $code .= '#include <typephp_runtime.h>' . PHP_EOL;
            if ($this->embeddedFiles === [] && $this->embeddedOpcodeFiles === []) {
                // The runtime still calls these hooks; keep empty builds in this translation unit.
                $code .= 'extern "C" void typephp_opcode_table_install(void) {}' . PHP_EOL;
                $code .= 'extern "C" void typephp_opcode_table_uninstall(void) {}' . PHP_EOL;
                $code .= 'extern "C" void typephp_opcode_table_request_startup(void) {}' . PHP_EOL;
                $code .= 'extern "C" void typephp_opcode_table_request_shutdown(void) {}' . PHP_EOL;
            }
        }

        if ($this->isBuildModeLib() && !$this->isWindows()) {
            // PHPX's embedded runtime references this CLI-only symbol even when main() is disabled.
            $code .= 'extern "C" void save_ps_args(int, char **) {}' . PHP_EOL;
        }

        if (!$this->isNanoMode()
            && $this->isBuildModeBin()
            && !$this->isWasiTarget()
            && !$this->isIosTarget()) {
            $cliHeaders = [
                '#include "php_cli_process_title.h"',
                '#include "php_cli_process_title_arginfo.h"',
            ];
            $code .= 'extern "C" {' . PHP_EOL;
            $code .= implode(PHP_EOL, $cliHeaders) . PHP_EOL;
            $code .= '}' . PHP_EOL;
        }

        $threadSymbols = [];
        if ($this->usesThreads) {
            foreach ($this->threadEntries as $entries) {
                foreach ($entries as $symbol) {
                    if (isset($threadSymbols[$symbol]) || $this->hasFunction($symbol)) {
                        throw new \RuntimeException('Conflicting thread entry: ' . $symbol);
                    }
                    $threadSymbols[$symbol] = $symbol;
                }
            }
            sort($threadSymbols, SORT_STRING);
            $code .= $this->threadDeclarations($threadSymbols);
        }
        $projectNamespace = $this->getProjectNamespace();
        foreach ($importLibraries as $library) {
            $code .= 'extern "C" TYPEPHP_SYMBOL_IMPORT zend_result typephp_' . $library
                . '_library_request_startup();' . PHP_EOL;
            $code .= 'extern "C" TYPEPHP_SYMBOL_IMPORT void typephp_' . $library
                . '_library_request_shutdown();' . PHP_EOL;
        }
        $code .= 'namespace ' . $projectNamespace . ' {' . PHP_EOL . PHP_EOL;

        $code .= "// global vars \n";
        foreach ($extensionGlobalVars as $name => $type) {
            $cppType = isset($this->nativeGlobalObjects[$name])
                ? $this->getNativeStorageType($this->nativeGlobalObjects[$name])
                : Type::VAR;
            $code .= 'THREAD_LOCAL ' . $cppType . ' ' . $this->escapeGlobalVar($name)
                . (isset($this->nativeGlobalObjects[$name]) ? ' = nullptr' : '') . ';' . PHP_EOL;
        }
        foreach ($this->nativeStaticInitializers as $name => $_) {
            $code .= 'THREAD_LOCAL bool ' . $this->escapeGlobalVar($name) . ' = false;' . PHP_EOL;
        }

        $code .= "// class register functions \n";
        foreach ($this->classCeList as $ce) {
            // These slots are consumed only by the module-entry translation
            // unit. Generated project sources resolve classes through the
            // request/persistent cache accessors instead, so exposing one
            // linkable data symbol per class is unnecessary.
            $code .= 'static zend_class_entry *' . $ce . ' = nullptr;' . PHP_EOL;
        }

        $code .= "// request-local caches \n";
        // Keep only one pointer in ELF TLS. Large generated TLS arrays can
        // exceed AArch64's static TLS addressing range when Opcache JIT is
        // enabled, while the cache entries themselves have request lifetime.
        // Ensure each array has at least one element to remain valid C++ when
        // a project does not use that cache kind.
        $code .= 'struct php_request_cache_storage final {' . PHP_EOL;
        $code .= $this->getIndent() . 'php_request_cache_storage() = default;' . PHP_EOL;
        $code .= $this->getIndent() . 'php_request_cache_storage(const php_request_cache_storage &) = delete;' . PHP_EOL;
        $code .= $this->getIndent() . 'php_request_cache_storage(php_request_cache_storage &&) = delete;' . PHP_EOL;
        $code .= $this->getIndent() . 'php_request_cache_storage &operator=(const php_request_cache_storage &) = delete;' . PHP_EOL;
        $code .= $this->getIndent() . 'php_request_cache_storage &operator=(php_request_cache_storage &&) = delete;' . PHP_EOL;
        $code .= $this->getIndent() . 'zend_class_entry *' . self::CLASS_MAP . '['
            . max(1, $this->getStableIdRegistry()->capacity('request-class')) . ']{};' . PHP_EOL;
        $code .= $this->getIndent() . 'zend_function *' . self::FUNC_MAP . '['
            . max(1, $this->getStableIdRegistry()->capacity('request-function')) . ']{};' . PHP_EOL;
        $code .= $this->getIndent() . 'php::PropertyCacheSlot property_cache_map['
            . max(1, $this->getStableIdRegistry()->capacity('property-access')) . ']{};' . PHP_EOL;
        $code .= $this->getIndent() . 'php::MethodCallCacheSlot method_call_cache_map['
            . max(1, $this->getStableIdRegistry()->capacity('method-call')) . ']{};' . PHP_EOL;
        $code .= $this->getIndent() . 'php::FunctionCallCacheSlot function_call_cache_map['
            . max(1, $this->getStableIdRegistry()->capacity('function-call')) . ']{};' . PHP_EOL;
        $code .= $this->getIndent() . 'uint8_t function_resolution_cache_map['
            . max(1, $this->getStableIdRegistry()->capacity('function-resolution')) . ']{};' . PHP_EOL;
        $code .= $this->getIndent() . 'php::Var literal_array_map['
            . max(1, $this->getStableIdRegistry()->capacity('literal-array')) . '];' . PHP_EOL;
        // Native static slots have no Zend property offset or symbol-table
        // entry. Request storage owns ordinary PHPX values and scalar defaults.
        foreach ($nativeStatics as $symbol => $property) {
            if (!isset($staticContainers[$symbol])) {
                $code .= $this->getIndent() . $this->getNativeObjectPropertyType($property) . ' ' . $symbol . '{};' . PHP_EOL;
            }
        }
        $code .= '};' . PHP_EOL;
        $code .= 'static THREAD_LOCAL php_request_cache_storage *php_request_cache = nullptr;' . PHP_EOL;
        foreach ($nativeStatics as $symbol => $property) {
            $type = $this->getNativeObjectPropertyType($property);
            $slot = 'php_request_cache->' . $symbol;
            if (isset($staticContainers[$symbol])) {
                $code .= 'static THREAD_LOCAL php::NativeStaticContainer<' . $type . '> ' . $symbol . ';' . PHP_EOL;
                $slot = $symbol . '.get()';
            }
            $code .= $type . ' &get_' . $symbol . '() { return ' . $slot . '; }' . PHP_EOL;
        }
        if ($this->isBuildModeLib()) {
            // A dependency can be shared by several consumers (including a
            // diamond of libraries). Its request state has one owner per edge.
            $code .= 'static THREAD_LOCAL uint32_t php_request_users = 0;' . PHP_EOL;
        }

        $code .= "// class entry \n";
        // Internal/compiled symbols have module lifetime. They are initialized
        // lazily after PHP startup, so disable_functions/disable_classes have
        // already finalized the runtime tables. ZTS publishes them atomically.
        $code .= 'static php::PersistentCacheSlot<zend_class_entry *> ' . self::PREFIX . self::PERSISTENT_CLASS_MAP . '[' . max(1, $this->getStableIdRegistry()->capacity('persistent-class')) . ']{};' . PHP_EOL;

        $code .= "// func \n";
        $code .= 'static php::PersistentCacheSlot<zend_function *> ' . self::PREFIX . self::PERSISTENT_FUNC_MAP . '[' . max(1, $this->getStableIdRegistry()->capacity('persistent-function')) . ']{};' . PHP_EOL;

        $code .= $this->genPythonModuleStorage();

        $code .= "// property \n";
        // No dynamic propMap: the property offset cache only covers declared
        // properties of compiled/built-in classes (see getPropertyId).
        $code .= 'static php::PersistentCacheSlot<uint32_t> ' . self::PREFIX . self::PERSISTENT_PROP_MAP . '[' . max(1, $this->getStableIdRegistry()->capacity('persistent-property')) . ']{};' . PHP_EOL;
        $code .= "// functions \n";

        $code .= <<<'CODE'
php::Var *get_literal_array(uint32_t index) noexcept {
    return php_request_cache == nullptr ? nullptr : &php_request_cache->literal_array_map[index];
}

zend_class_entry *get_class(RequestClassId class_id, const php::Str &class_name) {
    const auto index = static_cast<uint32_t>(class_id);
    auto &slot = php_request_cache->class_map[index];
    if (UNEXPECTED(slot == nullptr)) {
        slot = php::getClassEntrySafe(class_name);
    }
    return slot;
}

zend_function *get_func(RequestFuncId func_id, const php::Str &func_name) {
    const auto index = static_cast<uint32_t>(func_id);
    auto &slot = php_request_cache->func_map[index];
    if (UNEXPECTED(slot == nullptr)) {
        slot = php::getFunction(func_name);
    }
    return slot;
}

zend_function *get_method(RequestFuncId func_id, const php::Str &method_name, RequestClassId class_id, const php::Str &class_name) {
    const auto index = static_cast<uint32_t>(func_id);
    auto &slot = php_request_cache->func_map[index];
    if (UNEXPECTED(slot == nullptr)) {
        auto ce = get_class(class_id, class_name);
        slot = php::getMethod(ce, method_name);
    }
    return slot;
}

zend_class_entry *get_persistent_class(PersistentClassId class_id, const php::Str &class_name) {
    const auto index = static_cast<uint32_t>(class_id);
    return php::getPersistentCache(php_persistent_class_map[index], [&]() {
        return php::getClassEntrySafe(class_name);
    });
}

zend_function *get_persistent_func(PersistentFuncId func_id, const php::Str &func_name) {
    const auto index = static_cast<uint32_t>(func_id);
    return php::getPersistentCache(php_persistent_func_map[index], [&]() {
        return php::getFunction(func_name);
    });
}

zend_function *get_persistent_method(PersistentFuncId func_id, const php::Str &method_name, PersistentClassId class_id, const php::Str &class_name) {
    const auto index = static_cast<uint32_t>(func_id);
    return php::getPersistentCache(php_persistent_func_map[index], [&]() {
        auto ce = get_persistent_class(class_id, class_name);
        return php::getMethod(ce, method_name);
    });
}

uint32_t get_persistent_prop(PersistentPropertyId prop_id, const php::Str &prop_name, const php::Str &class_name) {
    const auto index = static_cast<uint32_t>(prop_id);
    auto value = php::getPersistentCache(php_persistent_property_map[index], [&]() {
        return php::getPropertyOffset(class_name, prop_name) + 1024;
    });
    return value - 1024;
}

php::PropertyCacheSlot &get_property_cache(PropertyCacheId cache_id) noexcept {
    return php_request_cache->property_cache_map[static_cast<uint32_t>(cache_id)];
}

php::MethodCallCacheSlot &get_method_call_cache(MethodCallCacheId cache_id) noexcept {
    return php_request_cache->method_call_cache_map[static_cast<uint32_t>(cache_id)];
}

php::FunctionCallCacheSlot &get_function_call_cache(FunctionCallCacheId cache_id) noexcept {
    return php_request_cache->function_call_cache_map[static_cast<uint32_t>(cache_id)];
}

uint8_t &get_function_resolution_cache(FunctionResolutionCacheId cache_id) noexcept {
    return php_request_cache->function_resolution_cache_map[static_cast<uint32_t>(cache_id)];
}
CODE;
        $code .= "\n\n";

        $code .= $this->genPythonModuleGetter();

        $code .= "// literal strings \n";
        if ($this->literalStrings) {
            $literalArrayCode = 'static ' . Type::STR . ' ' . self::LITERAL_STRINGS . '[] = {' . PHP_EOL;
            $strings = new StringLiteralGenerator();
            foreach ($this->literalStrings as $str => $index) {
                // PHP converts canonical integer-string array keys (for
                // example "0" and "-1") to int. literalStrings only accepts
                // strings, so restore the original key type at this boundary.
                $value = $strings->emit((string) $str, self::LITERAL_STRINGS . '_bytes_' . $index);
                $literalArrayCode .= Type::STR . '{ZEND_STRL(' . $value . '), true}, // [' . $index . ']' . PHP_EOL;
            }
            $literalArrayCode .= '};' . PHP_EOL . PHP_EOL;
            $code .= $strings->declarations() . $literalArrayCode;
            $code .= 'ZEND_ATTRIBUTE_CONST ' . Type::STR . ' &'
                . self::LITERAL_STRING_GETTER . '(uint32_t index) noexcept {' . PHP_EOL;
            $code .= $this->getIndent() . 'return ' . self::LITERAL_STRINGS . '[index];' . PHP_EOL;
            $code .= '}' . PHP_EOL . PHP_EOL;
        } else {
            $code .= PHP_EOL;
        }

        $code .= '}  // namespace ' . $projectNamespace . PHP_EOL . PHP_EOL;

        $code .= "// native/import stub callbacks \n";
        $code .= $stubWrapperCode;

        $code .= "// default argument values \n";
        $code .= $this->genDefaultArgumentHelperDefinitions();

        $code .= 'namespace ' . $projectNamespace . ' {' . PHP_EOL . PHP_EOL;
        $code .= "// constants \n";
        foreach ($this->constants as $name => $const) {
            $code .= $const->type . ' ' . $name . ";\n";
        }

        $code .= "// class \n";
        $code .= $this->genRequestArrayDefaultStorage();
        foreach ($this->getClassLikesWithConstants() as $classDef) {
            if ($classDef instanceof ClassDef
                && !$classDef->nativeObject
                && !$classDef->trait
                && !$classDef->enum
            ) {
                if ($classDef->requireCtor) {
                    $code .= 'static zend_object* (*create_object_' . $classDef->getNamespacedName()
                        . ")(zend_class_entry *class_type);\n";
                }
                $code .= 'static zend_object_handlers property_handlers_' . $classDef->getNamespacedName() . ";\n";
            }
            foreach ($classDef->constants as $constant) {
                if ($constant->type === Type::ARRAY) {
                    $constName = $this->getNativeClassConstName($constant->name, $classDef->namespace, $classDef->name);
                    $code .= 'THREAD_LOCAL ' . Type::VAR . ' ' . $constName . ";\n";
                }
            }
        }
        $code .= $this->genRequestArrayDefaultInitializers();

        if ($this->classArrayConstantLifecycleDeclarations !== []) {
            $code .= "// split request-lifecycle helpers\n";
            $code .= implode(PHP_EOL, $this->classArrayConstantLifecycleDeclarations)
                . PHP_EOL . PHP_EOL;
        }

        $traitMetadata = $this->genTraitMetadataCode();
        $code .= $traitMetadata['declarations'];

        $processTitleFunctions = '';
        if (!$this->isNanoMode()
            && $this->isBuildModeBin()
            && !$this->isWasiTarget()
            && !$this->isIosTarget()) {
            $processTitleFunctions .= $this->getIndent()
                . "PHP_FE(cli_set_process_title,        arginfo_cli_set_process_title)\n";
            $processTitleFunctions .= $this->getIndent()
                . "PHP_FE(cli_get_process_title,        arginfo_cli_get_process_title)\n";
        }

        $projectFunctions = '';
        if ($threadSymbols !== []) {
            $code .= "ZEND_BEGIN_ARG_INFO_EX(arginfo_typephp_thread, 0, 0, 0)\n"
                . "    ZEND_ARG_VARIADIC_INFO(0, slots)\nZEND_END_ARG_INFO()\n";
            foreach ($threadSymbols as $symbol) {
                $projectFunctions .= '    ZEND_RAW_FENTRY("' . $symbol . '", ZEND_FN(' . $symbol
                    . '), arginfo_typephp_thread, ZEND_ACC_STRICT_TYPES, NULL, NULL)' . PHP_EOL;
            }
        }
        foreach ($this->symbols->functions() as $functionDef) {
            if ($functionDef->attributeFactory) {
                continue;
            }
            if ($this->isBuildModeExt() and $functionDef->name === self::ENTRY_FUNCTION) {
                continue;
            }
            if ($functionDef->method) {
                continue;
            }
            if ($this->functionRequiresNativeAbi($functionDef)) {
                continue;
            }
            $fullName = $functionDef->getNamespacedName();
            $zifName = $this->escapeZendFnName($fullName);
            // TypePHP is always strict. Store the flag in the registered
            // zend_function instead of rewriting shared metadata on every call.
            $projectFunctions .= $this->getIndent() . 'ZEND_RAW_FENTRY("' . $this->escapeString($fullName)
                . '", ZEND_FN(' . $zifName . '), arginfo_' . $zifName
                . ', ZEND_ACC_STRICT_TYPES, NULL, NULL)' . PHP_EOL;
        }
        $code .= "// clang-format off\n";
        $code .= "static const zend_function_entry ext_functions[] = {\n";
        $code .= $processTitleFunctions;
        $code .= $projectFunctions;
        $code .= $this->getIndent() . "ZEND_FE_END\n};\n// clang-format on" . PHP_EOL . PHP_EOL;
        if ($this->isSapiBuild() && $processTitleFunctions !== '') {
            // PHP CLI already registers these functions, while FPM does not
            // provide their implementation. The SAPI module therefore uses a
            // table containing project functions only. Embed keeps the
            // original process-title API through ext_functions.
            $code .= "// clang-format off\n";
            $code .= "static const zend_function_entry sapi_ext_functions[] = {\n";
            $code .= $projectFunctions;
            $code .= $this->getIndent() . "ZEND_FE_END\n};\n// clang-format on" . PHP_EOL . PHP_EOL;
        }

        // minit begin
        $releaseAstConstantFns = array_unique($this->releaseAstConstantFns);
        $code .= 'PHP_MINIT_FUNCTION(' . $this->getModuleName() . ') {' . PHP_EOL;
        if ($this->usesThreads) {
            $code .= 'if (!typephp_thread::startup()) { return FAILURE; }' . PHP_EOL;
        }
        if ($releaseAstConstantFns !== [] && $this->isBuildModeExt()) {
            // Lifecycle contract for persistent AST class constants: Zend's
            // internal-class teardown (destroy_zend_class) only tolerates them
            // after this module's MSHUTDOWN has released them. A temporary
            // module loaded through dl() cannot honor that ordering —
            // module_destructor() runs clean_module_classes() before the
            // shutdown callback — so reject the load here, before any class is
            // registered: with nothing registered, teardown is trivially safe.
            $code .= 'if (type == MODULE_TEMPORARY) {' . PHP_EOL;
            $code .= $this->getIndent() . 'zend_error(E_WARNING, "' . $this->getModuleName()
                . ' registers AST class constants that must be released by MSHUTDOWN'
                . ' before class destruction; a temporary module loaded with dl() destroys'
                . ' its classes first. Load the extension from php.ini instead.");' . PHP_EOL;
            $code .= $this->getIndent() . 'return FAILURE;' . PHP_EOL;
            $code .= '}' . PHP_EOL;
        }
        $code .= '// class/interface class entries' . PHP_EOL;
        if ($traitMetadata['registration'] !== '') {
            $code .= 'if (' . $traitMetadata['registration'] . ' != SUCCESS) {' . PHP_EOL;
            $code .= $this->getIndent() . 'return FAILURE;' . PHP_EOL;
            $code .= '}' . PHP_EOL;
        }
        $code .= 'if (typephp_install_reflection_attribute_handlers() != SUCCESS) {' . PHP_EOL;
        if ($traitMetadata['registration'] !== '') {
            $code .= $this->getIndent() . 'typephp_unregister_trait_metadata(module_number);' . PHP_EOL;
        }
        $code .= $this->getIndent() . 'return FAILURE;' . PHP_EOL;
        $code .= '}' . PHP_EOL;
        if (!$this->isWasiTarget() && !$this->isNanoMode()) {
            $code .= 'if (typephp_register_buffer_class() != SUCCESS) {' . PHP_EOL;
            $code .= $this->getIndent() . 'typephp_uninstall_reflection_attribute_handlers();' . PHP_EOL;
            if ($traitMetadata['registration'] !== '') {
                $code .= $this->getIndent() . 'typephp_unregister_trait_metadata(module_number);' . PHP_EOL;
            }
            $code .= $this->getIndent() . 'return FAILURE;' . PHP_EOL;
            $code .= '}' . PHP_EOL;
            $code .= 'typephp_register_fiber_generator_class();' . PHP_EOL;
        }
        if ($this->isSapiBuild()) {
            // Install the process-wide compile hook only after every fallible
            // MINIT step has succeeded, so a failed module startup cannot
            // leave zend_compile_file pointing at TypePHP code.
            $code .= 'typephp_opcode_table_startup();' . PHP_EOL;
        }

        // The register_class_*() calls below install the persistent AST
        // constants. Their release runs in MSHUTDOWN, and Zend only calls
        // MSHUTDOWN once module_started is set — i.e. once MINIT returned
        // SUCCESS. So from the first class registration to the end of MINIT
        // no step may return FAILURE; every fallible step stays above. This
        // is enforced at generation time.
        $hasCallbackProperties = false;
        $registrationCode = $this->genClassPropertyInit($hasCallbackProperties) . PHP_EOL;
        $registrationCode .= '// register symbols' . PHP_EOL;
        foreach ($this->registerSymbols as $registerSymbolFn) {
            $registrationCode .= $registerSymbolFn . '(module_number);' . PHP_EOL;
        }
        if ($releaseAstConstantFns !== [] && str_contains($registrationCode, 'return FAILURE')) {
            throw new \LogicException('MINIT must not fail after class registration begins: a FAILURE return would leave persistent enum-case AST constants in the class table with no MSHUTDOWN guaranteed to release them before destroy_zend_class(). Move the fallible step before the first register_class_*() call, or release the AST constants on its failure path.');
        }
        // A module loaded after request startup normally uses request-local
        // interned strings. Internal class metadata (notably enum cases and
        // persistent constant ASTs) requires process-lifetime names instead.
        // Restrict the storage switch to the one-time MINIT registration
        // block; RINIT/RSHUTDOWN do no extra work.
        $code .= 'if (type == MODULE_TEMPORARY) {' . PHP_EOL;
        $code .= $this->getIndent() . 'EG(current_module)->type = MODULE_PERSISTENT;' . PHP_EOL;
        $code .= $this->getIndent() . 'zend_interned_strings_switch_storage(false);' . PHP_EOL;
        $code .= '}' . PHP_EOL;
        $code .= $registrationCode;
        $code .= 'if (type == MODULE_TEMPORARY) {' . PHP_EOL;
        $code .= $this->getIndent() . 'zend_interned_strings_switch_storage(true);' . PHP_EOL;
        $code .= $this->getIndent() . 'EG(current_module)->type = MODULE_TEMPORARY;' . PHP_EOL;
        $code .= '}' . PHP_EOL;
        $code .= 'php::detail::registerBuiltinCache(type);' . PHP_EOL;
        $code .= 'return SUCCESS;' . PHP_EOL;
        $code .= '}' . PHP_EOL . PHP_EOL;
        // minit end

        $code .= 'PHP_MSHUTDOWN_FUNCTION(' . $this->getModuleName() . ') {' . PHP_EOL;
        // Persistent AST class constants must be restored before Zend's
        // class teardown runs (its debug assertion only tolerates
        // CONST_ENUM_INIT there), and their contiguous blocks freed.
        foreach ($releaseAstConstantFns as $releaseFn) {
            $code .= $releaseFn . '();' . PHP_EOL;
        }
        // The cache owns no Zend symbols, but its pointers must not survive a
        // complete module shutdown/startup cycle in an embedded process.
        $code .= 'for (auto &slot : ' . self::PREFIX . self::PERSISTENT_CLASS_MAP . ') {' . PHP_EOL;
        $code .= $this->getIndent() . 'php::resetPersistentCache(slot);' . PHP_EOL;
        $code .= '}' . PHP_EOL;
        $code .= 'for (auto &slot : ' . self::PREFIX . self::PERSISTENT_FUNC_MAP . ') {' . PHP_EOL;
        $code .= $this->getIndent() . 'php::resetPersistentCache(slot);' . PHP_EOL;
        $code .= '}' . PHP_EOL;
        $code .= 'for (auto &slot : ' . self::PREFIX . self::PERSISTENT_PROP_MAP . ') {' . PHP_EOL;
        $code .= $this->getIndent() . 'php::resetPersistentCache(slot);' . PHP_EOL;
        $code .= '}' . PHP_EOL;
        if (!$this->isWasiTarget() && !$this->isNanoMode()) {
            $code .= 'typephp_unregister_fiber_generator_class();' . PHP_EOL;
            $code .= 'typephp_unregister_buffer_class();' . PHP_EOL;
        }
        if ($traitMetadata['registration'] !== '') {
            $code .= 'typephp_unregister_trait_metadata(module_number);' . PHP_EOL;
        }
        if ($hasCallbackProperties) {
            $code .= 'typephp_unregister_callback_properties(module_number);' . PHP_EOL;
        }
        $code .= 'typephp_uninstall_reflection_attribute_handlers();' . PHP_EOL;
        if ($this->isSapiBuild()) {
            $code .= 'typephp_opcode_table_shutdown();' . PHP_EOL;
        }
        $code .= 'php::detail::unregisterBuiltinCache(type);' . PHP_EOL;
        $code .= 'return SUCCESS;' . PHP_EOL;
        $code .= '}' . PHP_EOL . PHP_EOL;

        $code .= 'THREAD_LOCAL zval globals_array;' . PHP_EOL;

        // request-level module state initialization
        $code .= 'static void module_init() {' . PHP_EOL;
        $code .= $this->genCompiledGeneratorFingerprintRegistration();
        $code .= '// register constants' . PHP_EOL;
        foreach ($this->constants as $name => $const) {
            $initializationCode = $const->initializationCode;
            $afterInitializationCode = $const->afterInitializationCode;
            $scopedInitialization = $initializationCode !== '' || $afterInitializationCode !== '';
            if ($scopedInitialization) {
                // Each constant has its own temporary namespace. Declaration
                // lowering resets temporary IDs between independent values.
                $code .= "do {\n" . $initializationCode;
            }
            $code .= "{$name} = {$const->value};\n";
            $code .= $afterInitializationCode;
            $code .= 'php::fn::define(' . $this->genCharPtr($const->name, true) . ', ' . $name . ');' . PHP_EOL;
            if ($scopedInitialization) {
                $code .= "} while (0);\n";
            }
        }
        $code .= '// global vars ' . PHP_EOL;
        foreach ($extensionGlobalVars as $name => $type) {
            if ($name == 'GLOBALS') {
                continue;
            }
            if (isset($this->nativeGlobalObjects[$name])) {
                $code .= 'php::nativeGcRegisterRequestRoot(&'
                    . $this->escapeGlobalVar($name) . ');' . PHP_EOL;
                continue;
            }
            $code .= 'php::initGlobal(' . $this->genCharPtr($name) . ', ' . $this->escapeGlobalVar($name) . ');' . PHP_EOL;
        }

        foreach ($nativeStatics as $symbol => $property) {
            $slot = 'php_request_cache->' . $symbol;
            if ($property->type === Type::OBJECT && $this->isNativePointerClass($property->class)) {
                $code .= 'php::nativeGcRegisterRequestRoot(&' . $slot . ');' . PHP_EOL;
            } elseif ($property->stdContainer !== null) {
                $initial = $this->getStdContainerDefaultValueExpr($property->stdContainer['type']);
                if ($initial !== null) {
                    $code .= 'php::initializeStdContainer(' . $slot . ', ' . $initial . ');' . PHP_EOL;
                }
            } elseif ($property->default !== null) {
                $plan = $property->arrayInitPlan ?? new ArrayInitPlan(
                    $property->default, $property->defaultInit, $property->defaultClean,
                );
                $code .= $this->wrapArrayInitPlan($plan, $slot . ' = ' . $plan->expr . ';' . PHP_EOL);
            }
        }

        $code .= '// static property ' . PHP_EOL;
        foreach ($this->symbols->classes() as $classDef) {
            // Traits are never instantiated on their own; their static properties
            // live on the classes that use them (where the members are flattened).
            // Initialising a default on the trait itself would write to the trait's
            // static property table and, on PHP >= 8.3, trigger a
            // "Accessing static trait property" deprecation when the value is read
            // through `self::` from a consuming class. Skip traits here; the
            // consuming classes still initialise their own (flattened) copies.
            if ($classDef->trait || $classDef->isNative()) {
                continue;
            }
            foreach ($classDef->properties as $property) {
                if (!$property->isStatic() || $property->default === null) {
                    continue;
                }
                if ($property->arrayInitPlan) {
                    $statement = 'php::setStaticProperty('
                        . $this->genCharPtr($classDef->getNamespacedName(false), true) . ', '
                        . $this->genCharPtr($property->name) . ', '
                        . $property->arrayInitPlan->expr . ');' . PHP_EOL;
                    $code .= $this->wrapArrayInitPlan($property->arrayInitPlan, $statement);
                } else {
                    $default = $property->type === Type::FLOAT
                        ? $this->convertFloatExpr($property->default)
                        : $property->default;
                    $statement = 'php::setStaticProperty('
                        . $this->genCharPtr($classDef->getNamespacedName(false), true) . ', '
                        . $this->genCharPtr($property->name) . ', '
                        . 'php::Var(' . $default . '));' . PHP_EOL;
                    $plan = new \TypePhp\Entity\ArrayInitPlan($default, $property->defaultInit, $property->defaultClean);
                    $code .= $this->wrapArrayInitPlan($plan, $statement);
                }
            }
        }

        $code .= '// class array constants' . PHP_EOL;
        $code .= $this->genClassArrayConstants();
        $code .= '}' . PHP_EOL . PHP_EOL;
        // module_init end

        // request-level module state cleanup
        $code .= 'static void module_clean() {' . PHP_EOL;
        foreach ($extensionGlobalVars as $name => $type) {
            if ($name != 'GLOBALS') {
                if (isset($this->nativeGlobalObjects[$name])) {
                    $code .= $this->escapeGlobalVar($name) . ' = nullptr;' . PHP_EOL;
                    continue;
                }
                $code .= $this->escapeGlobalVar($name) . '.unset();' . PHP_EOL;
                $code .= 'php::unsetGlobal("' . $name . '");' . PHP_EOL;
            }
        }
        foreach ($this->nativeStaticInitializers as $name => $_) {
            $code .= $this->escapeGlobalVar($name) . ' = false;' . PHP_EOL;
        }
        $code .= $this->genRequestArrayDefaultCleanup();
        foreach ($this->constants as $name => $const) {
            if ($const->type !== Type::VAR && $const->type !== Type::STR) {
                continue;
            }
            $code .= $name . '.unset();' . PHP_EOL;
        }

        $code .= $this->genPythonModuleCleanup();

        $code .= '// class array constants' . PHP_EOL;
        $code .= $this->genClassArrayConstantCleanup();

        $code .= '}' . PHP_EOL . PHP_EOL;
        // module_clean end

        $moduleName = $this->getModuleName();
        // rinit begin
        $code .= 'PHP_RINIT_FUNCTION(' . $moduleName . ') {' . PHP_EOL;
        $code .= 'if (UNEXPECTED(php_request_cache != nullptr)) {' . PHP_EOL;
        if ($this->isBuildModeLib()) {
            $code .= '++php_request_users;' . PHP_EOL . 'return SUCCESS;' . PHP_EOL;
        } else {
            $code .= $this->getIndent() . ($this->nanoMode
                ? 'zend_error(E_WARNING, "TypePHP request cache is already initialized");'
                : 'php_error_docref(nullptr, E_WARNING, "TypePHP request cache is already initialized");') . PHP_EOL;
            $code .= $this->getIndent() . 'return FAILURE;' . PHP_EOL;
        }
        $code .= '}' . PHP_EOL;
        $code .= 'php_request_cache = new (std::nothrow) php_request_cache_storage{};' . PHP_EOL;
        $code .= 'if (UNEXPECTED(php_request_cache == nullptr)) {' . PHP_EOL;
        $code .= $this->getIndent() . ($this->nanoMode
            ? 'zend_error(E_WARNING, "Unable to allocate TypePHP request cache");'
            : 'php_error_docref(nullptr, E_WARNING, "Unable to allocate TypePHP request cache");') . PHP_EOL;
        $code .= $this->getIndent() . 'return FAILURE;' . PHP_EOL;
        $code .= '}' . PHP_EOL;
        if ($this->isBuildModeLib()) {
            $code .= 'php_request_users = 1;' . PHP_EOL;
        }
        $code .= 'php::request_init();' . PHP_EOL;
        foreach ($importLibraries as $index => $library) {
            $code .= 'if (typephp_' . $library . '_library_request_startup() != SUCCESS) {' . PHP_EOL;
            $code .= 'php::request_shutdown();' . PHP_EOL;
            foreach (array_reverse(array_slice($importLibraries, 0, $index)) as $initializedLibrary) {
                $code .= 'typephp_' . $initializedLibrary . '_library_request_shutdown();' . PHP_EOL;
            }
            $code .= 'delete php_request_cache;' . PHP_EOL . 'php_request_cache = nullptr;' . PHP_EOL;
            if ($this->isBuildModeLib()) {
                $code .= 'php_request_users = 0;' . PHP_EOL;
            }
            $code .= 'return FAILURE;' . PHP_EOL . '}' . PHP_EOL;
        }
        foreach ($staticContainers as $symbol => $property) {
            $code .= $symbol . '.requestInit();' . PHP_EOL;
        }
        $code .= 'module_init();' . PHP_EOL;

        $embeddedEntryCode = '';
        if ($this->isBuildModeBin() && $this->hasSapi('embed') && !$this->isNanoMode()) {
            // New PHPX runtimes invoke the application after request startup.
            // Older SDKs still need this RINIT entry, restricted to the main
            // thread so a Swoole worker cannot recursively start the application.
            $code .= '#ifndef TYPEPHP_RUNTIME_SEPARATE_ENTRY' . PHP_EOL;
            $code .= '#ifdef ZTS' . PHP_EOL . 'if (tsrm_is_main_thread()) {' . PHP_EOL . '#endif' . PHP_EOL;
            if ($this->isSapiBuild()) {
                $code .= 'if (strcmp(sapi_module.name, "embed") == 0) {' . PHP_EOL;
            }
            $entryFunction = $this->symbols->function(self::ENTRY_FUNCTION);
            // FunctionDef::sourceFile comes from loadFile()'s realpath(), so the
            // CLI script fields always identify main()'s canonical absolute file.
            $entryFile = $entryFunction->sourceFile;
            $entryFileArg = $this->genCharPtr($entryFile, true);
            $entryLineOffset = max(0, $entryFunction->startLine - 1);
            $withArguments = count($entryFunction->argInfoList) === 2;
            $entryScript = $withArguments ? 'global $argc, $argv; ' : '';
            $arguments = $withArguments ? '$argc, $argv' : '';
            $entryScript .= $this->asyncComponents !== []
                ? '\TypePhp\Async\Driver::runMain("main", [' . $arguments . ']);'
                : 'main(' . $arguments . ');';
            $entryScriptArg = $this->genCharPtr($entryScript, true);
            if ($entryLineOffset > 0) {
                // entryLineOffset is main()'s source start line minus one. The
                // generated std::string(N, '\n') supplies N padding newlines at
                // runtime, so the eval() entry call is reported on main()'s
                // original PHP source line. Constructing the padding at runtime
                // avoids embedding hundreds of escaped newlines in the C++ file.
                $entryScriptArg = 'std::string(' . $entryLineOffset . ", '\\n') + " . $entryScriptArg;
            }

            $embeddedEntryCode = 'php::eval(' . $entryScriptArg . ', ' . $entryFileArg . ');' . PHP_EOL;
            $code .= $embeddedEntryCode;
            if ($this->isSapiBuild()) {
                $code .= '}' . PHP_EOL;
            }
            $code .= '#ifdef ZTS' . PHP_EOL . '}' . PHP_EOL . '#endif' . PHP_EOL;
            $code .= '#endif' . PHP_EOL;
        }

        if ($this->isSapiBuild()) {
            // The request wrapper has no fallible initialization after it.
            $code .= 'typephp_opcode_table_request_startup();' . PHP_EOL;
        }
        $code .= 'return SUCCESS;' . PHP_EOL;
        $code .= '}' . PHP_EOL . PHP_EOL;
        // rinit end

        $code .= 'PHP_RSHUTDOWN_FUNCTION(' . $moduleName . ') {' . PHP_EOL;
        if ($this->isBuildModeLib()) {
            $code .= 'if (php_request_users == 0 || --php_request_users != 0) {' . PHP_EOL;
            $code .= 'return SUCCESS;' . PHP_EOL . '}' . PHP_EOL;
        } else {
            // RINIT can fail after rolling back its imported libraries. Zend
            // may still enter RSHUTDOWN; do not release those owners twice.
            $code .= 'if (php_request_cache == nullptr) {' . PHP_EOL;
            $code .= 'return SUCCESS;' . PHP_EOL . '}' . PHP_EOL;
        }
        $code .= 'php::request_shutdown();' . PHP_EOL;
        foreach ($staticContainers as $symbol => $property) {
            $code .= $symbol . '.requestShutdown();' . PHP_EOL;
        }
        // Cleanup can run user destructors that still need this module's
        // caches and imported libraries. Release the dependencies afterwards.
        $code .= 'module_clean();' . PHP_EOL;
        foreach (array_reverse($importLibraries) as $library) {
            $code .= 'typephp_' . $library . '_library_request_shutdown();' . PHP_EOL;
        }
        $code .= 'delete php_request_cache;' . PHP_EOL . 'php_request_cache = nullptr;' . PHP_EOL;
        if ($this->isBuildModeLib()) {
            // The library's own MSHUTDOWN does not run when its symbols were
            // registered by a consumer. Drop pointers before that consumer
            // can unload or restart its embedded PHP runtime.
            foreach ([self::PERSISTENT_CLASS_MAP, self::PERSISTENT_FUNC_MAP, self::PERSISTENT_PROP_MAP] as $map) {
                $code .= 'for (auto &slot : ' . self::PREFIX . $map . ') {' . PHP_EOL;
                $code .= 'php::resetPersistentCache(slot);' . PHP_EOL . '}' . PHP_EOL;
            }
        }
        if ($this->isSapiBuild()) {
            $code .= '    typephp_opcode_table_request_shutdown();' . PHP_EOL;
        }
        $code .= <<<'CODE'
    return SUCCESS;
}
CODE;

        $moduleInfoFunction = 'nullptr';
        $moduleVersion = $this->extensionVersion === ''
            ? 'nullptr'
            : $this->genCharPtr($this->extensionVersion, true);
        // Nano executables do not expose phpinfo(), and pulling the generated
        // MINFO handler into the module would force every Nano runtime to link
        // ext/standard/info.c solely for php_info_print_table_* symbols.
        if (!$this->isNanoMode() && ($this->extensionVersion !== '' || $this->extensionInfo !== [])) {
            $moduleInfoFunction = 'PHP_MINFO(' . $moduleName . ')';
            $code .= PHP_EOL . 'PHP_MINFO_FUNCTION(' . $moduleName . ') {' . PHP_EOL;
            $code .= '    php_info_print_table_start();' . PHP_EOL;
            $code .= '    php_info_print_table_header(2, '
                . $this->genCharPtr($moduleName . ' support', true) . ', "enabled");' . PHP_EOL;
            foreach ($this->extensionInfo as $label => $value) {
                $code .= '    php_info_print_table_row(2, '
                    . $this->genCharPtr($label, true) . ', '
                    . $this->genCharPtr($value, true) . ');' . PHP_EOL;
            }
            $code .= '    php_info_print_table_end();' . PHP_EOL;
            $code .= '}' . PHP_EOL;
        }

        // MINIT must resolve internal bases before registering derived classes.
        // Request-time uses of other internal symbols remain php-builder only.
        $extensionDependencies = $this->getExtensionDependencies();
        $seen = [];
        foreach ($extensionDependencies as $dependency) {
            $seen[strtolower($dependency)] = true;
        }
        foreach ($this->classCeList as $ce) {
            $this->appendExtensionDependency($extensionDependencies, $seen, $this->classCeInfo[$ce]['extension'] ?? null);
        }
        if ($extensionDependencies === []) {
            $moduleHeader = '    STANDARD_MODULE_HEADER,';
        } else {
            $dependencyArray = $moduleName . '_module_deps';
            $code .= PHP_EOL . 'static const zend_module_dep ' . $dependencyArray . '[] = {' . PHP_EOL;
            foreach ($extensionDependencies as $dependency) {
                $code .= '    ZEND_MOD_REQUIRED(' . $this->genCharPtr($dependency, true) . ')' . PHP_EOL;
            }
            $code .= '    ZEND_MOD_END' . PHP_EOL . '};' . PHP_EOL;
            $moduleHeader = "    STANDARD_MODULE_HEADER_EX,\n    nullptr,\n    {$dependencyArray},";
        }

        $code .= <<<CODE

zend_module_entry {$moduleName}_module_entry = {
{$moduleHeader}
    "{$moduleName}",
    ext_functions,
    PHP_MINIT({$moduleName}),
    PHP_MSHUTDOWN({$moduleName}),
    PHP_RINIT({$moduleName}),
    PHP_RSHUTDOWN({$moduleName}),
    {$moduleInfoFunction},
    {$moduleVersion},
    STANDARD_MODULE_PROPERTIES,
};
CODE;
        $code .= PHP_EOL . PHP_EOL;
        if ($this->isSapiBuild() && $processTitleFunctions !== '') {
            $code .= <<<CODE
zend_module_entry {$moduleName}_sapi_module_entry = {
{$moduleHeader}
    "{$moduleName}",
    sapi_ext_functions,
    PHP_MINIT({$moduleName}),
    PHP_MSHUTDOWN({$moduleName}),
    PHP_RINIT({$moduleName}),
    PHP_RSHUTDOWN({$moduleName}),
    {$moduleInfoFunction},
    {$moduleVersion},
    STANDARD_MODULE_PROPERTIES,
};
CODE;
            $code .= PHP_EOL . PHP_EOL;
        }

        if ($this->isBuildModeExt()) {
            $code .= "ZEND_GET_MODULE({$moduleName});\n";
            $code .= '}  // namespace ' . $projectNamespace . PHP_EOL;
        } elseif ($this->isBuildModeEmbed() && !$this->isNanoMode()) {
            $code .= '}  // namespace ' . $projectNamespace . PHP_EOL . PHP_EOL;
            if ($this->isSapiBuild()) {
                $code .= 'extern "C" zend_module_entry *' . $this->getSapiModulePointerName()
                    . ' = &' . $projectNamespace . '::' . $moduleName
                    . ($processTitleFunctions !== '' ? '_sapi' : '') . '_module_entry;' . PHP_EOL;
            }
            if (!$this->isSapiBuild() || $this->hasSapi('embed')) {
                $code .= 'TYPEPHP_EMBED_GET_MODULE_FUNCTION(' . $this->targetName . ') {' . PHP_EOL;
                $code .= $this->getIndent() . 'return &' . $projectNamespace . '::' . $moduleName . '_module_entry;' . PHP_EOL;
                $code .= '}' . PHP_EOL . PHP_EOL;
                $code .= 'TYPEPHP_EMBED_PRE_SHUTDOWN_FUNCTION(' . $this->targetName . ') {' . PHP_EOL;
                foreach ($releaseAstConstantFns as $releaseAstConstantFn) {
                    $code .= $this->getIndent() . $releaseAstConstantFn . '();' . PHP_EOL;
                }
                $code .= '}' . PHP_EOL;
                $code .= '#ifdef TYPEPHP_RUNTIME_SEPARATE_ENTRY' . PHP_EOL;
                $code .= 'TYPEPHP_EMBED_RUN_MAIN_FUNCTION(' . $this->targetName . ') {' . PHP_EOL;
                $code .= $embeddedEntryCode;
                $code .= '}' . PHP_EOL . '#endif' . PHP_EOL;
            }
        } else {
            $code .= '}  // namespace ' . $projectNamespace . PHP_EOL;
        }

        if ($this->isBuildModeLib()) {
            $code .= 'extern "C" TYPEPHP_SYMBOL_EXPORT zend_result typephp_' . $this->targetName
                . '_library_request_startup() {' . PHP_EOL;
            $code .= 'return ' . $projectNamespace . '::PHP_RINIT(' . $moduleName . ')(MODULE_PERSISTENT, 0);'
                . PHP_EOL . '}' . PHP_EOL;
            $code .= 'extern "C" TYPEPHP_SYMBOL_EXPORT void typephp_' . $this->targetName
                . '_library_request_shutdown() {' . PHP_EOL;
            $code .= $projectNamespace . '::PHP_RSHUTDOWN(' . $moduleName . ')(MODULE_PERSISTENT, 0);'
                . PHP_EOL . '}' . PHP_EOL;
        }

        $this->indentLevel--;

        $this->writeFile($file, $code);
        $this->formatCppCode($file);
        $this->generatedProjectSources[$file] = true;
        $this->localHeaders = [];
        return $file;
    }

    /**
     * Select PHP extension sources for php-builder from explicit dependencies
     * and internal symbols referenced by compiled sources. These inferred
     * extensions do not become Zend module registration dependencies.
     *
     * @return list<string>
     */
    private function resolvePhpBuilderExtensions(): array
    {
        $dependencies = $this->getExtensionDependencies();
        $seen = [];
        $sourceIndex = $this->isPhpBuilderBuild() && $this->sapiPhpSourceDirectory !== null
            ? PhpSourceExtensionIndex::forSource($this->sapiPhpSourceDirectory)
            : null;
        foreach ($dependencies as $dependency) {
            $seen[strtolower($dependency)] = true;
        }

        foreach (array_keys($this->compilationStatistics->get(CompilationStatistics::FUNCTIONS)) as $function) {
            $functionReflection = Reflection::getFunction(ltrim($function, '\\'));
            $extension = $functionReflection !== null && $functionReflection->isInternal()
                ? $functionReflection->getExtensionName()
                : $sourceIndex?->functionExtension($function);
            $this->appendExtensionDependency(
                $dependencies,
                $seen,
                $extension,
            );
        }

        $classes = $this->referencedClasses;
        foreach (array_keys($this->compilationStatistics->get(CompilationStatistics::CLASSES)) as $class) {
            $classes[$class] = true;
        }
        ksort($classes, SORT_STRING);
        foreach (array_keys($classes) as $class) {
            $classReflection = Reflection::getClass(ltrim($class, '\\'));
            $extension = $classReflection !== null && $classReflection->isInternal()
                ? $classReflection->getExtensionName()
                : $sourceIndex?->classExtension($class);
            $this->appendExtensionDependency(
                $dependencies,
                $seen,
                $extension,
            );
        }

        return $dependencies;
    }

    /**
     * @param list<string> $dependencies
     * @param array<string, true> $seen
     */
    private function appendExtensionDependency(array &$dependencies, array &$seen, mixed $extension): void
    {
        if (!is_string($extension)
            || $extension === ''
            || Reflection::isTypePhpExtension($extension)
        ) {
            return;
        }
        $key = strtolower($extension);
        if (!isset($seen[$key])) {
            $dependencies[] = $extension;
            $seen[$key] = true;
        }
    }

    public function getModuleName(): string
    {
        return Constants::EXTENSION_PREFIX . $this->targetName;
    }

    /**
     * Check whether source files under phpx/src/misc/ have a valid cache, always
     * effective (unless --force is specified). The cache must match the compile
     * command and the PHP ABI, and the .o file must not be older than the source
     * files and phpx headers.
     */
    public function hasMiscObjectFileCache(string $cppFile): bool
    {
        // This translation unit emits project-specific runtime symbols and is
        // intentionally rebuilt for every target.
        if ($this->isProjectRuntimeEntryFile($cppFile)) {
            return false;
        }
        if ($this->climate->arguments->defined('force') || $this->enableProfiler) {
            return false;
        }

        $objectFile = $this->getObjectFile($cppFile);
        if (!file_exists($objectFile)) {
            return false;
        }

        $metadataFile = $this->getMiscObjectCacheMetadataFile($objectFile);
        if (!is_file($metadataFile)) {
            return false;
        }

        $cachedKey = file_get_contents($metadataFile);
        if ($cachedKey === false || trim($cachedKey) !== $this->getMiscObjectCacheKey($cppFile, $objectFile)) {
            return false;
        }

        $objectMtime = filemtime($objectFile);
        if ($objectMtime < filemtime($cppFile)) {
            return false;
        }

        $phpxDir = $this->getPhpxDir();
        $headerDirs = [$phpxDir . '/include', $phpxDir . '/src/misc'];
        if (str_starts_with($cppFile, $phpxDir . '/thirdparty/opcache/')) {
            $headerDirs[] = $phpxDir . '/thirdparty/opcache';
        }

        foreach ($headerDirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if ($file->getExtension() === 'h' && $file->getMTime() > $objectMtime) {
                    return false;
                }
            }
        }

        return true;
    }

    protected function getMiscObjectCacheMetadataFile(string $objectFile): string
    {
        return $objectFile . '.typephp-cache';
    }

    protected function getMiscObjectCacheKey(string $sourceFile, string $objectFile): string
    {
        $abi = [
            'php_version_id' => PHP_VERSION_ID,
            'php_api_version' => defined('PHP_API_VERSION') ? constant('PHP_API_VERSION') : null,
            'zend_module_api' => defined('ZEND_MODULE_API_NO') ? constant('ZEND_MODULE_API_NO') : null,
            'php_zts' => defined('PHP_ZTS') ? PHP_ZTS : null,
            'php_debug' => defined('PHP_DEBUG') ? PHP_DEBUG : null,
            'integer_size' => PHP_INT_SIZE,
        ];

        return hash('sha256', $this->buildCompileFileCommand($sourceFile, $objectFile) . "\0" . serialize($abi));
    }

    /**
     * Project-provided native sources (project.yml `sources:` C/C++ files) are
     * immutable build inputs like the PHP sources, so they can share the object
     * cache. Their dependency list comes from the compiler's own dependency
     * report, which resolves macros and unusual include directives the source
     * text alone cannot.
     */
    private function isExternalNativeSource(string $sourceFile): bool
    {
        if (!$this->isNativeSourceFile($sourceFile)) {
            return false;
        }
        // Objective-C and assembly use module imports and assembler include
        // directives the compiler dependency report does not cover the same
        // way; leave those uncached rather than risk a stale object.
        if (!in_array(strtolower(pathinfo($sourceFile, PATHINFO_EXTENSION)), ['c', 'cc', 'cpp', 'cxx'], true)) {
            return false;
        }
        return !$this->isPhpxMiscFile($sourceFile)
            && !isset($this->nanoRuntimeSources[$sourceFile])
            && ($this->hasNativeStubIncludes
                || (!$this->isGeneratedProjectSource($sourceFile) && !$this->isProjectRuntimeEntryFile($sourceFile)));
    }

    private function getExternalDependencyFile(string $objectFile): string
    {
        return $objectFile . '.typephp-deps';
    }

    /** @return array{key: string, deps: list<string>}|null */
    private function readExternalObjectCacheMetadata(string $objectFile): ?array
    {
        $metadataFile = $this->getMiscObjectCacheMetadataFile($objectFile);
        if (!is_file($metadataFile)) {
            return null;
        }
        $contents = @file_get_contents($metadataFile);
        if (!is_string($contents)) {
            return null;
        }
        try {
            $metadata = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($metadata)
            || ($metadata['version'] ?? null) !== 3
            || !is_string($metadata['key'] ?? null)
            || !is_array($metadata['deps'] ?? null)) {
            return null;
        }
        $deps = [];
        foreach ($metadata['deps'] as $dep) {
            if (!is_string($dep) || $dep === '') {
                return null;
            }
            $deps[] = $dep;
        }
        return ['key' => $metadata['key'], 'deps' => $deps];
    }

    private function hasExternalObjectFileCache(string $sourceFile, string $objectFile, ?string $fingerprint): bool
    {
        if ($fingerprint === null
            || $this->climate->arguments->defined('force')
            || $this->enableProfiler
            || !is_file($sourceFile)
            || !is_file($objectFile)) {
            return false;
        }
        $metadata = $this->readExternalObjectCacheMetadata($objectFile);
        if ($metadata === null) {
            return false;
        }
        $key = $this->computeExternalObjectCacheKey($sourceFile, $objectFile, $metadata['deps'], $fingerprint);
        return $key !== null && $metadata['key'] === $key;
    }

    /** @param list<string> $dependencies */
    private function computeExternalObjectCacheKey(
        string $sourceFile,
        string $objectFile,
        array $dependencies,
        string $fingerprint,
    ): ?string {
        $context = hash_init('sha256');
        hash_update($context, $this->getMiscObjectCacheKey($sourceFile, $objectFile));
        hash_update($context, "\0external-deps-v3\0" . $fingerprint);
        foreach ($dependencies as $input) {
            $real = realpath($input);
            if ($real === false || !is_file($real)) {
                return null;
            }
            $digest = @hash_file('sha256', $real);
            if ($digest === false) {
                return null;
            }
            hash_update($context, $input . "\0" . $real . "\0" . $digest . "\0");
        }
        return hash_final($context);
    }

    /**
     * A depfile describes only files the previous compilation opened. It
     * cannot account for a new earlier include candidate or __has_include.
     * Ask the same compiler, with the same flags, before accepting a hit.
     * Stream through a temporary file so large headers stay out of PHP memory.
     */
    private function computeExternalInputFingerprint(string $sourceFile): ?string
    {
        if ($this->enableProfiler || !$this->getCompilerBackend()->supportsSourceDependencies()) {
            return null;
        }
        clearstatcache(true);
        $sourceHash = @hash_file('sha256', $sourceFile);
        if ($sourceHash === false) {
            return null;
        }
        $language = $this->getLanguageFromExtension($sourceFile);
        $options = $this->getSourceCompileCommandOptions($sourceFile, $language)
            ->with('preprocess_only', true);
        $output = @tempnam(sys_get_temp_dir(), 'tpc-pp-');
        if ($output === false) {
            return null;
        }
        try {
            $result = $this->getNativeBuilder()->compile($sourceFile, $output, $options, $language, true);
            if ($result['status'] !== 0 || !is_file($output) || !@filesize($output)) {
                return null;
            }
            $digest = @hash_file('sha256', $output);
            return $digest === false ? null : $sourceHash . $digest;
        } finally {
            @unlink($output);
        }
    }

    private function removeExternalDependencyFile(string $objectFile): void
    {
        $file = $this->getExternalDependencyFile($objectFile);
        if (is_file($file)) {
            @unlink($file);
        }
    }

    /** @return list<string>|null */
    private function parseExternalDependencyReport(string $reportFile): ?array
    {
        if (!is_file($reportFile)) {
            return null;
        }
        $contents = @file_get_contents($reportFile);
        if (!is_string($contents) || trim($contents) === '') {
            return null;
        }
        if (str_starts_with(ltrim($contents, "\xEF\xBB\xBF \t\r\n"), '{')) {
            return $this->parseMsvcSourceDependencies($contents);
        }
        return $this->parseGccDependencyFile($contents);
    }

    /** @return list<string>|null */
    private function parseMsvcSourceDependencies(string $contents): ?array
    {
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }
        try {
            $payload = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($payload) || !is_array($payload['Data'] ?? null)) {
            return null;
        }
        $data = $payload['Data'];
        $entries = [];
        if (is_array($data['Includes'] ?? null)) {
            $entries[] = $data;
        }
        if (is_array($data['SourceLevel'] ?? null)) {
            foreach ($data['SourceLevel'] as $level) {
                if (!is_array($level)) {
                    return null;
                }
                $entries[] = $level;
            }
        }
        if ($entries === []) {
            return null;
        }
        $deps = [];
        foreach ($entries as $entry) {
            // Module and header-unit imports need separate artifact tracking;
            // skip caching rather than guess which artifacts contributed.
            if (!empty($entry['ImportedModules']) || !empty($entry['ImportedHeaderUnits'])) {
                return null;
            }
            $includes = $entry['Includes'] ?? null;
            if (!is_array($includes)) {
                return null;
            }
            foreach ($includes as $include) {
                if (!is_string($include) || $include === '') {
                    return null;
                }
                $deps[] = $include;
            }
            if (is_string($entry['PCH'] ?? null) && $entry['PCH'] !== '') {
                $deps[] = $entry['PCH'];
            }
        }
        return $deps;
    }

    /** @return list<string>|null */
    private function parseGccDependencyFile(string $contents): ?array
    {
        // Join make-style continuation lines, then split the target from its
        // prerequisites at the first colon followed by whitespace.
        $normalized = str_replace(["\\\r\n", "\\\n"], ' ', $contents);
        if (preg_match('/^\s*(.+?):(?:\s+|$)(.*)$/s', $normalized, $match) !== 1) {
            return null;
        }
        $deps = [];
        $current = '';
        $length = strlen($match[2]);
        for ($i = 0; $i < $length; ++$i) {
            $char = $match[2][$i];
            if ($char === '\\' && $i + 1 < $length) {
                $next = $match[2][$i + 1];
                if ($next === ' ' || $next === "\t" || $next === '#' || $next === '\\') {
                    $current .= $next;
                    ++$i;
                    continue;
                }
            }
            if ($char === '$' && $i + 1 < $length && $match[2][$i + 1] === '$') {
                $current .= '$';
                ++$i;
                continue;
            }
            if (ctype_space($char)) {
                if ($current !== '') {
                    $deps[] = $current;
                    $current = '';
                }
                continue;
            }
            $current .= $char;
        }
        if ($current !== '') {
            $deps[] = $current;
        }
        return $deps === [] ? null : $deps;
    }

    private function finalizeExternalObjectCache(
        string $sourceFile,
        string $objectFile,
        ?string $inputFingerprint,
    ): void {
        $this->invalidateMiscObjectCache($objectFile);
        try {
            if ($inputFingerprint === null) {
                return;
            }
            $report = $this->parseExternalDependencyReport($this->getExternalDependencyFile($objectFile));
            if ($report === null) {
                return;
            }
            // Keep logical paths in metadata so retargeted symlinks are
            // resolved afresh even if the old target is still present.
            $dependencies = array_values(array_unique([$sourceFile, ...$report]));
            sort($dependencies, SORT_STRING);
            // Bind metadata to the pre-compile snapshot, including on a
            // cold build or when this compilation discovered new headers.
            $key = $this->computeExternalObjectCacheKey($sourceFile, $objectFile, $dependencies, $inputFingerprint);
            if ($key === null || $this->computeExternalInputFingerprint($sourceFile) !== $inputFingerprint) {
                return;
            }
            $metadataFile = $this->getMiscObjectCacheMetadataFile($objectFile);
            $payload = json_encode([
                'version' => 3,
                'key' => $key,
                'deps' => $dependencies,
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (file_put_contents($metadataFile, $payload . PHP_EOL) === false) {
                throw new \RuntimeException('Cannot write external object cache metadata: ' . $metadataFile);
            }
        } finally {
            $this->removeExternalDependencyFile($objectFile);
        }
    }

    protected function getGeneratedObjectCacheKey(string $sourceFile, string $objectFile): string
    {
        $context = hash_init('sha256');
        hash_update($context, $this->getMiscObjectCacheKey($sourceFile, $objectFile));
        $visited = [];
        $this->hashGeneratedCompileInput($context, $sourceFile, $visited);
        if ($this->isProjectRuntimeEntryFile($sourceFile)) {
            $this->hashGeneratedCompileInput(
                $context,
                $this->getIncludeDir() . '/' . $this->getAllDeclarationHeaderName(),
                $visited,
            );
        }
        return hash_final($context);
    }
    private bool $memoizeGeneratedCompileInputs = false;
    private ?int $generatedSdkHeaderMtime = null;
    private string|false|null $generatedIncludeRoot = null;

    /** @var array<string, array{digest: string, headers: array, resolvedHeaders: ?array}> */
    private array $generatedCompileInputCache = [];

    /** @param array<string, true> $visited */
    private function hashGeneratedCompileInput(
        \HashContext $context,
        string $file,
        array &$visited,
        bool $resolved = false,
    ): void {
        // $resolved paths are already normalized by realpath() when collected
        // into resolvedHeaders, so they can key the visited set directly. Most
        // calls revisit shared headers; short-circuiting here avoids a
        // realpath() + stat() per edge (tens of thousands per build).
        if ($resolved && isset($visited[$file])) {
            return;
        }
        $real = $resolved ? $file : realpath($file);
        // Generated files can be replaced atomically while a parallel build is
        // finishing. realpath() may therefore succeed immediately before the
        // old directory entry disappears. Treat that race like a cache miss:
        // an incomplete content graph cannot match metadata written from the
        // complete graph.
        if ($real === false || !is_file($real) || isset($visited[$real])) {
            return;
        }
        $visited[$real] = true;
        $memoize = $this->memoizeGeneratedCompileInputs;
        $input = $memoize ? ($this->generatedCompileInputCache[$real] ?? null) : null;
        if ($input === null) {
            $contents = @file_get_contents($real);
            if (!is_string($contents)) {
                return;
            }
            preg_match_all('/^\s*#\s*include\s*[<\"]([^>\"]+)[>\"]/m', $contents, $matches);
            $input = ['digest' => hash('sha256', $contents), 'headers' => $matches[1] ?? [], 'resolvedHeaders' => null];
            if ($memoize) {
                $this->generatedCompileInputCache[$real] = $input;
            }
        }
        hash_update($context, 'digest-v2' . "\0" . str_replace('\\', '/', $real) . "\0" . $input['digest'] . "\0");

        if ($memoize && $this->generatedIncludeRoot !== null) {
            $includeRoot = $this->generatedIncludeRoot;
        } else {
            $includeRoot = realpath($this->getIncludeDir());
            if ($memoize) {
                $this->generatedIncludeRoot = $includeRoot;
            }
        }
        if ($includeRoot === false) {
            return;
        }

        if ($input['resolvedHeaders'] === null) {
            $resolvedHeaders = [];
            foreach ($input['headers'] as $header) {
                $candidate = $includeRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $header);
                $resolvedHeader = realpath($candidate);
                if ($resolvedHeader === false
                    || ($resolvedHeader !== $includeRoot
                        && !str_starts_with($resolvedHeader, $includeRoot . DIRECTORY_SEPARATOR))) {
                    continue;
                }
                $resolvedHeaders[] = $resolvedHeader;
            }
            $input['resolvedHeaders'] = $resolvedHeaders;
            if ($memoize) {
                $this->generatedCompileInputCache[$real] = $input;
            }
        }
        foreach ($input['resolvedHeaders'] as $headerPath) {
            $this->hashGeneratedCompileInput($context, $headerPath, $visited, true);
        }
    }

    private function isGeneratedProjectSource(string $sourceFile): bool
    {
        return isset($this->generatedProjectSources[$sourceFile]);
    }

    private function hasGeneratedObjectFileCache(string $sourceFile, string $objectFile): bool
    {
        if ($this->climate->arguments->defined('force')
            || $this->enableProfiler
            || !is_file($sourceFile)
            || !is_file($objectFile)) {
            return false;
        }
        $metadata = $this->getMiscObjectCacheMetadataFile($objectFile);
        $key = is_file($metadata) ? file_get_contents($metadata) : false;
        if (!is_string($key)
            || trim($key) !== $this->getGeneratedObjectCacheKey($sourceFile, $objectFile)) {
            return false;
        }
        $objectMtime = @filemtime($objectFile);
        if ($objectMtime === false || $objectMtime < $this->getGeneratedRuntimeHeaderMtime()) {
            return false;
        }
        // The key covers the compile command, source contents, and all generated
        // project headers recursively. A regenerated file may have a newer
        // timestamp while retaining byte-identical contents; rejecting that
        // object would turn a generator-fingerprint change into a full native
        // rebuild and defeat the content-addressed cache.
        return true;
    }

    private function getGeneratedRuntimeHeaderMtime(): int
    {
        if ($this->isNanoMode()) {
            return $this->nanoRuntimeHeaderMtime;
        }
        if ($this->memoizeGeneratedCompileInputs && $this->generatedSdkHeaderMtime !== null) {
            return $this->generatedSdkHeaderMtime;
        }
        $phpxDir = $this->getPhpxDir();
        $sdkDir = $this->getTargetSdkDir();
        $mtime = $this->latestNativeHeaderMtime([
            $sdkDir === null ? $phpxDir . '/include' : $sdkDir . '/include',
            $phpxDir . '/src/misc',
        ]);
        if ($this->memoizeGeneratedCompileInputs) {
            $this->generatedSdkHeaderMtime = $mtime;
        }
        return $mtime;
    }

    private function writeGeneratedObjectCacheMetadata(string $sourceFile, string $objectFile): void
    {
        $metadata = $this->getMiscObjectCacheMetadataFile($objectFile);
        if (file_put_contents($metadata, $this->getGeneratedObjectCacheKey($sourceFile, $objectFile) . PHP_EOL) === false) {
            throw new \RuntimeException('Cannot write generated object cache metadata: ' . $metadata);
        }
    }

    protected function writeMiscObjectCacheMetadata(string $sourceFile, string $objectFile): void
    {
        $metadataFile = $this->getMiscObjectCacheMetadataFile($objectFile);
        if (file_put_contents($metadataFile, $this->getMiscObjectCacheKey($sourceFile, $objectFile) . PHP_EOL) === false) {
            throw new \RuntimeException('Cannot write misc object cache metadata: ' . $metadataFile);
        }
    }

    protected function invalidateMiscObjectCache(string $objectFile): void
    {
        $metadataFile = $this->getMiscObjectCacheMetadataFile($objectFile);
        if (is_file($metadataFile)) {
            unlink($metadataFile);
        }
    }

    public function isPhpxMiscFile(string $cppFile): bool
    {
        $miscDir = $this->getPhpxDir() . '/src/misc/';
        $opcacheDir = $this->getPhpxDir() . '/thirdparty/opcache/';
        return str_starts_with($cppFile, $miscDir)
            || (str_starts_with($cppFile, $opcacheDir)
                && preg_match('/\/opcode_unserialize_8[45]\.c$/', str_replace('\\', '/', $cppFile)) === 1);
    }

    /**
     * Determine whether a file is a C++ source file.
     */
    protected function isCppFile(string $filePath): bool
    {
        $extension = pathinfo($filePath, PATHINFO_EXTENSION);
        return in_array($extension, ['cc', 'cpp', 'cxx'], true);
    }

    /**
     * Get the language type identifier from the file extension (used for the -x flag).
     *
     * @return string|null Language identifier (c, assembler, objective-c, objective-c++),
     *                     or null to use the default detection (C++ files).
     */
    protected function getLanguageFromExtension(string $filePath): ?string
    {
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        return match ($ext) {
            'c' => 'c',
            's' => 'assembler',
            'm' => 'objective-c',
            'mm' => 'objective-c++',
            'cc', 'cpp', 'cxx' => null,
            default => null,
        };
    }

    /**
     * Determine whether a file is a natively compiled source file (C/C++/asm/ObjC, etc.).
     */
    protected function isNativeSourceFile(string $filePath): bool
    {
        return FileScanner::isNativeSourceFile($filePath);
    }

    public function compileFile(string $cppFile, string $objectFile, bool $parallel = false): void
    {
        $task = $this->prepareCompileFileTask($cppFile, $objectFile, $parallel);
        if ($task === null) {
            return;
        }

        $result = $this->getNativeBuilder()->compile(
            $cppFile,
            $objectFile,
            $task['options'],
            $task['language'],
            $parallel,
        );
        if (!$parallel) {
            $this->climate->comment($result['command']);
        }
        if ($result['status'] !== 0) {
            if ($parallel && !empty($result['output'])) {
                foreach ($result['output'] as $line) {
                    $this->climate->red($line);
                }
            }
            $this->error('compile failed: ' . $cppFile);
        }

        $this->finalizeCompileFileTask($cppFile, $objectFile, $task);
    }

    /**
     * @return array{
     *     language: ?string,
     *     options: CompileOptions,
     *     cacheable_misc: bool,
     *     nano_runtime: bool,
     *     generated_project: bool,
     *     external_source: bool,
     *     input_fingerprint: ?string
     * }|null
     */
    private function prepareCompileFileTask(
        string $cppFile,
        string $objectFile,
        bool $parallel,
    ): ?array {
        $isCacheableMiscFile = $this->isPhpxMiscFile($cppFile)
            && !$this->isProjectRuntimeEntryFile($cppFile);
        $isNanoRuntimeSource = isset($this->nanoRuntimeSources[$cppFile]);
        // The generated-header hash cannot see transitive CxxInclude dependencies.
        $isGeneratedProjectSource = !$this->hasNativeStubIncludes
            && ($this->isGeneratedProjectSource($cppFile) || $this->isProjectRuntimeEntryFile($cppFile));
        $isExternalSource = !$isCacheableMiscFile
            && !$isNanoRuntimeSource
            && !$isGeneratedProjectSource
            && $this->isExternalNativeSource($cppFile);
        if ($isCacheableMiscFile && $this->hasMiscObjectFileCache($cppFile)) {
            if (!$parallel) {
                $this->climate->darkGray('[cache] skip: ' . $cppFile);
            }
            return null;
        }
        if ($isNanoRuntimeSource && $this->hasNanoObjectFileCache($cppFile, $objectFile)) {
            return null;
        }
        if ($isGeneratedProjectSource && $this->hasGeneratedObjectFileCache($cppFile, $objectFile)) {
            return null;
        }
        $externalInputFingerprint = $isExternalSource ? $this->computeExternalInputFingerprint($cppFile) : null;
        if ($isExternalSource && $this->hasExternalObjectFileCache($cppFile, $objectFile, $externalInputFingerprint)) {
            return null;
        }

        if ($isCacheableMiscFile || $isGeneratedProjectSource || $isExternalSource) {
            $this->invalidateMiscObjectCache($objectFile);
        }
        if ($isExternalSource) {
            $this->removeExternalDependencyFile($objectFile);
        }

        $language = $this->getLanguageFromExtension($cppFile);
        return [
            'language' => $language,
            'options' => $this->getSourceCompileCommandOptions($cppFile, $language),
            'cacheable_misc' => $isCacheableMiscFile,
            'nano_runtime' => $isNanoRuntimeSource,
            'generated_project' => $isGeneratedProjectSource,
            'external_source' => $isExternalSource,
            'input_fingerprint' => $externalInputFingerprint,
        ];
    }

    /** @param array{language: ?string, options: CompileOptions, cacheable_misc: bool, nano_runtime: bool, generated_project: bool, external_source: bool, input_fingerprint: ?string} $task */
    private function finalizeCompileFileTask(string $cppFile, string $objectFile, array $task): void
    {
        if ($task['cacheable_misc'] || $task['nano_runtime']) {
            $this->writeMiscObjectCacheMetadata($cppFile, $objectFile);
        }
        if ($task['external_source']) {
            $this->finalizeExternalObjectCache(
                $cppFile,
                $objectFile,
                $task['input_fingerprint'],
            );
        }
        if ($task['generated_project']) {
            $this->writeGeneratedObjectCacheMetadata($cppFile, $objectFile);
        }
    }

    private function hasNanoObjectFileCache(string $sourceFile, string $objectFile): bool
    {
        if ($this->climate->arguments->defined('force') || !is_file($objectFile)) {
            return false;
        }
        $metadataFile = $this->getMiscObjectCacheMetadataFile($objectFile);
        $cachedKey = is_file($metadataFile) ? file_get_contents($metadataFile) : false;
        if ($cachedKey === false
            || trim($cachedKey) !== $this->getMiscObjectCacheKey($sourceFile, $objectFile)) {
            return false;
        }
        $objectMtime = filemtime($objectFile);
        $sourceMtime = filemtime($sourceFile);
        return $objectMtime !== false
            && $sourceMtime !== false
            && $objectMtime >= $sourceMtime
            && $objectMtime >= $this->nanoRuntimeHeaderMtime;
    }

    protected function getSourceCompileCommandOptions(string $sourceFile, ?string $language): CompileOptions
    {
        if ($this->isProjectRuntimeEntryFile($sourceFile)) {
            return $this->getProjectRuntimeEntryCompileCommandOptions();
        }

        $options = match ($language) {
            null => $this->getCompileCommandOptions(),
            'c' => $this->getCCompileCommandOptions(),
            default => $this->getNativeCompileCommandOptions($language),
        };
        if (($this->isGeneratedProjectSource($sourceFile)
                || isset($this->nanoRuntimeSources[$sourceFile])
                || $this->isExternalNativeSource($sourceFile))
            && isset($options['forced_include'])) {
            // Generated translation units include their declaration headers
            // themselves. Project-provided native sources include <phpx.h> and
            // the Windows SDK headers in their own order; forcing the library
            // declaration header before them breaks that order (for example
            // UIAutomationClient.h loses the `interface` macro).
            $values = $options->toArray();
            unset($values['forced_include']);
            $options = new CompileOptions($values);
        }
        if ($this->isExternalNativeSource($sourceFile)
            && $this->getCompilerBackend()->supportsSourceDependencies()) {
            $options = $options->with(
                'dependency_file',
                $this->getExternalDependencyFile($this->getObjectFile($sourceFile)),
            );
        }
        return $options;
    }

    protected function buildCompileFileCommand(string $sourceFile, string $objectFile): string
    {
        $language = $this->getLanguageFromExtension($sourceFile);
        $options = $this->getSourceCompileCommandOptions($sourceFile, $language);
        return $this->getNativeBuilder()->compileCommand($sourceFile, $objectFile, $options, $language);
    }

    public function compile(array $sourceFiles): array
    {
        $sourceFiles = $this->prepareNativeSourceFiles($sourceFiles);
        $this->prepareNativeCompilationEnvironment();
        return $this->dispatchNativeCompilation($sourceFiles);
    }

    /** @param list<string> $sourceFiles @return list<string> */
    private function prepareNativeSourceFiles(array $sourceFiles): array
    {
        if ($this->isNanoMode()) {
            return $this->composeNanoRuntimeSources($sourceFiles);
        }
        if ($this->isBuildModeEmbed()) {
            array_push($sourceFiles, ...$this->getEmbeddedRuntimeSources());
        }

        if ($this->isBuildModeBin()
            && !$this->isWasiTarget()
            && !$this->isIosTarget()) {
            $sourceFiles[] = $this->getPhpxDir() . '/src/misc/php_cli_process_title.c';
            $sourceFiles[] = $this->getPhpxDir() . '/src/misc/ps_title.c';
        }
        return $sourceFiles;
    }

    /** @return list<string> */
    private function getEmbeddedRuntimeSources(): array
    {
        $sources = [];
        if (!$this->isSapiBuild() || $this->hasSapi('embed')) {
            $runtimeSource = $this->getPhpxDir() . '/src/misc/typephp_runtime.cc';
            // PHPX 2.6.3 keeps the common runtime in typephp_main.cc. Newer PHPX
            // versions split it out so the object can be shared across projects.
            if (is_file($runtimeSource)) {
                $sources[] = $runtimeSource;
            }
            $sources[] = $this->getPhpxDir() . '/src/misc/typephp_main.cc';
        }
        if ($this->isSapiBuild() || $this->embeddedFiles !== [] || $this->embeddedOpcodeFiles !== []) {
            $sources[] = $this->getPhpxDir() . '/src/misc/typephp_opcode_table.cc';
            if ($this->isSapiBuild()) {
                $sources[] = $this->getPhpxDir() . '/src/misc/typephp_sapi.cc';
            }
            // typephp_opcode_table.cc calls typephp_opcache_load() from an
            // unconditional code path, so the decoder object has to take part in
            // the link even when the project embeds no opcode blob at all.
            $sources[] = $this->getEmbeddedOpcodeDecoderSource();
        }
        return $sources;
    }

    private function getEmbeddedOpcodeDecoderSource(): string
    {
        // Prefer the PHP CLI that generated the blobs. A project that embeds no
        // opcode blob has no such CLI, but still links the (unused) decoder, so
        // fall back to the target PHP version the decoder is compiled against.
        if ($this->opcodeBuildPhpVersion === '') {
            $this->probeOpcodeBuildExtensionArgs();
        }
        $version = $this->opcodeBuildPhpVersion === ''
            ? $this->phpVersion
            : $this->opcodeBuildPhpVersion;
        if (!preg_match('/^8\.(4|5)\./', $version, $versionMatch)) {
            throw new \RuntimeException("Unsupported opcode decoder PHP version: {$version}");
        }
        return $this->getPhpxDir() . '/thirdparty/opcache/opcode_unserialize_8'
            . $versionMatch[1] . '.c';
    }

    private function prepareNativeCompilationEnvironment(): void
    {
        if (!$this->isNanoMode()) {
            $this->preparePhpXPrecompiledHeader();
        }
        $this->compileResourceFile();
    }

    /** @param list<string> $sourceFiles @return list<string> */
    private function dispatchNativeCompilation(array $sourceFiles): array
    {
        if ($this->maxJob <= 1) {
            return $this->compileSourceFile($sourceFiles);
        }

        if (function_exists('proc_open') && function_exists('proc_get_status')) {
            return $this->compileWithProcessPool($sourceFiles, $this->maxJob);
        }

        $this->climate->out(
            'proc_open/proc_get_status unavailable, using sequential compilation',
        );
        return $this->compileSourceFile($sourceFiles);
    }

    /** @param list<string> $generatedSources @return list<string> */
    private function composeNanoRuntimeSources(array $generatedSources): array
    {
        $composition = (new NanoSourceComposer(
            $this->compilerRuntime->installationRoot,
            $this->getPlatform()->getName(),
        ))->compose(
            $this->getBuildDir(),
            $this->targetName,
            true,
            $this->getCompilationStatistics(),
            $this->isBuildModeLib(),
        );
        $this->nanoRuntimeIncludePaths = $composition['includeDirs'];
        $this->nanoRuntimeDefines = $composition['defines'];
        $this->nanoRuntimeSources = array_fill_keys($composition['packageSources'], true);
        $this->nanoRuntimeHeaderMtime = $this->latestNativeHeaderMtime(
            $this->nanoRuntimeIncludePaths,
        );

        return array_values(array_unique([
            ...$generatedSources,
            ...$composition['packageSources'],
            $composition['registry'],
        ]));
    }

    /** @param list<string> $directories */
    private function latestNativeHeaderMtime(array $directories): int
    {
        $latest = 0;
        foreach ($directories as $directory) {
            if (!is_dir($directory)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $latest = max($latest, $file->getMTime());
                }
            }
        }
        return $latest;
    }

    protected function preparePhpXPrecompiledHeader(): void
    {
        $backend = $this->getCompilerBackend();
        if (!$backend->supportsPrecompiledHeaders()) {
            return;
        }

        $phpxDir = $this->getPhpxDir();
        $phpDir = $this->getPhpDir();
        $dependencies = [
            $phpxDir . '/include',
            $phpxDir . '/src/misc',
            $phpxDir . '/thirdparty/mpdecimal/libmpdec',
            $phpxDir . '/thirdparty/mpdecimal/libmpdec++',
            $phpDir . '/include',
        ];

        try {
            $result = (new PrecompiledHeaderManager($backend, $this->getNativeBuilder()))->prepare(
                $this->globalHeaders,
                $dependencies,
                $this->getBuildDir() . '/cache/pch',
                $this->getPrecompiledHeaderCompileCommandOptions(),
            );
            $this->precompiledHeaderLease = $result['lease'];
            $this->precompiledHeader = [
                'header' => $result['header'],
                'artifact' => $result['artifact'],
            ];
            $displayArtifact = $this->getRelativePath($result['artifact']);
            $this->climate->darkGray($result['cached']
                ? '[pch] cache: ' . $displayArtifact
                : '[pch] built: ' . $displayArtifact);
        } catch (\Throwable $e) {
            // PCH is an optimization. A compiler-specific failure must not make
            // an otherwise valid TypePHP project unbuildable.
            $this->precompiledHeader = null;
            $this->precompiledHeaderLease = null;
            $this->climate->out('[pch] disabled: ' . $e->getMessage());
        }
    }

    protected function compileSourceFile(array $sourceFiles): array
    {
        $this->memoizeGeneratedCompileInputs = true;
        $this->generatedCompileInputCache = [];
        $this->generatedSdkHeaderMtime = null;
        $this->generatedIncludeRoot = null;
        try {
            return $this->compileSourceFileUncached($sourceFiles);
        } finally {
            $this->memoizeGeneratedCompileInputs = false;
            $this->generatedCompileInputCache = [];
            $this->generatedSdkHeaderMtime = null;
            $this->generatedIncludeRoot = null;
        }
    }

    private function compileSourceFileUncached(array $sourceFiles): array
    {
        $objectFiles = [];
        $totalFiles = count($sourceFiles);
        $failedFiles = [];

        $this->climate->lightBlue("Starting compilation for {$totalFiles} files");

        $index = 0;
        foreach ($sourceFiles as $cppFile) {
            $objectFile = $this->getObjectFile($cppFile);

            try {
                $this->compileFile($cppFile, $objectFile, false);
                if (is_file($objectFile)) {
                    $objectFiles[] = $objectFile;
                } else {
                    $failedFiles[] = $cppFile;
                    $this->climate->red("Compilation failed: {$cppFile}");
                    $index++;
                    continue;
                }
            } catch (\Throwable $e) {
                $failedFiles[] = $cppFile;
                $this->climate->red("Compilation error: {$cppFile} - " . $e->getMessage());
                $index++;
                continue;
            }

            $index++;
            if ($this->noProgress) {
                $percent = intval($index / $totalFiles * 100);
                $cppFileShorted = $this->removeCommonPrefix($this->buildDir, $cppFile);
                $this->climate->white("[{$index}/{$totalFiles}] {$percent}% {$cppFileShorted}");
            }
        }

        if (!empty($failedFiles)) {
            throw new \Exception('Compilation failed for: ' . implode(', ', $failedFiles));
        }

        $this->climate->green("Successfully prepared {$totalFiles} files");
        return $objectFiles;
    }

    protected function compileWithProcessPool(array $sourceFiles, int $job): array
    {
        // Generation/formatting is finished. Share immutable file digests only
        // for this native build, including completion callbacks, then discard.
        $this->memoizeGeneratedCompileInputs = true;
        $this->generatedCompileInputCache = [];
        $this->generatedSdkHeaderMtime = null;
        $this->generatedIncludeRoot = null;
        try {
            return $this->compileWithProcessPoolUncached($sourceFiles, $job);
        } finally {
            $this->memoizeGeneratedCompileInputs = false;
            $this->generatedCompileInputCache = [];
            $this->generatedSdkHeaderMtime = null;
            $this->generatedIncludeRoot = null;
        }
    }

    private function compileWithProcessPoolUncached(array $sourceFiles, int $job): array
    {
        $totalFiles = count($sourceFiles);
        $this->climate->lightBlue("Preparing native compilation for {$totalFiles} files with {$job} jobs");
        $progress = null;
        if (!$this->noProgress) {
            $progress = new Progressbar();
            $progress->barStyle([AnsiTerminal::FG_GREEN])
                ->percentageStyle([AnsiTerminal::TEXT_BOLD])
                ->labelStyle([AnsiTerminal::FG_CYAN])
            ;
            $progress->renderInPlace(0, $totalFiles, 'Compiling');
        }

        $tasks = [];
        $cachedObjects = [];
        $taskMetadata = [];
        $completedBeforeDispatch = 0;
        foreach (SourceCompileQueue::largestFirst($sourceFiles) as $source) {
            $object = $this->getObjectFile($source);
            $task = $this->prepareCompileFileTask($source, $object, true);
            if ($task === null) {
                $cachedObjects[] = $object;
                $completedBeforeDispatch++;
                if ($this->noProgress) {
                    $percent = $completedBeforeDispatch >= $totalFiles
                        ? 100
                        : min(99, (int) ceil($completedBeforeDispatch / $totalFiles * 100));
                    $shortSource = $this->removeCommonPrefix($this->buildDir, $source);
                    $this->climate->white(
                        "[{$completedBeforeDispatch}/{$totalFiles}] {$percent}% {$shortSource} [cache]",
                    );
                }
                continue;
            }
            $tasks[] = [
                'source' => $source,
                'object' => $object,
                'command' => $this->getNativeBuilder()->compileCommand(
                    $source,
                    $object,
                    $task['options'],
                    $task['language'],
                ),
            ];
            $taskMetadata[$object] = $task;
        }

        $toCompile = count($tasks);
        $this->climate->lightBlue(sprintf(
            'Compilation plan: %d cached, %d to compile (%d total)',
            $completedBeforeDispatch,
            $toCompile,
            $totalFiles,
        ));
        if ($completedBeforeDispatch > 0 && !$this->noProgress) {
            $progress->renderInPlace($completedBeforeDispatch, $totalFiles, 'Compiling');
        }

        $result = $this->getNativeBuilder()->dispatchProcessParallel(
            $tasks,
            $job,
            function (
                string $source,
                string $object,
                string $command,
                array $output,
                int $status,
                bool $success,
                int $completed,
            ) use ($progress, $totalFiles, $completedBeforeDispatch, $taskMetadata): void {
                $absoluteCompleted = $completedBeforeDispatch + $completed;
                if ($success) {
                    $this->finalizeCompileFileTask($source, $object, $taskMetadata[$object]);
                } else {
                    if (!$this->noProgress) {
                        echo PHP_EOL;
                    }
                    foreach ($output as $line) {
                        $this->climate->red($line);
                    }
                    $this->climate->red("Compilation failed: {$source} (exit status {$status})");
                    $this->climate->comment($command);
                }
                if ($this->noProgress) {
                    $percent = $absoluteCompleted >= $totalFiles
                        ? 100
                        : min(99, (int) ceil($absoluteCompleted / $totalFiles * 100));
                    $shortSource = $this->removeCommonPrefix($this->buildDir, $source);
                    $this->climate->white("[{$absoluteCompleted}/{$totalFiles}] {$percent}% {$shortSource}");
                } else {
                    $progress->renderInPlace($absoluteCompleted, $totalFiles, 'Compiling');
                }
            },
            true,
        );

        if (!$this->noProgress) {
            echo PHP_EOL;
        }

        if ($result['failures'] !== []) {
            throw new \Exception('Compilation failed for: ' . implode(', ', $result['failures']));
        }
        $this->climate->green(
            "Successfully prepared {$totalFiles} files ({$completedBeforeDispatch} cached, {$toCompile} compiled)",
        );
        // Parallel completion and cache-hit order are intentionally unrelated
        // to dependency order. Return objects in the stable source-list order
        // so the link command (and therefore its cache key) is reproducible.
        return array_map($this->getObjectFile(...), $sourceFiles);
    }

    public function output(string $message, string $style = 'out'): void
    {
        $this->climate->{$style}($message);
    }

    protected function buildLinkCommand(array $objectFiles, string $targetFile): string
    {
        return $this->getNativeBuilder()->linkCommand($objectFiles, $targetFile, $this->getLinkCommandOptions());
    }

    /** @param list<string> $objectFiles */
    private function getLinkCacheKey(array $objectFiles, string $targetFile): string
    {
        return hash('sha256', $this->buildLinkCommand($objectFiles, $targetFile));
    }

    /** @param list<string> $objectFiles */
    private function hasLinkCache(array $objectFiles, string $targetFile): bool
    {
        if ($this->climate->arguments->defined('force')
            || $this->enableProfiler
            || !is_file($targetFile)) {
            return false;
        }
        $targetMtime = filemtime($targetFile);
        if ($targetMtime === false) {
            return false;
        }
        foreach ($objectFiles as $objectFile) {
            $objectMtime = is_file($objectFile) ? filemtime($objectFile) : false;
            if ($objectMtime === false || $targetMtime < $objectMtime) {
                return false;
            }
        }
        $metadata = $this->getLinkCacheMetadataFile($targetFile);
        $key = is_file($metadata) ? file_get_contents($metadata) : false;
        return is_string($key) && trim($key) === $this->getLinkCacheKey($objectFiles, $targetFile);
    }

    private function getLinkCacheMetadataFile(string $targetFile): string
    {
        // Both modes overwrite the same executable. Only the last link command can be a hit.
        return ($this->treeShakingBuildRoot ?? $this->getBuildDir()) . DIRECTORY_SEPARATOR . 'cache'
            . DIRECTORY_SEPARATOR . 'link' . DIRECTORY_SEPARATOR
            . basename($targetFile) . '.typephp-link-cache';
    }

    /** @param list<string> $objectFiles */
    private function writeLinkCache(array $objectFiles, string $targetFile): void
    {
        $metadata = $this->getLinkCacheMetadataFile($targetFile);
        if (!is_dir(dirname($metadata)) && !mkdir(dirname($metadata), 0777, true)
            && !is_dir(dirname($metadata))) {
            throw new \RuntimeException('Cannot create link cache directory: ' . dirname($metadata));
        }
        if (file_put_contents($metadata, $this->getLinkCacheKey($objectFiles, $targetFile) . PHP_EOL) === false) {
            throw new \RuntimeException('Cannot write link cache metadata: ' . $metadata);
        }
    }

    /** @param list<string> $objectFiles @return list<string> */
    private function selectLibraryRuntimeObjects(array $objectFiles): array
    {
        $runtimeObjects = [];
        foreach (['typephp_runtime.cc', 'typephp_main.cc'] as $source) {
            $file = $this->getPhpxDir() . '/src/misc/' . $source;
            if (is_file($file)) {
                $runtimeObjects[] = $this->getObjectFile($file);
            }
        }
        $projectObjects = array_values(array_diff($objectFiles, $runtimeObjects));
        $inspectors = [];
        foreach (['nm', 'llvm-nm'] as $tool) {
            $path = \TypePhp\Build\ExecutableLocator::resolve($tool);
            if ($path !== null) {
                $inspectors[$path] = true;
            }
        }
        if ($inspectors === []) {
            $this->error('Library builds require nm or llvm-nm to inspect native runtime entry points');
        }
        $symbols = '';
        $status = 1;
        foreach (array_keys($inspectors) as $nm) {
            $process = proc_open([$nm, '-u', ...$projectObjects], [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['redirect', 1],
            ], $pipes);
            if (!is_resource($process)) {
                continue;
            }
            fclose($pipes[0]);
            $symbols = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $status = proc_close($process);
            if ($status === 0) {
                break;
            }
            // GNU nm may not understand LLVM LTO objects. Retry with LLVM's
            // inspector before rejecting an otherwise supported Clang build.
        }
        if ($status !== 0) {
            $this->error('Unable to inspect library runtime entry points: ' . $symbols);
        }
        // Inspect real object symbols, not source text. C/C++ adapters that
        // explicitly start PHP keep the standalone Embed entry and libphp.
        // Ordinary libraries inherit PHP from their bin/ext consumer; loading
        // libphp into a PHP extension can bind to a second, unstarted ZendVM.
        $this->libraryEmbedsPhp = preg_match(
            '/(?:^|\\s)_?(?:typephp_' . preg_quote($this->targetName, '/')
                . '_runtime_(?:init|shutdown)|typephp_runtime_(?:start|stop))\\s*$/m',
            $symbols,
        ) === 1;
        return $this->libraryEmbedsPhp ? $objectFiles : $projectObjects;
    }

    public function build(array $objectFiles): string
    {
        if ($this->isBuildModeLib() && !$this->isNanoMode()
            && ($this->isLinux() || $this->isMacos())
            && !$this->isAndroidTarget() && !$this->isIosTarget() && !$this->isWasiTarget()
            && !$this->fullStatic && !$this->isPhpBuilderBuild()
        ) {
            $objectFiles = $this->selectLibraryRuntimeObjects($objectFiles);
        }
        if ($this->isPhpBuilderBuild()) {
            if ($this->sapiPhpSourceDirectory === null
                || $this->sapiPhpBuildDirectory === null
                || $this->sapiPhpxArchive === null
                || $this->sapiRuntimeArchives === []) {
                throw new \LogicException('PHP builder runtime was not prepared before linking');
            }
            $outputs = $this->getSapiOutputFiles();
            $mainObject = $this->getObjectFile($this->getPhpxDir() . '/src/misc/typephp_main.cc');
            $runtimeObject = $this->getObjectFile($this->getPhpxDir() . '/src/misc/typephp_runtime.cc');
            $sapiObject = $this->getObjectFile($this->getPhpxDir() . '/src/misc/typephp_sapi.cc');
            $processTitleObject = $this->getObjectFile(
                $this->getPhpxDir() . '/src/misc/php_cli_process_title.c',
            );
            $psTitleObject = $this->getObjectFile($this->getPhpxDir() . '/src/misc/ps_title.c');
            $internalFunctionsObject = $this->getObjectFile(
                $this->getBuildDir() . '/sapi-internal-functions-' . $this->targetName . '.c',
            );

            if ($this->isSapiBuild()) {
                $sapiTargets = array_values(array_intersect($this->sapiTargets, ['cli', 'fpm']));
                $sapiObjects = array_values(array_diff(
                    $objectFiles,
                    [$mainObject, $runtimeObject, $processTitleObject, $psTitleObject],
                ));
                try {
                    (new SapiApplicationLinker(
                        $this->sapiPhpSourceDirectory,
                        $this->sapiPhpBuildDirectory,
                        $this->sapiPhpxArchive,
                        $this->sapiRuntimeArchives,
                        $this->getBuildDir(),
                        $sapiTargets,
                        $this->sapiEntryFile,
                        fn (string $message) => $this->output($message, 'lightBlue'),
                    ))->link($sapiObjects, $outputs);
                } catch (\Throwable $exception) {
                    $this->error('PHP builder SAPI link failed: ' . $exception->getMessage());
                }
            }
            if ($this->hasSapi('embed')) {
                $embedObjects = array_values(array_diff(
                    $objectFiles,
                    [$sapiObject, $internalFunctionsObject],
                ));
                $this->linkNativeTarget($embedObjects, $outputs['embed'], false);
            }

            $runnableTargets = array_values(array_intersect($this->sapiTargets, ['embed', 'cli']));
            $primaryTarget = $runnableTargets[0] ?? $this->sapiTargets[0];
            $target = $outputs[$primaryTarget];
            $this->climate->green('Build successful: ' . implode(', ', $outputs));
            return $target;
        }
        return $this->linkNativeTarget($objectFiles, $this->getTargetFileName());
    }

    /** @param list<string> $objectFiles */
    private function linkNativeTarget(
        array $objectFiles,
        string $targetFile,
        bool $announceSuccess = true,
    ): string
    {

        // Windows: add the .res resource file to the link
        if ($this->isWindows() && $this->hasResourceFile()) {
            $resFile = $this->getResourceResFile();
            if (file_exists($resFile)) {
                $objectFiles[] = $resFile;
            }
        }

        if ($this->hasLinkCache($objectFiles, $targetFile)) {
            $this->climate->darkGray('[incremental] link cache: ' . $targetFile);
            if ($announceSuccess) {
                $this->climate->green('Build successful: ' . $targetFile);
            }
            return $targetFile;
        }

        $buildError = null;
        try {
            $result = $this->getNativeBuilder()->link($objectFiles, $targetFile, $this->getLinkCommandOptions());
        } catch (\RuntimeException $exception) {
            $this->error($exception->getMessage());
        }
        $this->climate->comment($result['command']);
        foreach ($result['output'] as $line) {
            $this->climate->out($line);
        }
        if ($result['status'] !== 0) {
            $buildError = 'link failed: ' . $targetFile;
        } elseif (!$result['generated']) {
            $buildError = 'target file not generated: ' . $targetFile;
        }

        if ($buildError !== null) {
            $this->error($buildError);
        }

        if ($this->isNanoMode()) {
            $this->auditNanoArtifact($objectFiles, $targetFile);
        }
        $this->writeLinkCache($objectFiles, $targetFile);

        if ($announceSuccess) {
            $this->climate->green('Build successful: ' . $targetFile);
        }

        return $targetFile;
    }

    /** @param list<string> $objectFiles */
    private function auditNanoArtifact(array $objectFiles, string $targetFile): void
    {
        $this->climate->info('Auditing Nano runtime dependencies');
        $auditor = new NativeDependencyAuditor();
        if ($this->isWasiTarget()) {
            $nm = getenv('TYPEPHP_WASI_NM');
            if (!is_string($nm) || $nm === '') {
                $compiler = $this->getCompilerBackend()->getCompilerCommand();
                $candidate = dirname($compiler) . DIRECTORY_SEPARATOR . 'llvm-nm';
                $nm = is_executable($candidate) ? $candidate : 'llvm-nm';
            }
            $auditor->assertUndefinedSymbols(
                'wasip2',
                $this->captureNativeCommand([$nm, '--undefined-only', ...$objectFiles]),
            );
            return;
        }
        if ($this->isAndroidTarget()) {
            $nm = getenv('TYPEPHP_ANDROID_NM');
            if (!is_string($nm) || $nm === '') {
                $compiler = $this->getCompilerBackend()->getCompilerCommand();
                $candidate = dirname($compiler) . DIRECTORY_SEPARATOR . 'llvm-nm';
                $nm = is_executable($candidate) ? $candidate : 'llvm-nm';
            }
            $auditor->assertUndefinedSymbols(
                'android',
                $this->captureNativeCommand([$nm, '--undefined-only', $targetFile]),
            );
            return;
        }
        if ($this->isWindows()) {
            $command = ['dumpbin', '/imports', $targetFile];
            $backend = $this->getCompilerBackend();
            if ($backend instanceof \TypePhp\Backend\Clang) {
                $compiler = \TypePhp\Build\ExecutableLocator::resolve(
                    \TypePhp\Backend\CompilerFactory::getCommandProgram($backend->getCompilerCommand()),
                );
                $readobj = $compiler === null ? null
                    : \TypePhp\Build\ExecutableLocator::resolve(dirname($compiler) . '/llvm-readobj.exe');
                $command = [$readobj ?? 'llvm-readobj', '--coff-imports', $targetFile];
            }
            $auditor->assertWindowsImports(
                $this->captureNativeCommand($command),
            );
            return;
        }
        /* Native objects may deliberately provide an OS ABI to one another
         * (for example a freestanding syscall shim). Only unresolved imports
         * in the final ELF cross the host-capability boundary. */
        $auditor->assertUndefinedSymbols(
            'native',
            $this->captureNativeCommand(['nm', '-u', $targetFile]),
        );
    }

    /** @param list<string> $command */
    private function captureNativeCommand(array $command): string
    {
        $process = proc_open(
            $command,
            [STDIN, ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            getcwd() ?: $this->rootPath,
        );
        if (!is_resource($process)) {
            throw new \RuntimeException("Unable to start Nano audit tool: {$command[0]}");
        }
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        if ($status !== 0) {
            throw new \RuntimeException("Nano audit command failed with status {$status}" . ($stderr === '' ? '' : ": {$stderr}"));
        }
        return (string) $stdout;
    }

    protected function getNativeBuilder(): NativeBuilder
    {
        return $this->nativeBuilder ??= new NativeBuilder($this->getCompilerBackend());
    }

    public function isRunRequested(): bool
    {
        return $this->climate->arguments->defined('run');
    }

    public function isDryRun(): bool
    {
        return $this->dryRun;
    }

    public function run(string $targetFile): never
    {
        if ($this->isPhpBuilderBuild()
            && !$this->hasSapi('embed')
            && !$this->hasSapi('cli')) {
            $this->climate->error('--run requires an embed or CLI target in `sapi`');
            exit(1);
        }
        if ($this->buildMode !== self::BUILD_MODE_BIN && !$this->isSapiBuild()) {
            $this->climate->error('--run is only supported in binary mode (-m bin), not library or extension mode');
            exit(1);
        }

        if (DIRECTORY_SEPARATOR !== '\\' && !str_starts_with($targetFile, '/')) {
            $targetFile = './' . $targetFile;
        }

        $targetArgs = $this->getTargetArgs();
        $command = escapeshellcmd($targetFile);
        if (!empty($targetArgs)) {
            $escapedArgs = [];
            foreach ($targetArgs as $targetArg) {
                $escapedArgs[] = escapeshellarg($targetArg);
            }
            $command .= ' ' . implode(' ', $escapedArgs);
        }

        fwrite(STDERR, "Running: {$command}\n");
        passthru($command, $exitCode);
        exit($exitCode);
    }

    public function getTargetArgs(): array
    {
        return $this->climate->arguments->trailingArray() ?? [];
    }

    public function genFunctionDeclarations(string $file): void
    {
        $this->writeFile($file, $this->renderFunctionDeclarations());
    }

    /** @param array<string, FunctionDef>|null $functions */
    protected function renderFunctionDeclarations(?string $sourceFile = null, ?array $functions = null): string
    {
        $functions ??= $sourceFile === null
            ? $this->symbols->functions()
            : array_filter(
                $this->symbols->functions(),
                static fn (FunctionDef $function): bool => $function->sourceFile === $sourceFile,
            );
        $code = '#pragma once' . PHP_EOL . PHP_EOL;
        $code .= '#include <phpx.h>' . PHP_EOL;
        $code .= '#include <typephp_helper.h>' . PHP_EOL;
        $code .= '#include <typephp_fiber_generator.h>' . PHP_EOL;
        if ($sourceFile !== null && $this->declarationHeaderFiles !== []) {
            $code .= '#include <' . $this->getRuntimeDeclarationHeaderName() . '>' . PHP_EOL;
            foreach ($this->getDeclarationHeaderDependencies($sourceFile, $functions) as $header) {
                $code .= '#include <' . $header . '>' . PHP_EOL;
            }
        }
        $code .= PHP_EOL;

        if ($sourceFile === null || $this->declarationHeaderFiles === []) {
            $code .= $this->genNativeEnumDeclarations();
        }
        $code .= $this->genNativeObjectDeclarations($sourceFile);

        if ($this->isBuildModeLib()) {
            $code .= $this->genLibraryApiMacro($this->targetName);
        }
        $importLibraries = [];
        foreach ($functions as $function) {
            if ($this->isImportedFunction($function)) {
                $importLibraries[$function->importLibrary] = true;
            }
        }
        foreach (array_keys($importLibraries) as $library) {
            $code .= $this->genLibraryImportMacro($library);
        }

        $code .= $this->genDefaultArgumentHelperDeclarations($functions);

        foreach ($functions as $name => $func) {
            if ($func->abstractMethod) {
                continue;
            }
            if ($func->method && $this->isNativePointerClass($func->declaringClass)) {
                // Native methods are declared directly in their generated C++
                // class. They deliberately have no php_* free-function ABI.
                continue;
            }
            $functionDeclarationPrefix = $this->getFunctionDeclarationPrefix($func);
            $list = [];
            if ($func->method) {
                $list[] = ($this->getNativeObjectMethodThisType($func) ?? (Type::OBJECT . ' &')) . 'this_';
            }
            $argInfoList = $func->argInfoList;
            if ($argInfoList) {
                foreach ($argInfoList as $argumentIndex => $argInfo) {
                    if ($argInfo->variadic) {
                        $arg = Type::ARRAY . ' ' . $argInfo->name
                            . ' = ' . $this->genDefaultArgumentExpr($name, $argumentIndex);
                    } else {
                        $arg = $this->genArgumentDeclaration($argInfo);
                        if ($argInfo->hasDefaultValue() && !$this->isConstructorNativeFunction($func)) {
                            $arg .= ' = ' . $this->genDefaultArgumentExpr($name, $argumentIndex);
                        }
                    }
                    $list[] = $arg;
                }
            }
            if (($result = $this->nativeContainerResultType($func)) !== null) {
                array_unshift($list, $result . ' &typephp_result');
            }
            $params = implode(', ', $list);
            $functionAttribute = $this->getFunctionOptimizationAttribute($func);
            $returnType = $this->getNativeMethodReturnCppType($func);
            $code .= $functionDeclarationPrefix . $functionAttribute . $returnType . ' ' . self::PREFIX . $name . '(' . $params . ');' . PHP_EOL;
            if ($func->throwFactory) {
                $code .= 'php::Object typephp_exception_' . $name . '(' . $params . ');' . PHP_EOL;
            }
            if ($func->hasMultiReturn()) {
                $code .= 'namespace ' . self::MULTI_RETURN_NAMESPACE . ' {' . PHP_EOL;
                $code .= $functionDeclarationPrefix . $functionAttribute . $func->getMultiReturnCppType() . ' ' . self::PREFIX . $name . '(' . $params . ');' . PHP_EOL;
                $code .= '}' . PHP_EOL;
            }
        }

        return $code;
    }

    private function sourcePathId(string $realFile): string
    {
        // Hash before stripping suffixes or escaping names. Foo.php and
        // foo.stub.php must stay distinct even on case-insensitive volumes.
        return substr(hash('sha256', str_replace('\\', '/', $realFile)), 0, 10);
    }

    private function sourceHeaderStem(string $file): string
    {
        $file = realpath($file) ?: $file;
        // Materialized sources live inside the build tree. Repeating the
        // absolute worker directory in the filename can exceed MSVC's MAX_PATH.
        $normalized = str_replace('\\', '/', $file);
        $build = str_replace('\\', '/', $this->getBuildDir()) . '/';
        if (str_starts_with($normalized, $build)) {
            $path = 'build_' . substr(hash('sha256', $build), 0, 10) . '/' . substr($normalized, strlen($build));
        } else {
            $path = $this->getRelativePath($file);
        }
        $path = str_replace(['.stub.php', '.php'], '', $path);
        return $this->escapeFileName(str_replace(['/', '\\'], '_', $path)) . '_' . $this->sourcePathId($file);
    }

    public function getDeclarationHeaderFile(string $file, bool $relative = false): string
    {
        $name = $this->sourceHeaderStem($file);
        $absolute = $this->getIncludeDir() . '/php_' . $this->targetName . '_' . $name . '_decl.h';
        return $relative ? basename($absolute) : $absolute;
    }

    private function getRuntimeDeclarationHeaderName(): string
    {
        return 'php_' . $this->targetName . '_runtime_decl.h';
    }

    private function getAllDeclarationHeaderName(): string
    {
        return 'php_' . $this->targetName . '_all_decl.h';
    }

    /** @param list<string> $files */
    private function initializeDeclarationHeaderFiles(array $files): void
    {
        $this->declarationHeaderFiles = [];
        foreach ($this->getDeclarationInputFiles($files) as $file) {
            if (FileScanner::isPhpFile($file)) {
                $this->declarationHeaderFiles[$file] = $this->getDeclarationHeaderFile($file, true);
            }
        }
    }

    /** @return list<string> */
    private function getDeclarationHeadersForFile(string $file, bool $includeOwn = true): array
    {
        $headers = [];
        if ($includeOwn && isset($this->declarationHeaderFiles[$file])) {
            $headers[] = $this->declarationHeaderFiles[$file];
        }
        $owners = [$file, ...$this->getComposedTraitSourceFiles($file)];
        foreach (array_unique($owners) as $owner) {
            foreach ($this->getFileSymbolUses($owner) as $symbol) {
                $dependencyFile = $this->getSymbolDeclarationFile($symbol);
                if ($dependencyFile === null || $dependencyFile === $file) {
                    continue;
                }
                if (isset($this->declarationHeaderFiles[$dependencyFile])) {
                    $headers[] = $this->declarationHeaderFiles[$dependencyFile];
                }
            }
        }
        $headers = array_values(array_unique($headers));
        sort($headers, SORT_STRING);
        return $headers;
    }

    /**
     * Trait method bodies are emitted into each consuming class translation
     * unit, while their symbol uses are recorded under the trait source file.
     * Include those dependencies alongside the file's own uses.
     *
     * @return list<string>
     */
    private function getComposedTraitSourceFiles(string $file): array
    {
        $queue = [];
        foreach ($this->symbols->classes() as $classDef) {
            if ($classDef->sourceFile === $file) {
                foreach ($classDef->usedTraits as $trait) {
                    $queue[] = $trait;
                }
            }
        }
        $visited = [];
        $traitFiles = [];
        while ($queue !== []) {
            $traitName = array_pop($queue);
            $key = strtolower(ltrim($traitName, '\\'));
            if ($key === '' || isset($visited[$key]) || !$this->hasClass($traitName)) {
                continue;
            }
            $visited[$key] = true;
            $traitDef = $this->getClass($traitName);
            if ($traitDef->trait === null) {
                continue;
            }
            if ($traitDef->sourceFile !== $file && $traitDef->sourceFile !== '') {
                $traitFiles[$traitDef->sourceFile] = true;
            }
            foreach ($traitDef->usedTraits as $nestedTrait) {
                $queue[] = $nestedTrait;
            }
        }
        return array_keys($traitFiles);
    }

    /**
     * Declaration headers referenced by a file's own header. Bodies are not
     * part of that header, so only declaration signatures and native class
     * layouts may pull in other headers.
     *
     * @param array<FunctionDef> $functions
     * @return list<string>
     */
    private function getDeclarationHeaderDependencies(string $sourceFile, array $functions): array
    {
        $dependencies = [];
        $addClass = function (?string $class) use (&$dependencies, $sourceFile): void {
            if ($class === null || $class === '' || !$this->isNativeObjectClass($class)) {
                return;
            }
            $class = ltrim($class, '\\');
            if (!$this->hasClass($class)) {
                return;
            }
            $classFile = $this->getClass($class)->sourceFile;
            if ($classFile === $sourceFile || !isset($this->declarationHeaderFiles[$classFile])) {
                return;
            }
            $dependencies[$classFile] = $this->declarationHeaderFiles[$classFile];
        };
        $addSignature = function (FunctionDef $function) use ($addClass): void {
            if (!$function->returnsByRef) {
                if ($function->returnType === Type::OBJECT) {
                    $addClass($function->returnClass);
                }
                foreach ($function->callbackReturn['classes'] ?? [] as $class) {
                    $addClass($class);
                }
            }
            foreach ($function->argInfoList as $argument) {
                if ($argument->variadic) {
                    continue;
                }
                if ($argument->type === Type::OBJECT) {
                    $addClass($argument->declaredClass ?: $argument->class);
                }
                foreach ($argument->callbackSignature['classes'] ?? [] as $class) {
                    $addClass($class);
                }
                if ($argument->stdContainer !== null) {
                    $addClass($argument->stdContainer['class'] ?? null);
                }
            }
        };

        foreach ($functions as $function) {
            if ($function->abstractMethod
                || ($function->method && $this->isNativeObjectClass($function->declaringClass))) {
                continue;
            }
            $addSignature($function);
        }
        foreach ($this->getNativeObjectClassesInDeclarationOrder() as $class) {
            if ($class->sourceFile !== $sourceFile) {
                continue;
            }
            $addClass($class->extends);
            foreach ($class->properties as $property) {
                if ($property->flags & Modifiers::STATIC
                    || $this->isNativeObjectInheritedPropertyRedeclaration($class, $property)) {
                    continue;
                }
                if ($property->type === Type::OBJECT) {
                    $addClass($property->class);
                }
                foreach ($property->callbackSignature['classes'] ?? [] as $callbackClass) {
                    $addClass($callbackClass);
                }
                if ($property->stdContainer !== null) {
                    $addClass($property->stdContainer['class'] ?? null);
                }
            }
            foreach ($class->methods as $method) {
                if ($method->functionDef !== null && !($method->flags & Modifiers::ABSTRACT)) {
                    $addSignature($method->functionDef);
                }
            }
            $constructor = $this->findNativeObjectMethod($class->getNamespacedName(false), '__construct');
            if ($constructor?->functionDef !== null) {
                $addSignature($constructor->functionDef);
            }
            foreach ([...$class->methods, ...$class->abstractMethodDefs] as $method) {
                foreach ($this->getNativeVirtualMethodSlots($class, $method) as $slot) {
                    $slotMethod = $slot[1];
                    if ($slotMethod->functionDef !== null) {
                        $addSignature($slotMethod->functionDef);
                    }
                }
            }
        }

        $headers = array_values(array_unique($dependencies));
        sort($headers, SORT_STRING);
        return $headers;
    }

    /** @param list<string> $files */
    private function genDeclarationHeaders(array $files): void
    {
        foreach ([
            $this->getIncludeDir() . '/php_' . $this->targetName . '_func_decl.h',
            $this->getIncludeDir() . '/php_' . $this->targetName . '_data_decl.h',
        ] as $legacyHeader) {
            if (is_file($legacyHeader)) {
                @unlink($legacyHeader);
            }
        }

        $manifest = $this->getBuildDir() . '/cache/incremental/' . $this->targetName
            . '/declaration-headers.json';
        $previous = [];
        if (is_file($manifest)) {
            $decoded = json_decode((string) file_get_contents($manifest), true);
            if (is_array($decoded)) {
                $previous = array_values(array_filter($decoded, 'is_string'));
            }
        }
        $current = array_values($this->declarationHeaderFiles);
        foreach (array_diff($previous, $current) as $staleHeader) {
            $path = $this->getIncludeDir() . '/' . basename($staleHeader);
            if (is_file($path)) {
                @unlink($path);
            }
        }

        $runtimeHeader = $this->getIncludeDir() . '/' . $this->getRuntimeDeclarationHeaderName();
        $this->writeFile($runtimeHeader, '#pragma once' . PHP_EOL . PHP_EOL
            . $this->renderDataDeclarations(null, true, false)
            . $this->genNativeEnumDeclarations()
            . $this->genNativeObjectForwardDeclarations());
        $functionsBySource = null;
        foreach ($this->declarationHeaderFiles as $file => $header) {
            if (!$this->shouldRegeneratePhpFile($file)) {
                continue;
            }
            // Group once, only if a header needs regeneration. Keep this local
            // so later passes see symbols finalized by their own conversion.
            if ($functionsBySource === null) {
                $functionsBySource = [];
                foreach ($this->symbols->functions() as $name => $function) {
                    $functionsBySource[$function->sourceFile][$name] = $function;
                }
            }
            $code = $this->renderFunctionDeclarations($file, $functionsBySource[$file] ?? []);
            $code .= $this->renderDataDeclarations($file, false, false);
            $this->writeFile(
                $this->getIncludeDir() . '/' . $header,
                $code,
                $this->shouldRegeneratePhpFile($file),
            );
        }
        $allDeclarations = '#pragma once' . PHP_EOL . PHP_EOL;
        $allDeclarations .= '#include <' . $this->getRuntimeDeclarationHeaderName() . '>' . PHP_EOL;
        foreach ($current as $header) {
            $allDeclarations .= '#include <' . $header . '>' . PHP_EOL;
        }
        $this->writeFile(
            $this->getIncludeDir() . '/' . $this->getAllDeclarationHeaderName(),
            $allDeclarations,
        );
        $this->writeFile(
            $manifest,
            json_encode($current, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL,
        );
    }

    protected function getLibraryApiMacroName(): string
    {
        return 'TYPEPHP_' . strtoupper($this->targetName) . '_API';
    }

    protected function genLibraryApiMacro(string $library): string
    {
        $apiMacro = $this->getNamedLibraryApiMacroName($library);
        $exportsMacro = $this->getNamedLibraryExportsMacroName($library);
        $code = "#if defined({$exportsMacro})\n";
        $code .= "# define {$apiMacro} TYPEPHP_SYMBOL_EXPORT\n";
        $code .= "#else\n";
        $code .= "# define {$apiMacro} TYPEPHP_SYMBOL_IMPORT\n";
        return $code . "#endif\n\n";
    }

    protected function genLibraryImportMacro(string $library): string
    {
        $importMacro = $this->getNamedLibraryImportMacroName($library);
        return "#define {$importMacro} TYPEPHP_SYMBOL_IMPORT\n\n";
    }

    protected function getFunctionDeclarationPrefix(FunctionDef $function): string
    {
        if ($this->isImportedFunction($function)) {
            return $this->getNamedLibraryImportMacroName($function->importLibrary) . ' ';
        }
        if ($this->isBuildModeLib() && $function->exported) {
            return $this->getLibraryApiMacroName() . ' ';
        }
        return 'extern ';
    }

    protected function getFunctionOptimizationAttribute(FunctionDef $function): string
    {
        if ($function->hot) {
            return 'TYPEPHP_HOT_ATTRIBUTE ';
        }
        if ($function->cold) {
            return 'TYPEPHP_COLD_ATTRIBUTE ';
        }
        return '';
    }

    protected function isImportedFunction(FunctionDef $function): bool
    {
        return $function->importLibrary !== '';
    }

    protected function getNamedLibraryApiMacroName(string $library): string
    {
        return 'TYPEPHP_' . strtoupper($library) . '_API';
    }

    protected function getNamedLibraryImportMacroName(string $library): string
    {
        return 'TYPEPHP_' . strtoupper($library) . '_IMPORT';
    }

    protected function getNamedLibraryExportsMacroName(string $library): string
    {
        return 'TYPEPHP_' . strtoupper($library) . '_EXPORTS';
    }

    protected function getLibraryExportsMacroName(): string
    {
        return $this->getNamedLibraryExportsMacroName($this->targetName);
    }

    public function getBuildMode(): string
    {
        return $this->buildMode;
    }

    /** Write the public WIT contract and PHPX host-bindgen manifest. */
    public function writeWasmInterface(
        string $manifestFile,
        string $witFile,
        string $adapterFile,
        string $asyncExportsFile,
        string $package,
        string $world,
    ): void {
        if (!$this->isWasiTarget() || !$this->isBuildModeLib()) {
            $this->error('WIT interfaces can only be generated for a WASI library build');
        }
        try {
            $generator = new WasmInterfaceGenerator();
            $manifest = $generator->buildManifest(
                $this->symbols->functions(),
                $package,
                $world,
                $this->targetName,
                fn (FunctionDef $function): string => self::PREFIX
                    . $this->getNativeName($function->name, $function->namespace),
            );
            foreach (array_unique([
                dirname($manifestFile),
                dirname($witFile),
                dirname($adapterFile),
                dirname($asyncExportsFile),
            ]) as $directory) {
                if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
                    throw new \RuntimeException("Unable to create WASM interface directory: {$directory}");
                }
            }
            $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (file_put_contents($manifestFile, $json . PHP_EOL) === false
                || file_put_contents($witFile, $generator->renderWit($manifest)) === false
                || file_put_contents($adapterFile, $generator->renderCppAdapter($manifest)) === false
                || file_put_contents($asyncExportsFile, $generator->renderJcoAsyncExports($manifest)) === false) {
                throw new \RuntimeException('Unable to write the generated WASM interface');
            }
        } catch (\Throwable $exception) {
            $this->error($exception->getMessage());
        }
    }

    public function getArgInfoStubFilename(string $stubFile): string
    {
        $file = realpath($stubFile) ?: $stubFile;
        // gen_stub uses the basename as part of C++ identifiers.
        $stem = str_replace(['.stub.php', '.php'], '', basename($file));
        $name = preg_replace('/[^A-Za-z0-9_]/', '_', $stem);
        return dirname($file) . '/' . $name . '_' . $this->sourcePathId($file);
    }

    public function isNativeClassForStub(string $class): bool
    {
        return $this->isNativeObjectClass($class);
    }

    public function isNativeFunctionForStub(string $function): bool
    {
        // gen_stub passes a PHP name, while the symbol table uses the C++ name.
        $name = ltrim($function, '\\');
        $symbol = $this->escapeNamespace($name);
        if (!$this->hasFunction($symbol)) {
            return false;
        }
        $definition = $this->getFunction($symbol);
        return !$definition->method && strcasecmp($definition->getNamespacedName(), $name) === 0
            && $this->functionRequiresNativeAbi($definition);
    }

    public function isNativeMethodForStub(string $class, string $method): bool
    {
        $function = $this->findAotMethodFunctionDef(ltrim($class, '\\'), $method);
        return $function !== null && $this->functionRequiresNativeAbi($function);
    }

    public function getArgInfoHeaderFile(string $file, bool $relative = false): string
    {
        $filename = self::PREFIX . $this->sourceHeaderStem($file) . '_arginfo.h';
        return $relative ? $filename : $this->getIncludeDir() . '/' . $filename;
    }

    private function genStdJsonSources(): array
    {
        $file = $this->getBuildDir() . '/std-json-' . $this->targetName . '.cc';
        if (!$this->stdJsonRoots) {
            // An incremental build may have lost its last jsonEncode() call.
            if (is_file($file)) {
                $this->removeGeneratedSourceArtifacts($file);
            }
            return [];
        }
        foreach ($this->stdJsonRoots as $roots) {
            foreach ($roots as $info) {
                $this->stdJsonRoot($info, null);
            }
        }
        ksort($this->stdJsonFunctions);
        $code = $this->renderIncludeHeaderFiles([
            ...$this->getGeneratedSourceGlobalHeaders(),
            $this->getRuntimeDeclarationHeaderName(),
            ...array_values($this->declarationHeaderFiles),
            'typephp_std_json.h',
        ]);
        $code .= 'namespace ' . $this->getProjectNamespace() . " {\n";
        foreach ($this->stdJsonFunctions as $function) {
            $code .= $function['signature'] . ";\n";
        }
        foreach ($this->stdJsonFunctions as $function) {
            $code .= "\n" . $function['signature'] . " {\n" . $function['body'] . "}\n";
        }
        $this->writeFile($file, $code . "}\n");
        $this->registerGeneratedProjectSource($file);
        return [$file];
    }

    public function genIncludeHeaderFiles(bool $allDeclarations = false): string
    {
        $globalHeaders = $this->getGeneratedSourceGlobalHeaders();
        if ($this->declarationHeaderFiles === []) {
            $declarationHeaders = [$this->getRuntimeDeclarationHeaderName()];
        } elseif ($allDeclarations) {
            $declarationHeaders = [
                $this->getRuntimeDeclarationHeaderName(),
                ...array_values($this->declarationHeaderFiles),
            ];
        } else {
            $declarationHeaders = [
                $this->getRuntimeDeclarationHeaderName(),
                ...$this->getDeclarationHeadersForFile($this->file),
            ];
        }
        return $this->renderIncludeHeaderFiles([
            ...$globalHeaders,
            ...$declarationHeaders,
            ...$this->localHeaders,
        ]) . $this->renderGlobalDeclarationsForSource($this->file)
            . $this->stdJsonDeclarations($this->file)
            . ($this->usesThreads ? $this->threadDeclarations(array_keys($this->threadBodies)) : '');
    }

    private function renderGlobalDeclarationsForSource(string $sourceFile): string
    {
        $lines = [];
        foreach ($this->globalVarsInFile[$sourceFile] ?? [] as $name => $_) {
            $cppType = isset($this->nativeGlobalObjects[$name])
                ? $this->getNativeStorageType($this->nativeGlobalObjects[$name])
                : Type::VAR;
            $lines[] = 'extern THREAD_LOCAL ' . $cppType . ' ' . $this->escapeGlobalVar($name) . ';';
        }
        foreach ($this->nativeStaticInitializersInFile[$sourceFile] ?? [] as $name => $_) {
            $lines[] = 'extern THREAD_LOCAL bool ' . $this->escapeGlobalVar($name) . ';';
        }
        if ($lines === []) {
            return '';
        }
        sort($lines, SORT_STRING);
        return PHP_EOL . 'namespace ' . $this->getProjectNamespace() . ' {' . PHP_EOL
            . implode(PHP_EOL, $lines) . PHP_EOL . '}' . PHP_EOL;
    }

    /**
     * The module entry aggregates Zend arginfo and registration helpers, but it
     * does not call every compiled php_* function. Pulling every per-source
     * declaration into this translation unit made an unrelated declaration
     * change invalidate the large extension object and greatly increased C++
     * parsing work. Project sources declare the global storage they use in
     * their own translation units; arginfo headers provide Zend-facing symbols.
     */
    private function genExtensionIncludeHeaderFiles(): string
    {
        if ($this->declarationHeaderFiles === []) {
            $declarationHeaders = [$this->getRuntimeDeclarationHeaderName()];
        } else {
            $declarationHeaders = [$this->getRuntimeDeclarationHeaderName()];
            // The callbacks emitted here bridge stub declarations to native
            // C++ implementations. Arginfo remains included only by this TU.
            foreach ($this->declarationHeaderFiles as $source => $header) {
                if ($this->isStubFile($source)) {
                    $declarationHeaders[] = $header;
                }
            }
            // Attribute factories and default-value helpers reference symbols
            // declared in source headers (including constant storage). Factory
            // wrappers call the factory function declared in their own source
            // header; default-value helpers include only the headers of the
            // symbols recorded while lowering their default expressions, so an
            // unrelated body dependency cannot invalidate this translation unit.
            foreach ($this->symbols->functions() as $functionDef) {
                if ($functionDef->attributeFactory) {
                    $header = $this->declarationHeaderFiles[$functionDef->sourceFile] ?? null;
                    if ($header !== null) {
                        $declarationHeaders[] = $header;
                    }
                }
                foreach ($functionDef->argInfoList as $argument) {
                    foreach ($argument->defaultDependencySymbols as $symbol) {
                        $dependencyFile = $this->getSymbolDeclarationFile($symbol);
                        if ($dependencyFile !== null && isset($this->declarationHeaderFiles[$dependencyFile])) {
                            $declarationHeaders[] = $this->declarationHeaderFiles[$dependencyFile];
                        }
                    }
                }
            }
        }

        return $this->renderIncludeHeaderFiles([
            ...$this->getGeneratedSourceGlobalHeaders(),
            ...$declarationHeaders,
            ...$this->localHeaders,
        ]);
    }

    /** @return list<string> */
    private function getGeneratedSourceGlobalHeaders(): array
    {
        return $this->isNanoMode()
            ? [
                'cstring',
                'phpx.h',
                'phpx_helper.h',
                'typephp_helper.h',
                'phpx_big_int.h',
                'phpx_big_float.h',
                'phpx_decimal.h',
                'std/core.h',
                'std/ctype.h',
                'std/array.h',
                'std/string.h',
                'std/math.h',
                'std/json.h',
                'std/datetime.h',
                'std/fs.h',
                'std/hash.h',
                'std/misc.h',
                'std/random.h',
            ]
            : ($this->isWasiTarget() ? $this->globalHeaders : [...$this->globalHeaders, 'typephp_buffer.h']);
    }

    /** @param list<string> $headers */
    private function renderIncludeHeaderFiles(array $headers): string
    {
        $headers = array_values(array_unique($headers));
        $lines = [];
        foreach ($headers as $header) {
            $lines[] = '#include <' . $header . '>';
        }

        return implode(PHP_EOL, $lines) . PHP_EOL;
    }

    /** @return array<PropertyDef> */
    private function getRequestArrayDefaultProperties(ClassDef $classDef): array
    {
        $properties = [];
        foreach ($classDef->properties as $property) {
            if (!$property->isStatic()
                && $property->requiresRuntimeDefaultInit
                && $property->arrayInitPlan !== null
            ) {
                $properties[] = $property;
            }
        }
        return $properties;
    }

    private function getRequestArrayDefaultInitializedName(ClassDef $classDef): string
    {
        return 'typephp_request_array_defaults_initialized_' . $classDef->getNamespacedName();
    }

    private function getRequestArrayDefaultInitializerName(ClassDef $classDef): string
    {
        return 'typephp_ensure_request_array_defaults_' . $classDef->getNamespacedName();
    }

    /**
     * Finalize whole-program metadata required to materialize runtime
     * property defaults. This cannot be a side effect of per-file conversion:
     * an incrementally reused file does not run genClassWrapper(), while the
     * regenerated extension source still needs the custom object allocator.
     */
    protected function finalizeRuntimePropertyDefaults(): void
    {
        foreach ($this->symbols->classes() as $classDef) {
            if ($classDef->trait !== null || $classDef->isNative()) {
                continue;
            }
            foreach ($classDef->properties as $property) {
                // A mutable box belongs to one instance (or one request for
                // statics). It cannot live in Zend's shared default table.
                if ($property->stdContainer !== null && $property->defaultExpr === null && !$property->virtual) {
                    $property->default = $this->genStdBoxDefault($property->stdContainer);
                    $property->requiresRuntimeDefaultInit = !$property->isStatic();
                }
                if ($property->isStatic() || !$property->requiresRuntimeDefaultInit) {
                    continue;
                }
                $property->runtimeDefaultOffset = $this->getPropertyOffset(
                    $classDef->getNamespacedName(false),
                    $property->name,
                );
                $classDef->requireCtor = true;
            }
        }
    }

    private function getRequestArrayDefaultTemplateName(ClassDef $classDef, PropertyDef $property): string
    {
        return 'typephp_request_array_default_'
            . $this->getNativeName($property->name, $classDef->namespace, $classDef->name);
    }

    private function indentGeneratedBlock(string $code, int $level): string
    {
        $code = rtrim($code, "\r\n");
        if ($code === '') {
            return '';
        }
        $indent = str_repeat('    ', $level);
        return $indent . str_replace("\n", "\n{$indent}", $code) . PHP_EOL;
    }

    private function genRequestArrayDefaultStorage(): string
    {
        $code = '';
        foreach ($this->symbols->classes() as $classDef) {
            if ($classDef->trait || $classDef->enum || $classDef->nativeObject) {
                continue;
            }
            $properties = $this->getRequestArrayDefaultProperties($classDef);
            if (!$properties) {
                continue;
            }
            $code .= 'THREAD_LOCAL bool '
                . $this->getRequestArrayDefaultInitializedName($classDef)
                . ' = false;' . PHP_EOL;
            foreach ($properties as $property) {
                $code .= 'THREAD_LOCAL php::Var '
                    . $this->getRequestArrayDefaultTemplateName($classDef, $property)
                    . ';' . PHP_EOL;
            }
        }
        return $code === '' ? '' : "// request array property defaults\n{$code}";
    }

    private function genRequestArrayDefaultInitializers(): string
    {
        $code = '';
        foreach ($this->symbols->classes() as $classDef) {
            if ($classDef->trait || $classDef->enum || $classDef->nativeObject) {
                continue;
            }
            $properties = $this->getRequestArrayDefaultProperties($classDef);
            if (!$properties) {
                continue;
            }

            $initialized = $this->getRequestArrayDefaultInitializedName($classDef);
            $code .= 'static inline void '
                . $this->getRequestArrayDefaultInitializerName($classDef)
                . '() {' . PHP_EOL;
            $code .= "    if (UNEXPECTED(!{$initialized})) {" . PHP_EOL;

            foreach ($properties as $index => $_property) {
                $code .= "        php::Var prepared_default_{$index};" . PHP_EOL;
            }
            foreach ($properties as $index => $property) {
                $plan = $property->arrayInitPlan;
                $code .= '        do {' . PHP_EOL;
                $code .= $this->indentGeneratedBlock($plan->init, 3);
                $code .= $this->indentGeneratedBlock(
                    "prepared_default_{$index} = {$plan->expr};",
                    3,
                );
                $code .= $this->indentGeneratedBlock($plan->clean, 3);
                $code .= '        } while (0);' . PHP_EOL;
            }
            foreach ($properties as $index => $property) {
                $template = $this->getRequestArrayDefaultTemplateName($classDef, $property);
                $code .= "        {$template} = std::move(prepared_default_{$index});" . PHP_EOL;
            }
            $code .= "        {$initialized} = true;" . PHP_EOL;
            $code .= '    }' . PHP_EOL;
            $code .= '}' . PHP_EOL . PHP_EOL;
        }
        return $code;
    }

    private function genRequestArrayDefaultCleanup(): string
    {
        $code = '';
        foreach ($this->symbols->classes() as $classDef) {
            if ($classDef->trait || $classDef->enum || $classDef->nativeObject) {
                continue;
            }
            $properties = $this->getRequestArrayDefaultProperties($classDef);
            if (!$properties) {
                continue;
            }
            $initialized = $this->getRequestArrayDefaultInitializedName($classDef);
            $code .= "if ({$initialized}) {" . PHP_EOL;
            foreach ($properties as $property) {
                $code .= '    '
                    . $this->getRequestArrayDefaultTemplateName($classDef, $property)
                    . '.unset();' . PHP_EOL;
            }
            $code .= "    {$initialized} = false;" . PHP_EOL;
            $code .= '}' . PHP_EOL;
        }
        return $code === '' ? '' : "// request array property defaults\n{$code}";
    }

    public function genClassPropertyInit(bool &$hasCallbackProperties = false): string
    {
        $code = '';
        foreach ($this->classCeList as $ce) {
            $info = $this->classCeInfo[$ce];
            $code .= "{$ce} = {$info['func']}({$info['args']});\n";
            $classDef = !empty($info['classDef']) ? $info['classDef'] : null;

            /**
             * @var ClassDef $classDef
             */
            if ($classDef && !$classDef->trait && !$classDef->enum) {
                $className = $classDef->getNamespacedName();
                $handlers = "property_handlers_{$className}";
                $requestArrayDefaults = $this->getRequestArrayDefaultProperties($classDef);
                $ensureRequestArrayDefaults = $requestArrayDefaults
                    ? $this->getRequestArrayDefaultInitializerName($classDef) . '();' . PHP_EOL
                    : '';
                $initBlock = '';
                $needsDefaultTarget = false;
                foreach ($classDef->properties as $property) {
                    // Scalar/null/empty-array defaults already live in the
                    // Zend class default-property table generated by
                    // gen_stub.php. Only values represented there by a
                    // placeholder (for example non-empty arrays and enum
                    // cases) belong in the per-object initialization path.
                    if ($property->isStatic()
                        || $property->default === null
                        || !$property->requiresRuntimeDefaultInit
                    ) {
                        continue;
                    }
                    if ($property->arrayInitPlan) {
                        $initBlock .= 'typephp_init_array_default(obj, ' . $property->runtimeDefaultOffset . ', '
                            . $this->getRequestArrayDefaultTemplateName($classDef, $property)
                            . ');' . PHP_EOL;
                    } else {
                        $needsDefaultTarget = true;
                        // Runtime-only constant value (for example an enum
                        // case). Wrap it in php::Var and write the already
                        // resolved backing slot directly. Each property uses a
                        // separate block so its local `value` cannot clash with
                        // siblings in the same create_object body.
                        $default = $property->type === Type::FLOAT
                            ? $this->convertFloatExpr($property->default)
                            : $property->default;
                        $init = "do {\n";
                        $init .= $property->defaultInit;
                        $init .= "auto value = php::Var({$default});\n";
                        $init .= $property->defaultClean;
                        $init .= 'target.attr(' . $property->runtimeDefaultOffset
                            . ", php::AttrMode::Update) = value;\n";
                        $init .= "} while (0);\n";
                        $initBlock .= $init;
                    }
                }

                $delegateToParentAllocator = $this->parentHasCustomCreateObjectOnPhp84($classDef);
                $buildCreateBody = function () use (
                    $classDef,
                    $className,
                    $handlers,
                    $ensureRequestArrayDefaults,
                    $initBlock,
                    $needsDefaultTarget,
                    $delegateToParentAllocator,
                ): string {
                    $body = $classDef->ctorInit;
                    $body .= $ensureRequestArrayDefaults;
                    $body .= "auto obj = typephp_create_object_with_defaults(\n";
                    $body .= "class_type, create_object_{$className}, ";
                    $body .= ($delegateToParentAllocator ? 'true' : 'false') . ",\n";
                    $body .= "[&](zend_object *obj) {\n";
                    if ($needsDefaultTarget) {
                        $body .= "php::Object target{obj};\n";
                    }
                    $body .= $initBlock;
                    $body .= "});\n";
                    $body .= $classDef->ctorClean;
                    return $body . "return obj;\n";
                };

                $needsHookReadHandler = false;
                $needsHookWriteHandler = false;
                foreach ($classDef->properties as $property) {
                    if ($property->callbackSignature !== null) {
                        $hasCallbackProperties = true;
                        $needsHookWriteHandler = $needsHookWriteHandler || !$property->isStatic();
                        $code .= "typephp_register_callback_property(module_number, {$ce}, "
                            . $this->genCharPtr($property->name, true) . ', '
                            . $this->callbackSignatureInitializer($property->callbackSignature) . ');' . PHP_EOL;
                    }
                    if ($property->getter !== null) {
                        $needsHookReadHandler = true;
                        $needsHookWriteHandler = true;
                    }
                    if ($property->setter !== null || $property->isPrivateSet() || $property->isProtectedSet()) {
                        $needsHookWriteHandler = true;
                    }
                }
                if (!$needsHookReadHandler || !$needsHookWriteHandler) {
                    $baseHandlers = "base_property_handlers_{$className}";
                    // Keep the inherited handlers before PHPX installs the
                    // TypePHP unset/clone table. Most classes have no hooks;
                    // routing every ordinary property access through the hook
                    // name lookup makes dynamic properties several times
                    // slower even though the lookup can never succeed.
                    $code .= "const auto *{$baseHandlers} = {$ce}->default_object_handlers;\n";
                }
                $code .= "typephp_install_property_handlers({$ce}, &{$handlers});\n";
                if (!$needsHookReadHandler) {
                    $code .= "{$handlers}.read_property = {$baseHandlers}->read_property;\n";
                }
                if (!$needsHookWriteHandler) {
                    $code .= "{$handlers}.write_property = {$baseHandlers}->write_property;\n";
                }
                if ($classDef->requireCtor) {
                    $code .= "create_object_{$className} = php::getCreateObjectFn({$ce});\n";
                    $code .= "{$ce}->create_object = [](zend_class_entry *class_type) -> zend_object* {\n";
                    $code .= $buildCreateBody();
                    $code .= "};\n";
                }
            }
        }
        return $code;
    }

    private function parentHasCustomCreateObjectOnPhp84(ClassDef $classDef): bool
    {
        if ($classDef->extends === '') {
            return false;
        }
        if ($classDef->inheritedFromInternalClass) {
            return true;
        }

        $parent = $this->getClassDef($classDef->extends);
        while ($parent !== null) {
            foreach ($parent->properties as $property) {
                if (!$property->isStatic() && $property->requiresRuntimeDefaultInit) {
                    return true;
                }
            }
            if ($parent->extends === '') {
                break;
            }
            if ($parent->inheritedFromInternalClass) {
                return true;
            }
            $parent = $this->getClassDef($parent->extends);
        }
        return false;
    }

    protected function getRegisterClassFunction(string $name): string
    {
        return self::PREFIX . 'register_class_' . $name;
    }

    protected function getRegisterClassFunctionCeList(ClassDef|InterfaceDef $classDef): array
    {
        $list = [];
        if ($classDef instanceof InterfaceDef) {
            foreach ($classDef->extendsList ?: ($classDef->extends ? [$classDef->extends] : []) as $parentInterface) {
                $list[] = self::PREFIX . 'class_entry_' . $this->escapeCeName($parentInterface);
            }
            return $list;
        }

        $parentCe = $this->getParentClassCe($classDef);
        if ($parentCe !== '') {
            $list = [$parentCe];
        }
        $implements = $this->getImplementCe($classDef);

        return array_merge($list, $implements);
    }

    protected function getClassCe(ClassLikeDef $classDef): string
    {
        return self::PREFIX . 'class_entry_' . $this->escapeCeName($classDef->getNamespacedName());
    }

    /**
     * @return array<ClassDef|InterfaceDef>
     */
    private function getClassLikesWithConstants(): array
    {
        $classes = array_filter(
            $this->symbols->classes(),
            static fn (ClassDef $classDef): bool => $classDef->trait === null,
        );
        return array_merge($classes, $this->symbols->interfaces());
    }

    protected function getFilesFromDir(string $path): array
    {
        $scanner = new FileScanner($path);

        return $scanner->scan();
    }

    protected function genClassArrayConstants(): string
    {
        if ($this->classArrayConstantLifecycleSplit) {
            return implode(PHP_EOL, $this->classArrayConstantInitCalls)
                . ($this->classArrayConstantInitCalls === [] ? '' : PHP_EOL);
        }

        return implode('', array_column($this->getClassArrayConstantLifecycleOperations(), 'init'));
    }

    protected function genClassArrayConstantCleanup(): string
    {
        if ($this->classArrayConstantLifecycleSplit) {
            return implode(PHP_EOL, $this->classArrayConstantCleanCalls)
                . ($this->classArrayConstantCleanCalls === [] ? '' : PHP_EOL);
        }

        return implode('', array_column($this->getClassArrayConstantLifecycleOperations(), 'clean'));
    }

    /**
     * Keep the arginfo-defined php_register_class_* functions in the extension
     * translation unit, but isolate the much larger request-time array builders.
     * Each constant gets its own non-inline function so GCC's points-to analysis
     * cannot reconstruct the former multi-thousand-line module_init() under LTO.
     *
     * @return list<string>
     */
    public function genClassArrayConstantLifecycleSources(): array
    {
        $this->classArrayConstantInitCalls = [];
        $this->classArrayConstantCleanCalls = [];
        $this->classArrayConstantLifecycleDeclarations = [];
        $this->classArrayConstantLifecycleSplit = true;

        /** @var array<string, list<string>> $definitions */
        $definitions = [];
        /** @var array<string, array<string, true>> $dependencyFiles */
        $dependencyFiles = [];
        foreach ($this->getClassArrayConstantLifecycleOperations() as $operation) {
            $sourceFile = $operation['sourceFile'];
            if ($sourceFile === '' || !isset($this->declarationHeaderFiles[$sourceFile])) {
                // Project class-likes normally always have an owner. Falling
                // back to the extension keeps the generator correct for direct
                // embedding APIs that construct symbols without source files.
                $this->classArrayConstantInitCalls[] = $operation['init'];
                $this->classArrayConstantCleanCalls[] = $operation['clean'];
                continue;
            }

            $suffix = substr(hash('sha256', $sourceFile . "\0" . $operation['key']), 0, 20);
            $initFunction = 'typephp_request_init_class_constant_' . $suffix;
            $cleanFunction = 'typephp_request_clean_class_constant_' . $suffix;
            $this->classArrayConstantLifecycleDeclarations[] =
                "zend_never_inline void {$initFunction}();";
            $this->classArrayConstantLifecycleDeclarations[] =
                "zend_never_inline void {$cleanFunction}();";
            $this->classArrayConstantInitCalls[] = "{$initFunction}();";
            $this->classArrayConstantCleanCalls[] = "{$cleanFunction}();";
            $definitions[$sourceFile][] = "zend_never_inline void {$initFunction}() {\n"
                . $operation['init'] . "}\n\n";
            $definitions[$sourceFile][] = "zend_never_inline void {$cleanFunction}() {\n"
                . $operation['clean'] . "}\n\n";
            foreach ($operation['dependencies'] as $dependencyFile) {
                if ($dependencyFile !== '' && $dependencyFile !== $sourceFile) {
                    $dependencyFiles[$sourceFile][$dependencyFile] = true;
                }
            }
        }

        $sources = [];
        foreach ($definitions as $sourceFile => $sourceDefinitions) {
            $headers = [
                ...$this->getGeneratedSourceGlobalHeaders(),
                $this->getRuntimeDeclarationHeaderName(),
                ...$this->getDeclarationHeadersForFile($sourceFile),
            ];
            foreach (array_keys($dependencyFiles[$sourceFile] ?? []) as $dependencyFile) {
                if (isset($this->declarationHeaderFiles[$dependencyFile])) {
                    $headers[] = $this->declarationHeaderFiles[$dependencyFile];
                }
            }

            $lifecycleSource = $this->getClassArrayConstantLifecycleSourceFile($sourceFile);
            $code = $this->renderIncludeHeaderFiles($headers)
                . $this->renderGlobalDeclarationsForSource($sourceFile) . PHP_EOL;
            $code .= 'namespace ' . $this->getProjectNamespace() . ' {' . PHP_EOL . PHP_EOL;
            $code .= implode('', $sourceDefinitions);
            $code .= '}  // namespace ' . $this->getProjectNamespace() . PHP_EOL;
            $this->writeFile($lifecycleSource, $code);
            $this->formatCppCode($lifecycleSource);
            $this->registerGeneratedProjectSource($lifecycleSource);
            $sources[] = $lifecycleSource;
        }

        $this->removeStaleClassArrayConstantLifecycleSources($sources);
        return $sources;
    }

    private function getClassArrayConstantLifecycleSourceFile(string $sourceFile): string
    {
        $header = $this->declarationHeaderFiles[$sourceFile]
            ?? basename($this->getDeclarationHeaderFile($sourceFile));
        $stem = preg_replace('/_decl\.h$/', '', basename($header)) ?: pathinfo($header, PATHINFO_FILENAME);
        return $this->getBuildDir() . '/init/' . $stem . '_class_constants.cc';
    }

    private function removeGeneratedSourceArtifacts(string $source): void
    {
        $object = $this->getObjectFile($source);
        foreach ([$source, $object, $this->getMiscObjectCacheMetadataFile($object)] as $artifact) {
            if (is_file($artifact)) {
                @unlink($artifact);
            }
        }
    }

    /** @param list<string> $currentSources */
    private function removeStaleClassArrayConstantLifecycleSources(array $currentSources): void
    {
        $manifest = $this->getBuildDir() . '/cache/incremental/' . $this->targetName
            . '/class-constant-sources.json';
        $previous = [];
        if (is_file($manifest)) {
            $decoded = json_decode((string) file_get_contents($manifest), true);
            if (is_array($decoded)) {
                $previous = array_values(array_filter($decoded, 'is_string'));
            }
        }
        $current = array_map('basename', $currentSources);
        foreach (array_diff($previous, $current) as $staleBasename) {
            $staleSource = $this->getBuildDir() . '/init/' . basename($staleBasename);
            $this->removeGeneratedSourceArtifacts($staleSource);
        }
        $this->writeFile(
            $manifest,
            json_encode($current, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                . PHP_EOL,
        );
    }

    /**
     * @return list<array{
     *     sourceFile: string,
     *     key: string,
     *     dependencies: list<string>,
     *     init: string,
     *     clean: string
     * }>
     */
    private function getClassArrayConstantLifecycleOperations(): array
    {
        $operations = [];
        foreach ($this->getClassLikesWithConstants() as $classDef) {
            foreach ($classDef->constants as $constant) {
                if ($constant->type === Type::ARRAY) {
                    $constName = $this->getNativeClassConstName($constant->name, $classDef->namespace, $classDef->name);
                    $init = "do {\n";
                    $init .= $constant->arrayExpr;
                    $init .= $constName . ' = ' . $constant->value . ";\n";
                    $clean = $constName . ".unset();\n";
                    if (!$classDef instanceof ClassDef || !$classDef->nativeObject) {
                        $classNameStr = $this->genCharPtr($classDef->getNamespacedName(false), true);
                        $classConstStr = $this->genCharPtr($constant->name);
                        $init .= "php::updateConstant({$classNameStr}, {$classConstStr}, {$constant->value});\n";
                        $clean .= "php::updateConstant({$classNameStr}, {$classConstStr}, php::null);\n";
                    }
                    $init .= "} while(0);\n";
                    $operations[] = [
                        'sourceFile' => $classDef->sourceFile,
                        'key' => 'own:' . $classDef->getNamespacedName(false) . ':' . $constant->name,
                        'dependencies' => [],
                        'init' => $init,
                        'clean' => $clean,
                    ];
                }
            }
        }

        // Propagate array constants to child classes that don't override them
        foreach ($this->symbols->classes() as $className => $classDef) {
            if ($classDef->isNative()) {
                continue;
            }
            $ownConstNames = [];
            foreach ($classDef->constants as $constant) {
                if ($constant->type === Type::ARRAY) {
                    $ownConstNames[$constant->name] = true;
                }
            }

            $parentName = $this->escapeClass($classDef->extends);
            while ($parentName && $this->symbols->hasClass($parentName)) {
                $parentDef = $this->symbols->class($parentName);
                foreach ($parentDef->constants as $constant) {
                    if ($constant->type === Type::ARRAY && !isset($ownConstNames[$constant->name])) {
                        $ownConstNames[$constant->name] = true;
                        $constName = $this->getNativeClassConstName($constant->name, $parentDef->namespace, $parentDef->name);
                        $classNameStr = $this->genCharPtr($classDef->getNamespacedName(false), true);
                        $classConstStr = $this->genCharPtr($constant->name);
                        $operations[] = [
                            'sourceFile' => $classDef->sourceFile,
                            'key' => 'inherited:' . $classDef->getNamespacedName(false) . ':'
                                . $constant->name . ':' . $parentDef->getNamespacedName(false),
                            'dependencies' => [$parentDef->sourceFile],
                            'init' => "php::updateConstant({$classNameStr}, {$classConstStr}, {$constName});\n",
                            'clean' => "php::updateConstant({$classNameStr}, {$classConstStr}, php::null);\n",
                        ];
                    }
                }
                $parentName = $this->escapeClass($parentDef->extends);
            }

            foreach ($this->getClassImplementedInterfaces($classDef) as $interfaceName) {
                if (!$this->hasInterface($interfaceName)) {
                    continue;
                }
                $interfaceDef = $this->getInterface($interfaceName);
                foreach ($interfaceDef->constants as $constant) {
                    if ($constant->type === Type::ARRAY && !isset($ownConstNames[$constant->name])) {
                        $ownConstNames[$constant->name] = true;
                        $constName = $this->getNativeClassConstName($constant->name, $interfaceDef->namespace, $interfaceDef->name);
                        $classNameStr = $this->genCharPtr($classDef->getNamespacedName(false), true);
                        $classConstStr = $this->genCharPtr($constant->name);
                        $operations[] = [
                            'sourceFile' => $classDef->sourceFile,
                            'key' => 'interface:' . $classDef->getNamespacedName(false) . ':'
                                . $constant->name . ':' . $interfaceDef->getNamespacedName(false),
                            'dependencies' => [$interfaceDef->sourceFile],
                            'init' => "php::updateConstant({$classNameStr}, {$classConstStr}, {$constName});\n",
                            'clean' => "php::updateConstant({$classNameStr}, {$classConstStr}, php::null);\n",
                        ];
                    }
                }
            }
        }

        return $operations;
    }

    protected function getAbsolutePath(string $path, string $projectDir): string
    {
        $absPath = $this->resolvePath($path, $projectDir, 'Source path');
        return realpath($absPath);
    }

    protected function resolvePath(string $path, string $baseDir, string $label = 'Path'): string
    {
        $path = trim($path);
        if ($path === '') {
            $this->error($label . ' must not be empty');
        }

        if ($this->isAbsolutePath($path)) {
            return $path;
        }

        return $baseDir . '/' . $path;
    }

    /**
     * Resolve `.` and `..` without touching the filesystem.
     *
     * realpath() would do this too, but it also follows every symlink on the
     * way, which is exactly what a path compared against a scanned one must
     * not do.
     */
    protected function normalizeLexicalPath(string $path): string
    {
        $prefix = '';
        if (preg_match('/^[A-Za-z]:/', $path) === 1) {
            $prefix = substr($path, 0, 2);
            $path   = substr($path, 2);
        }
        if (DIRECTORY_SEPARATOR === '\\') {
            $path = str_replace('\\', '/', $path);
        }

        // Preserve the double leading separator of Windows UNC paths. Keeping
        // it on POSIX as well makes the normalization rule deterministic and
        // retains the implementation-defined // network-root form.
        $networkRoot = str_starts_with($path, '//');
        $absolute = str_starts_with($path, '/');
        // The server and share names form the root of a UNC path. `..` cannot
        // cross that boundary into another share on the same server.
        $rootDepth = $networkRoot ? 2 : 0;
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if (count($segments) > $rootDepth && end($segments) !== '..') {
                    array_pop($segments);
                } elseif (!$absolute) {
                    $segments[] = $segment;
                }
                continue;
            }
            $segments[] = $segment;
        }

        $normalized = ($networkRoot ? '//' : ($absolute ? '/' : '')) . implode('/', $segments);
        if ($prefix !== '') {
            $normalized = $prefix . $normalized;
        }

        return str_replace('/', DIRECTORY_SEPARATOR, $normalized);
    }

    protected function isAbsolutePath(string $path): bool
    {
        return $path !== ''
            && (
                $path[0] === '/'
                || $path[0] === '\\'
                || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1
            );
    }

    protected function parseProjectYaml(string $path): array
    {
        $cfg = $this->getProjectYamlLoader()->load($path);
        $projectDir = dirname($path);
        if ($this->climate->arguments->get('tree-shaking') && array_key_exists('tree-shaking', $cfg)) {
            $this->treeShakingRules = $cfg['tree-shaking'];
        }

        if (array_key_exists('version', $cfg)) {
            if (!is_string($cfg['version']) || trim($cfg['version']) === '') {
                $this->error('`version` must be a non-empty string');
            }
            $this->extensionVersion = trim($cfg['version']);
            if (str_contains($this->extensionVersion, "\0")) {
                $this->error('`version` must not contain NUL bytes');
            }
        }

        if (array_key_exists('info', $cfg)) {
            if (!is_array($cfg['info']) || ($cfg['info'] !== [] && array_is_list($cfg['info']))) {
                $this->error('`info` must be a mapping of labels to values');
            }
            foreach ($cfg['info'] as $label => $value) {
                if (!is_string($label) || trim($label) === '') {
                    $this->error('Each `info` label must be a non-empty string');
                }
                if (!is_scalar($value)) {
                    $this->error("The `info` value for `{$label}` must be a scalar");
                }
                $label = trim($label);
                $value = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
                if (str_contains($label, "\0") || str_contains($value, "\0")) {
                    $this->error('`info` labels and values must not contain NUL bytes');
                }
                $this->extensionInfo[$label] = $value;
            }
        }

        $objects = $cfg['objects'] ?? [];
        if (!is_array($objects)) {
            $this->error('`objects` must be an array');
        }
        foreach ($objects as $entry) {
            [$object, $condition] = $this->getProjectYamlLoader()->parseObjectEntry($entry);
            if ($condition !== null && !$this->evaluateProjectYamlCondition($condition)) {
                continue;
            }
            $object = $this->resolvePath($object, $projectDir, 'Object path');
            if (!in_array(strtolower(pathinfo($object, PATHINFO_EXTENSION)), ['o', 'obj'], true)) {
                $this->error("Project object must use the .o or .obj extension: {$object}");
            }
            $object = realpath($object) ?: $object;
            $this->projectObjectFiles[] = $object;
        }
        $this->projectObjectFiles = array_values(array_unique($this->projectObjectFiles));

        if (array_key_exists('php-version', $cfg) && !$this->climate->arguments->defined('php-version')) {
            $this->setPhpVersion((string) $cfg['php-version']);
        }
        if (array_key_exists('sapi', $cfg) && !$this->climate->arguments->defined('sapi')) {
            $this->configureSapiTargets($cfg['sapi']);
        }
        if (array_key_exists('php-builder', $cfg) && !$this->climate->arguments->defined('php-builder')) {
            try {
                $this->configurePhpBuilder(PhpBuilderConfiguration::fromYaml($cfg['php-builder']));
            } catch (\InvalidArgumentException $exception) {
                $this->error($exception->getMessage());
            }
        }
        if (array_key_exists('entry', $cfg)) {
            $this->configureSapiEntry($cfg['entry'], $projectDir);
        }

        if (!empty($cfg['sources'])) {
            $sources = $cfg['sources'];
            if (!is_array($sources)) {
                $this->error('`sources` must be array');
            }
            $list = [];
            foreach ($sources as $sourceEntry) {
                [$src, $condition] = $this->parseProjectYamlSourceEntry($sourceEntry);
                if ($condition !== null && !$this->evaluateProjectYamlCondition($condition)) {
                    continue;
                }
                $realPath = $this->getAbsolutePath($src, $projectDir);
                if (!$realPath) {
                    $this->error('Source file not exists: `' . $src . '`');
                }
                if (is_file($realPath)) {
                    $list[] = $realPath;
                    $this->sourceDirs[] = basename($realPath);
                } else {
                    $tmp = $this->getFilesFromDir($realPath);
                    $list = array_merge($list, $tmp);
                    $this->sourceDirs[] = $realPath;
                }
            }
        } else {
            $list = $this->getFilesFromDir($projectDir);
        }

        // Raw files are embedded; PHP files not emitted by `sources` are also
        // compiled into OPcache blobs for ZendVM execution at runtime.
        if (array_key_exists('opcode-sources', $cfg)) {
            $this->error('`opcode-sources` has been renamed to `embedded-files`');
        }
        if (array_key_exists('bundled-files', $cfg)) {
            $this->error('`bundled-files` has been renamed to `embedded-files`');
        }
        if (array_key_exists('embedded-files', $cfg)) {
            if (!is_array($cfg['embedded-files'])) {
                $this->error('`embedded-files` must be an array');
            }
            foreach ($cfg['embedded-files'] as $entry) {
                [$src, $condition] = $this->parseProjectYamlSourceEntry($entry);
                if ($condition !== null && !$this->evaluateProjectYamlCondition($condition)) {
                    continue;
                }
                $resolved = $this->getAbsolutePath($src, $projectDir);
                if (!$resolved) {
                    $this->error('Embedded file or directory does not exist: `' . $src . '`');
                }
                if (is_file($resolved)) {
                    $this->embeddedFiles[] = $resolved;
                    continue;
                }
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($resolved, \FilesystemIterator::SKIP_DOTS),
                );
                foreach ($iterator as $file) {
                    if ($file->isFile()) {
                        $this->embeddedFiles[] = $file->getPathname();
                    }
                }
            }
        }
        $this->embeddedFiles = array_values(array_unique($this->embeddedFiles));
        sort($this->embeddedFiles, SORT_STRING);
        $this->embeddedPhpFiles = array_values(array_filter(
            $this->embeddedFiles,
            // PHP extension stubs are API declarations for code generators.
            // They remain in the raw archive but must never be executed.
            static fn (string $file): bool => FileScanner::isPhpFile($file)
                && !str_ends_with($file, '.stub.php'),
        ));
        if ($this->embeddedFiles !== []) {
            $this->output(
                'embedded-files: found ' . count($this->embeddedFiles)
                . ' files (' . count($this->embeddedPhpFiles) . ' PHP)',
                'lightBlue',
            );
        }

        if (array_key_exists('optimize', $cfg)) {
            $this->optimizeLevel = (int) $cfg['optimize'];
        }

        if (array_key_exists('job', $cfg)) {
            $this->maxJob = (int) $cfg['job'];
        }

        if (!empty($cfg['debug'])) {
            $this->debug = true;
        }

        if (!empty($cfg['no-literal-strings'])) {
            $this->noLiteralStrings = true;
        }

        if (!empty($cfg['profile'])) {
            if (!$this->isLinux()) {
                $this->climate->error('`profile` in YAML is only supported on Linux (requires gperftools)');
                exit(1);
            }
            $this->enableProfiler = true;
        }

        if (!empty($cfg['no-progress'])) {
            $this->noProgress = true;
        }

        if (array_key_exists('stack-size', $cfg)) {
            $this->setStackSize($cfg['stack-size']);
        }

        if (!empty($cfg['no-console'])) {
            $this->noConsole = true;
        }

        $sanitize = $cfg['sanitize'] ?? null;
        if (!empty($sanitize)) {
            $this->sanitize = (string) $sanitize;
        }

        // Read cxx-flags
        $cxxFlags = $cfg['cxx-flags'] ?? null;
        if (!empty($cxxFlags)) {
            if (is_array($cxxFlags)) {
                $this->cxxFlags = implode(' ', $cxxFlags);
            } else {
                $this->cxxFlags = str_replace("\n", ' ', $cxxFlags);
            }
        }

        // Read C and assembler flags independently. This keeps project-level
        // native builds generic while allowing each language its own ABI flags.
        $cFlags = $cfg['c-flags'] ?? null;
        if (!empty($cFlags)) {
            $this->cFlags = is_array($cFlags)
                ? implode(' ', $cFlags)
                : str_replace("\n", ' ', (string) $cFlags);
        }
        $asmFlags = $cfg['asm-flags'] ?? null;
        if (!empty($asmFlags)) {
            $this->asmFlags = is_array($asmFlags)
                ? implode(' ', $asmFlags)
                : str_replace("\n", ' ', (string) $asmFlags);
        }

        // Read cxx-std
        $cxxStd = $cfg['cxx-std'] ?? null;
        if (!empty($cxxStd)) {
            $this->cxxStd = $cxxStd;
        }

        // Read march (target CPU instruction set)
        $march = $cfg['march'] ?? null;
        if (!empty($march)) {
            $this->march = $march;
        }

        // Read target-platform
        $targetPlatform = $cfg['target-platform'] ?? null;
        if (!empty($targetPlatform)) {
            $this->targetPlatform = (string) $targetPlatform;
            if (Ios::supportsTarget($this->targetPlatform)) {
                if (strtoupper(substr(PHP_OS, 0, 6)) !== 'DARWIN') {
                    $this->error('The iOS target requires a macOS build host with Xcode');
                }
                $this->platform = new Ios();
                $this->compilerBackend = null;
                $this->cppCompiler = $this->platform->getDefaultCompiler();
                $this->initializeNewArchitecture();
            } elseif (Android::supportsTarget($this->targetPlatform)) {
                $this->platform = new Android();
                $this->compilerBackend = null;
                $this->cppCompiler = $this->platform->getDefaultCompiler();
                $this->initializeNewArchitecture();
            }
        }

        // Read build-dir
        $buildDir = $cfg['build-dir'] ?? null;
        if (!empty($buildDir)) {
            $this->setBuildDir($this->resolvePath((string) $buildDir, $projectDir, 'Build path'));
        }

        if (!empty($cfg['dry'])) {
            $this->dryRun = true;
        }

        // Read ld-flags
        $ldflags = $cfg['ld-flags'] ?? null;
        if (!empty($ldflags)) {
            if (is_array($ldflags)) {
                $this->ldflags = implode(' ', $ldflags);
            } else {
                $this->ldflags = str_replace("\n", ' ', $ldflags);
            }
        }

        // Read include-paths
        $includePaths = $cfg['include-paths'] ?? null;
        if (!empty($includePaths) && is_array($includePaths)) {
            foreach ($includePaths as $includePath) {
                $this->userIncludePaths[] = $this->resolvePath((string) $includePath, $projectDir, 'Include path');
            }
        }

        // Read defines
        $defines = $cfg['defines'] ?? null;
        if (!empty($defines) && is_array($defines)) {
            foreach ($defines as $define) {
                $this->userDefines[] = (string) $define;
            }
        }

        // Read lto
        if (!empty($cfg['lto'])) {
            $this->enableLto = true;
        }

        // Read format
        if (!empty($cfg['format'])) {
            $this->enableCodeFormattingIfAvailable('YAML format');
        }

        // Read link-libs
        $linkLibs = $cfg['link-libs'] ?? null;
        if (!empty($linkLibs) && is_array($linkLibs)) {
            foreach ($linkLibs as $lib) {
                $this->linkLibs[] = (string) $lib;
            }
        }

        // Read link-paths
        $linkPaths = $cfg['link-paths'] ?? null;
        if (!empty($linkPaths) && is_array($linkPaths)) {
            foreach ($linkPaths as $linkPath) {
                $this->linkPaths[] = $this->resolvePath((string) $linkPath, $projectDir, 'Link path');
            }
        }

        // Required PHP modules. These are emitted as zend_module_dep entries;
        // they are unrelated to native libraries configured through link-libs.
        $hasExtensionDependencies = array_key_exists('extension-dependencies', $cfg);
        $hasExtensionDependenciesAlias = array_key_exists('ext-deps', $cfg);
        if ($hasExtensionDependencies && $hasExtensionDependenciesAlias) {
            $this->error('`extension-dependencies` and `ext-deps` cannot be used together');
        }
        if ($hasExtensionDependencies || $hasExtensionDependenciesAlias) {
            $configKey = $hasExtensionDependencies ? 'extension-dependencies' : 'ext-deps';
            $dependencies = $cfg[$configKey];
            if (!is_array($dependencies)) {
                $this->error("`{$configKey}` must be array");
            }
            foreach ($dependencies as $dependency) {
                if (!is_string($dependency) || trim($dependency) === '') {
                    $this->error("Each `{$configKey}` entry must be a non-empty string");
                }
                $dependency = trim($dependency);
                if (str_contains($dependency, "\0")) {
                    $this->error('Extension dependency names must not contain NUL bytes');
                }
                if (!in_array($dependency, $this->extensionDependencies, true)) {
                    $this->extensionDependencies[] = $dependency;
                }
            }
        }

        // Read output/name. `name` only denotes the target name; it must not be
        // resolved against the YAML directory as an output path.
        $output = $cfg['output'] ?? null;
        if (!empty($output)) {
            $this->setOutputPath($this->resolvePath((string) $output, $projectDir, 'Output path'));
        } elseif (!empty($cfg['name'])) {
            $this->setTargetName((string) $cfg['name']);
        }

        // Read cpp-compiler
        $cppCompiler = $cfg['cpp-compiler'] ?? null;
        if (!empty($cppCompiler)) {
            $this->setCppCompiler($cppCompiler);
        }

        // Read mode/type/build-mode (supports both the CLI and YAML naming)
        $buildMode = $cfg['mode'] ?? $cfg['build-mode'] ?? $cfg['type'] ?? null;
        if (!empty($buildMode)) {
            $normalizedMode = strtolower(trim((string) $buildMode));
            $this->setBuildMode($normalizedMode);
        }

        // Read ignore (supports both hyphen and underscore)
        $ignore = $cfg['ignore'] ?? null;
        if (!empty($ignore)) {
            if (!is_array($ignore)) {
                $this->error('`ignore` must be array');
            }
            foreach ($ignore as $src) {
                $path = $this->normalizeLexicalPath($this->resolvePath($src, $projectDir, 'Ignore path'));
                if (!file_exists($path)) {
                    // Ignore entries describe optional exclusions. Projects often
                    // share one configuration across dependency versions where an
                    // excluded file or directory may not exist.
                    continue;
                }
                // The scanner reports the path it traversed, symlinks and all,
                // so an entry naming a linked directory has to be compared as
                // the project wrote it. Resolving it first would compare a real
                // path against a linked one and never match.
                $this->ignorePaths[] = $path;
                // A source entry is resolved before it is scanned, so a project
                // that links its source root traverses real paths instead. Keep
                // the target as well, for that case.
                $realPath = realpath($path);
                if ($realPath !== false && $realPath !== $path) {
                    $this->ignorePaths[] = $realPath;
                }
            }
        }

        // Read resource (Windows resource config: icon, version info)
        $resource = $cfg['resource'] ?? null;
        if (!empty($resource)) {
            if (!is_array($resource)) {
                $this->error('`resource` must be array');
            }
            // Verify that the icon file exists
            if (!empty($resource['icon'])) {
                $iconPath = $resource['icon'];
                if (!$this->isAbsolutePath($iconPath)) {
                    $iconPath = $projectDir . DIRECTORY_SEPARATOR . $iconPath;
                }
                if (!file_exists($iconPath)) {
                    $this->error('Icon file not exists: `' . $resource['icon'] . '`');
                }
            }
            $this->resourceConfig = $resource;
            $this->resourceConfig['_projectDir'] = $projectDir;
        }

        // Read manifest (Windows manifest file, same level as resource, omitted by default)
        $manifest = $cfg['manifest'] ?? null;
        if (!empty($manifest)) {
            if (!is_string($manifest)) {
                $this->error('`manifest` must be a string (path to manifest file)');
            }
            $manifestPath = $manifest;
            if (!$this->isAbsolutePath($manifestPath)) {
                $manifestPath = $projectDir . DIRECTORY_SEPARATOR . $manifestPath;
            }
            if (!file_exists($manifestPath)) {
                $this->error('Manifest file not exists: `' . $manifest . '`');
            }
            if (empty($this->resourceConfig)) {
                $this->resourceConfig = ['_projectDir' => $projectDir];
            }
            $this->resourceConfig['manifest'] = $manifest;
        }

        return $this->filterIgnoredFiles($list);
    }

    private function configurePhpBuilder(PhpBuilderConfiguration $configuration): void
    {
        $this->phpBuilderEnabled = true;
        $this->phpBuilderZts = $configuration->zts;
        $this->phpBuilderDebug = $configuration->debug;
        $this->phpBuilderExtensions = $configuration->extensions;
        // The SAPI executable owns main(). Generated TypePHP code is linked as
        // an internal Zend module and therefore has no dynamic get_module().
    }

    private function configureSapiEntry(mixed $value, string $baseDirectory): void
    {
        if (!is_string($value) || trim($value) === '') {
            $this->error('`entry` must be a non-empty PHP file path');
        }
        $value = trim($value);
        // Existence and file-type checks are deliberately deferred until the
        // final SAPI selection is known. Command-line --sapi may override YAML,
        // and entry has no semantics unless that final selection contains CLI.
        $this->sapiEntryConfiguredValue = $value;
        $this->sapiEntryConfiguredPath = $this->resolvePath($value, $baseDirectory, 'Entry path');
        $this->sapiEntryFile = null;
    }

    private function configureSapiTargets(string|array $value): void
    {
        try {
            $this->sapiTargets = SapiBuildConfiguration::parseTargets($value);
            $this->sapiConfigured = true;
        } catch (\InvalidArgumentException $exception) {
            $this->error($exception->getMessage());
        }
    }

    /** @return list<string> */
    public function getProjectObjectFiles(): array
    {
        return $this->projectObjectFiles;
    }

    protected function validateProjectObjectFiles(): void
    {
        if ($this->isDryRun()) {
            return;
        }
        foreach ($this->projectObjectFiles as $object) {
            if (!is_file($object)) {
                $this->error(
                    "Precompiled project object not found: {$object}\n"
                    . 'Compile project C/C++/assembly sources before invoking tpc.'
                );
            }
        }
    }

    /**
     * @return array{0: string, 1: string|null}
     */
    protected function parseProjectYamlSourceEntry(mixed $entry): array
    {
        return $this->getProjectYamlLoader()->parseSourceEntry($entry);
    }

    protected function evaluateProjectYamlCondition(string $condition): bool
    {
        return $this->getProjectYamlLoader()->evaluateCondition($condition);
    }

    protected function getProjectYamlLoader(): ProjectYamlLoader
    {
        $this->projectYamlLoader ??= new ProjectYamlLoader($this->phpVersion, fn (string $message): never => $this->error($message));
        $this->projectYamlLoader->setPhpVersion($this->phpVersion);
        return $this->projectYamlLoader;
    }

    protected function getInternalCeInfo(string $name): array
    {
        // Preserve the PHP name here. A C++ symbol cannot distinguish namespace
        // separators from underscores. Never autoload user code for metadata.
        $name = ltrim($name, '\\');
        $reflection = class_exists($name, false) || interface_exists($name, false)
            ? Reflection::getClass($name)
            : null;
        return [
            'func' => 'php::getInternalClassEntrySafe',
            'args' => $this->genCharPtr($name, true),
            'extension' => $reflection !== null && $reflection->isInternal() ? $reflection->getExtensionName() : null,
        ];
    }

    protected function getParentClassCe(ClassLikeDef $classDef): string
    {
        if (!$classDef->extends) {
            return '';
        }

        return self::PREFIX . 'class_entry_' . $this->escapeCeName($classDef->extends);
    }

    protected function doConvert(string $phpCode): string
    {
        $this->threadBodies = [];
        $this->generatedMethodBodies = [];
        $this->climate->info('convert: ' . $this->getRelativePath($this->file));

        $ast = $this->getAstCache()->load($this->file, $phpCode);
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver(null, ['replaceNodes' => false]));
        $traverser->addVisitor(new KeywordMethodNameNormalizer());
        if ($this->isNanoPolicyMode()) {
            $traverser->addVisitor(new NanoSyntaxValidationVisitor(
                fn (Node $node, string $message) => $this->fatalError($node, $message),
            ));
        }
        $traverser->addVisitor(new VoidCastValidationVisitor(
            fn (Node $node, string $message) => $this->fatalError($node, $message),
        ));
        $traverser->addVisitor(new Visitor(sourceFile: $this->file));
        $traverser->addVisitor(new ConstantExpressionValidationVisitor(
            $this->phpVersion,
            fn (Node $node, string $message) => $this->fatalError($node, $message),
        ));
        $traverser->addVisitor(new RuntimeAttributeFactoryLowering(
            $this->file,
            fn (string $class, string $case): bool => $this->isDeclaredEnumCase($class, $case),
        ));

        $stmts = $traverser->traverse($ast);

        $this->cacheSitePass = 'body';
        $this->resetFile();
        $this->resetNamespace();
        $this->resetClass();
        $this->resetMethod();
        $this->resetFunction();

        $cppCode = '';
        foreach ($stmts as $v) {
            if ($v instanceof Node\Stmt\Declare_) {
                $this->parseDeclare($v);
            } elseif ($v instanceof Node\Stmt\Namespace_) {
                $cppCode .= $this->parseNamespace($v);
            } elseif ($v instanceof Node\Stmt\Class_ || $v instanceof Node\Stmt\Trait_ || $v instanceof Node\Stmt\Enum_) {
                $cppCode .= $this->parseClass($v);
            } elseif ($v instanceof Node\Stmt\Use_) {
                $this->parseUse($v);
            } elseif ($v instanceof Node\Stmt\GroupUse) {
                $this->parseGroupUse($v);
            } elseif ($v instanceof Node\Stmt\Function_) {
                $cppCode .= $this->parseFunction($v) . PHP_EOL;
            } elseif ($v instanceof Node\Stmt\Const_) {
                $this->parseConstDef($v);
            } elseif ($v instanceof Node\Stmt\Interface_) {
                $this->validateInterfaceOverrideAttributes($v);
                $this->validateInterfaceConstants($v);
                $this->validateInterfaceMethodCompatibility($v);
            } elseif (!$v instanceof Node\Stmt\Nop) {
                $this->unsupportedSyntax($v);
            }
        }

        foreach ($this->classesDefineInFile as $classDef) {
            if ($classDef->isNative()) {
                continue;
            }
            $cppCode .= $this->genClassWrapper($classDef);
        }

        foreach ($this->interfacesDefineInFile as $interfaceDef) {
            $cppCode .= $this->genClassWrapper($interfaceDef);
        }

        foreach ($this->functionDefineInFile as $functionDef) {
            if ($functionDef->attributeFactory || $this->functionRequiresNativeAbi($functionDef)) {
                continue;
            }
            $cppCode .= $this->genFunctionWrapper($functionDef);
        }

        $this->threadEntries[$this->file] = array_keys($this->threadBodies);
        $cppCode .= implode('', $this->threadBodies);
        $constDataCode = '';
        foreach ($this->constData as $name => $data) {
            $constDataCode .= 'static const unsigned char ' . $name . '[] = {' . $data . '};' . PHP_EOL;
        }

        // Preparing and converting a compile-time-only source is still
        // required for diagnostics, symbol collection and trait AST
        // composition. Avoid creating a header-only .cc file when that work
        // produced no C++ entity.
        if (trim($constDataCode . $cppCode) === '') {
            return '';
        }

        $constDataCode .= PHP_EOL;

        return $this->genIncludeHeaderFiles() . $constDataCode . $cppCode;
    }

    protected function genClassCeList(): void
    {
        if (empty($this->symbols->interfaces()) and empty($this->symbols->classes())) {
            return;
        }

        $sorter = new StringSort();

        foreach ($this->symbols->interfaces() as $interfaceDef) {
            $ce = $this->getClassCe($interfaceDef);
            $deps = [];

            foreach ($interfaceDef->extendsList ?: ($interfaceDef->extends ? [$interfaceDef->extends] : []) as $parent) {
                $tmpCe = self::PREFIX . 'class_entry_' . $this->escapeCeName($parent);
                // A non-existent interface is likely a built-in interface
                if (!$this->hasInterface($parent)) {
                    $this->classCeInfo[$tmpCe] = $this->getInternalCeInfo($parent);
                    $sorter->add($tmpCe);
                }
                $deps[] = $tmpCe;
            }

            $this->classCeInfo[$ce] = [
                'deps' => $deps,
                'func' => $this->getRegisterClassFunction($interfaceDef->getNamespacedName()),
                'args' => $this->getRegisterClassFunctionArgs($interfaceDef),
                'argDef' => $this->getRegisterClassFunctionArgDef($interfaceDef),
            ];
            $sorter->add($ce, $deps);
        }

        foreach ($this->symbols->classes() as $classDef) {
            if ($classDef->trait !== null || $classDef->isNative()) {
                continue;
            }
            $ce = $this->getClassCe($classDef);
            $deps = [];
            $parent = $classDef->extends;
            if ($parent) {
                // A non-existent parent is likely a built-in class
                $tmpCe = $this->getParentClassCe($classDef);
                if (!$this->hasClass($parent)) {
                    $this->classCeInfo[$tmpCe] = $this->getInternalCeInfo($parent);
                    $sorter->add($tmpCe);
                }
                $deps[] = $tmpCe;
            }

            $implements = $classDef->implements;
            if ($implements) {
                foreach ($implements as $interface) {
                    $tmpCe = self::PREFIX . 'class_entry_' . $this->escapeCeName($interface);
                    if (!$this->hasInterface($interface)) {
                        $this->classCeInfo[$tmpCe] = $this->getInternalCeInfo($interface);
                        $sorter->add($tmpCe);
                    }
                    $deps[] = $tmpCe;
                }
            }

            $this->classCeInfo[$ce] = [
                'classDef' => $classDef,
                'deps' => $deps,
                'func' => $this->getRegisterClassFunction($classDef->getNamespacedName()),
                'args' => $this->getRegisterClassFunctionArgs($classDef),
                'argDef' => $this->getRegisterClassFunctionArgDef($classDef),
            ];
            $sorter->add($ce, $deps);
        }

        // StringSort yields an empty placeholder when the symbol table contains
        // only compile-time traits. Never turn that placeholder into a bogus
        // `zend_class_entry *;` declaration.
        $this->classCeList = array_values(array_filter(
            $sorter->sort(),
            static fn (mixed $ce): bool => is_string($ce) && $ce !== '',
        ));
    }

    protected function getNativeMethodName(ClassDef $classDef, MethodDef $methodDef): string
    {
        return $this->getNativeName($methodDef->name, $classDef->namespace, $classDef->name);
    }

    protected function parseDeclare(mixed $v): void
    {
        $declares = $v->declares;
        foreach ($declares as $declare) {
            $key = $this->parseIdentifier($declare->key);
            $value = match (true) {
                $declare->value instanceof Node\Scalar\String_ => $declare->value->value,
                $declare->value instanceof Node\Scalar\Int_ => (string) $declare->value->value,
                default => $this->parseIdentifier($declare->value),
            };
            if ($key === 'ticks') {
                $this->fatalError($v, 'declare(ticks=1) is not supported');
            } elseif ($key === 'encoding') {
                if (strtolower($value) !== 'utf-8') {
                    $this->fatalError($v, 'declare(encoding="' . $value . '") is not supported, only UTF-8 is supported');
                }
            } elseif ($key === 'strict_types') {
                if (!($declare->value instanceof Node\Scalar\Int_) or $declare->value->value !== 1) {
                    $this->fatalError($v, 'TypePHP always uses strict types; declare(strict_types=0) is not allowed');
                }
            } else {
                $this->fatalError($v, 'declare(' . $key . '=' . $value . ') is not supported');
            }
        }
    }

    protected function parseNamespace(Node\Stmt\Namespace_ $node): string
    {
        $ns = $node->name ? $this->parseIdentifier($node->name) : '';
        $code = '';

        $this->resetNamespace();
        $this->resetClass();
        $this->resetMethod();
        $this->resetFunction();

        $this->namespace = $ns;
        $ns_end = '';

        foreach ($node->stmts as $v2) {
            if ($v2 instanceof Node\Stmt\Class_ || $v2 instanceof Node\Stmt\Trait_ || $v2 instanceof Node\Stmt\Enum_) {
                $code .= $this->parseClass($v2);
            } elseif ($v2 instanceof Node\Stmt\Const_) {
                $this->parseConstDef($v2);
            } elseif ($v2 instanceof Node\Stmt\Function_) {
                $code .= $this->parseFunction($v2) . PHP_EOL;
            } elseif ($v2 instanceof Node\Stmt\Use_) {
                $this->parseUse($v2);
            } elseif ($v2 instanceof Node\Stmt\GroupUse) {
                $this->parseGroupUse($v2);
            } elseif ($v2 instanceof Node\Stmt\Interface_) {
                $this->validateInterfaceOverrideAttributes($v2);
                $this->validateInterfaceConstants($v2);
                $this->validateInterfaceMethodCompatibility($v2);
            } elseif (!$v2 instanceof Node\Stmt\Nop) {
                $this->unsupportedSyntax($v2);
            }
        }
        $code .= $ns_end;
        $this->resetNamespace();

        return $code;
    }

    protected function genStubFile(string $file): void
    {
        $headerFile = $this->getArgInfoHeaderFile($file, true);

        $this->climate->info('generate arginfo file: ' . $this->getRelativePath($file));
        generateStubFile($file, $this->getIncludeDir() . '/' . $headerFile, true, $this->getPhpVersion());

        $this->registerArgInfoHeader($headerFile);
    }

    protected function registerExistingArgInfoHeader(string $file): void
    {
        $this->registerArgInfoHeader($this->getArgInfoHeaderFile($file, true));
    }

    private function registerArgInfoHeader(string $headerFile): void
    {
        $headerCode = file_get_contents($this->getBuildDir() . '/include/' . $headerFile);
        if (!is_string($headerCode)) {
            throw new \RuntimeException('Cannot read generated arginfo header: ' . $headerFile);
        }
        if (preg_match('/\bstatic\s+void\s+(typephp_release_ast_constants_[A-Za-z0-9_]+)\s*\(void\)/', $headerCode, $releaseMatch)) {
            $this->releaseAstConstantFns[] = $releaseMatch[1];
        }
        $needsAttributeSymbols = str_contains($headerCode, 'zend_add_function_attribute(')
            || str_contains($headerCode, 'zend_add_parameter_attribute(')
            || str_contains($headerCode, 'zend_add_global_constant_attribute(');
        if ($needsAttributeSymbols) {
            if (preg_match('/\bstatic\s+void\s+(register_[A-Za-z0-9_]+_symbols)\s*\(\s*int\s+module_number\s*\)/', $headerCode, $matches)) {
                $registerSymbolFn = $matches[1];
                $this->registerSymbols[] = $registerSymbolFn;
            }
        }
        if (!in_array($headerFile, $this->argInfoHeaderFiles, true)) {
            $this->argInfoHeaderFiles[] = $headerFile;
        }
    }

    public function composeTraitAst(Node\Stmt\ClassLike $stmt, Node\Name $className): void
    {
        $methods = [];
        $constants = [];
        $properties = [];
        $traitMethods = [];
        $traitConstants = [];
        $traitProperties = [];
        $seenTraitMethods = [];
        $classDef = $this->getClass($className->toString());
        $usingClassDef = $classDef;
        $compositionOwner = $classDef->getNamespacedName(false);

        foreach ($stmt->stmts as $classStmt) {
            if ($classStmt instanceof Node\Stmt\ClassMethod) {
                $name = strtolower($classStmt->name->toString());
                $methods[$name] = $classStmt;
            }
            if ($classStmt instanceof Node\Stmt\Property) {
                foreach ($classStmt->props as $prop) {
                    $name = strtolower($prop->name->toString());
                    $properties[$name] = $prop;
                }
            }
            if ($classStmt instanceof Node\Stmt\ClassConst) {
                foreach ($classStmt->consts as $const) {
                    $name = strtolower($const->name->toString());
                    $constants[$name] = $const;
                }
            }
        }

        foreach ($stmt->stmts as $classStmt) {
            if (!$classStmt instanceof Node\Stmt\TraitUse) {
                continue;
            }

            foreach ($classStmt->traits as $trait1) {
                $traitFullName = $this->getNamespacedClassName($this->parseIdentifier($trait1));
                if (!$this->hasClass($traitFullName)) {
                    $this->fatalError($classStmt, "Trait `{$traitFullName}` not found");
                }

                $traitDef = $this->getClass($traitFullName);
                if (!$traitDef->trait) {
                    $this->fatalError($classStmt, "Trait `{$traitFullName}` not found");
                }

                /** @var Node\Stmt\Trait_ $traitAst */
                $traitAst = $this->cloneAstNode($traitDef->trait);
                // Recursively flatten traits used by this trait before copying
                // its members into the final class. The nested TraitUse nodes
                // must be resolved in the lexical context of the trait being
                // expanded, not in the context of its eventual consumer.
                $this->withTraitNameContext($traitFullName, function () use ($traitAst, $traitFullName): void {
                    $this->composeTraitAst($traitAst, new Node\Name($traitFullName));
                });
                $traitStmts = $traitAst->stmts;
                $aliasStmts = [];
                foreach ($traitStmts as $k1 => $traitStmt) {
                    if ($traitStmt instanceof Node\Stmt\ClassMethod) {
                        $methodName = strtolower($traitStmt->name->toString());
                        if ($traitStmt->getAttribute(self::TRAIT_ORIGIN_ATTRIBUTE) === null) {
                            $traitStmt->setAttribute(self::TRAIT_ORIGIN_ATTRIBUTE, $traitFullName);
                            $traitStmt->setAttribute(self::TRAIT_METHOD_ATTRIBUTE, $traitStmt->name->toString());
                        }
                        $fullMethodName = $this->getFullMethodName($traitFullName, $methodName);
                        $seenTraitMethods[$fullMethodName] = true;
                        // A trait method's `self`/`static`/`parent` return and parameter
                        // types refer to the class that uses the trait, not the trait
                        // itself. Re-resolve them on the cloned AST so the generated
                        // arginfo reflects the consuming class (PHP trait semantics) and
                        // passes ZendVM's runtime signature-compatibility checks. The
                        // alias clones below inherit this rewrite.
                        $traitOrigin = (string) $traitStmt->getAttribute(
                            self::TRAIT_ORIGIN_ATTRIBUTE,
                            $traitFullName,
                        );
                        $this->reresolveTraitMethodAstLateBoundTypes($usingClassDef, $traitOrigin, $traitStmt);
                        // Every adaptation derives its flags from the original
                        // method's flags: a same-name visibility change must not
                        // leak into aliases of the same method that are processed
                        // after it, so the original statement is only mutated once
                        // all adaptations have been handled.
                        $originalFlags = $traitStmt->flags;
                        $adaptedFlags = $originalFlags;
                        foreach ($classDef->traitAliases[$fullMethodName] ?? [] as $alias) {
                            $aliasName = strtolower($alias['newName']);
                            if ($aliasName === $methodName) {
                                if ($alias['newModifier']) {
                                    $adaptedFlags = $this->applyTraitAliasModifier($originalFlags, $alias['newModifier']);
                                }
                            } elseif (isset($methods[$aliasName])) {
                                // The class defines the alias name itself. An
                                // abstract source is still a requirement the
                                // class method has to satisfy.
                                if ($traitStmt->isAbstract()) {
                                    [$requirementSource, $requirementDef] = $this->resolveTraitStmtMethodDef($traitStmt, $traitFullName);
                                    $this->validateTraitAbstractImplementation(
                                        $classStmt,
                                        $traitStmt, $requirementSource, $requirementDef,
                                        $methods[$aliasName], $compositionOwner,
                                        $classDef->methods[$aliasName] ?? $classDef->abstractMethodDefs[$aliasName] ?? null,
                                        $usingClassDef,
                                    );
                                }
                            } elseif (!isset($traitMethods[$aliasName])) {
                                $aliasStmt = clone $traitStmt;
                                $aliasStmt->name = new Node\Identifier($alias['newName']);
                                if ($alias['newModifier']) {
                                    $aliasStmt->flags = $this->applyTraitAliasModifier($originalFlags, $alias['newModifier']);
                                }
                                $aliasStmts[] = $aliasStmt;
                                $traitMethods[$aliasName] = [$traitFullName, $aliasStmt];
                            }
                        }
                        $traitStmt->flags = $adaptedFlags;
                        if (isset($classDef->traitIgnored[$fullMethodName])) {
                            unset($traitStmts[$k1]);
                            continue;
                        }
                        if (isset($methods[$methodName])) {
                            // The class's own method always wins: suppressed
                            // trait copies must not take part in trait-vs-trait
                            // conflict resolution. An abstract trait method is
                            // still a requirement the class method must satisfy.
                            if ($traitStmt->isAbstract()) {
                                [$requirementSource, $requirementDef] = $this->resolveTraitStmtMethodDef($traitStmt, $traitFullName);
                                $this->validateTraitAbstractImplementation(
                                    $classStmt,
                                    $traitStmt, $requirementSource, $requirementDef,
                                    $methods[$methodName], $compositionOwner,
                                    $classDef->methods[$methodName] ?? $classDef->abstractMethodDefs[$methodName] ?? null,
                                    $usingClassDef,
                                );
                            }
                            unset($traitStmts[$k1]);
                            continue;
                        }
                        if (isset($traitMethods[$methodName])) {
                            [$existingTraitName, $existingStmt] = $traitMethods[$methodName];
                            $newAbstract = $traitStmt->isAbstract();
                            $existingAbstract = $existingStmt->isAbstract();

                            if ($newAbstract && $existingAbstract) {
                                // Both abstract: validate signature compatibility
                                $this->validateTraitAbstractMethodCompatibility(
                                    $classStmt, $existingTraitName, $traitFullName,
                                    $methodName, $existingStmt, $traitStmt
                                );
                                // Signatures compatible, skip this duplicate
                                unset($traitStmts[$k1]);
                                continue;
                            }

                            if ($newAbstract && !$existingAbstract) {
                                // Existing concrete wins over new abstract, but
                                // it must satisfy the abstract requirement.
                                [$requirementSource, $requirementDef] = $this->resolveTraitStmtMethodDef($traitStmt, $traitFullName);
                                [$implementationSource, $implementationDef] = $this->resolveTraitStmtMethodDef($existingStmt, $existingTraitName);
                                $this->validateTraitAbstractImplementation(
                                    $classStmt,
                                    $traitStmt, $requirementSource, $requirementDef,
                                    $existingStmt, $implementationSource, $implementationDef,
                                    $usingClassDef,
                                );
                                unset($traitStmts[$k1]);
                                continue;
                            }

                            if (!$newAbstract && $existingAbstract) {
                                // The new concrete method fulfills the abstract
                                // requirement: validate it against the
                                // requirement, then drop the already-collected
                                // abstract declaration and keep this one.
                                [$requirementSource, $requirementDef] = $this->resolveTraitStmtMethodDef($existingStmt, $existingTraitName);
                                [$implementationSource, $implementationDef] = $this->resolveTraitStmtMethodDef($traitStmt, $traitFullName);
                                $this->validateTraitAbstractImplementation(
                                    $classStmt,
                                    $existingStmt, $requirementSource, $requirementDef,
                                    $traitStmt, $implementationSource, $implementationDef,
                                    $usingClassDef,
                                );
                                foreach ($stmt->stmts as $k3 => $mergedStmt) {
                                    if ($mergedStmt === $existingStmt) {
                                        unset($stmt->stmts[$k3]);
                                    }
                                }
                                foreach ($aliasStmts as $k3 => $pendingAliasStmt) {
                                    if ($pendingAliasStmt === $existingStmt) {
                                        unset($aliasStmts[$k3]);
                                    }
                                }
                                $traitMethods[$methodName] = [$traitFullName, $traitStmt];
                                continue;
                            }

                            // Both concrete — error
                            $this->fatalError($classStmt, "Trait `{$traitFullName}` method `{$methodName}` already exists");
                        }
                        $traitMethods[$methodName] = [$traitFullName, $traitStmt];
                    }
                    if ($traitStmt instanceof Node\Stmt\ClassConst) {
                        if ($traitStmt->getAttribute(self::TRAIT_ORIGIN_ATTRIBUTE) === null) {
                            $traitStmt->setAttribute(self::TRAIT_ORIGIN_ATTRIBUTE, $traitFullName);
                        }
                        foreach ($traitStmt->consts as $k2 => $const) {
                            $constName = strtolower($const->name->toString());
                            if (isset($constants[$constName])) {
                                unset($traitStmt->consts[$k2]);
                                if (!$traitStmt->consts) {
                                    unset($traitStmts[$k1]);
                                }
                                continue;
                            }
                            if (isset($traitConstants[$constName])) {
                                [$existingConstStmt, $existingConst] = $traitConstants[$constName];
                                $existingOrigin = (string) $existingConstStmt->getAttribute(
                                    self::TRAIT_ORIGIN_ATTRIBUTE,
                                    $traitFullName,
                                );
                                if ($existingConstStmt->flags !== $traitStmt->flags
                                    || $this->typeNodeToStringOrNull($existingConstStmt->type) !== $this->typeNodeToStringOrNull($traitStmt->type)
                                    || !$this->traitMemberExpressionsAreIdentical(
                                        $existingConst->value,
                                        $existingOrigin,
                                        $const->value,
                                        $traitFullName,
                                        $usingClassDef,
                                        $this->typeNodeToStringOrNull($traitStmt->type),
                                    )) {
                                    $this->fatalError($classStmt, "Trait `{$traitFullName}` constant `{$constName}` already exists");
                                }
                                unset($traitStmt->consts[$k2]);
                                if (!$traitStmt->consts) {
                                    unset($traitStmts[$k1]);
                                }
                                continue;
                            }
                            $traitConstants[$constName] = [$traitStmt, $const];
                        }
                    }
                    if ($traitStmt instanceof Node\Stmt\Property) {
                        if ($traitStmt->getAttribute(self::TRAIT_ORIGIN_ATTRIBUTE) === null) {
                            $traitStmt->setAttribute(self::TRAIT_ORIGIN_ATTRIBUTE, $traitFullName);
                        }
                        foreach ($traitStmt->props as $k2 => $prop) {
                            $propName = strtolower($prop->name->toString());
                            if (isset($properties[$propName])) {
                                unset($traitStmt->props[$k2]);
                                if (!$traitStmt->props) {
                                    unset($traitStmts[$k1]);
                                }
                                continue;
                            }
                            if (isset($traitProperties[$propName])) {
                                [$existingPropStmt, $existingProp] = $traitProperties[$propName];
                                $existingOrigin = (string) $existingPropStmt->getAttribute(
                                    self::TRAIT_ORIGIN_ATTRIBUTE,
                                    $traitFullName,
                                );
                                if ($existingPropStmt->flags !== $traitStmt->flags
                                    || $this->typeNodeToStringOrNull($existingPropStmt->type) !== $this->typeNodeToStringOrNull($traitStmt->type)
                                    || !$this->traitMemberExpressionsAreIdentical(
                                        $existingProp->default,
                                        $existingOrigin,
                                        $prop->default,
                                        $traitFullName,
                                        $usingClassDef,
                                        $this->typeNodeToStringOrNull($traitStmt->type),
                                    )) {
                                    $this->fatalError($classStmt, "Trait `{$traitFullName}` property `{$propName}` already exists");
                                }
                                unset($traitStmt->props[$k2]);
                                if (!$traitStmt->props) {
                                    unset($traitStmts[$k1]);
                                }
                                continue;
                            }
                            // A trait property keeps its own declaration: the
                            // consuming class's `readonly` modifier does not
                            // upgrade it, so Zend refuses to compose a
                            // non-readonly (or static, which can never be
                            // readonly) trait property into a readonly class.
                            // Zend names the directly used trait, even when
                            // the property originated in a nested trait.
                            if (($classDef->flags & Modifiers::READONLY)
                                && !($traitStmt->flags & Modifiers::READONLY)
                            ) {
                                $this->fatalError(
                                    $traitStmt,
                                    "Readonly class `{$compositionOwner}` cannot use trait with a non-readonly property `{$traitFullName}::\${$prop->name->toString()}`",
                                );
                            }
                            $traitProperties[$propName] = [$traitStmt, $prop];
                        }
                    }
                }

                $stmt->stmts = array_merge($stmt->stmts, $traitStmts, $aliasStmts);
            }
        }

        $this->validateTraitAdaptations($stmt, $classDef, $seenTraitMethods);
    }

    /**
     * Validate adaptation declarations after all directly used traits have
     * been expanded. Preprocessing intentionally cannot do this: a referenced
     * trait may be declared in a source file prepared later.
     *
     * @param array<string, true> $seenTraitMethods
     */
    private function validateTraitAdaptations(
        Node\Stmt\ClassLike $origin,
        ClassDef $classDef,
        array $seenTraitMethods,
    ): void {
        $usedTraits = [];
        foreach ($classDef->usedTraits as $trait) {
            $usedTraits[strtolower($trait)] = $trait;
        }

        $aliasGroups = [];
        foreach ($classDef->traitAliases as $fullMethodName => $aliases) {
            foreach ($aliases as $alias) {
                $group = $alias['group'];
                $aliasGroups[$group] ??= [
                    'trait' => $alias['trait'],
                    'method' => $alias['method'],
                    'candidates' => [],
                ];
                $aliasGroups[$group]['candidates'][$fullMethodName] = true;
            }
        }

        foreach ($aliasGroups as $alias) {
            $requestedTrait = $alias['trait'];
            if ($requestedTrait !== null && !isset($usedTraits[strtolower($requestedTrait)])) {
                $this->fatalError(
                    $origin,
                    "Required Trait `{$requestedTrait}` wasn't added to `{$classDef->getNamespacedName(false)}`",
                );
            }

            $matches = 0;
            foreach ($alias['candidates'] as $fullMethodName => $_) {
                if (isset($seenTraitMethods[$fullMethodName])) {
                    $matches++;
                }
            }
            if ($matches === 0) {
                $qualifier = $requestedTrait !== null ? "{$requestedTrait}::" : '';
                $this->fatalError(
                    $origin,
                    "An alias was defined for method `{$qualifier}{$alias['method']}()`, but this method does not exist",
                );
            }
            if ($requestedTrait === null && $matches > 1) {
                $this->fatalError(
                    $origin,
                    "An alias was defined for method `{$alias['method']}()`, which exists in multiple traits; qualify the source trait",
                );
            }
        }

        foreach ($classDef->traitIgnored as $fullMethodName => $rules) {
            foreach ($rules as $rule) {
                foreach (['winnerTrait', 'loserTrait'] as $role) {
                    $trait = $rule[$role];
                    if (!isset($usedTraits[strtolower($trait)])) {
                        $this->fatalError(
                            $origin,
                            "Required Trait `{$trait}` wasn't added to `{$classDef->getNamespacedName(false)}`",
                        );
                    }
                }
                $winnerMethod = $this->getFullMethodName($rule['winnerTrait'], $rule['method']);
                if (!isset($seenTraitMethods[$winnerMethod])) {
                    $this->fatalError(
                        $origin,
                        "A precedence rule was defined for `{$rule['winnerTrait']}::{$rule['method']}()`, but this method does not exist",
                    );
                }
            }
            if (count($rules) > 1) {
                $this->fatalError(
                    $origin,
                    "Failed to evaluate trait precedence for `{$rules[0]['method']}()`: method `{$fullMethodName}` was excluded multiple times",
                );
            }
        }
    }

    /**
     * Apply a trait alias modifier the way PHP does: a new visibility replaces
     * only the visibility bits, and every other flag (static, final, abstract)
     * is kept. A modifier without visibility (e.g. `as final`) keeps the
     * original visibility.
     */
    private function applyTraitAliasModifier(int $flags, int $newModifier): int
    {
        if ($newModifier & Modifiers::VISIBILITY_MASK) {
            $flags &= ~Modifiers::VISIBILITY_MASK;
        }
        return $flags | $newModifier;
    }

    private function traitMemberExpressionsAreIdentical(
        ?Expr $left,
        string $leftOrigin,
        ?Expr $right,
        string $rightOrigin,
        ClassDef $usingClass,
        ?string $declaredType,
    ): bool {
        if ($left === null || $right === null) {
            return $left === $right;
        }

        try {
            $leftValue = $this->evaluateTraitMemberExpression($left, $leftOrigin, $usingClass);
            $rightValue = $this->evaluateTraitMemberExpression($right, $rightOrigin, $usingClass);
            if ($declaredType === 'float' || $declaredType === Type::FLOAT) {
                $leftValue = is_int($leftValue) ? (float) $leftValue : $leftValue;
                $rightValue = is_int($rightValue) ? (float) $rightValue : $rightValue;
            }
            return $this->compileTimeValuesAreIdentical($leftValue, $rightValue);
        } catch (TestError $error) {
            throw $error;
        } catch (\Throwable) {
            // Keep compatibility with expressions accepted by the lowering
            // pipeline but not yet understood by the compile-time evaluator.
            // Identical source remains safe; non-identical source remains a
            // conflict until its semantics can be proven.
            return $this->printer->prettyPrintExpr($left) === $this->printer->prettyPrintExpr($right);
        }
    }

    private function evaluateTraitMemberExpression(
        Expr $expression,
        string $origin,
        ClassDef $usingClass,
    ): mixed {
        if ($origin !== '' && $this->hasClass($origin)) {
            $scope = $this->getClass($origin);
            if ($scope->trait !== null) {
                return $this->withTraitNameContext(
                    $origin,
                    fn (): mixed => $this->evaluateCompileTimeExpression($expression, $scope, $usingClass),
                );
            }
        }
        return $this->evaluateCompileTimeExpression($expression, $usingClass, $usingClass);
    }

    private function compileTimeValuesAreIdentical(mixed $left, mixed $right): bool
    {
        if ($left instanceof EnumCaseRef || $right instanceof EnumCaseRef) {
            return $left instanceof EnumCaseRef
                && $right instanceof EnumCaseRef
                && strcasecmp($left->enumClass, $right->enumClass) === 0
                && $left->caseName === $right->caseName;
        }
        if (is_array($left) || is_array($right)) {
            if (!is_array($left) || !is_array($right) || array_keys($left) !== array_keys($right)) {
                return false;
            }
            foreach ($left as $key => $value) {
                if (!$this->compileTimeValuesAreIdentical($value, $right[$key])) {
                    return false;
                }
            }
            return true;
        }
        return $left === $right;
    }

    /**
     * Resolve the trait a flattened method statement originated from and its
     * preprocessed method definition. Recursive trait composition tags every
     * copied statement with its true origin, which may be a nested trait
     * rather than the trait currently being applied.
     *
     * @return array{string, ?MethodDef}
     */
    private function resolveTraitStmtMethodDef(Node\Stmt\ClassMethod $stmt, string $fallbackTrait): array
    {
        $origin = $stmt->getAttribute(self::TRAIT_ORIGIN_ATTRIBUTE);
        if (!is_string($origin) || $origin === '') {
            $origin = $fallbackTrait;
        }
        $originalName = $stmt->getAttribute(self::TRAIT_METHOD_ATTRIBUTE);
        if (!is_string($originalName) || $originalName === '') {
            $originalName = $stmt->name->toString();
        }
        $def = null;
        if ($this->hasClass($origin)) {
            $originDef = $this->getClass($origin);
            $lower = strtolower($originalName);
            $def = $originDef->methods[$lower] ?? $originDef->abstractMethodDefs[$lower] ?? null;
        }
        return [$origin, $def];
    }

    /**
     * Validate that a concrete method satisfies an abstract requirement
     * declared by a trait, following Zend's trait-composition rules: the
     * static modifier must match, an abstract by-reference return must be
     * kept, the implementation cannot require more parameters, parameter
     * types are contravariant, and the return type is covariant. Visibility
     * is deliberately not restricted — Zend allows an implementation of any
     * visibility to fulfill an abstract trait requirement.
     */
    private function validateTraitAbstractImplementation(
        Node $errorNode,
        Node\Stmt\ClassMethod $requirement,
        string $requirementSource,
        ?MethodDef $requirementDef,
        Node\Stmt\ClassMethod $implementation,
        string $implementationSource,
        ?MethodDef $implementationDef,
        ClassDef $usingClassDef,
    ): void {
        $requirementName = $requirement->name->toString();
        $implementationName = $implementation->name->toString();
        $consumingClass = $usingClassDef->getNamespacedName(false);

        if ($requirement->isStatic() !== $implementation->isStatic()) {
            $this->fatalError($errorNode, $requirement->isStatic()
                ? "Cannot make static method `{$requirementSource}::{$requirementName}()` non static in class `{$consumingClass}`"
                : "Cannot make non static method `{$requirementSource}::{$requirementName}()` static in class `{$consumingClass}`");
        }

        $incompatible = function () use ($errorNode, $implementationSource, $implementationName, $requirementSource, $requirementName): never {
            $this->fatalError(
                $errorNode,
                "Declaration of `{$implementationSource}::{$implementationName}()` must be compatible " .
                "with `{$requirementSource}::{$requirementName}()`"
            );
        };

        // The requirement's by-reference return must be kept; the
        // implementation may add one.
        if ($requirement->byRef && !$implementation->byRef) {
            $incompatible();
        }

        if ($this->countRequiredParams($implementation->params) > $this->countRequiredParams($requirement->params)) {
            $incompatible();
        }
        $implParamCount = count($implementation->params);
        $lastImplParam = $implParamCount > 0 ? $implementation->params[$implParamCount - 1] : null;
        foreach ($requirement->params as $i => $requiredParam) {
            // A trailing variadic accepts every remaining requirement position.
            $implParam = $implementation->params[$i]
                ?? ($lastImplParam?->variadic ? $lastImplParam : null);
            if ($implParam === null
                || $implParam->byRef !== $requiredParam->byRef
                || ($requiredParam->variadic && !$implParam->variadic)
            ) {
                $incompatible();
            }
        }
        foreach ($implementation->params as $i => $implParam) {
            if ($i >= count($requirement->params) && !$implParam->default && !$implParam->variadic) {
                $incompatible();
            }
        }

        // Type variance is checked on the preprocessed definitions, whose
        // names were resolved in each declaration's own lexical context.
        $requirementFunc = $requirementDef?->functionDef;
        $implementationFunc = $implementationDef?->functionDef;
        if (!$requirementFunc || !$implementationFunc) {
            return;
        }

        $implArgs = $implementationFunc->argInfoList;
        $lastImplArg = $implArgs === [] ? null : $implArgs[count($implArgs) - 1];
        foreach ($requirementFunc->argInfoList as $i => $requiredArg) {
            $implArg = $implArgs[$i] ?? ($lastImplArg?->variadic ? $lastImplArg : null);
            if ($implArg === null) {
                continue;
            }
            if (!$this->isTraitParameterTypeCompatible(
                $implArg,
                $requiredArg,
                $usingClassDef,
                $errorNode,
            )) {
                $incompatible();
            }
        }

        if ($requirementFunc->returnTypeUndeclared) {
            return;
        }
        if ($implementationFunc->returnTypeUndeclared) {
            $incompatible();
        }
        $requirementTypes = $this->getTraitReturnAcceptedTypes(
            $requirementFunc,
            $usingClassDef,
            $errorNode,
        );
        $implementationTypes = $this->getTraitReturnAcceptedTypes(
            $implementationFunc,
            $usingClassDef,
            $errorNode,
        );
        foreach ($implementationTypes as $implementationType) {
            if (!$this->isReturnTypeCoveredBy($implementationType, $requirementTypes)) {
                $incompatible();
            }
        }
    }

    /**
     * @param array<Node\Param> $params
     */
    private function countRequiredParams(array $params): int
    {
        $required = 0;
        foreach (array_values($params) as $i => $param) {
            if (!$param->default && !$param->variadic) {
                $required = $i + 1;
            }
        }
        return $required;
    }

    private function isTraitParameterTypeCompatible(
        ArgInfo $implementation,
        ArgInfo $requirement,
        ClassDef $usingClassDef,
        Node $errorNode,
    ): bool {
        if ($this->isTopParameterType($implementation)) {
            return true;
        }
        if ($this->isTopParameterType($requirement)) {
            return false;
        }

        $requirementTypes = $this->getTraitParameterAcceptedTypes(
            $requirement,
            $usingClassDef,
            $errorNode,
        );
        $implementationTypes = $this->getTraitParameterAcceptedTypes(
            $implementation,
            $usingClassDef,
            $errorNode,
        );
        if ($requirementTypes === null || $implementationTypes === null) {
            return $this->isParameterTypeOverrideCompatible($implementation, $requirement);
        }
        return $this->isAcceptedTypeSubset($requirementTypes, $implementationTypes);
    }

    private function getTraitParameterAcceptedTypes(
        ArgInfo $argument,
        ClassDef $usingClassDef,
        Node $errorNode,
    ): ?array {
        if ($argument->typeKeyword !== '') {
            return $this->getLateBoundTraitAcceptedType($argument->typeKeyword, $usingClassDef, $errorNode);
        }
        return $this->resolveLateBoundAcceptedTypes(
            $this->getParameterAcceptedTypes($argument),
            $usingClassDef,
            $errorNode,
        );
    }

    private function getTraitReturnAcceptedTypes(
        FunctionDef $function,
        ClassDef $usingClassDef,
        Node $errorNode,
    ): array {
        if ($function->returnTypeKeyword !== '') {
            return $this->getLateBoundTraitAcceptedType($function->returnTypeKeyword, $usingClassDef, $errorNode);
        }
        return $this->resolveLateBoundAcceptedTypes(
            $this->getReturnAcceptedTypes($function, $usingClassDef->getNamespacedName(false)),
            $usingClassDef,
            $errorNode,
        ) ?? [];
    }

    private function getLateBoundTraitAcceptedType(
        string $keyword,
        ClassDef $usingClassDef,
        Node $errorNode,
    ): array {
        if ($keyword === 'static') {
            return [['kind' => 'isStatic', 'class' => $usingClassDef->getNamespacedName(false)]];
        }
        $class = $this->resolveLateBoundClass($usingClassDef, $keyword);
        if ($class === null) {
            $this->fatalError($errorNode, 'Cannot use "parent" when current class scope has no parent');
        }
        return [['kind' => 'instanceof', 'class' => $class]];
    }

    private function resolveLateBoundAcceptedTypes(
        ?array $types,
        ClassDef $usingClassDef,
        Node $errorNode,
    ): ?array {
        if ($types === null) {
            return null;
        }
        foreach ($types as &$type) {
            if (($type['kind'] ?? null) === 'allOf') {
                $type['types'] = $this->resolveLateBoundAcceptedTypes(
                    $type['types'],
                    $usingClassDef,
                    $errorNode,
                );
                continue;
            }
            $lateBound = $type['lateBound'] ?? '';
            if (!is_string($lateBound) || $lateBound === '') {
                continue;
            }
            $resolved = $this->getLateBoundTraitAcceptedType($lateBound, $usingClassDef, $errorNode)[0];
            $type['kind'] = $resolved['kind'];
            $type['class'] = $resolved['class'];
            unset($type['lateBound']);
        }
        return $types;
    }

    private function cloneAstNode(Node $node): Node
    {
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new CloningVisitor());
        return $traverser->traverse([$node])[0];
    }

    /**
     * Re-resolve a trait method's late-bound `self`/`static`/`parent` return and
     * parameter types on the cloned AST that is being flattened into a class.
     *
     * `resolveTypeDecl()` mutates a trait method's `self`/`static`/`parent` type
     * node to the trait's own name at parse time, so the cloned AST carries the
     * trait name rather than the late-bound keyword. We instead rewrite those
     * nodes to the consuming class (or its parent) using the keyword recorded on
     * the trait method's FunctionDef, matching PHP's trait semantics. This keeps
     * the generated arginfo correct for ZendVM's runtime compatibility checks.
     */
    private function reresolveTraitMethodAstLateBoundTypes(
        ClassDef $usingClassDef,
        string $traitFullName,
        Node\Stmt\ClassMethod $methodStmt,
    ): void {
        if (!$this->hasClass($traitFullName)) {
            return;
        }
        $traitDef = $this->getClass($traitFullName);
        $methodName = strtolower($methodStmt->name->toString());
        $methodDef = $traitDef->methods[$methodName]
            ?? $traitDef->abstractMethodDefs[$methodName]
            ?? null;
        if ($methodDef === null) {
            return;
        }
        $fn = $methodDef->functionDef;

        if ($fn->returnTypeKeyword !== '' && $methodStmt->returnType instanceof Node\Name) {
            $methodStmt->returnType = $this->resolveTraitTypeNode(
                $methodStmt->returnType,
                $fn->returnTypeKeyword,
                $usingClassDef,
            );
        } elseif ($methodStmt->returnType !== null) {
            $methodStmt->returnType = $this->reresolveCompositeTraitTypeNode(
                $methodStmt->returnType,
                $usingClassDef,
            );
        }

        foreach ($fn->argInfoList as $i => $arg) {
            if (
                $arg->typeKeyword !== ''
                && isset($methodStmt->params[$i])
                && $methodStmt->params[$i]->type instanceof Node\Name
            ) {
                $methodStmt->params[$i]->type = $this->resolveTraitTypeNode(
                    $methodStmt->params[$i]->type,
                    $arg->typeKeyword,
                    $usingClassDef,
                );
            } elseif (isset($methodStmt->params[$i]) && $methodStmt->params[$i]->type !== null) {
                $methodStmt->params[$i]->type = $this->reresolveCompositeTraitTypeNode(
                    $methodStmt->params[$i]->type,
                    $usingClassDef,
                );
            }
        }
    }

    private function reresolveCompositeTraitTypeNode(
        Node\ComplexType|Node\Identifier|Node\Name $type,
        ClassDef $usingClassDef,
    ): Node\ComplexType|Node\Identifier|Node\Name {
        if ($type instanceof Node\NullableType) {
            $type->type = $this->reresolveTraitTypeMember($type->type, $usingClassDef);
            return $type;
        }
        if ($type instanceof Node\IntersectionType) {
            foreach ($type->types as $i => $member) {
                $type->types[$i] = $this->reresolveTraitTypeMember($member, $usingClassDef);
            }
            return $type;
        }
        if ($type instanceof Node\UnionType) {
            foreach ($type->types as $i => $member) {
                if ($member instanceof Node\IntersectionType) {
                    foreach ($member->types as $j => $intersectionMember) {
                        $member->types[$j] = $this->reresolveTraitTypeMember(
                            $intersectionMember,
                            $usingClassDef,
                        );
                    }
                } else {
                    $type->types[$i] = $this->reresolveTraitTypeMember($member, $usingClassDef);
                }
            }
            return $type;
        }
        return $this->reresolveTraitTypeMember($type, $usingClassDef);
    }

    private function reresolveTraitTypeMember(
        Node\Identifier|Node\Name $type,
        ClassDef $usingClassDef,
    ): Node\Identifier|Node\Name {
        if (!$type instanceof Node\Name) {
            return $type;
        }
        $keyword = $type->getAttribute(self::LATE_BOUND_TYPE_ATTRIBUTE);
        if (!is_string($keyword) || $keyword === '') {
            return $type;
        }
        return $this->resolveTraitTypeNode($type, $keyword, $usingClassDef);
    }

    private function resolveTraitTypeNode(
        Node\Name $type,
        string $keyword,
        ClassDef $usingClassDef,
    ): Node\Name {
        if ($keyword === 'static') {
            return new Node\Name('static', $type->getAttributes());
        }
        $resolved = $this->resolveLateBoundClass($usingClassDef, $keyword);
        if ($resolved === null) {
            // A trait can import another trait whose signature contains
            // `parent` before any class consumes either one. PHP keeps that
            // type late-bound until the outer trait is flattened into a
            // class. Signature compatibility checks performed while traits
            // are composed still reject `parent` in this scope, because
            // there is no parent against which the two methods can be
            // compared.
            if ($keyword === 'parent' && $usingClassDef->trait !== null) {
                return new Node\Name('parent', $type->getAttributes());
            }
            $this->fatalError($type, 'Cannot use "parent" when current class scope has no parent');
        }
        // NameResolver's cached name still points at the original trait scope.
        // Arginfo reads that attribute before the spelling of the new node.
        $attributes = $type->getAttributes();
        unset($attributes['resolvedName']);
        return new Node\Name\FullyQualified($resolved, $attributes);
    }

    /**
     * Validate that two abstract trait methods have compatible signatures.
     * PHP allows multiple traits to declare the same abstract method as long
     * as parameters and return type are compatible.
     */
    protected function validateTraitAbstractMethodCompatibility(
        Node\Stmt\TraitUse $classStmt,
        string $traitA,
        string $traitB,
        string $methodName,
        Node\Stmt\ClassMethod $a,
        Node\Stmt\ClassMethod $b,
    ): void {
        // Compare visibility
        if ($a->flags !== $b->flags) {
            $this->fatalError(
                $classStmt,
                "Trait `{$traitA}` and Trait `{$traitB}` define the same abstract method `{$methodName}` " .
                'but with different visibility'
            );
        }

        // Compare return type
        $aRet = $a->returnType ? $this->typeNodeToString($a->returnType) : null;
        $bRet = $b->returnType ? $this->typeNodeToString($b->returnType) : null;
        if ($aRet !== $bRet) {
            $this->fatalError(
                $classStmt,
                "Trait `{$traitA}` and Trait `{$traitB}` define the same abstract method `{$methodName}` " .
                'but with different return types'
            );
        }

        // Compare parameter count
        if (count($a->params) !== count($b->params)) {
            $this->fatalError(
                $classStmt,
                "Trait `{$traitA}` and Trait `{$traitB}` define the same abstract method `{$methodName}` " .
                'but with incompatible parameter counts'
            );
        }

        // Compare parameter types
        foreach ($a->params as $i => $paramA) {
            $paramB = $b->params[$i];
            $typeA = $paramA->type ? $this->typeNodeToString($paramA->type) : null;
            $typeB = $paramB->type ? $this->typeNodeToString($paramB->type) : null;
            if ($typeA !== $typeB
                || $this->parseContainerDeclaration($paramA) !== $this->parseContainerDeclaration($paramB)
                || $this->parseCallbackSignature($paramA) !== $this->parseCallbackSignature($paramB)) {
                $this->fatalError(
                    $classStmt,
                    "Trait `{$traitA}` and Trait `{$traitB}` define the same abstract method `{$methodName}` " .
                    "but parameter #{$i} has incompatible types"
                );
            }
            if ($paramA->byRef !== $paramB->byRef) {
                $this->fatalError(
                    $classStmt,
                    "Trait `{$traitA}` and Trait `{$traitB}` define the same abstract method `{$methodName}` " .
                    "but parameter #{$i} differs in by-reference"
                );
            }
            if ($paramA->variadic !== $paramB->variadic) {
                $this->fatalError(
                    $classStmt,
                    "Trait `{$traitA}` and Trait `{$traitB}` define the same abstract method `{$methodName}` " .
                    "but parameter #{$i} differs in variadic"
                );
            }
        }
    }

    /**
     * Convert a PHP-Parser type node to a normalized string for comparison.
     */
    private function typeNodeToString(NodeAbstract $typeNode): string
    {
        if ($typeNode instanceof Node\Identifier) {
            return $typeNode->name;
        }
        if ($typeNode instanceof Node\Name) {
            return $typeNode->toString();
        }
        if ($typeNode instanceof Node\NullableType) {
            return '?' . $this->typeNodeToString($typeNode->type);
        }
        if ($typeNode instanceof Node\UnionType) {
            $parts = [];
            foreach ($typeNode->types as $t) {
                $parts[] = $this->typeNodeToString($t);
            }
            sort($parts);
            return implode('|', $parts);
        }
        if ($typeNode instanceof Node\IntersectionType) {
            $parts = [];
            foreach ($typeNode->types as $t) {
                $parts[] = $this->typeNodeToString($t);
            }
            sort($parts);
            return implode('&', $parts);
        }
        // Fallback: use pretty printer
        return $this->printer->prettyPrint([$typeNode]);
    }

    private function typeNodeToStringOrNull(?NodeAbstract $typeNode): ?string
    {
        return $typeNode ? $this->typeNodeToString($typeNode) : null;
    }

    private function configureGeneratedConstructorParentCall(Node\Stmt\Class_ $class): void
    {
        $constructor = null;
        foreach ($class->getMethods() as $method) {
            if ($method->getAttribute(ConstructorLowering::GENERATED_ATTRIBUTE, false)) {
                $constructor = $method;
                break;
            }
        }
        if ($constructor === null || $this->classDef->extends === '') {
            return;
        }

        $parent = $this->classDef->extends;
        while ($parent !== '') {
            $parentDef = $this->getClassDef($parent);
            if ($parentDef === null) {
                $reflection = Reflection::getClass($parent);
                $parentConstructor = $reflection?->getConstructor();
                if ($parentConstructor === null) {
                    return;
                }
                $owner = $parentConstructor->getDeclaringClass()->getName();
                $this->applyGeneratedConstructorParentRule(
                    $constructor,
                    $owner,
                    $parentConstructor->getModifiers(),
                    $parentConstructor->getNumberOfRequiredParameters(),
                    $parentConstructor->isAbstract(),
                );
                return;
            }

            if ($parentDef->hasMethod('__construct')) {
                $parentConstructor = $parentDef->getMethod('__construct');
                $this->applyGeneratedConstructorParentRule(
                    $constructor,
                    $parent,
                    $parentConstructor->flags,
                    $parentConstructor->functionDef?->argCountRequired ?? 0,
                    false,
                );
                return;
            }
            if ($parentDef->hasAbstractMethod('__construct')) {
                $parentConstructor = $parentDef->getAbstractMethod('__construct');
                $this->applyGeneratedConstructorParentRule(
                    $constructor,
                    $parent,
                    $parentConstructor->flags,
                    $parentConstructor->functionDef?->argCountRequired ?? 0,
                    true,
                );
                return;
            }
            $parent = $parentDef->extends;
        }
    }

    private function applyGeneratedConstructorParentRule(
        Node\Stmt\ClassMethod $constructor,
        string $parent,
        int $flags,
        int $requiredArguments,
        bool $abstract,
    ): void {
        $attributeTarget = $constructor->getAttribute(
            CompileTimeAttributeDiagnostic::GENERATED_TARGET,
            $constructor,
        );
        if (!$attributeTarget instanceof Node) {
            $attributeTarget = $constructor;
        }
        if ($flags & Modifiers::FINAL) {
            $this->fatalCompileTimeAttribute(
                $attributeTarget,
                'Constructor',
                "Cannot override final method `{$parent}::__construct()`",
                $attributeTarget,
            );
        }
        if ($flags & Modifiers::PRIVATE) {
            return;
        }
        if ($requiredArguments > 0) {
            $this->fatalCompileTimeAttribute(
                $attributeTarget,
                'Constructor',
                "Constructor cannot be generated because parent constructor `{$parent}::__construct()` " .
                "requires {$requiredArguments} argument(s); declare `__construct()` explicitly",
                $attributeTarget,
            );
        }
        if ($abstract) {
            return;
        }

        array_unshift($constructor->stmts, new Node\Stmt\Expression(new Expr\StaticCall(
            new Node\Name('parent'),
            new Node\Identifier('__construct'),
        )));
    }

    protected function parseClass(Node\Stmt\Class_|Node\Stmt\Trait_|Node\Stmt\Enum_ $class): string
    {
        $this->class = $this->parseIdentifier($class->name);
        $fullName = $this->getFullClassName();
        if (!$this->hasClass($fullName)) {
            $this->fatalError($class, "class {$fullName} not found");
        }
        $this->classDef = $this->getClass($fullName);
        $this->parseMethodsForTarget($class);

        if ($class instanceof Node\Stmt\Class_) {
            $this->configureGeneratedConstructorParentCall($class);
        }

        if ($class instanceof Node\Stmt\Class_ && $this->classDef->printerGenerated) {
            $available = [...$this->parentPublicProperties($this->classDef->extends), ...Transform\ClassFieldSelection::ownPublicProperties($class)];
            try {
                $properties = Transform\ClassFieldSelection::resolve(
                    $this->classDef->printerFields,
                    $this->classDef->printerFields === null
                        ? $available
                        : $this->selectableProperties($this->classDef),
                    'Printer',
                );
            } catch (SyntaxError $error) {
                throw new SyntaxError(CompileTimeAttributeDiagnostic::format($error->getMessage(), 'Printer', $class, $this->file), 0, $error);
            }
            Transform\PrinterLowering::rebuildGeneratedMethod(
                $class,
                $properties,
                $this->classDef->printerFields,
                $this->classStringProperties($this->classDef),
            );
        }
        if ($class instanceof Node\Stmt\Class_ && $this->classDef->arrayableGenerated) {
            $available = [...$this->parentPublicProperties($this->classDef->extends), ...Transform\ClassFieldSelection::ownPublicProperties($class)];
            try {
                $properties = Transform\ClassFieldSelection::resolve(
                    $this->classDef->arrayableFields,
                    $this->classDef->arrayableFields === null
                        ? $available
                        : $this->selectableProperties($this->classDef),
                    'Arrayable',
                );
            } catch (SyntaxError $error) {
                throw new SyntaxError(CompileTimeAttributeDiagnostic::format($error->getMessage(), 'Arrayable', $class, $this->file), 0, $error);
            }
            Transform\ArrayableLowering::rebuildGeneratedMethod(
                $class,
                $properties,
                $this->classDef->arrayableFields,
            );
        }

        // When not inheriting from a built-in class, verify the parent exists.
        // The preprocess phase only checks whether a built-in class is inherited.
        // Currently, inheriting from an autoloaded custom class is not allowed.
        if ($this->classDef->extends and !$this->classDef->inheritedFromInternalClass) {
            $parentClass = $this->getNamespacedClassName($this->parseIdentifier($class->extends));
            if ($this->hasClass($parentClass)) {
                $parent = $this->getClass($parentClass);
                if ($this->classDef->nativeObject !== $parent->nativeObject) {
                    $this->fatalError(
                        $class,
                        'Native and ZendVM-backed classes cannot inherit from each other'
                    );
                }
                // The parent class is final and cannot be extended
                if ($parent->flags & Modifiers::FINAL) {
                    $this->fatalError($class, "Class `{$this->class}` cannot extend final class `{$parentClass}`");
                }
                // Readonly-ness is part of the inheritance contract in both
                // directions (Zend: a readonly class seals its property
                // semantics for the whole hierarchy).
                $this->assertReadonlyInheritanceContract(
                    $class,
                    $parentClass,
                    (bool) ($parent->flags & Modifiers::READONLY),
                );
            } else {
                $this->fatalError($class, "Class `{$this->class}` inherits from a non-existent class `{$parentClass}`");
            }
        } elseif ($this->classDef->extends and $this->classDef->inheritedFromInternalClass and $class instanceof Node\Stmt\Class_) {
            // Internal parents are not in the symbol table; the host runtime's
            // reflection is authoritative for their readonly-ness (e.g.
            // BcMath\Number is an internal readonly class, ArrayObject is not),
            // so the contract holds in both directions here as well.
            $parentClass = $this->getNamespacedClassName($this->parseIdentifier($class->extends));
            if (class_exists($parentClass)) {
                $this->assertReadonlyInheritanceContract(
                    $class,
                    $parentClass,
                    (new \ReflectionClass($parentClass))->isReadOnly(),
                );
            }
        }

        if (is_array($this->classDef->implements)) {
            foreach ($this->classDef->implements as $interfaceName) {
                if (!$this->hasInterface($interfaceName) and !$this->isInternalInterface($interfaceName)) {
                    $this->fatalError($class, "Class `{$this->class}` implements a non-existent interface `{$interfaceName}`");
                }
            }
        }

        if ($class instanceof Node\Stmt\Class_ || $class instanceof Node\Stmt\Enum_) {
            /** @var Node\Stmt\Class_|Node\Stmt\Enum_ $composedClass */
            $composedClass = $this->cloneAstNode($class);
            $this->composeTraitAst($composedClass, new Node\Name($fullName));
            $this->installComposedTraitDataMembers($composedClass);
        } else {
            $composedClass = null;
        }

        $this->checkPropertyOverride($class);
        $this->checkConstantOverride($class);

        $className = $this->classDef->getNamespacedName();
        $this->classesDefineInFile[$className] = $this->classDef;

        $methodCodes = [];

        // Trait methods are flattened into the consuming class and therefore
        // participate in that class's lexical visibility. Install every
        // composed declaration before lowering any method body: a class method
        // may call a protected/private trait method on another instance, and
        // runtime dispatch needs to know that the call carries class scope.
        $composedTraitMethods = [];
        if ($composedClass !== null) {
            foreach ($composedClass->stmts as $stmt) {
                if (!$stmt instanceof Node\Stmt\ClassMethod
                    || !is_string($stmt->getAttribute(self::TRAIT_ORIGIN_ATTRIBUTE))) {
                    continue;
                }
                $origin = (string) $stmt->getAttribute(self::TRAIT_ORIGIN_ATTRIBUTE);
                $this->withTraitNameContext($origin, function () use ($stmt): void {
                    $this->installComposedTraitMethod($stmt);
                });
                $composedTraitMethods[] = [$stmt, $origin];
            }
        }

        foreach ($class->stmts as $v) {
            $type = $v->getType();
            switch ($type) {
                case 'Stmt_ClassConst':
                case 'Stmt_Property':
                case 'Stmt_Nop':
                case 'Stmt_EnumCase':
                    break;
                case 'Stmt_ClassMethod':
                    if (!$class instanceof Node\Stmt\Trait_) {
                        $this->parseClassMethod($v, $methodCodes);
                    }
                    break;
                case 'Stmt_TraitUse':
                    $this->parseTraitUse($v, $methodCodes);
                    break;
                default:
                    $this->unsupportedSyntax($v);
                    break;
            }
        }
        // All composed declarations are now visible. Lower their bodies in a
        // separate pass so one trait method can call another method declared
        // later in the same or a nested trait.
        foreach ($composedTraitMethods as [$stmt, $origin]) {
            $traitMethodCodes = $this->withTraitNameContext($origin, function () use ($stmt): array {
                $codes = [];
                $this->parseClassMethod($stmt, $codes);
                return $codes;
            });
            foreach ($traitMethodCodes as $methodName => $methodCode) {
                $methodCodes[$methodName] = $methodCode;
            }
        }
        if (!$class instanceof Node\Stmt\Trait_) {
            $this->validateOverrideAttributes($class);
            $this->checkInterfaceImplementations($class);
            $this->checkInheritedConstantContracts($class);
            $this->checkInterfaceMethodCollisions($class);
            $this->checkAbstractMethodsAreImplemented($class);
        }
        $code = $this->genNativeMethod($methodCodes);
        if ($this->classDef->nativeEnum) {
            $code .= $this->genNativeEnumDefinition($this->classDef);
        } elseif ($this->classDef->nativeObject) {
            $code .= $this->genNativeObjectRuntimeDefinition($this->classDef);
        }

        $this->withFunctionContext($this->classDef->propertyContext, function (): void {
            $this->classDef->ctorInit .= $this->genScopeVarDecl() . $this->parseBeforeStmtLines();
            $this->classDef->ctorClean .= $this->parseAfterStmtLines();
        });

        $this->resetClass();

        return $code;
    }

    /**
     * Inject declarations received through Trait composition during the
     * explicit phase between prepare and convert. At this point every Trait
     * AST is known, while expression lowering and method-body generation are
     * still forbidden.
     */
    protected function composePreparedTraitDeclarations(
        Node\Stmt\Class_|Node\Stmt\Trait_|Node\Stmt\Enum_ $class,
    ): void {
        if ($class instanceof Node\Stmt\Trait_ || $this->classDef->usedTraits === []) {
            return;
        }

        /** @var Node\Stmt\Class_|Node\Stmt\Enum_ $composedClass */
        $composedClass = $this->cloneAstNode($class);
        $this->composeTraitAst(
            $composedClass,
            new Node\Name($this->classDef->getNamespacedName(false)),
        );
        $this->installComposedTraitDataMembers($composedClass);

        foreach ($composedClass->stmts as $statement) {
            if (!$statement instanceof Node\Stmt\ClassMethod
                || !is_string($statement->getAttribute(self::TRAIT_ORIGIN_ATTRIBUTE))) {
                continue;
            }
            $origin = (string) $statement->getAttribute(self::TRAIT_ORIGIN_ATTRIBUTE);
            $this->withTraitNameContext($origin, function () use ($statement): void {
                $this->installComposedTraitMethod($statement);
            });
        }

        $this->resetMethod();
        $this->resetFunction();
    }

    protected function finalizePreparedProperty(PropertyDef $property, Expr $expression): void
    {
        // Preprocessing cannot always resolve enum properties or constants
        // declared in another file. Revisit that conservative classification
        // after all declarations and Trait composition are available. Scalar
        // and null results already live in gen_stub's class default table;
        // lowering the original expression for create_object would duplicate
        // initialization and can leave its captured temporaries out of scope.
        if ($property->requiresRuntimeDefaultInit
            && $this->classDef !== null
            && !$this->classDef->nativeObject
            && $this->classDef->trait === null
            && !$expression instanceof Expr\Array_
        ) {
            $origin = (string) $property->node?->getAttribute(self::TRAIT_ORIGIN_ATTRIBUTE, '');
            try {
                $class = $this->classDef;
                $evaluator = new ConstExprEvaluator(function (Expr $part) use ($origin, $class): mixed {
                    $value = $this->evaluateTraitMemberExpression($part, $origin, $class);
                    if (is_scalar($value) || $value === null) {
                        return $value;
                    }
                    // EnumCaseRef is a compiler carrier, not a runtime case
                    // singleton. Do not let PHP compare carrier identities or
                    // otherwise consume an object while folding scalars.
                    throw new \RuntimeException('Property default requires a runtime value');
                });
                $value = $evaluator->evaluateDirectly($expression);
                if (is_scalar($value) || $value === null) {
                    $property->requiresRuntimeDefaultInit = false;
                    $expression = BuilderHelpers::normalizeValue($value);
                }
            } catch (TestError $error) {
                throw $error;
            } catch (\Throwable) {
                // Expressions not understood by the declaration evaluator
                // retain the existing runtime initialization path.
            }
        }

        parent::finalizePreparedProperty($property, $expression);
    }

    protected function finalizePreparedConstant(ConstantDef $constant, Expr $expression): void
    {
        // Lower the original AST first so constant-access and expression
        // validation cannot be bypassed by folding an otherwise valid value.
        parent::finalizePreparedConstant($constant, $expression);
        if (!$this->classDef?->nativeObject || $constant->type === Type::ARRAY) {
            return;
        }

        // Native classes have no Zend constant table to fall back to.
        // Replace declaration-local temporaries with a scalar literal evaluated
        // in the declaring scope. Keep valueExpr for metadata evaluation.
        try {
            $value = $this->evaluateCompileTimeClassConstant(
                $expression,
                $this->classDef,
                $constant,
                $constant->name,
            );
        } catch (TestError $error) {
            throw $error;
        } catch (\Throwable) {
            // Preserve lowering for values the evaluator cannot represent
            // (for example runtime objects), as for property defaults.
            return;
        }
        if (is_scalar($value) || $value === null) {
            $literal = BuilderHelpers::normalizeValue($value);
            parent::finalizePreparedConstant($constant, $literal);
            $expression->setAttribute(self::ATTR_LOWERED_TYPE, $this->getLoweredExpressionType($literal));
        }
    }

    /**
     * Lower only the declaration expressions belonging to members injected in
     * the preceding Trait-composition phase. Their signatures already exist in
     * ClassDef; this convert-phase pass does not add declarations or bodies.
     */
    protected function finalizeClassDeclarationExpressions(
        Node\Stmt\Class_|Node\Stmt\Trait_|Node\Stmt\Enum_ $class,
    ): void {
        parent::finalizeClassDeclarationExpressions($class);

        // Stub bodies skip parseClass(), but ordinary Native stubs can still override a PHP or stub base.
        if ($class instanceof Node\Stmt\Class_ && $this->classDef->nativeStub !== null && $this->classDef->extends !== '') {
            $this->checkPropertyOverride($class);
            foreach ($this->classDef->methods as $method) {
                if ($method->node !== null) {
                    $this->method = $method->name;
                    $this->methodDef = $method;
                    $this->checkParentMethodCanBeOverridden($method->node, $method->name);
                }
            }
            $this->resetMethod();
        }

        if ($class instanceof Node\Stmt\Trait_ || $this->classDef->usedTraits === []) {
            return;
        }

        foreach ($this->classDef->constants as $constant) {
            if ($constant->codegenFinalized
                || $constant->traitOrigin === ''
                || !$constant->valueExpr instanceof Expr
            ) {
                continue;
            }
            $this->withTraitNameContext($constant->traitOrigin, function () use ($constant): void {
                $this->finalizePreparedConstant($constant, $constant->valueExpr);
            });
        }

        foreach ($this->classDef->properties as $property) {
            $origin = $property->node?->getAttribute(self::TRAIT_ORIGIN_ATTRIBUTE);
            if (!is_string($origin) || $origin === '' || !$property->defaultExpr instanceof Expr) {
                continue;
            }
            $this->withTraitNameContext($origin, function () use ($property): void {
                $this->finalizePreparedProperty($property, $property->defaultExpr);
            });
        }

        foreach ([$this->classDef->methods, $this->classDef->abstractMethodDefs] as $methods) {
            foreach ($methods as $method) {
                if ($method->traitOrigin === ''
                    || !$method->node instanceof Node\Stmt\ClassMethod
                    || $method->functionDef === null
                ) {
                    continue;
                }
                $this->method = $method->name;
                $this->methodDef = $method;
                $this->withTraitNameContext($method->traitOrigin, function () use ($method): void {
                    $this->finalizePreparedFunctionDefaults($method->node, $method->functionDef);
                });
            }
        }

        $this->resetMethod();
        $this->resetFunction();
    }

    protected function genNativeMethod(array $methodCodes): string
    {
        $code = '';
        foreach ($methodCodes as $methodCode) {
            // Record the final emission order after trait composition and overrides.
            if ($this->splitTranslationUnitsEnabled && !$this->classDef->nativeObject && $methodCode !== '') {
                $this->generatedMethodBodies[] = $methodCode;
            }
            $code .= $methodCode . PHP_EOL;
        }
        $code .= PHP_EOL;

        return $code;
    }

    private function canCopyFrameArgumentsDirectly(FunctionDef $function): bool
    {
        // Argument expressions may be evaluated in any order in C++. Only
        // plain by-value reads can cross each other without observable effects.
        foreach ($function->argInfoList as $arg) {
            if ($arg->type !== Type::VAR || (!$arg->undeclared && !$arg->explicitMixed)
                || $arg->byRef || $arg->variadic || $arg->hasDefaultValue()
                || $arg->typeCheck || $arg->stdContainer !== null) {
                return false;
            }
        }
        return true;
    }

    protected function genWrapperFunctionArgs(
        string $fn,
        FunctionDef $functionDef,
        string $displayName,
        array $implicitMethodArgs = [],
    ): string {
        // A generated ZEND_FUNCTION/ZEND_METHOD is a callback boundary owned by
        // ZendVM. Native TypePHP code uses C++ exceptions so its local RAII
        // objects unwind correctly, but that exception must not escape through
        // Zend's C frames: those frames perform their cleanup after the handler
        // returns with EG(exception) set. Convert back to normal Zend exception
        // propagation at the outermost wrapper.
        $this->indentLevel++;
        $cppCode = $this->getIndent() . 'PHPX_TRY {' . PHP_EOL;
        $this->indentLevel++;

        $argCountCheck = $this->genParameterCountCheck(
            $functionDef->argCountRequired,
            count($functionDef->argInfoList),
            $functionDef->hasVariadicArg(),
        );
        if ($argCountCheck !== '') {
            $cppCode .= $this->getIndent() . rtrim($argCountCheck) . PHP_EOL;
        }

        $callParams = '';
        $refWrapVars = [];
        $typedRefArgs = [];
        $copyDirectly = $this->canCopyFrameArgumentsDirectly($functionDef);
        foreach ($functionDef->argInfoList as $k => $argInfo) {
            if ($copyDirectly) {
                $callParams .= 'php::copyValue(php::getCallArgView(' . $k . ')),';
                continue;
            }
            $var = 'arg_' . $argInfo->name;
            if ($argInfo->variadic) {
                $cppCode .= $this->getIndent() . Type::ARRAY . ' ' . $var . ';' . PHP_EOL;
                $cppCode .= $this->getIndent() . 'for (uint32_t i = ' . $k . '; i < php::getCallArgNum(); i++) {' . PHP_EOL;
                $this->indentLevel++;
                if ($argInfo->byRef) {
                    $cppCode .= $this->getIndent() . $var . '.append(php::getCallArgByRef(i));' . PHP_EOL;
                } elseif ($this->isStrictScalarType($argInfo->type)) {
                    $rawVar = 'raw_' . $var;
                    $cppCode .= $this->getIndent() . Type::VAR . ' ' . $rawVar . ' = php::getCallArg(i);' . PHP_EOL;
                    $cppCode .= $this->genStrictScalarParamCheck($argInfo, $rawVar, $displayName, 'i + 1');
                    $cppCode .= $this->getIndent() . $var . '.appendValue('
                        . $this->convertExprFromType($argInfo->type, $rawVar) . ');' . PHP_EOL;
                } else {
                    $cppCode .= $this->getIndent() . $var . '.appendValue(php::getCallArg(i));' . PHP_EOL;
                }
                $this->indentLevel--;
                $cppCode .= $this->getIndent() . '}' . PHP_EOL;
                $cppCode .= $this->genExtraNamedVariadicArgs($var);
            } else {
                if ($argInfo->hasDefaultValue()) {
                    $nativeName = str_starts_with($fn, self::PREFIX)
                        ? substr($fn, strlen(self::PREFIX))
                        : $fn;
                    $defaultExpr = $this->genDefaultArgumentExpr($nativeName, $k);
                    if ($argInfo->byRef) {
                        $argExpr = 'php::getCallArgByRef(' . $k . ', ' . $defaultExpr . ')';
                    } else {
                        $argExpr = 'php::getCallArg(' . $k . ', ' . $defaultExpr . ')';
                    }
                } else {
                    if ($argInfo->byRef) {
                        $argExpr = 'php::getCallArgByRef(' . $k . ')';
                    } elseif ($this->isStrictScalarType($argInfo->type)) {
                        // The check and conversion finish before the next
                        // argument. Only the native or owning value escapes.
                        $argExpr = 'php::getCallArgView(' . $k . ')';
                    } else {
                        $argExpr = 'php::getCallArg(' . $k . ')';
                    }
                }
                $cppType = $this->getDefaultArgumentType($argInfo);
                $declaredClass = $argInfo->declaredClass ?: $argInfo->class;
                $expr = '';
                if (Type::isTypedRefType($argInfo->type)) {
                    $referencedType = Type::getReferencedType($argInfo->type);
                    $wrapVar = 'wrap_' . $var;
                    $refWrapVars[] = $wrapVar;
                    $cppCode .= $this->getIndent() . 'php::RefWrap<' . $referencedType . '> '
                        . $wrapVar . '(' . $argExpr . ');' . PHP_EOL;
                    // Two Zend arguments may reference the same slot. Bind both
                    // T& parameters to the first proxy so writes are visible immediately.
                    $binding = $wrapVar . '.typed()';
                    foreach ($typedRefArgs[$referencedType] ?? [] as $previousWrap => $previousArg) {
                        $binding = $wrapVar . '.ref().unwrap_ptr() == ' . $previousWrap . '.ref().unwrap_ptr()'
                            . ' ? ' . $previousArg . ' : ' . $binding;
                    }
                    $typedRefArgs[$referencedType][$wrapVar] = $var;
                    $cppCode .= $this->getIndent() . $cppType . ' ' . $var . ' = '
                        . $binding . ';' . PHP_EOL;
                } elseif ($this->isStrictScalarType($argInfo->type)) {
                    $rawVar = 'raw_' . $var;
                    $cppCode .= $this->getIndent() . Type::VAR . ' ' . $rawVar . ' = ' . $argExpr . ';' . PHP_EOL;
                    $cppCode .= $this->genStrictScalarParamCheck(
                        $argInfo,
                        $rawVar,
                        $displayName,
                        (string) ($k + 1)
                    );
                    $expr = $argInfo->type === Type::STR
                        ? 'php::toStringExact(' . $rawVar . ')'
                        : $this->convertExprFromType($argInfo->type, $rawVar);
                } elseif ($argInfo->type === Type::OBJECT && $declaredClass === '' && $argInfo->typeCheck) {
                    $expr = $this->convertCompositeObjectArgument($argExpr, $argInfo, $displayName, $k);
                } elseif ($argInfo->type === Type::OBJECT && $declaredClass !== '') {
                    $expr = $argInfo->nullable
                        ? $this->convertNullableObjectExpr($argExpr, $this->getClassEntryPtr($declaredClass))
                        : $this->convertObjectExpr($argExpr, $this->getClassEntryPtr($declaredClass));
                } else {
                    $expr = $this->convertExprFromType($argInfo->type, $argExpr);
                }
                if (!Type::isTypedRefType($argInfo->type)) {
                    $cppCode .= $this->getIndent() . $cppType . ' ' . $var . ' = ' . $expr . ';' . PHP_EOL;
                }
            }
            $callParam = $var;
            if ($this->canConsumeForwardedArgument($argInfo)) {
                $callParam = 'php::takeValue(' . $var . ')';
            }
            $callParams .= $callParam . ',';
        }

        if ($functionDef->method) {
            $methodArgs = implode(', ', array_merge(['this_'], $implicitMethodArgs));
            $callParams = $functionDef->argInfoList ? $methodArgs . ', ' . rtrim($callParams, ',') : $methodArgs;
        } else {
            $isEntryFunction = $this->hasFunction(self::ENTRY_FUNCTION)
                && $functionDef === $this->getFunction(self::ENTRY_FUNCTION);
            if ($this->isBuildModeBin() && !$this->isNanoMode() && $isEntryFunction) {
                // $_SERVER initialization must live inside the main entry function so
                // the runtime environment and superglobal context are fully ready
                // before it is accessed.
                $cppCode .= $this->registerServerEnvironment($functionDef->sourceFile);
            }
            $callParams = $functionDef->argInfoList ? rtrim($callParams, ',') : '';
        }

        if ($functionDef->returnType !== Type::VOID) {
            $cppCode .= $this->getIndent() . 'auto retval = ' . $fn . '(' . $callParams . ');' . PHP_EOL;
            foreach ($refWrapVars as $refWrapVar) {
                $cppCode .= $this->getIndent() . $refWrapVar . '.commit();' . PHP_EOL;
            }
            $cppCode .= $this->getIndent() . 'php::move(retval, return_value);' . PHP_EOL;
            if (!$functionDef->returnsByRef) {
                $cppCode .= $this->getIndent() . 'php::deref(return_value);' . PHP_EOL;
            }
        } else {
            $cppCode .= $this->getIndent() . $fn . '(' . $callParams . ');' . PHP_EOL;
            foreach ($refWrapVars as $refWrapVar) {
                $cppCode .= $this->getIndent() . $refWrapVar . '.commit();' . PHP_EOL;
            }
        }
        $this->indentLevel--;
        $cppCode .= $this->getIndent()
            . '} PHPX_CATCH(zend_object *, typephp_wrapper_exception) {' . PHP_EOL;
        $this->indentLevel++;
        $cppCode .= $this->getIndent() . '/* EG(exception) is already set; return control to ZendVM for frame cleanup. */' . PHP_EOL;
        $this->indentLevel--;
        $cppCode .= $this->getIndent() . '}' . PHP_EOL;
        $this->indentLevel--;
        $cppCode .= $this->getIndent() . '}' . PHP_EOL . PHP_EOL;

        return $cppCode;
    }

    private function registerServerEnvironment(string $entryFile): string
    {
        if (!$this->hasGlobalVar('_SERVER')) {
            $this->addGlobalVar('_SERVER', Type::ARRAY);
        } else {
            $this->recordGlobalVarUsage('_SERVER');
        }

        /**
         * For long-running (resident) applications, control enters a long-lived
         * event loop immediately after the current logic finishes. These
         * variables are therefore only temporary and should be destroyed as soon
         * as they are used, rather than held for the long term.
         */
        $indent = $this->getIndent();
        $cppCode = $indent . 'const char *value = ' . $this->genCharPtr($entryFile, true) . ';' . PHP_EOL;
        $cppCode .= $indent . 'php::Var &_SERVER = ' . $this->escapeGlobalVar('_SERVER') . ';' . PHP_EOL;
        $cppCode .= $indent . '_SERVER.item("PHP_SELF", true) = value;' . PHP_EOL;
        $cppCode .= $indent . '_SERVER.item("SCRIPT_NAME", true) = value;' . PHP_EOL;
        $cppCode .= $indent . '_SERVER.item("SCRIPT_FILENAME", true) = value;' . PHP_EOL;
        $cppCode .= $indent . '_SERVER.item("PATH_TRANSLATED", true) = value;' . PHP_EOL;
        $cppCode .= $indent . '_SERVER.item("DOCUMENT_ROOT", true) = php::empty_string;' . PHP_EOL;

        return $cppCode . PHP_EOL;
    }

    private function canConsumeForwardedArgument(ArgInfo $argInfo): bool
    {
        if ($argInfo->byRef) {
            return false;
        }
        if ($argInfo->variadic) {
            return true;
        }

        return in_array($this->getDefaultArgumentType($argInfo), [
            Type::VAR,
            Type::STR,
            Type::ARRAY,
            Type::OBJECT,
        ], true);
    }

    protected function genMethodWrapper(ClassDef $classDef, MethodDef $methodDef): string
    {
        $name = $classDef->getNamespacedName();
        $cppCode = 'ZEND_METHOD(' . $name . ', ' . $methodDef->name . ') {' . PHP_EOL;
        $this->indentLevel++;
        $receiver = ($methodDef->flags & Modifiers::STATIC)
            ? 'typephp_static_method_scope(execute_data)'
            : '&execute_data->This';
        $cppCode .= $this->getIndent() . Type::OBJECT . ' this_(' . $receiver . ');' . PHP_EOL;
        $this->indentLevel--;
        $fn = self::PREFIX . $this->getNativeMethodName($classDef, $methodDef);
        $cppCode .= $this->genWrapperFunctionArgs(
            $fn,
            $methodDef->functionDef,
            $classDef->getNamespacedName(false) . '::' . $methodDef->name,
        );

        return $cppCode;
    }

    protected function genClassWrapper(ClassDef|InterfaceDef $classDef): string
    {
        $cppCode = '';

        // Interfaces have no method bodies
        if ($classDef instanceof ClassDef && $classDef->trait === null) {
            if ($classDef->isNative()) {
                return '';
            }
            $methods = $classDef->methods;
            foreach ($methods as $methodDef) {
                if ($this->functionRequiresNativeAbi($methodDef->functionDef)) {
                    continue;
                }
                $wrapper = $this->genMethodWrapper($classDef, $methodDef);
                if ($this->splitTranslationUnitsEnabled) {
                    $this->generatedMethodBodies[] = $wrapper;
                }
                $cppCode .= $wrapper;
            }
        }

        return $cppCode;
    }

    /**
     * Build type-check descriptor array from UnionType or NullableType AST node.
     * Returns ['check' => array, 'typeStr' => string] or empty check array if no check needed.
     */
    /**
     * Generate a C++ boolean expression for a single type descriptor entry.
     */
    /**
     * Generate C++ runtime type-check block for a function parameter with union/nullable type.
     */
    /**
     * Generate C++ runtime type-check block for a function return value with union/nullable type.
     */
    /**
     * @throws \Exception
     */
    protected function parseFunction(Node\Stmt\Function_|Node\Stmt\ClassMethod $v): string
    {
        $this->resetFunction();
        $name = $this->getFunctionName($v);
        $this->function = $this->parseIdentifier($v->name);

        if (!$this->hasFunction($name)) {
            $this->fatalError($v, 'Function `' . $name . '` not found');
        }
        $this->functionDef = $this->getFunction($name);

        // Class methods are not stored in `functions`
        if ($this->methodDef) {
            $this->methodDef->functionDef = $this->functionDef;
        } else {
            $this->functionDefineInFile[$name] = $this->functionDef;
        }

        // Stub functions have no concrete implementation, only a declaration;
        // the implementation is defined in C++ or a .so file.
        if ($this->functionDef->stub) {
            $this->resetFunction();
            return '';
        }

        $nativeStaticMethod = $this->classDef?->nativeObject && $v instanceof Node\Stmt\ClassMethod && $v->isStatic();
        if ($this->class && !$nativeStaticMethod) {
            if ($this->classDef->nativeEnum) {
                $this->addArgument('this_', $this->nativeEnumType($this->classDef));
                $this->addNativeObject('this_', $this->classDef->getNamespacedName(false));
            } elseif ($this->classDef->nativeObject) {
                $this->addArgument('this_', $this->getNativeObjectCppName($this->classDef) . ' &');
                $this->addNativeObject('this_', $this->classDef->getNamespacedName(false));
            } else {
                $this->addArgument('this_', Type::OBJECT);
            }
        }
        foreach ($this->functionDef->argInfoList as $argInfo) {
            $argumentType = $argInfo->variadic
                ? Type::ARRAY
                : ($this->getNativeObjectArgumentType($argInfo) ?? $argInfo->type);
            $this->addArgument($argInfo->name, $argumentType);
            if ($argInfo->callbackSignature !== null) {
                $this->context->callbackSignatures[$argInfo->name] = $argInfo->callbackSignature;
            }
            if ($argInfo->typedArray !== null) {
                $this->context->registerTypedArrayContract($argInfo->name, $argInfo->typedArray);
            }
            if (!$argInfo->variadic and $argInfo->declaredClass) {
                if ($argInfo->byRef && $argInfo->type === Type::REF) {
                    $this->context->declareObjectClass($argInfo->name, $argInfo->declaredClass);
                } else {
                    $this->addObject($argInfo->name, $argInfo->declaredClass);
                }
            }
            $argumentClass = $argInfo->declaredClass ?: $argInfo->class;
            if (!$argInfo->nullable && $this->isNativeObjectClass($argumentClass)) {
                // genNativeObjectParameterChecks() establishes this invariant
                // once at function entry. Rebinding the local pointer later
                // invalidates it conservatively in parseAssign()/parseUnset().
                $this->markNativeObjectNonNull($argInfo->name);
            }
        }
        $this->prepareObjectBindingFacts($v->stmts);
        $stdParameterBindings = $this->initializeStdContainerParameters($this->functionDef);
        $this->initializeImmutableFunctionContext();
        $this->prepareReferenceCaptureDegradations($v->stmts, true);
        $this->prepareLiteralArrayShapes($v->stmts);

        if ($this->functionDef->generator) {
            try {
                return $this->genFiberGeneratorFunction($v, $this->functionDef, $name);
            } finally {
                $this->resetFunction();
            }
        }

        $this->prepareLocalStringConstants($v->stmts ?? []);

        // Build SSA/e-SSA analysis for this function
        if ($v->stmts) {
            $optimizedLoopVars = $this->context->withAnalysisTemporaries(function () use ($v): array {
                /** SSA/e-SSA analysis for the current function. Built once per function, discarded with the context. */
                $ssaBuilder = new SsaBuilder($v->stmts, $this->functionDef->argInfoList);
                $ssaBuilder->build();
                $this->context->ssaBuilder = $ssaBuilder;
                $this->analyzeStableObjects($ssaBuilder);
                // Range-proven loop counters are safe to narrow even with
                // `use varint_types`: the optimizer rejects counters whose PHP
                // integer semantics could widen to float or otherwise escape.
                $optimizedLoopVars = $this->optimizeLoopVars($ssaBuilder);
                if (!$this->varIntTypes) {
                    // Narrow local variable types based on SSA analysis.
                    $this->optimizeVarTypes($ssaBuilder);
                    // Narrow native property accesses.
                    $this->optimizeObjectProps($ssaBuilder);
                }
                return $optimizedLoopVars;
            });
            foreach ($optimizedLoopVars as $varName => $type) {
                $this->context->setInferredLocalType($varName, $type);
            }

            $this->prepareNativeObjectLocals($v->stmts, $optimizedLoopVars);
            $this->prepareNativeContainerSlots($v->stmts);
        }

        if ($v->stmts && !$this->class && $this->methodDef === null) {
            $excludedNames = [];
            foreach ($v->params as $param) {
                if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                    $excludedNames[] = $param->var->name;
                }
            }
            $candidates = (new LocalClosureAnalyzer($this->useFunctions))->analyze($v->stmts, $excludedNames);
            foreach ($candidates as $candidateName => $candidate) {
                $local = $this->escapeVarName($candidateName);
                // use (&$self) provisionally reserves a Variant before escape
                // analysis. Only a proven self-call can replace this slot.
                if ($this->hasVar($local) && !(isset($this->context->varTypeDegradations[$local])
                    && $this->isPlainMixedLocal($candidate['assignment']->var, $local)
                    && LocalClosureAnalyzer::capturesSelf($candidate['closure'], $candidateName))) {
                    unset($candidates[$candidateName]);
                }
            }
            $this->context->setLocalClosureCandidates($candidates);
        }

        $stmts = '';
        $this->indentLevel++;
        try {
            if ($v->stmts) {
                $stmts = $this->parseStmts($v->stmts);
            }
            if (!$this->functionDef->throwFactory && !$this->isReturnStmtInLastLine($v->stmts ?? [])) {
                $returnCode = $this->genReturnCode();
                if ($returnCode !== '') {
                    $stmts .= rtrim($returnCode, "\r\n") . PHP_EOL;
                }
            }
        } catch (Skip) {
            $this->climate->cyan('Skip function ' . $name);
        }
        $this->indentLevel--;

        $multiReturn = $this->functionDef->hasMultiReturn();
        $cppReturnType = $multiReturn
            ? $this->functionDef->getMultiReturnCppType()
            : ($this->functionDef->returnsByRef
                ? Type::REF
                : ($this->nativeCallbackType($this->functionDef->callbackReturn) ?? $this->getNativeObjectReturnType($this->functionDef) ?? $this->getReturnType()));
        if ($this->nativeContainerResultType($this->functionDef) !== null) {
            $cppReturnType = Type::VOID;
        }
        $nativeName = self::PREFIX . $name;
        $nativeClassMethod = $this->classDef?->nativeObject === true;
        $functionAttribute = $this->getFunctionOptimizationAttribute($this->functionDef);
        if ($nativeClassMethod) {
            $functionDeclCode = $functionAttribute . $cppReturnType . ' '
                . $this->getNativeObjectCppName($this->classDef) . '::'
                . $this->getNativeObjectMethodCppName($this->method) . '(';
        } else {
            $functionDeclCode = $functionAttribute . $cppReturnType . ' '
                . ($multiReturn ? $this->getMultiReturnImplName($name) : $nativeName) . '(';
        }
        if ($this->class && !$nativeClassMethod) {
            $functionDeclCode .= ($this->getNativeObjectMethodThisType($this->functionDef)
                ?? (Type::OBJECT . ' &')) . 'this_';
            if ($this->functionDef->params) {
                $functionDeclCode .= ', ';
            }
        }
        // Rebuild parameter declarations from ArgInfo at code-generation time.
        // Native classes may be discovered after an earlier declaration was
        // normalized; the final ABI must use the precise native pointer type,
        // not a stale php::Object spelling cached during preprocessing.
        $functionDeclCode .= $this->getNativeMethodParameterDeclarations(
            $this->functionDef,
            useDegradedArgumentNames: true,
        ) . ')';

        $code = $functionDeclCode . ' {' . PHP_EOL;
        if ($this->functionDef->throwFactory) {
            $factory = 'typephp_exception_' . $name;
            $forward = implode(', ', $this->getNativeMethodArgumentNames($this->functionDef));
            $code .= '    ' . ($cppReturnType === Type::VOID ? '' : 'return ')
                . 'php::throwException(' . $factory . '(' . $forward . '));' . PHP_EOL . '}' . PHP_EOL;
            $code .= 'php::Object ' . $factory . '(' . $this->getNativeMethodParameterDeclarations($this->functionDef)
                . ') {' . PHP_EOL;
        }
        $this->indentLevel++;
        $preamble = $nativeClassMethod && !$nativeStaticMethod
            ? $this->getIndent() . 'auto &this_ = *this;' . PHP_EOL
            : '';
        $preamble .= $this->genDegradedArgumentLocals();
        $preamble .= $stdParameterBindings;
        // Promote the constructor's class entry before scope declarations so
        // promoted-property writes reuse the function-local class entry slot.
        foreach ($this->functionDef->argInfoList as $argInfo) {
            if ($argInfo->property && $this->class !== '' && !$this->classDef?->nativeObject) {
                $this->getLocalClassEntryPtr($this->getFullClassName());
                break;
            }
        }
        $preamble .= $this->genScopeVarDecl();
        $preamble .= $this->genNativeObjectParameterChecks($this->functionDef);
        // Runtime union/nullable parameter type checks
        foreach ($this->functionDef->argInfoList as $i => $argInfo) {
            if (!empty($argInfo->typeCheck)) {
                $preamble .= $this->genUnionParamCheck($argInfo, $i);
            }
        }
        // Constructor Property Promotion happens after parameter type validation.
        foreach ($this->functionDef->argInfoList as $argInfo) {
            if (!$argInfo->property) {
                continue;
            }
            $preamble .= $this->genPropertyPromotion($argInfo);
        }
        if ($preamble !== '') {
            $code .= $preamble . PHP_EOL;
        }
        $this->indentLevel--;
        // Build the PHP-level function name for debug backtraces
        if ($this->class) {
            $debugName = $this->class . '::' . $this->function;
        } else {
            $debugName = $this->function;
            if ($this->namespace) {
                $debugName = $this->namespace . '\\' . $debugName;
            }
        }
        $code .= $this->genDebugInfo(null, $debugName, $v->getStartLine());

        // Argument unpacking can hide a callback position from the compiler.
        // Only that fallback exposes the called class through the user frame;
        // ordinary callback resolution uses the explicit CallableScope above.
        if ($this->context->needsUserCodeCallableScope()) {
            $code .= $this->genUserCodeCallableScopeGuard();
        }

        if (!$this->debug && !$this->varIntTypes && !$this->bigintTypes && !$this->decimalTypes
            && !$this->isWasiTarget() && $v instanceof Node\Stmt\Function_ && $v->stmts) {
            $recursion = new IntegerRecursion($name, $this->getPlatform()->getIntegerLiteralSuffix(), $this->indentStr);
            $code .= $recursion->generate($this->functionDef, $v->stmts, $this->genTmpVarName(), $this->genTmpVarName());
        }
        $code .= $stmts;
        $code .= "}\n";

        if ($multiReturn && !$nativeClassMethod) {
            $forwardArgs = implode(', ', array_map(
                fn ($argInfo) => $this->canConsumeForwardedArgument($argInfo)
                    ? 'php::takeValue(' . $argInfo->name . ')'
                    : $argInfo->name,
                $this->functionDef->argInfoList,
            ));
            $code .= $functionAttribute . Type::ARRAY . ' ' . $nativeName . '(' . $this->functionDef->params . ') {' . PHP_EOL;
            $this->indentLevel++;
            $code .= $this->getIndent() . 'return ' . Type::ARRAY . '(' . $this->getMultiReturnImplName($name) . '(' . $forwardArgs . '));' . PHP_EOL;
            $this->indentLevel--;
            $code .= '}' . PHP_EOL;
        }

        $this->resetFunction();

        return $code;
    }

    /**
     * Check whether a parent method can be overridden: private methods cannot be
     * overridden, and the signature must be compatible. With $childIsAbstract,
     * the declaration additionally may not turn a concrete inherited method
     * abstract (Zend: "Cannot make non abstract method ... abstract").
     */
    protected function checkParentMethodCanBeOverridden(
        Node\Stmt\ClassMethod $v,
        string $name,
        bool $childIsAbstract = false,
    ): void {
        // Zend exempts constructors from the LSP checks against a CONCRETE
        // parent constructor (subclasses may freely change the construction
        // signature and even narrow its visibility). A FINAL parent
        // constructor still cannot be overridden — even a final private one —
        // and an ABSTRACT parent constructor imposes a real signature
        // contract, exactly like an interface constructor.
        $isConstructor = strtolower($name) === '__construct';

        $classDef = $this->classDef;
        $childFuncDef = $this->methodDef->functionDef;
        while (true) {
            $extends = $classDef->extends;
            if (!$extends) {
                break;
            }
            // The parent class is a built-in class
            if ($classDef->inheritedFromInternalClass) {
                $modifiers = Reflection::getClassMethodModifiers($extends, $name);
                if (!$isConstructor && ($modifiers & \ReflectionMethod::IS_PRIVATE)) {
                    // Private methods are not inherited: a child may redeclare
                    // one with any signature. Zend ignores FINAL on private
                    // methods outside constructors (declaring one only raises
                    // a warning), so no final check applies here either.
                    break;
                }
                if ($modifiers & \ReflectionMethod::IS_FINAL) {
                    goto _final_error;
                }
                if ($childIsAbstract && $modifiers !== null && !($modifiers & \ReflectionMethod::IS_ABSTRACT)) {
                    $this->fatalError($v,
                        "Cannot make non abstract method `{$extends}::{$name}()` abstract in class `{$this->getFullClassName()}`");
                }
                // Concrete parent constructors are exempt from signature
                // compatibility, while abstract constructors still define a
                // contract. Ordinary internal methods always use the full
                // Reflection-based override validation added on master.
                if (!$isConstructor
                    || ($modifiers !== null && ($modifiers & \ReflectionMethod::IS_ABSTRACT))
                ) {
                    $this->validateInternalMethodOverrideSignature($v, $name, $this->methodDef, $extends);
                }
                break;
            }
            $classDef = $this->getClass($extends);
            if ($classDef->hasMethod($name)) {
                $methodDef = $classDef->getMethod($name);
                if (!$isConstructor && ($methodDef->flags & Modifiers::PRIVATE)) {
                    // See the internal-parent branch above: a private method
                    // may be redeclared freely. Generated code stays correct
                    // because private calls are devirtualized to the declaring
                    // class's body, matching PHP's
                    // private-scope binding, and Native classes never give
                    // private methods a virtual slot (isNativeVirtualMethod()).
                    break;
                }
                if ($methodDef->flags & Modifiers::FINAL) {
                    _final_error:
                    $hook = $v->getAttribute(PropertyHookLowering::METHOD_ATTRIBUTE);
                    if (is_array($hook)
                        && isset($hook['property'], $hook['kind'])
                        && is_string($hook['property'])
                        && is_string($hook['kind'])
                    ) {
                        $message = 'Cannot override final property hook '
                            . $extends . '::$' . $hook['property'] . '::' . $hook['kind'] . '()';
                    } else {
                        $message = 'Cannot override final method `' . $extends . '::' . $name . '()`';
                    }
                    $this->fatalGeneratedMethodAttributeIfAny($v, $message, $extends, $name);
                    $this->fatalError($v,
                        $message);
                }
                if ($childIsAbstract) {
                    $this->fatalError($v,
                        "Cannot make non abstract method `{$extends}::{$name}()` abstract in class `{$this->getFullClassName()}`");
                }
                if (!$isConstructor) {
                    $this->validateMethodOverrideSignature($v, $name, $this->methodDef, $methodDef, $extends);
                }
                break;
            }
            if ($classDef->hasAbstractMethod($name) && isset($classDef->abstractMethodDefs[strtolower($name)])) {
                // An abstract parent constructor is validated like an
                // interface constructor: its signature is a contract.
                $this->validateMethodOverrideSignature($v, $name, $this->methodDef, $classDef->getAbstractMethod($name), $extends);
                break;
            }
        }
    }

    protected function validateMethodOverrideSignature(
        NodeAbstract $v,
        string $methodName,
        MethodDef $childMethodDef,
        MethodDef $parentMethodDef,
        string $parentClass,
        ?string $childClass = null,
    ): void {
        $className = $childClass ?? $this->getFullClassName();

        // PHP allows widening visibility in overrides (e.g. protected -> public),
        // but forbids narrowing it.
        if ($this->getVisibilityRank($childMethodDef->flags) < $this->getVisibilityRank($parentMethodDef->flags)) {
            $this->fatalMethodOverrideIncompatible($v, $className, $methodName, $parentClass);
        }

        if (($childMethodDef->flags & Modifiers::STATIC) !== ($parentMethodDef->flags & Modifiers::STATIC)) {
            $this->fatalMethodOverrideIncompatible($v, $className, $methodName, $parentClass);
        }

        $childFuncDef = $childMethodDef->functionDef;
        $parentFuncDef = $parentMethodDef->functionDef;
        if (!$childFuncDef || !$parentFuncDef) {
            return;
        }

        // MustUse is part of the callable contract. An override may strengthen
        // this guarantee, but it must not drop one promised by a parent class
        // or interface.
        if ($parentFuncDef->mustUse && !$childFuncDef->mustUse) {
            $message = "Declaration of `{$className}::{$methodName}()` must be compatible with " .
                "`{$parentClass}::{$methodName}()`";
            $this->error(CompileTimeAttributeDiagnostic::formatPositions(
                $message,
                'MustUse',
                "method {$parentClass}::{$methodName}()",
                $parentFuncDef->sourceFile,
                $parentFuncDef->startLine,
                'override drops MustUse contract',
                $this->file,
                $v->getStartLine(),
            ));
        }

        // Immutable is an effect contract. Code compiled against the parent
        // may pass a read-only object or call the method through a read-only
        // receiver, so an override must not silently regain write access.
        if ($parentFuncDef->immutable && !$childFuncDef->immutable) {
            $this->fatalMethodOverrideIncompatible($v, $className, $methodName, $parentClass);
        }

        if (!$this->isReturnTypeOverrideCompatible(
            $childFuncDef,
            $parentFuncDef,
            $className,
            $parentClass,
        )) {
            $this->fatalMethodOverrideIncompatible($v, $className, $methodName, $parentClass);
        }
        // Zend treats by-ref returns as covariant: an override may add `&`
        // (callers expecting a value still work), but it must not drop one
        // promised by the parent contract.
        if ($parentFuncDef->returnsByRef && !$childFuncDef->returnsByRef) {
            $this->fatalMethodOverrideIncompatible($v, $className, $methodName, $parentClass);
        }

        // Child methods may add optional trailing parameters, but they cannot
        // require more arguments than the parent contract.
        if ($childFuncDef->argCountRequired > $parentFuncDef->argCountRequired) {
            $this->fatalMethodOverrideIncompatible($v, $className, $methodName, $parentClass);
        }

        // A variadic parent accepts unbounded arguments, so Zend requires the
        // override to be variadic as well.
        $parentVariadic = $parentFuncDef->hasVariadicArg();
        $childVariadic = $childFuncDef->hasVariadicArg();
        if ($parentVariadic && !$childVariadic) {
            $this->fatalMethodOverrideIncompatible($v, $className, $methodName, $parentClass);
        }

        // Compare each parent-declared parameter position. Following Zend's
        // inheritance check, a trailing child variadic stands in for every
        // remaining parent position (the decorator pattern), and when the
        // parent is variadic each extra child parameter is validated against
        // the parent's variadic slot.
        $positions = count($parentFuncDef->argInfoList);
        if ($parentVariadic) {
            $positions = max($positions, count($childFuncDef->argInfoList));
        }
        for ($i = 0; $i < $positions; $i++) {
            $parentArg = $parentFuncDef->argInfoList[$i]
                ?? $parentFuncDef->argInfoList[count($parentFuncDef->argInfoList) - 1];
            $childArg = $childFuncDef->argInfoList[$i] ?? null;
            if ($childArg === null) {
                if (!$childVariadic) {
                    $this->fatalMethodOverrideIncompatible($v, $className, $methodName, $parentClass);
                }
                $childArg = $childFuncDef->argInfoList[count($childFuncDef->argInfoList) - 1];
            }
            if ($parentArg->immutable && !$childArg->immutable) {
                $this->fatalMethodOverrideIncompatible($v, $className, $methodName, $parentClass);
            }
            if (!$this->isParameterTypeOverrideCompatible($childArg, $parentArg)) {
                $this->fatalMethodOverrideIncompatible($v, $className, $methodName, $parentClass);
            }
            if ($childArg->byRef !== $parentArg->byRef) {
                $this->fatalMethodOverrideIncompatible($v, $className, $methodName, $parentClass);
            }
        }

        // Any extra child parameters must be optional or variadic.
        for ($i = count($parentFuncDef->argInfoList); $i < count($childFuncDef->argInfoList); $i++) {
            $childArg = $childFuncDef->argInfoList[$i];
            if (!$childArg->variadic && $childArg->defaultValue === null) {
                $this->fatalMethodOverrideIncompatible($v, $className, $methodName, $parentClass);
            }
        }

        if ($this->classDef?->nativeObject
            && $this->hasClass($parentClass)
            && $this->getClass($parentClass)->nativeObject
        ) {
            $this->assertNativeVirtualByRefStorageCompatible($v, $childFuncDef, $parentFuncDef);
        }
    }

    private function fatalMethodOverrideIncompatible(
        NodeAbstract $v,
        string $className,
        string $methodName,
        string $parentClass,
    ): void {
        $message = "Declaration of `{$className}::{$methodName}()` must be compatible " .
            "with `{$parentClass}::{$methodName}()`";
        $this->fatalGeneratedMethodAttributeIfAny($v, $message, $parentClass, $methodName);
        $this->fatalError($v, $message);
    }

    private function fatalGeneratedMethodAttributeIfAny(
        NodeAbstract $method,
        string $message,
        string $parentClass,
        string $methodName,
    ): void {
        $attribute = $method->getAttribute(CompileTimeAttributeDiagnostic::GENERATED_BY);
        $target = $method->getAttribute(CompileTimeAttributeDiagnostic::GENERATED_TARGET);
        if (!is_string($attribute) || !$target instanceof Node) {
            return;
        }

        $parentFunction = null;
        $parentDef = $this->getClassDef($parentClass);
        if ($parentDef instanceof ClassDef) {
            if ($parentDef->hasMethod($methodName)) {
                $parentFunction = $parentDef->getMethod($methodName)->functionDef;
            } elseif ($parentDef->hasAbstractMethod($methodName)
                && isset($parentDef->abstractMethodDefs[strtolower($methodName)])) {
                $parentFunction = $parentDef->getAbstractMethod($methodName)->functionDef;
            }
        }
        $this->error(CompileTimeAttributeDiagnostic::formatPositions(
            $message,
            $attribute,
            CompileTimeAttributeDiagnostic::describeTarget($target),
            $this->file,
            $target->getStartLine(),
            $parentFunction === null ? null : 'parent method',
            $parentFunction?->sourceFile,
            $parentFunction?->startLine,
        ));
    }

    /**
     * Validate an override of a method inherited from a Zend built-in class.
     * The parent signature is only available through host reflection, so this
     * mirrors validateMethodOverrideSignature() (and Zend's
     * zend_do_perform_implementation_check) on ReflectionMethod data:
     * visibility may widen but not narrow, staticness must match, a by-ref
     * return may be added but not dropped, the child may not require more
     * arguments, parameters are contravariant with invariant by-ref-ness and
     * variadic absorption, and the return type is covariant. Built-in methods
     * whose return type is TENTATIVE are exempt from the return check: Zend
     * only raises a deprecation for a tentative mismatch, never a fatal.
     */
    private function validateInternalMethodOverrideSignature(
        Node\Stmt\ClassMethod $v,
        string $methodName,
        MethodDef $childMethodDef,
        string $parentClass,
    ): void {
        $parentRef = Reflection::getClass($parentClass);
        if (!$parentRef || !$parentRef->hasMethod($methodName)) {
            return;
        }
        try {
            $parentMethod = $parentRef->getMethod($methodName);
        } catch (\ReflectionException) {
            return;
        }
        $className = $this->getFullClassName();

        $parentVisibility = $parentMethod->isPublic()
            ? Modifiers::PUBLIC
            : ($parentMethod->isProtected() ? Modifiers::PROTECTED : Modifiers::PRIVATE);
        if ($this->getVisibilityRank($childMethodDef->flags) < $this->getVisibilityRank($parentVisibility)) {
            $this->fatalMethodOverrideIncompatible($v, $className, $methodName, $parentClass);
        }

        if ((($childMethodDef->flags & Modifiers::STATIC) !== 0) !== $parentMethod->isStatic()) {
            $this->fatalMethodOverrideIncompatible($v, $className, $methodName, $parentClass);
        }

        $childFuncDef = $childMethodDef->functionDef;
        if (!$childFuncDef) {
            return;
        }

        // By-ref returns are covariant: the override may add `&`, but must not
        // drop one promised by the built-in parent.
        if ($parentMethod->returnsReference() && !$childFuncDef->returnsByRef) {
            $this->fatalMethodOverrideIncompatible($v, $className, $methodName, $parentClass);
        }

        if ($childFuncDef->argCountRequired > $parentMethod->getNumberOfRequiredParameters()) {
            $this->fatalMethodOverrideIncompatible($v, $className, $methodName, $parentClass);
        }

        $parentParams = $parentMethod->getParameters();
        $parentVariadic = $parentMethod->isVariadic();
        $childVariadic = $childFuncDef->hasVariadicArg();
        if ($parentVariadic && !$childVariadic) {
            $this->fatalMethodOverrideIncompatible($v, $className, $methodName, $parentClass);
        }

        $positions = count($parentParams);
        if ($parentVariadic) {
            $positions = max($positions, count($childFuncDef->argInfoList));
        }
        for ($i = 0; $i < $positions; $i++) {
            $parentParam = $parentParams[$i] ?? $parentParams[count($parentParams) - 1];
            $childArg = $childFuncDef->argInfoList[$i] ?? null;
            if ($childArg === null) {
                if (!$childVariadic) {
                    $this->fatalMethodOverrideIncompatible($v, $className, $methodName, $parentClass);
                }
                $childArg = $childFuncDef->argInfoList[count($childFuncDef->argInfoList) - 1];
            }
            if ($childArg->byRef !== $parentParam->isPassedByReference()) {
                $this->fatalMethodOverrideIncompatible($v, $className, $methodName, $parentClass);
            }
            if (!$this->isParameterTypeOverrideCompatibleWithReflection($childArg, $parentParam, $parentClass)) {
                $this->fatalMethodOverrideIncompatible($v, $className, $methodName, $parentClass);
            }
        }

        // Any extra child parameters must be optional or variadic.
        for ($i = count($parentParams); $i < count($childFuncDef->argInfoList); $i++) {
            $childArg = $childFuncDef->argInfoList[$i];
            if (!$childArg->variadic && $childArg->defaultValue === null) {
                $this->fatalMethodOverrideIncompatible($v, $className, $methodName, $parentClass);
            }
        }

        // getReturnType() is null for tentative return types, so only real
        // declared return types are enforced here — matching Zend, which
        // fatals on real mismatches and merely deprecates tentative ones.
        $parentReturn = $parentMethod->getReturnType();
        if ($parentReturn === null) {
            return;
        }
        if ($childFuncDef->returnTypeUndeclared) {
            $this->fatalMethodOverrideIncompatible($v, $className, $methodName, $parentClass);
        }
        $parentTypes = $this->reflectionTypeToAcceptedTypes($parentReturn, $parentClass);
        $childTypes = $this->getReturnAcceptedTypes($childFuncDef, $className);
        foreach ($childTypes as $childType) {
            if (!$this->isReturnTypeCoveredBy($childType, $parentTypes)) {
                $this->fatalMethodOverrideIncompatible($v, $className, $methodName, $parentClass);
            }
        }
    }

    private function isParameterTypeOverrideCompatibleWithReflection(
        ArgInfo $childArg,
        \ReflectionParameter $parentParam,
        string $parentClass,
    ): bool {
        // A child accepting anything is always contravariant-compatible.
        if ($this->isTopParameterType($childArg)) {
            return true;
        }
        $parentType = $parentParam->getType();
        if ($parentType === null) {
            // Untyped built-in parameter: the parent accepts anything, so a
            // narrower child type breaks the contract.
            return false;
        }
        $childAccepted = $this->getParameterAcceptedTypes($childArg);
        if ($childAccepted === null) {
            // The child type cannot be modelled in the accepted-types DNF;
            // stay permissive rather than reject a potentially valid program.
            return true;
        }
        $parentAccepted = $this->reflectionTypeToAcceptedTypes($parentType, $parentClass);
        return $this->isAcceptedTypeSubset($parentAccepted, $childAccepted);
    }

    /**
     * Map a host ReflectionType (named, nullable, union or intersection) into
     * the accepted-types DNF used by the override comparison machinery.
     *
     * @return list<array<string, mixed>>
     */
    private function reflectionTypeToAcceptedTypes(\ReflectionType $type, string $declaringClass): array
    {
        if ($type instanceof \ReflectionUnionType) {
            $entries = [];
            foreach ($type->getTypes() as $member) {
                foreach ($this->reflectionTypeToAcceptedTypes($member, $declaringClass) as $entry) {
                    $entries[] = $entry;
                }
            }
            return $entries;
        }
        if ($type instanceof \ReflectionIntersectionType) {
            $members = [];
            foreach ($type->getTypes() as $member) {
                $members[] = $this->reflectionNamedTypeEntry($member, $declaringClass);
            }
            return [['kind' => 'allOf', 'types' => $members]];
        }
        /** @var \ReflectionNamedType $type */
        $entries = [$this->reflectionNamedTypeEntry($type, $declaringClass)];
        if ($type->allowsNull() && !in_array(strtolower($type->getName()), ['mixed', 'null'], true)) {
            $entries[] = ['kind' => 'isNull'];
        }
        return $entries;
    }

    /** @return array<string, mixed> */
    private function reflectionNamedTypeEntry(\ReflectionNamedType $type, string $declaringClass): array
    {
        $name = strtolower($type->getName());
        return match ($name) {
            'int' => ['kind' => 'isInt'],
            'float' => ['kind' => 'isFloat'],
            'string' => ['kind' => 'isString'],
            'bool' => ['kind' => 'isBool'],
            'array' => ['kind' => 'isArray'],
            'object' => ['kind' => 'isObject'],
            'mixed' => ['kind' => 'isMixed'],
            'void' => ['kind' => 'isVoid'],
            'never' => ['kind' => 'isNever'],
            'null' => ['kind' => 'isNull'],
            'true' => ['kind' => 'isTrue'],
            'false' => ['kind' => 'isFalse'],
            'callable' => ['kind' => 'callable'],
            'iterable' => ['kind' => 'iterable'],
            'static' => ['kind' => 'isStatic', 'class' => $declaringClass],
            'self' => ['kind' => 'instanceof', 'class' => $declaringClass],
            'parent' => ['kind' => 'instanceof', 'class' => get_parent_class($declaringClass) ?: $declaringClass],
            default => ['kind' => 'instanceof', 'class' => $type->getName()],
        };
    }

    private function isReturnTypeOverrideCompatible(
        FunctionDef $childFuncDef,
        FunctionDef $parentFuncDef,
        string $childClass,
        string $parentClass,
    ): bool {
        if ($parentFuncDef->callbackReturn !== $childFuncDef->callbackReturn) {
            return false;
        }
        if ($parentFuncDef->containerReturn !== null || $childFuncDef->containerReturn !== null) {
            return $parentFuncDef->containerReturn === $childFuncDef->containerReturn;
        }
        if ($parentFuncDef->returnTypeUndeclared) {
            return true;
        }
        if ($childFuncDef->returnTypeUndeclared) {
            return false;
        }

        $parentTypes = $this->getReturnAcceptedTypes($parentFuncDef, $parentClass);
        $childTypes = $this->getReturnAcceptedTypes($childFuncDef, $childClass);

        // Type checks are stored in disjunctive normal form: the outer list is
        // a union, while an allOf entry is an intersection. Every child union
        // branch must imply at least one complete parent branch.
        foreach ($childTypes as $childType) {
            if (!$this->isReturnTypeCoveredBy($childType, $parentTypes)) {
                return false;
            }
        }
        return true;
    }

    private function getReturnAcceptedTypes(FunctionDef $functionDef, string $declaringClass): array
    {
        $returnTypeCheck = $functionDef->generator
            ? $functionDef->declaredReturnTypeCheck
            : $functionDef->returnTypeCheck;
        $returnType = $functionDef->generator
            ? $functionDef->declaredReturnType
            : $functionDef->returnType;
        $returnClass = $functionDef->generator
            ? $functionDef->declaredReturnClass
            : $functionDef->returnClass;
        $returnTypeStr = $functionDef->generator
            ? $functionDef->declaredReturnTypeStr
            : $functionDef->returnTypeStr;

        if (!empty($returnTypeCheck)) {
            return array_map(
                fn (array $type): array => $this->normalizeReturnTypeEntry($type, $declaringClass),
                $returnTypeCheck,
            );
        }

        if ($functionDef->returnTypeKeyword === 'static' || ($returnType === Type::OBJECT && $returnClass !== '')) {
            $types = $functionDef->returnTypeKeyword === 'static'
                ? [['kind' => 'isStatic', 'class' => $declaringClass]]
                : [['kind' => 'instanceof', 'class' => $returnClass]];
            // ?NativeClass uses a pointer and a separate nullable flag, without a union typeCheck.
            if ($functionDef->returnNullable) {
                $types[] = ['kind' => 'isNull'];
            }
            return $types;
        }

        $declaredType = strtolower($returnTypeStr);
        return match ($declaredType) {
            'mixed' => [['kind' => 'isMixed']],
            'never' => [['kind' => 'isNever']],
            'void' => [['kind' => 'isVoid']],
            'null' => [['kind' => 'isNull']],
            'true' => [['kind' => 'isTrue']],
            'false' => [['kind' => 'isFalse']],
            'callable' => [['kind' => 'callable']],
            'iterable' => [['kind' => 'iterable']],
            'object' => [['kind' => 'isObject']],
            default => match ($returnType) {
                Type::INT => [['kind' => 'isInt']],
                Type::FLOAT => [['kind' => 'isFloat']],
                Type::BOOL => [['kind' => 'isBool']],
                Type::STR => [['kind' => 'isString']],
                Type::ARRAY => [['kind' => 'isArray']],
                Type::RESOURCE => [['kind' => 'isResource']],
                Type::OBJECT => [['kind' => 'isObject']],
                default => [['kind' => 'isMixed']],
            },
        };
    }

    private function normalizeReturnTypeEntry(array $type, string $declaringClass): array
    {
        if (($type['kind'] ?? null) === 'allOf') {
            $type['types'] = array_map(
                fn (array $member): array => $this->normalizeReturnTypeEntry($member, $declaringClass),
                $type['types'],
            );
        } elseif (($type['kind'] ?? null) === 'instanceof' && ($type['class'] ?? null) === 'static') {
            $type = ['kind' => 'isStatic', 'class' => $declaringClass];
        }
        return $type;
    }

    private function isReturnTypeCoveredBy(array $childType, array $parentTypes): bool
    {
        $childClause = ($childType['kind'] ?? null) === 'allOf'
            ? $childType['types']
            : [$childType];

        foreach ($parentTypes as $parentType) {
            $parentClause = ($parentType['kind'] ?? null) === 'allOf'
                ? $parentType['types']
                : [$parentType];
            if ($this->isReturnTypeClauseSubtype($childClause, $parentClause)) {
                return true;
            }
        }
        return false;
    }

    private function isReturnTypeClauseSubtype(array $childClause, array $parentClause): bool
    {
        foreach ($parentClause as $parentType) {
            $covered = false;
            foreach ($childClause as $childType) {
                if ($this->isReturnTypeEntryCompatible($childType, $parentType)) {
                    $covered = true;
                    break;
                }
            }
            if (!$covered) {
                return false;
            }
        }
        return true;
    }

    private function isReturnTypeEntryCompatible(array $childType, array $parentType): bool
    {
        $childKind = $childType['kind'] ?? null;
        $parentKind = $parentType['kind'] ?? null;

        if ($childKind === 'isNever' || $parentKind === 'isMixed') {
            return true;
        }
        if (($childKind === 'isTrue' || $childKind === 'isFalse') && $parentKind === 'isBool') {
            return true;
        }
        if ($childKind === 'isArray' && $parentKind === 'iterable') {
            return true;
        }
        if ($childKind === 'isStatic') {
            if ($parentKind === 'isObject' || $parentKind === 'isStatic') {
                return true;
            }
            if ($parentKind === 'instanceof') {
                return $this->isInheritedFrom(
                    $childType['class'] ?? '',
                    $parentType['class'] ?? '',
                );
            }
            return false;
        }
        if ($childKind === 'instanceof') {
            if ($parentKind === 'isObject') {
                return true;
            }
            $childClass = $childType['class'] ?? '';
            if ($parentKind === 'iterable') {
                return $childClass !== '' && $this->isInheritedFrom($childClass, 'Traversable');
            }
            if ($parentKind === 'instanceof') {
                $parentClass = $parentType['class'] ?? '';
                return $childClass !== ''
                    && $parentClass !== ''
                    && $this->isInheritedFrom($childClass, $parentClass);
            }
            return false;
        }
        return $childKind !== null && $childKind === $parentKind;
    }

    private function isParameterTypeOverrideCompatible(ArgInfo $childArg, ArgInfo $parentArg): bool
    {
        if ($childArg->callbackSignature !== $parentArg->callbackSignature) {
            return false;
        }
        if ($childArg->typedArray !== null || $parentArg->typedArray !== null) {
            return $childArg->typedArray !== null && $childArg->typedArray === $parentArg->typedArray;
        }
        // Child methods may omit parameter types (contravariance — accepting a
        // wider set of inputs is always compatible with the parent contract).
        if ($this->isTopParameterType($childArg)) {
            return true;
        }
        if ($this->isTopParameterType($parentArg)) {
            return false;
        }
        if ($childArg->stdContainer !== null || $parentArg->stdContainer !== null) {
            return $childArg->stdContainer !== null && $parentArg->stdContainer !== null
                && $this->getStdTypeKey($childArg->stdContainer) === $this->getStdTypeKey($parentArg->stdContainer);
        }

        $parentAcceptedTypes = $this->getParameterAcceptedTypes($parentArg);
        $childAcceptedTypes = $this->getParameterAcceptedTypes($childArg);
        if ($parentAcceptedTypes !== null || $childAcceptedTypes !== null) {
            if ($parentAcceptedTypes === null || $childAcceptedTypes === null) {
                return false;
            }
            return $this->isAcceptedTypeSubset($parentAcceptedTypes, $childAcceptedTypes);
        }

        if ($childArg->type !== $parentArg->type) {
            return false;
        }
        if ($parentArg->type !== Type::OBJECT) {
            return true;
        }
        if ($childArg->class === $parentArg->class) {
            return true;
        }
        if (!$childArg->class || !$parentArg->class) {
            return false;
        }
        return $this->isInheritedFrom($parentArg->class, $childArg->class);
    }

    private function isTopParameterType(ArgInfo $arg): bool
    {
        return $arg->undeclared || $arg->explicitMixed;
    }

    private function getParameterAcceptedTypes(ArgInfo $arg): ?array
    {
        if (!empty($arg->typeCheck)) {
            return $arg->typeCheck;
        }

        $declaredClass = $arg->declaredClass ?: $arg->class;
        if ($arg->type === Type::OBJECT && $arg->nullable && $this->isNativeObjectClass($declaredClass)) {
            return [['kind' => 'instanceof', 'class' => $declaredClass], ['kind' => 'isNull']];
        }
        // Typed-ref is a native ABI detail. Signature compatibility is based
        // on the PHP value type plus the independently checked byRef flag.
        return match (Type::getReferencedType($arg->type)) {
            Type::INT => [['kind' => 'isInt']],
            Type::FLOAT => [['kind' => 'isFloat']],
            Type::BOOL => [['kind' => 'isBool']],
            Type::STR => [['kind' => 'isString']],
            Type::ARRAY => [['kind' => 'isArray']],
            Type::RESOURCE => [['kind' => 'isResource']],
            Type::OBJECT => $declaredClass
                ? [['kind' => 'instanceof', 'class' => $declaredClass]]
                : [['kind' => 'isObject']],
            default => null,
        };
    }

    private function isAcceptedTypeSubset(array $parentTypes, array $childTypes): bool
    {
        foreach ($parentTypes as $parentType) {
            if (!$this->isAcceptedTypeCovered($parentType, $childTypes)) {
                return false;
            }
        }
        return true;
    }

    private function isAcceptedTypeCovered(array $parentType, array $childTypes): bool
    {
        // Parameter contravariance requires every value accepted by the parent
        // clause to also be accepted by at least one child clause. The same DNF
        // clause-subtyping relation used for covariant returns applies here,
        // with the parent clause as the narrower candidate.
        return $this->isReturnTypeCoveredBy($parentType, $childTypes);
    }

    private function checkInterfaceImplementations(Node\Stmt\Class_|Node\Stmt\Enum_ $classStmt): void
    {
        $classDef = $this->classDef;
        $interfaces = $this->getClassImplementedInterfaces($classDef);
        foreach ($interfaces as $interfaceName) {
            if ($classDef->enum && strcasecmp($interfaceName, 'Serializable') === 0) {
                $this->fatalError(
                    $classStmt,
                    "Enum {$classDef->getNamespacedName(false)} cannot implement interface Serializable",
                );
            }
            if (!$classDef->enum
                && (strcasecmp($interfaceName, 'UnitEnum') === 0
                    || strcasecmp($interfaceName, 'BackedEnum') === 0)
            ) {
                $this->fatalError(
                    $classStmt,
                    "Class {$classDef->getNamespacedName(false)} cannot implement interface {$interfaceName}",
                );
            }
            $this->checkInterfaceImplementation($classStmt, $classDef, $interfaceName);
        }
    }

    private function validateOverrideAttributes(Node\Stmt\Class_|Node\Stmt\Enum_ $classStmt): void
    {
        $methods = [...$this->classDef->methods, ...$this->classDef->abstractMethodDefs];
        foreach ($methods as $methodDef) {
            if (!$methodDef->functionDef?->overrideRequired) {
                continue;
            }
            if ($this->hasMatchingOverrideDeclaration($this->classDef, $methodDef->name)) {
                continue;
            }
            $this->fatalMissingOverride(
                $methodDef->node ?? $classStmt,
                $this->classDef->getNamespacedName(false),
                $methodDef->name,
            );
        }
    }

    private function hasMatchingOverrideDeclaration(ClassDef $classDef, string $methodName): bool
    {
        if (strtolower($methodName) === '__construct') {
            return false;
        }

        $current = $classDef;
        while ($current->extends !== '') {
            $parentName = $current->extends;
            if ($current->inheritedFromInternalClass || $this->isInternalClass($parentName)) {
                $modifiers = Reflection::getClassMethodModifiers($parentName, $methodName);
                if ($modifiers !== null && !($modifiers & \ReflectionMethod::IS_PRIVATE)) {
                    return true;
                }
                break;
            }
            if (!$this->hasClass($parentName)) {
                break;
            }
            $current = $this->getClass($parentName);
            if ($current->hasMethod($methodName)) {
                if (!($current->getMethod($methodName)->flags & Modifiers::PRIVATE)) {
                    return true;
                }
            } elseif ($current->hasAbstractMethod($methodName)) {
                if (!($current->getMethodFlags($methodName) & Modifiers::PRIVATE)) {
                    return true;
                }
            }
        }

        foreach ($this->getClassImplementedInterfaces($classDef) as $interfaceName) {
            if ($this->isInternalInterface($interfaceName)) {
                if (Reflection::hasMethod($interfaceName, $methodName)) {
                    return true;
                }
                continue;
            }
            if ($this->hasInterface($interfaceName) && $this->getInterface($interfaceName)->hasMethod($methodName)) {
                return true;
            }
        }
        return false;
    }

    private function validateInterfaceOverrideAttributes(Node\Stmt\Interface_ $interfaceStmt): void
    {
        $name = $this->parseIdentifier($interfaceStmt->name);
        $interfaceName = $this->namespace === '' ? $name : $this->namespace . '\\' . $name;
        if (!$this->hasInterface($interfaceName)) {
            return;
        }

        $interfaceDef = $this->getInterface($interfaceName);
        foreach ($interfaceDef->methods as $methodDef) {
            if (!$methodDef->functionDef?->overrideRequired) {
                continue;
            }
            $visited = [];
            if ($this->interfaceParentsHaveMethod($interfaceDef, $methodDef->name, $visited)) {
                continue;
            }
            $this->fatalMissingOverride($methodDef->node ?? $interfaceStmt, $interfaceName, $methodDef->name);
        }
    }

    private function fatalMissingOverride(NodeAbstract $node, string $className, string $methodName): never
    {
        $this->fatalCompileTimeAttribute(
            $node,
            'Override',
            "{$className}::{$methodName}() has #[\\Override] attribute, " .
            'but no matching parent method exists',
        );
    }

    /** @param array<string, true> $visited */
    private function interfaceParentsHaveMethod(
        InterfaceDef $interfaceDef,
        string $methodName,
        array &$visited,
    ): bool {
        foreach ($interfaceDef->extendsList ?: ($interfaceDef->extends ? [$interfaceDef->extends] : []) as $parentName) {
            $key = strtolower($parentName);
            if (isset($visited[$key])) {
                continue;
            }
            $visited[$key] = true;
            if ($this->isInternalInterface($parentName)) {
                if (Reflection::hasMethod($parentName, $methodName)) {
                    return true;
                }
                continue;
            }
            if (!$this->hasInterface($parentName)) {
                continue;
            }
            $parent = $this->getInterface($parentName);
            if ($parent->hasMethod($methodName)
                || $this->interfaceParentsHaveMethod($parent, $methodName, $visited)) {
                return true;
            }
        }
        return false;
    }

    private function checkInterfaceImplementation(NodeAbstract $node, ClassDef $classDef, string $interfaceName): void
    {
        if ($this->isInternalInterface($interfaceName)) {
            // Zend validates ordinary classes while registering their class
            // entries. Only Native classes need the compiler-side reflection
            // contract because they deliberately have no zend_class_entry.
            if ($classDef->isNative()) {
                $this->checkInternalInterfaceImplementation($node, $classDef, $interfaceName);
            }
            return;
        }
        if (!$this->hasInterface($interfaceName)) {
            return;
        }

        $interfaceDef = $this->getInterface($interfaceName);
        foreach ($interfaceDef->methods as $methodName => $interfaceMethodDef) {
            $childMethodDef = $this->findClassMethodDef($classDef, $methodName, $classDef->isAbstract());
            if ($childMethodDef === null) {
                if ($this->enumProvidesBuiltinMethod($classDef, $methodName)) {
                    $this->validateBuiltinEnumMethodImplementation(
                        $node,
                        $classDef,
                        $interfaceName,
                        $interfaceMethodDef,
                    );
                    continue;
                }
                if ($classDef->isAbstract()) {
                    continue;
                }
                // Enums cannot be abstract. Defer missing methods so Trait and
                // interface requirements can be reported together with Zend's
                // "Enum ... must implement N abstract methods" diagnostic.
                if ($classDef->enum) {
                    continue;
                }
                $this->fatalError($node, "Class `{$classDef->getNamespacedName(false)}` must implement method `{$interfaceName}::{$interfaceMethodDef->name}()`");
            }
            $this->validateMethodOverrideSignature(
                $node,
                $interfaceMethodDef->name,
                $childMethodDef,
                $interfaceMethodDef,
                $interfaceName
            );
        }

        foreach ($interfaceDef->properties as $property) {
            $this->checkInterfacePropertyImplementation($node, $classDef, $interfaceName, $property);
        }

        foreach ($interfaceDef->extendsList ?: ($interfaceDef->extends ? [$interfaceDef->extends] : []) as $parentInterface) {
            $this->checkInterfaceImplementation($node, $classDef, $parentInterface);
        }
    }

    private function checkInterfacePropertyImplementation(
        NodeAbstract $node,
        ClassDef $classDef,
        string $interfaceName,
        InterfacePropertyDef $contract,
    ): void {
        $property = $this->findClassPropertyDef($classDef, $contract->name);
        if ($property === null) {
            if ($classDef->isAbstract()) {
                return;
            }
            $this->fatalError(
                $node,
                "Class `{$classDef->getNamespacedName(false)}` must implement property " .
                "`{$interfaceName}::\${$contract->name}`",
            );
        }
        if (!$property->isPublic()) {
            $this->fatalError(
                $node,
                "Property `{$classDef->getNamespacedName(false)}::\${$contract->name}` must be public " .
                "to satisfy `{$interfaceName}::\${$contract->name}`",
            );
        }

        $readable = $property->getter !== null || !$property->virtual;
        $writable = $property->setter !== null
            || (!$property->virtual
                && !$property->isReadonly()
                && !$property->isPrivateSet()
                && !$property->isProtectedSet());
        if (($contract->readable && !$readable) || ($contract->writable && !$writable)) {
            $this->fatalError(
                $node,
                "Property `{$classDef->getNamespacedName(false)}::\${$contract->name}` does not satisfy " .
                "the required hooks of `{$interfaceName}::\${$contract->name}`",
            );
        }

        $implementationTypes = $this->getPropertyAcceptedTypes($property);
        $contractTypes = $this->getPropertyAcceptedTypes($contract);
        $compatible = match (true) {
            $contract->readable && !$contract->writable => $this->isPropertyTypeSubset($implementationTypes, $contractTypes),
            $contract->writable && !$contract->readable => $this->isPropertyTypeSubset($contractTypes, $implementationTypes),
            default => $this->isPropertyTypeSubset($implementationTypes, $contractTypes)
                && $this->isPropertyTypeSubset($contractTypes, $implementationTypes),
        };
        if (!$compatible) {
            $this->fatalError(
                $node,
                "Property `{$classDef->getNamespacedName(false)}::\${$contract->name}` must be compatible " .
                "with `{$interfaceName}::\${$contract->name}`",
            );
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getPropertyAcceptedTypes(PropertyDef|InterfacePropertyDef $property): array
    {
        if ($property->typeCheck !== []) {
            return $property->typeCheck;
        }
        return match ($property->type) {
            Type::INT => [['kind' => 'isInt']],
            Type::FLOAT => [['kind' => 'isFloat']],
            Type::BOOL => [['kind' => 'isBool']],
            Type::STR => [['kind' => 'isString']],
            Type::ARRAY => [['kind' => 'isArray']],
            Type::RESOURCE => [['kind' => 'isResource']],
            Type::OBJECT => $property->class !== ''
                ? [['kind' => 'instanceof', 'class' => $property->class]]
                : [['kind' => 'isObject']],
            default => [['kind' => 'isMixed']],
        };
    }

    private function isPropertyTypeSubset(array $candidateTypes, array $acceptedTypes): bool
    {
        foreach ($candidateTypes as $candidateType) {
            if (!$this->isReturnTypeCoveredBy($candidateType, $acceptedTypes)) {
                return false;
            }
        }
        return true;
    }

    private function findClassPropertyDef(ClassDef $classDef, string $propertyName): ?PropertyDef
    {
        $current = $classDef;
        while (true) {
            if ($current->hasProperty($propertyName)) {
                return $current->getProperty($propertyName);
            }
            if (!$current->extends || !$this->hasClass($current->extends)) {
                return null;
            }
            $current = $this->getClass($current->extends);
        }
    }

    protected function findClassMethodDef(ClassDef $classDef, string $methodName, bool $includeAbstract = true): ?MethodDef
    {
        $current = $classDef;
        while (true) {
            if ($current->hasMethod($methodName)) {
                return $current->getMethod($methodName);
            }
            if ($includeAbstract && $current->hasAbstractMethod($methodName) && isset($current->abstractMethodDefs[strtolower($methodName)])) {
                return $current->getAbstractMethod($methodName);
            }
            if (!$current->extends || !$this->hasClass($current->extends)) {
                return null;
            }
            $current = $this->getClass($current->extends);
        }
    }

    private function checkAbstractMethodsAreImplemented(NodeAbstract $node): void
    {
        $classDef = $this->classDef;
        if ($classDef->isAbstract()) {
            return;
        }

        if ($classDef->enum) {
            $missing = $this->collectMissingEnumAbstractMethods($classDef);
            if ($missing !== []) {
                $count = count($missing);
                $noun = $count === 1 ? 'method' : 'methods';
                $this->fatalError(
                    $node,
                    "Enum {$classDef->getNamespacedName(false)} must implement {$count} abstract {$noun} (" .
                    implode(', ', $missing) . ')',
                );
            }
        } elseif ($classDef->abstractMethodDefs !== []) {
            foreach ($classDef->abstractMethodDefs as $methodDef) {
                if ($this->findClassMethodDef($classDef, $methodDef->name, false) === null) {
                    $this->fatalError(
                        $node,
                        "Class `{$classDef->getNamespacedName(false)}` must implement abstract method " .
                        "`{$classDef->getNamespacedName(false)}::{$methodDef->name}()`",
                    );
                }
            }
        }

        $current = $classDef;
        while ($current->extends && $this->hasClass($current->extends)) {
            $parent = $this->getClass($current->extends);
            foreach ($parent->abstractMethodDefs as $methodName => $abstractMethodDef) {
                if ($this->findClassMethodDef($classDef, $methodName, false) === null) {
                    $this->fatalError(
                        $node,
                        "Class `{$classDef->getNamespacedName(false)}` must implement abstract method `{$parent->getNamespacedName(false)}::{$abstractMethodDef->name}()`"
                    );
                }
            }
            $current = $parent;
        }
    }

    /** @return list<string> */
    private function collectMissingEnumAbstractMethods(ClassDef $enum): array
    {
        /** @var array<string, string> $requirements */
        $requirements = [];
        $enumName = $enum->getNamespacedName(false);
        foreach ($enum->abstractMethodDefs as $methodDef) {
            $name = strtolower($methodDef->name);
            if (!$this->enumProvidesBuiltinMethod($enum, $methodDef->name)
                && $this->findClassMethodDef($enum, $methodDef->name, false) === null
            ) {
                $requirements[$name] = "{$enumName}::{$methodDef->name}";
            }
        }

        foreach ($this->getClassImplementedInterfaces($enum) as $interfaceName) {
            if ($this->isInternalInterface($interfaceName)) {
                $interface = Reflection::getClass($interfaceName);
                if ($interface === null) {
                    continue;
                }
                foreach ($interface->getMethods() as $method) {
                    $name = strtolower($method->getName());
                    if (!isset($requirements[$name])
                        && !$this->enumProvidesBuiltinMethod($enum, $method->getName())
                        && $this->findClassMethodDef($enum, $method->getName(), false) === null
                    ) {
                        $requirements[$name] = $method->getDeclaringClass()->getName() . '::' . $method->getName();
                    }
                }
                continue;
            }
            if (!$this->hasInterface($interfaceName)) {
                continue;
            }
            foreach ($this->getInterface($interfaceName)->methods as $methodDef) {
                $name = strtolower($methodDef->name);
                if (!isset($requirements[$name])
                    && !$this->enumProvidesBuiltinMethod($enum, $methodDef->name)
                    && $this->findClassMethodDef($enum, $methodDef->name, false) === null
                ) {
                    $requirements[$name] = "{$interfaceName}::{$methodDef->name}";
                }
            }
        }

        return array_values($requirements);
    }

    private function enumProvidesBuiltinMethod(ClassDef $enum, string $methodName): bool
    {
        if (!$enum->enum) {
            return false;
        }
        $methodName = strtolower($methodName);
        return $methodName === 'cases'
            || ($enum->enumBackingType !== null
                && ($methodName === 'from' || $methodName === 'tryfrom'));
    }

    private function validateBuiltinEnumMethodImplementation(
        NodeAbstract $node,
        ClassDef $enum,
        string $interfaceName,
        MethodDef $contract,
    ): void {
        $function = $contract->functionDef;
        if ($function === null) {
            return;
        }

        $methodName = strtolower($contract->name);
        $parameterTypes = $methodName === 'cases'
            ? []
            : [[['kind' => 'isInt'], ['kind' => 'isString']]];
        $required = $methodName === 'cases' ? 0 : 1;
        $incompatible = !($contract->flags & Modifiers::STATIC)
            || $function->returnsByRef
            || $function->hasVariadicArg()
            || $function->argCountRequired < $required
            || count($function->argInfoList) > count($parameterTypes);

        foreach ($function->argInfoList as $index => $argument) {
            if (!isset($parameterTypes[$index])) {
                $incompatible = true;
                break;
            }
            $accepted = $this->getParameterAcceptedTypes($argument);
            if ($accepted === null
                || !$this->isAcceptedTypeSubset($accepted, $parameterTypes[$index])
                || $argument->byRef
            ) {
                $incompatible = true;
                break;
            }
        }

        if (!$function->returnTypeUndeclared) {
            $builtinReturns = $methodName === 'cases'
                ? [['kind' => 'isArray']]
                : [['kind' => 'isStatic', 'class' => $enum->getNamespacedName(false)]];
            if ($methodName === 'tryfrom') {
                $builtinReturns[] = ['kind' => 'isNull'];
            }
            $contractReturns = $this->getReturnAcceptedTypes($function, $interfaceName);
            foreach ($builtinReturns as $builtinReturn) {
                if (!$this->isReturnTypeCoveredBy($builtinReturn, $contractReturns)) {
                    $incompatible = true;
                    break;
                }
            }
        }

        if ($incompatible) {
            $this->fatalMethodOverrideIncompatible(
                $node,
                $enum->getNamespacedName(false),
                $contract->name,
                $interfaceName,
            );
        }
    }

    private function getVisibilityRank(int $flags): int
    {
        if ($flags & Modifiers::PUBLIC) {
            return 3;
        }
        if ($flags & Modifiers::PROTECTED) {
            return 2;
        }
        if ($flags & Modifiers::PRIVATE) {
            return 1;
        }
        return 3;
    }

    private function checkPropertyOverride(Node\Stmt\Class_|Node\Stmt\Trait_|Node\Stmt\Enum_ $classStmt): void
    {
        $classDef = $this->classDef;
        $className = $this->getFullClassName();
        $matchedOverrides = [];
        $chainNode = $classDef;
        while ($chainNode->extends && !$chainNode->inheritedFromInternalClass) {
            $parentClass = $chainNode->extends;
            $chainNode = $this->getClass($parentClass);
            if (!$chainNode) {
                break;
            }
            foreach ($this->classDef->properties as $name => $childProp) {
                if ($chainNode->hasProperty($name)) {
                    $parentProp = $chainNode->getProperty($name);
                    // TypePHP deliberately forbids the two independent slots
                    // PHP would create when a child hides a parent private
                    // property. This applies equally to Zend-backed and Native
                    // classes, even though Native storage could represent it.
                    if ($parentProp->flags & Modifiers::PRIVATE) {
                        $this->fatalError($classStmt,
                            "Declaration of `{$className}::\${$name}` conflicts with private property " .
                            "`{$parentClass}::\${$name}`; property shadowing across inheritance is not allowed");
                    }
                    $matchedOverrides[$name] = true;
                    // A static property and an instance property are different
                    // kinds of storage; Zend forbids redeclaring one as the
                    // other in either direction.
                    if (($childProp->flags & Modifiers::STATIC) !== ($parentProp->flags & Modifiers::STATIC)) {
                        $this->fatalError($classStmt, ($parentProp->flags & Modifiers::STATIC)
                            ? "Cannot redeclare static `{$parentClass}::\${$name}` as non static `{$className}::\${$name}`"
                            : "Cannot redeclare non static `{$parentClass}::\${$name}` as static `{$className}::\${$name}`");
                    }
                    // PHP inherits get and set independently. A child may
                    // override only one hook, or redeclare the property
                    // without hooks while retaining both parent hooks.
                    $childProp->getter ??= $parentProp->getter;
                    $childProp->setter ??= $parentProp->setter;
                    // PHP 8.4 treats private(set) properties as implicitly
                    // final because a child cannot widen their write scope.
                    if ($parentProp->flags & (Modifiers::FINAL | Modifiers::PRIVATE_SET)) {
                        $this->fatalError(
                            $classStmt,
                            "Cannot override final property {$parentClass}::\${$name}"
                        );
                    }
                    if ($childProp->type !== $parentProp->type
                        || $childProp->class !== $parentProp->class
                        || ($childProp->nullable !== $parentProp->nullable && $this->isNativeObjectClass($parentProp->class))
                        || $childProp->nativeStorageType !== $parentProp->nativeStorageType
                        || $childProp->stdContainer !== $parentProp->stdContainer
                        || $childProp->typedArray !== $parentProp->typedArray
                        || $childProp->callbackSignature !== $parentProp->callbackSignature
                    ) {
                        $this->fatalError($classStmt,
                            "Declaration of `{$className}::\${$name}` must be compatible " .
                            "with `{$parentClass}::\${$name}`");
                    }
                    if ($this->getVisibilityRank($childProp->flags) < $this->getVisibilityRank($parentProp->flags)) {
                        $this->fatalError($classStmt,
                            "Declaration of `{$className}::\${$name}` must be compatible " .
                            "with `{$parentClass}::\${$name}`");
                    }
                    if ($this->getPropertySetVisibilityRank($childProp) < $this->getPropertySetVisibilityRank($parentProp)) {
                        $this->fatalError($classStmt,
                            "Declaration of `{$className}::\${$name}` must not restrict set visibility " .
                            "of `{$parentClass}::\${$name}`");
                    }
                    if (($childProp->flags & Modifiers::READONLY) !== ($parentProp->flags & Modifiers::READONLY)) {
                        $this->fatalError($classStmt,
                            "Declaration of `{$className}::\${$name}` must be compatible " .
                            "with `{$parentClass}::\${$name}`");
                    }
                }
            }
        }

        if ($classStmt instanceof Node\Stmt\Trait_) {
            // A trait property is validated after it is composed into the
            // consuming class, where the actual parent chain is known.
            return;
        }
        foreach ($classDef->properties as $name => $property) {
            if (!$property->overrideRequired || isset($matchedOverrides[$name])) {
                continue;
            }
            $this->fatalCompileTimeAttribute(
                $property->node ?? $classStmt,
                'Override',
                "{$className}::\${$name} has #[\\Override] attribute, "
                    . 'but no matching parent class property exists',
            );
        }
    }

    private function getPropertySetVisibilityRank(PropertyDef $property): int
    {
        if ($property->isPrivateSet()) {
            return 1;
        }
        if ($property->isProtectedSet()) {
            return 2;
        }
        return $this->getVisibilityRank($property->flags);
    }

    /**
     * Parse a class constant declaration and additionally record the
     * accepted-types DNF of its declared type. The base implementation
     * collapses composite declared types (unions, nullables, intersections)
     * to a single variant type, which is too coarse for the covariant
     * constant-override checks; the DNF preserves the full declaration.
     */
    protected function parseClassConstDef(Node\Stmt\ClassConst $v): void
    {
        parent::parseClassConstDef($v);
        if ($v->type === null) {
            return;
        }
        $typeInfo = $this->buildTypeCheckFromNode($v->type, true);
        foreach ($v->consts as $const) {
            $constName = $this->parseIdentifier($const->name);
            if ($this->classDef !== null && $this->classDef->hasConstant($constName)) {
                $constDef = $this->classDef->getConstant($constName);
                $constDef->typeCheck = $typeInfo['check'];
                $constDef->typeStr = $typeInfo['typeStr'];
            }
        }
    }

    /**
     * Parse an interface declaration and additionally record the
     * accepted-types DNF of each typed constant, mirroring the
     * parseClassConstDef() override above. The base implementation collapses
     * composite declared types to a single variant type.
     */
    protected function parseInterface(Node\Stmt\Interface_ $v): void
    {
        parent::parseInterface($v);
        $name = $this->parseIdentifier($v->name);
        $interfaceName = $this->namespace === '' ? $name : $this->namespace . '\\' . $name;
        if (!$this->hasInterface($interfaceName)) {
            return;
        }
        $interfaceDef = $this->getInterface($interfaceName);
        foreach ($v->stmts as $stmt) {
            if (!$stmt instanceof Node\Stmt\ClassConst || $stmt->type === null) {
                continue;
            }
            $typeInfo = $this->buildTypeCheckFromNode($stmt->type, true);
            foreach ($stmt->consts as $const) {
                $constName = $this->parseIdentifier($const->name);
                if (isset($interfaceDef->constants[$constName])) {
                    $interfaceDef->constants[$constName]->typeCheck = $typeInfo['check'];
                    $interfaceDef->constants[$constName]->typeStr = $typeInfo['typeStr'];
                }
            }
        }
    }

    /**
     * Accepted-types DNF for a constant's DECLARED type, or null when the
     * constant is untyped (no type contract to enforce on overrides).
     */
    private function getConstantAcceptedTypes(ConstantDef $const): ?array
    {
        if ($const->declaredType === null) {
            return null;
        }
        if ($const->typeCheck !== []) {
            return $const->typeCheck;
        }
        return match ($const->declaredType) {
            Type::INT => [['kind' => 'isInt']],
            Type::FLOAT => [['kind' => 'isFloat']],
            Type::BOOL => [['kind' => 'isBool']],
            Type::STR => [['kind' => 'isString']],
            Type::ARRAY => [['kind' => 'isArray']],
            Type::RESOURCE => [['kind' => 'isResource']],
            Type::OBJECT => $const->class !== ''
                ? [['kind' => 'instanceof', 'class' => $const->class]]
                : [['kind' => 'isObject']],
            default => [['kind' => 'isMixed']],
        };
    }

    /**
     * PHP 8.3 typed class constants are covariant: an override may narrow the
     * declared type but never widen it or move to an unrelated type.
     */
    private function isConstantTypeOverrideCompatible(ConstantDef $childConst, array $parentAccepted): bool
    {
        if ($childConst->declaredType === null) {
            return false;
        }
        foreach ($this->getConstantAcceptedTypes($childConst) as $childType) {
            if (!$this->isReturnTypeCoveredBy($childType, $parentAccepted)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The constants visible on a class-like, keyed by name, each entry
     * carrying its ConstantDef and the ORIGINAL declaring class or interface.
     * Mirrors Zend's constants-table build order (parent class first, own
     * declarations, then interfaces). Conflicts between ancestors are resolved
     * silently here — first entry wins — because they are reported by the
     * declaring type's own validation pass when it is compiled.
     *
     * @return array<string, array{const: ConstantDef, origin: string}>
     */
    private function getEffectiveConstantTable(ClassDef|InterfaceDef $def, NodeAbstract $errorNode): array
    {
        $ownName = $def->getNamespacedName(false);
        $key = strtolower($ownName);
        if (isset($this->effectiveConstantTables[$key])) {
            return $this->effectiveConstantTables[$key];
        }
        if (isset($this->effectiveConstantTableVisiting[$key])) {
            $kind = $def instanceof InterfaceDef ? 'Interface' : 'Class';
            $this->fatalError($errorNode, "{$kind} inheritance cycle detected at `{$ownName}`");
        }

        $this->effectiveConstantTableVisiting[$key] = true;
        try {
            $table = [];
            if ($def instanceof ClassDef) {
                if ($def->extends !== '' && !$def->inheritedFromInternalClass && $this->hasClass($def->extends)) {
                    foreach ($this->getEffectiveConstantTable($this->getClass($def->extends), $errorNode) as $name => $entry) {
                        // Private constants are not inherited.
                        if (!($entry['const']->flags & Modifiers::PRIVATE)) {
                            $table[$name] = $entry;
                        }
                    }
                }
                foreach ($def->constants as $name => $const) {
                    $table[$name] = ['const' => $const, 'origin' => $ownName];
                }
                $parents = $def->implements;
            } else {
                foreach ($def->constants as $name => $const) {
                    $table[$name] = ['const' => $const, 'origin' => $ownName];
                }
                $parents = $def->extendsList ?: ($def->extends ? [$def->extends] : []);
            }
            foreach ($parents as $interfaceName) {
                if (!$this->hasInterface($interfaceName)) {
                    continue;
                }
                foreach ($this->getEffectiveConstantTable($this->getInterface($interfaceName), $errorNode) as $name => $entry) {
                    $table[$name] ??= $entry;
                }
            }
            return $this->effectiveConstantTables[$key] = $table;
        } finally {
            unset($this->effectiveConstantTableVisiting[$key]);
        }
    }

    /**
     * Validate the class's constants against every constant contract arriving
     * through an interface — implemented directly, inherited through a parent
     * interface, or carried by an ancestor class (Zend keeps the original
     * declaring interface in the inherited constants table, so a final or
     * typed interface constant binds every transitive subclass):
     *
     *  - a final interface constant cannot be overridden;
     *  - the same constant name arriving from two different declarations is
     *    ambiguous unless the class declares it itself;
     *  - an override of an interface constant must stay public;
     *  - typed constants are covariant (see checkConstantOverride()).
     */
    private function checkInheritedConstantContracts(Node\Stmt\Class_|Node\Stmt\Enum_ $classStmt): void
    {
        $classDef = $this->classDef;
        $className = $classDef->getNamespacedName(false);

        // Constants visible before this class's interfaces are merged: the
        // parent chain's effective table, then the class's own declarations.
        $table = [];
        if ($classDef->extends !== '' && !$classDef->inheritedFromInternalClass && $this->hasClass($classDef->extends)) {
            foreach ($this->getEffectiveConstantTable($this->getClass($classDef->extends), $classStmt) as $name => $entry) {
                if (!($entry['const']->flags & Modifiers::PRIVATE)) {
                    $table[$name] = $entry;
                }
            }
        }
        foreach ($classDef->constants as $name => $const) {
            if (isset($table[$name]) && $this->hasInterface($table[$name]['origin'])) {
                // The nearest inherited declaration originates in an interface
                // reached through an ancestor class; class-chain declarations
                // are validated by checkConstantOverride() instead.
                $this->validateConstantAgainstInheritedEntry(
                    $classStmt,
                    'Class',
                    $className,
                    $name,
                    ['const' => $const, 'origin' => $className],
                    $table[$name],
                );
            }
            $table[$name] = ['const' => $const, 'origin' => $className];
        }

        foreach ($classDef->implements as $interfaceName) {
            if (!$this->hasInterface($interfaceName)) {
                continue;
            }
            foreach ($this->getEffectiveConstantTable($this->getInterface($interfaceName), $classStmt) as $name => $entry) {
                if (!isset($table[$name])) {
                    $table[$name] = $entry;
                    continue;
                }
                $this->validateConstantAgainstInheritedEntry(
                    $classStmt,
                    'Class',
                    $className,
                    $name,
                    $table[$name],
                    $entry,
                );
            }
        }
    }

    /**
     * Validate an interface's own constants against the ones inherited from
     * its parent interfaces, and inherited same-name constants against each
     * other (Zend: ambiguous unless declared by the interface itself).
     */
    private function validateInterfaceConstants(Node\Stmt\Interface_ $interfaceStmt): void
    {
        $name = $this->parseIdentifier($interfaceStmt->name);
        $interfaceName = $this->namespace === '' ? $name : $this->namespace . '\\' . $name;
        if (!$this->hasInterface($interfaceName)) {
            return;
        }
        $interfaceDef = $this->getInterface($interfaceName);

        $table = [];
        foreach ($interfaceDef->constants as $constName => $const) {
            $table[$constName] = ['const' => $const, 'origin' => $interfaceName];
        }
        foreach ($interfaceDef->extendsList ?: ($interfaceDef->extends ? [$interfaceDef->extends] : []) as $parentName) {
            if (!$this->hasInterface($parentName)) {
                continue;
            }
            foreach ($this->getEffectiveConstantTable($this->getInterface($parentName), $interfaceStmt) as $constName => $entry) {
                if (!isset($table[$constName])) {
                    $table[$constName] = $entry;
                    continue;
                }
                $this->validateConstantAgainstInheritedEntry(
                    $interfaceStmt,
                    'Interface',
                    $interfaceName,
                    $constName,
                    $table[$constName],
                    $entry,
                );
            }
        }
    }

    /**
     * Zend's do_inherit_constant_check: $existing is the constant already in
     * the type's table (its own declaration, or one inherited earlier), and
     * $incoming the same-name constant arriving from another declaration.
     *
     * @param array{const: ConstantDef, origin: string} $existing
     * @param array{const: ConstantDef, origin: string} $incoming
     */
    private function validateConstantAgainstInheritedEntry(
        NodeAbstract $node,
        string $kind,
        string $typeName,
        string $constName,
        array $existing,
        array $incoming,
    ): void {
        if ($existing['origin'] === $incoming['origin']) {
            // The same original declaration reached through two paths
            // (diamond inheritance) never conflicts.
            return;
        }
        if ($incoming['const']->flags & Modifiers::FINAL) {
            $this->fatalError($node,
                "`{$existing['origin']}::{$constName}` cannot override final constant " .
                "`{$incoming['origin']}::{$constName}`");
        }
        if ($existing['origin'] !== $typeName) {
            $this->fatalError($node,
                "{$kind} `{$typeName}` inherits both `{$existing['origin']}::{$constName}` and " .
                "`{$incoming['origin']}::{$constName}`, which is ambiguous");
        }

        // The type's own declaration overrides the inherited constant.
        $childConst = $existing['const'];
        if ($this->getVisibilityRank($childConst->flags) < $this->getVisibilityRank($incoming['const']->flags)) {
            $this->fatalError($node,
                "Access level to `{$typeName}::{$constName}` must be public " .
                "(as in interface `{$incoming['origin']}`)");
        }
        $parentAccepted = $this->getConstantAcceptedTypes($incoming['const']);
        if ($parentAccepted !== null && !$this->isConstantTypeOverrideCompatible($childConst, $parentAccepted)) {
            $this->fatalError($node,
                "Declaration of `{$typeName}::{$constName}` must be compatible " .
                "with `{$incoming['origin']}::{$constName}`");
        }
    }

    /**
     * Memoized effective method tables of interfaces (method name => def and
     * its original declaring interface).
     *
     * @var array<string, array<string, array{def: MethodDef, origin: string}>>
     */
    private array $effectiveInterfaceMethodTables = [];

    /** @var array<string, true> Interface method tables being constructed. */
    private array $effectiveInterfaceMethodTableVisiting = [];

    /** @return array<string, array{def: MethodDef, origin: string}> */
    private function getEffectiveInterfaceMethodTable(InterfaceDef $def, NodeAbstract $errorNode): array
    {
        $ownName = $def->getNamespacedName(false);
        $key = strtolower($ownName);
        if (isset($this->effectiveInterfaceMethodTables[$key])) {
            return $this->effectiveInterfaceMethodTables[$key];
        }
        if (isset($this->effectiveInterfaceMethodTableVisiting[$key])) {
            // A cyclic extends graph would recurse forever; fail promptly with
            // the same diagnostic getEffectiveConstantTable() uses, so the
            // helper stays safe regardless of which validation runs first.
            $this->fatalError($errorNode, "Interface inheritance cycle detected at `{$ownName}`");
        }

        $this->effectiveInterfaceMethodTableVisiting[$key] = true;
        try {
            $table = [];
            foreach ($def->methods as $name => $methodDef) {
                $table[$name] = ['def' => $methodDef, 'origin' => $ownName];
            }
            foreach ($def->extendsList ?: ($def->extends ? [$def->extends] : []) as $parentName) {
                if (!$this->hasInterface($parentName)) {
                    continue;
                }
                foreach ($this->getEffectiveInterfaceMethodTable($this->getInterface($parentName), $errorNode) as $name => $entry) {
                    $table[$name] ??= $entry;
                }
            }
            return $this->effectiveInterfaceMethodTables[$key] = $table;
        } finally {
            unset($this->effectiveInterfaceMethodTableVisiting[$key]);
        }
    }

    /**
     * Zend's interface merge validates the FIRST-seen declaration of a method
     * as an override of every LATER same-name declaration ("Declaration of
     * I1::f() must be compatible with I2::f()"): the interface's own method,
     * or the one inherited from the earliest-listed parent, is the child.
     */
    private function validateInterfaceMethodCompatibility(Node\Stmt\Interface_ $interfaceStmt): void
    {
        $name = $this->parseIdentifier($interfaceStmt->name);
        $interfaceName = $this->namespace === '' ? $name : $this->namespace . '\\' . $name;
        if (!$this->hasInterface($interfaceName)) {
            return;
        }
        $interfaceDef = $this->getInterface($interfaceName);

        // An interface can only extend other interfaces; naming a class here
        // is a Zend fatal, not a lookup failure.
        foreach ($interfaceDef->extendsList ?: ($interfaceDef->extends ? [$interfaceDef->extends] : []) as $parentName) {
            if (!$this->hasInterface($parentName) && !$this->isInternalInterface($parentName) && $this->hasClass($parentName)) {
                $this->fatalError($interfaceStmt,
                    "`{$interfaceName}` cannot implement `{$parentName}` - it is not an interface");
            }
        }

        $table = [];
        foreach ($interfaceDef->methods as $methodName => $methodDef) {
            $table[$methodName] = ['def' => $methodDef, 'origin' => $interfaceName];
        }
        foreach ($interfaceDef->extendsList ?: ($interfaceDef->extends ? [$interfaceDef->extends] : []) as $parentName) {
            if (!$this->hasInterface($parentName)) {
                continue;
            }
            foreach ($this->getEffectiveInterfaceMethodTable($this->getInterface($parentName), $interfaceStmt) as $methodName => $entry) {
                if (!isset($table[$methodName])) {
                    $table[$methodName] = $entry;
                    continue;
                }
                $existing = $table[$methodName];
                if ($existing['origin'] === $entry['origin']) {
                    continue; // diamond: same original declaration
                }
                $this->validateMethodOverrideSignature(
                    $interfaceStmt,
                    $existing['def']->name,
                    $existing['def'],
                    $entry['def'],
                    $entry['origin'],
                    $existing['origin'],
                );
            }
        }
    }

    /**
     * When a class(-like) implements several interfaces declaring the same
     * method and neither the class nor a userland ancestor defines it, Zend
     * still validates the interface declarations against each other
     * (first-seen as the child). A defined method silences this pairwise
     * check — it is instead validated against every interface individually.
     */
    private function checkInterfaceMethodCollisions(Node\Stmt\Class_|Node\Stmt\Enum_ $classStmt): void
    {
        $classDef = $this->classDef;
        $definedInChain = function (string $methodName) use ($classDef): bool {
            $current = $classDef;
            while (true) {
                if ($current->hasMethod($methodName) || $current->hasAbstractMethod($methodName)) {
                    return true;
                }
                if ($current->extends === '' || $current->inheritedFromInternalClass || !$this->hasClass($current->extends)) {
                    return false;
                }
                $current = $this->getClass($current->extends);
            }
        };

        $table = [];
        foreach ($this->getClassImplementedInterfaces($classDef) as $interfaceName) {
            if (!$this->hasInterface($interfaceName)) {
                continue;
            }
            foreach ($this->getEffectiveInterfaceMethodTable($this->getInterface($interfaceName), $classStmt) as $methodName => $entry) {
                if (!isset($table[$methodName])) {
                    $table[$methodName] = $entry;
                    continue;
                }
                $existing = $table[$methodName];
                if ($existing['origin'] === $entry['origin'] || $definedInChain($methodName)) {
                    continue;
                }
                $this->validateMethodOverrideSignature(
                    $classStmt,
                    $existing['def']->name,
                    $existing['def'],
                    $entry['def'],
                    $entry['origin'],
                    $existing['origin'],
                );
            }
        }
    }

    private function checkConstantOverride(Node\Stmt\Class_|Node\Stmt\Trait_|Node\Stmt\Enum_ $classStmt): void
    {
        $classDef = $this->classDef;
        $className = $this->getFullClassName();
        $chainNode = $classDef;
        while ($chainNode->extends && !$chainNode->inheritedFromInternalClass) {
            $parentClass = $chainNode->extends;
            $chainNode = $this->getClass($parentClass);
            if (!$chainNode) {
                break;
            }
            foreach ($this->classDef->constants as $name => $childConst) {
                if ($chainNode->hasConstant($name)) {
                    $parentConst = $chainNode->getConstant($name);
                    if ($parentConst->flags & Modifiers::PRIVATE) {
                        continue;
                    }
                    if ($parentConst->flags & Modifiers::FINAL) {
                        $this->fatalError($classStmt,
                            "Cannot override final constant `{$parentClass}::{$name}`");
                    }
                    // PHP only enforces type compatibility when the parent constant
                    // carries an explicit declared type. Overriding an untyped constant
                    // with a value of any type is permitted, so the type check is skipped
                    // in that case. Typed constants are covariant (PHP 8.3): the child
                    // may narrow the declared type (e.g. int|string -> int) but never
                    // widen it or move to an unrelated type. Visibility is always
                    // enforced below.
                    $parentAccepted = $this->getConstantAcceptedTypes($parentConst);
                    if ($parentAccepted !== null
                        && !$this->isConstantTypeOverrideCompatible($childConst, $parentAccepted)) {
                        $this->fatalError($classStmt,
                            "Declaration of `{$className}::{$name}` must be compatible " .
                            "with `{$parentClass}::{$name}`");
                    }
                    if ($this->getVisibilityRank($childConst->flags) < $this->getVisibilityRank($parentConst->flags)) {
                        $this->fatalError($classStmt,
                            "Declaration of `{$className}::{$name}` must be compatible " .
                            "with `{$parentClass}::{$name}`");
                    }
                }
            }
        }
    }

    protected function parseClassMethod(Node\Stmt\ClassMethod $v, array &$methodCodes): void
    {
        $name = $this->getMethodName($v);
        $this->method = $name;
        $flags = $this->parseModifiers($v->flags);

        if (!($flags & Modifiers::ABSTRACT)) {
            $this->methodDef = $this->classDef->getMethod($name);
            // Keep the AST node so trait-composed methods can report accurate
            // line numbers when validated for override compatibility later.
            $this->methodDef->node = $v;
            if ($this->classDef->trait === null
                && $this->methodDef->functionDef?->overrideRequired
                && !$this->hasMatchingOverrideDeclaration($this->classDef, $name)) {
                $this->fatalMissingOverride($v, $this->classDef->getNamespacedName(false), $name);
            }
            // The preprocess phase has no parent-class info, so the check can
            // only run in the implementation phase.
            $this->checkParentMethodCanBeOverridden($v, $name);
            $methodCodes[$name] = $this->parseFunction($v);
        } elseif ($this->classDef->trait === null
            && !is_string($v->getAttribute(self::TRAIT_ORIGIN_ATTRIBUTE))
            && $this->classDef->hasAbstractMethod($name)
            && isset($this->classDef->abstractMethodDefs[strtolower($name)])
        ) {
            // An abstract method the class itself declares participates in
            // the parent checks: it cannot turn a concrete inherited method
            // abstract, and it must stay compatible with an inherited
            // abstract contract. Abstract requirements arriving from traits
            // are exempt — Zend lets an inherited concrete method satisfy
            // them.
            $this->methodDef = $this->classDef->getAbstractMethod($name);
            $this->methodDef->node = $v;
            $this->checkParentMethodCanBeOverridden($v, $name, childIsAbstract: true);
        }

        $this->resetMethod();
    }

    protected function parseTraitUse(Node\Stmt\TraitUse $v, array &$methodCodes): void
    {
        $classDef = $this->classDef;
        foreach ($v->traits as $trait) {
            $traitName = $this->parseIdentifier($trait);
            $traitFullName = $this->getNamespacedClassName($traitName);
            if (!$this->hasClass($traitFullName)) {
                $this->fatalError($v, $traitFullName . ' not found');
            }
            $traitDef = $this->getClass($traitFullName);
            foreach ($traitDef->constants as $const) {
                if ($classDef->hasConstant($const->name)) {
                    if (!$this->isCompatibleTraitConstant(
                        $classDef->getConstant($const->name),
                        $const,
                        $traitFullName,
                    )) {
                        $this->fatalError($v, "Trait `{$traitFullName}` constant `{$const->name}` conflicts with class `{$classDef->getNamespacedName(false)}`");
                    }
                    continue;
                }
                $classDef->constants[$const->name] = $const;
            }
            foreach ($traitDef->properties as $prop) {
                if ($classDef->enum) {
                    $this->fatalError(
                        $v,
                        "Enum {$classDef->getNamespacedName(false)} cannot include properties",
                    );
                }
                if ($classDef->hasProperty($prop->name)) {
                    if (!$this->isCompatibleTraitProperty(
                        $classDef->getProperty($prop->name),
                        $prop,
                        $traitFullName,
                    )) {
                        $this->fatalError($v, "Trait `{$traitFullName}` property `{$prop->name}` conflicts with class `{$classDef->getNamespacedName(false)}`");
                    }
                    continue;
                }
                $classDef->properties[$prop->name] = $prop;
            }
        }
    }

    /**
     * Zend seals readonly-ness across a class hierarchy in both directions: a
     * readonly class cannot extend a non-readonly one and vice versa. The
     * parent's readonly-ness comes from the symbol table for compiled classes
     * and from host reflection for internal ones.
     */
    private function assertReadonlyInheritanceContract(NodeAbstract $errorNode, string $parentClass, bool $parentReadonly): void
    {
        $childReadonly = (bool) ($this->classDef->flags & Modifiers::READONLY);
        if ($childReadonly === $parentReadonly) {
            return;
        }
        $this->fatalError($errorNode, $parentReadonly
            ? "Non-readonly class `{$this->class}` cannot extend readonly class `{$parentClass}`"
            : "Readonly class `{$this->class}` cannot extend non-readonly class `{$parentClass}`");
    }

    private function installComposedTraitDataMembers(Node\Stmt\ClassLike $class): void
    {
        foreach ($class->stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\ClassConst) {
                foreach ($stmt->consts as $const) {
                    if (!$this->classDef->hasConstant($const->name->toString())) {
                        $this->parseClassConstDef($stmt);
                        $origin = $stmt->getAttribute(self::TRAIT_ORIGIN_ATTRIBUTE);
                        if (is_string($origin)) {
                            foreach ($stmt->consts as $installedConst) {
                                $this->classDef->getConstant($installedConst->name->toString())->traitOrigin = $origin;
                            }
                        }
                        break;
                    }
                }
            } elseif ($stmt instanceof Node\Stmt\Property) {
                if ($this->classDef->enum) {
                    $this->fatalError(
                        $stmt,
                        "Enum {$this->classDef->getNamespacedName(false)} cannot include properties",
                    );
                }
                foreach ($stmt->props as $prop) {
                    if (!$this->classDef->hasProperty($prop->name->toString())) {
                        $origin = $stmt->getAttribute(self::TRAIT_ORIGIN_ATTRIBUTE);
                        if (is_string($origin)) {
                            $this->withTraitNameContext($origin, function () use ($stmt): void {
                                $this->parseClassPropertyDef($stmt);
                            });
                        } else {
                            $this->parseClassPropertyDef($stmt);
                        }
                        break;
                    }
                }
            }
        }
    }

    private function installComposedTraitMethod(Node\Stmt\ClassMethod $methodStmt): void
    {
        $name = $methodStmt->name->toString();
        $this->assertNativeMethodSupported($methodStmt, $name);
        $this->assertEnumMayIncludeMethod($methodStmt, $name);
        if ($this->classDef->hasMethod($name) || $this->classDef->hasAbstractMethod($name)) {
            return;
        }

        $flags = $this->parseModifiers($methodStmt->flags);
        $methodDef = new MethodDef($flags, $name);
        $methodDef->node = $methodStmt;
        $methodDef->traitOrigin = (string) $methodStmt->getAttribute(self::TRAIT_ORIGIN_ATTRIBUTE, '');

        $this->method = $name;
        $this->methodDef = $methodDef;
        if ($flags & Modifiers::ABSTRACT) {
            $methodDef->functionDef = $this->parseFunctionDecl($methodStmt);
            $methodDef->functionDef->method = true;
            $this->checkRequiredArgNum($name, $methodDef, $methodStmt);
            $this->classDef->addAbstractMethod($name, $flags, $methodDef);
        } else {
            $this->prepareFunction($methodStmt);
            $this->checkRequiredArgNum($name, $methodDef, $methodStmt);
            $this->classDef->addMethod($methodDef);
        }
        $this->resetMethod();
    }

    private function withTraitNameContext(string $traitName, callable $callback): mixed
    {
        if (!$this->hasClass($traitName)) {
            $this->error("Internal compiler error: trait `{$traitName}` is not available while composing AST");
        }
        $traitDef = $this->getClass($traitName);
        if ($traitDef->trait === null) {
            $this->error("Internal compiler error: `{$traitName}` is not a trait AST template");
        }

        $savedNamespace = $this->namespace;
        $savedUseNamespaces = $this->useNamespaces;
        $savedUseAliases = $this->useAliases;
        $savedUseFunctions = $this->useFunctions;
        $savedUseConstants = $this->useConstants;

        $this->namespace = $traitDef->namespace;
        $this->useNamespaces = $traitDef->traitUseNamespaces;
        $this->useAliases = $traitDef->traitUseAliases;
        $this->useFunctions = $traitDef->traitUseFunctions;
        $this->useConstants = $traitDef->traitUseConstants;
        try {
            return $callback();
        } finally {
            $this->namespace = $savedNamespace;
            $this->useNamespaces = $savedUseNamespaces;
            $this->useAliases = $savedUseAliases;
            $this->useFunctions = $savedUseFunctions;
            $this->useConstants = $savedUseConstants;
        }
    }

    private function isCompatibleTraitConstant(
        ConstantDef $existing,
        ConstantDef $incoming,
        string $incomingOrigin,
    ): bool {
        if ($existing->flags !== $incoming->flags
            || $existing->declaredType !== $incoming->declaredType
            || $existing->class !== $incoming->class
        ) {
            return false;
        }

        $existingOrigin = $existing->traitOrigin !== ''
            ? $existing->traitOrigin
            : $this->classDef->getNamespacedName(false);
        if ($existing->valueExpr instanceof Expr && $incoming->valueExpr instanceof Expr) {
            return $this->traitMemberExpressionsAreIdentical(
                $existing->valueExpr,
                $existingOrigin,
                $incoming->valueExpr,
                $incomingOrigin,
                $this->classDef,
                $existing->declaredType,
            );
        }

        return $existing->flags === $incoming->flags
            && $existing->declaredType === $incoming->declaredType
            && $existing->class === $incoming->class
            && $existing->value === $incoming->value;
    }

    private function isCompatibleTraitProperty(
        PropertyDef $existing,
        PropertyDef $incoming,
        string $incomingOrigin,
    ): bool {
        if ($existing->flags !== $incoming->flags
            || $existing->type !== $incoming->type
            || $existing->class !== $incoming->class
            || $existing->nullable !== $incoming->nullable
            || $existing->typedArray != $incoming->typedArray
            || $existing->callbackSignature !== $incoming->callbackSignature
            || $existing->stdContainer != $incoming->stdContainer
        ) {
            return false;
        }

        $originAttribute = $existing->node?->getAttribute(self::TRAIT_ORIGIN_ATTRIBUTE);
        $existingOrigin = is_string($originAttribute) && $originAttribute !== ''
            ? $originAttribute
            : $this->classDef->getNamespacedName(false);
        if ($existing->defaultExpr instanceof Expr || $incoming->defaultExpr instanceof Expr) {
            return $this->traitMemberExpressionsAreIdentical(
                $existing->defaultExpr instanceof Expr ? $existing->defaultExpr : null,
                $existingOrigin,
                $incoming->defaultExpr instanceof Expr ? $incoming->defaultExpr : null,
                $incomingOrigin,
                $this->classDef,
                $existing->type,
            );
        }

        return $existing->default === $incoming->default;
    }

    private function resolveLateBoundClass(ClassDef $usingClassDef, string $keyword): ?string
    {
        if ($keyword === 'self') {
            return $usingClassDef->getNamespacedName(false);
        }
        if ($keyword === 'parent') {
            return $usingClassDef->extends !== '' ? $usingClassDef->extends : null;
        }
        // `static` is late-static-bound and resolved to the concrete class only at
        // call time, so it must keep an empty class (matching a directly-declared
        // `: static` method). Resolving it to the consuming class here would break
        // interface/trait signature-compatibility checks, which compare the empty
        // `static` class on both sides.
        return null;
    }

    private function getRegisterClassFunctionArgDef(ClassDef|InterfaceDef $classDef): string
    {
        $depsCeList = $this->getRegisterClassFunctionCeList($classDef);
        if (empty($depsCeList)) {
            return '';
        }

        return 'zend_class_entry *' . implode(', zend_class_entry *', $depsCeList);
    }

    private function getImplementCe(ClassDef $classDef): array
    {
        $list = [];
        foreach ($classDef->implements as $interface) {
            $list[] = self::PREFIX . 'class_entry_' . $this->escapeCeName($interface);
        }

        return $list;
    }

    private function genFunctionWrapper(FunctionDef $functionDef): string
    {
        $name = $this->escapeZendFnName($functionDef->getNamespacedName());
        $cppCode = 'ZEND_FUNCTION(' . $name . ') {' . PHP_EOL;
        $fn = self::PREFIX . $this->getNativeName($functionDef->name, $functionDef->namespace);
        $cppCode .= $this->genWrapperFunctionArgs($fn, $functionDef, $functionDef->getNamespacedName());

        return $cppCode;
    }

    private function genStubWrappers(): string
    {
        $code = '';
        foreach ($this->symbols->classes() as $classDef) {
            if (!$this->isStubFile($classDef->sourceFile) || $classDef->nativeObject || $classDef->trait !== null) {
                continue;
            }
            foreach ($classDef->methods as $methodDef) {
                if (!$methodDef->functionDef->abstractMethod
                    && !$this->functionRequiresNativeAbi($methodDef->functionDef)) {
                    $code .= $this->genMethodWrapper($classDef, $methodDef);
                }
            }
        }
        foreach ($this->symbols->functions() as $functionDef) {
            if ($functionDef->stub && !$functionDef->method && !$functionDef->attributeFactory
                && !$this->functionRequiresNativeAbi($functionDef)) {
                $code .= $this->genFunctionWrapper($functionDef);
            }
        }
        return $code;
    }

    /** Return the generated C++ symbol for a hidden runtime-attribute factory. */
    public function getRuntimeAttributeFactoryNativeName(string $fullName): string
    {
        $fullName = ltrim($fullName, '\\');
        $separator = strrpos($fullName, '\\');
        if ($separator === false) {
            return self::PREFIX . $this->getNativeName($fullName);
        }
        return self::PREFIX . $this->getNativeName(
            substr($fullName, $separator + 1),
            substr($fullName, 0, $separator),
        );
    }
}
