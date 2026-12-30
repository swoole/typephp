<?php

namespace TypePhp\Build;

/** Project-level incremental planning kept separate from the language parser. */
trait IncrementalCompilationTrait
{
    private ?IncrementalBuildState $incrementalBuildState = null;
    private string $incrementalBuildStateFile = '';
    /** @var array<string, string> */
    private array $incrementalSourceHashes = [];
    /** @var array<string, string> Hashes used for dirty decisions (semantic when available). */
    private array $incrementalEffectiveHashes = [];
    /** @var array<string, list<string>> Dependencies found before body conversion. */
    private array $incrementalPreparedSymbolUses = [];
    /** @var array<string, list<string>> */
    private array $incrementalDependencies = [];
    /** @var array<string, true> */
    private array $incrementalDirtyFiles = [];
    /** @var array<string, array<string, mixed>> */
    private array $incrementalFileMetadata = [];
    /** @var array<string, bool> */
    private array $incrementalTranslationUnits = [];
    private string $incrementalGeneratorFingerprint = '';
    private bool $incrementalPlanInitialized = false;

    /**
     * Stubs provide declarations without emitting a body translation unit.
     * Include them in header generation and dependency invalidation as well.
     * @param list<string> $files
     * @return list<string>
     */
    private function getDeclarationInputFiles(array $files): array
    {
        $inputs = [];
        foreach ($files as $file) {
            $inputs[realpath($file) ?: $file] = true;
        }
        foreach ($this->preparedFileAsts as $file => $_ast) {
            if ($this->isStubFile($file)) {
                $inputs[$file] = true;
            }
        }
        return array_keys($inputs);
    }

    /**
     * Hash the tokens that can affect generated code. Comments and whitespace
     * are ignored only when they cannot affect line numbers, reflection, or a
     * compiler directive. Keep token boundaries explicit to avoid collisions
     * between differing token sequences with the same concatenation.
     */
    private function hashPhpSourceSemantically(string $contents): string
    {
        $tokens = token_get_all($contents);
        if ($this->isLineSensitivePhpSource($tokens)) {
            // Closure names, __LINE__, and debug output embed exact line
            // numbers; the raw hash is the only safe fallback.
            return hash('sha256', $contents);
        }

        $parts = [];
        foreach ($tokens as $token) {
            if (!is_array($token)) {
                $parts[] = $token;
                continue;
            }
            [$id, $text] = $token;
            if ($id === T_DOC_COMMENT) {
                // Reflection exposes docblock text through generated arginfo.
                $parts[] = $id . ':' . $text;
                continue;
            }
            if ($id === T_COMMENT) {
                // gen_stub interprets hash-prefixed comments as preprocessor
                // directives, including #if/#else/#endif and invalid directives.
                if (str_starts_with($text, '#') || preg_match('/@import-library\b/', $text) === 1) {
                    $parts[] = 'directive:' . $text;
                }
                continue;
            }
            if ($id === T_WHITESPACE) {
                continue;
            }
            $parts[] = $id . ':' . $text;
        }
        return hash('sha256', implode("\0", $parts));
    }

    /** @param list<int|string|array{int, string, int}> $tokens */
    private function isLineSensitivePhpSource(array $tokens): bool
    {
        if ($this->debug) {
            return true;
        }
        $count = count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if (!is_array($token)) {
                continue;
            }
            // The host tokenizer sees TypePHP's async as an identifier.
            // AsyncLowering synthesizes a closure with the original line.
            if ($token[0] === T_LINE || $token[0] === T_FN
                || ($token[0] === T_STRING && strcasecmp($token[1], 'async') === 0)) {
                return true;
            }
            if ($token[0] !== T_FUNCTION) {
                continue;
            }
            // Closure names embed their start line; named functions keep a
            // stable name, so only anonymous declarations are line-sensitive.
            for ($j = $i + 1; $j < $count; ++$j) {
                $next = $tokens[$j];
                if (is_array($next)
                    && ($next[0] === T_WHITESPACE
                        || $next[0] === T_COMMENT
                        || $next[0] === T_DOC_COMMENT)) {
                    continue;
                }
                if ($next === '&' || (is_array($next) && $next[1] === '&')) {
                    continue;
                }
                if ($next === '(') {
                    return true;
                }
                break;
            }
        }
        return false;
    }

    /** @param list<string> $files */
    protected function initializeIncrementalCompilation(array $files): void
    {
        $this->incrementalPlanInitialized = false;
        $this->incrementalFileMetadata = [];
        $this->incrementalTranslationUnits = [];
        $this->incrementalDirtyFiles = [];
        $this->incrementalPreparedSymbolUses = [];

        $phpFiles = [];
        foreach ($this->getDeclarationInputFiles($files) as $file) {
            if (!FileScanner::isPhpFile($file)) {
                continue;
            }
            $path = realpath($file);
            if ($path !== false) {
                $phpFiles[] = $path;
            }
        }
        sort($phpFiles, SORT_STRING);

        $this->incrementalSourceHashes = [];
        $this->incrementalEffectiveHashes = [];
        $state = $this->getIncrementalBuildState();
        $this->incrementalGeneratorFingerprint = $this->getIncrementalGeneratorFingerprint();
        // Semantic hashes must be recorded on the first build too, otherwise
        // the next build compares a semantic hash against a stored raw hash.
        // A generator-fingerprint mismatch already invalidates everything in
        // dirtyFiles(), so enabling them here cannot mask a stale plan.
        $useSemanticHashes = !$this->climate->arguments->defined('force');
        $stateMatchesGenerator = $state->matchesGeneratorFingerprint($this->incrementalGeneratorFingerprint);
        foreach ($phpFiles as $file) {
            $rawHash = hash_file('sha256', $file);
            if (!is_string($rawHash)) {
                throw new \RuntimeException('Cannot hash PHP source: ' . $file);
            }
            $this->incrementalSourceHashes[$file] = $rawHash;
            $effectiveHash = $rawHash;
            if ($useSemanticHashes) {
                $previous = $state->metadata($file);
                $previousRawHash = $previous['rawHash'] ?? null;
                $previousHash = $previous['hash'] ?? null;
                if ($stateMatchesGenerator
                    && $previousRawHash === $rawHash
                    && is_string($previousHash)) {
                    // Byte-identical under the same generator: reuse the last
                    // decision without tokenizing.
                    $effectiveHash = $previousHash;
                } else {
                    // A changed generator (for example Release to Debug) alters
                    // what line numbers mean, so the previous decision is not
                    // valid even for byte-identical sources.
                    $contents = file_get_contents($file);
                    if (!is_string($contents)) {
                        throw new \RuntimeException('Cannot hash PHP source: ' . $file);
                    }
                    $effectiveHash = $this->hashPhpSourceSemantically($contents);
                }
            }
            $this->incrementalEffectiveHashes[$file] = $effectiveHash;
        }
        $this->restoreConversionSymbolUsesForPlanning($phpFiles, $state);
        $this->restoreGlobalDependencyOwnersForPlanning($phpFiles, $state);
        $this->incrementalDependencies = $this->buildPhpFileDependencyGraph($phpFiles);
        $this->incrementalDirtyFiles = $state->dirtyFiles(
            $this->incrementalEffectiveHashes,
            $this->incrementalDependencies,
            $this->incrementalGeneratorFingerprint,
            function (string $source, ?array $metadata): bool {
                if (!is_array($metadata)
                    || !is_file($this->getDeclarationHeaderFile($source))
                    || !is_file($this->getArgInfoHeaderFile($source))) {
                    return false;
                }
                $emits = $metadata['emitsTranslationUnit'] ?? null;
                if (($metadata['splitTranslationUnits'] ?? []) !== $this->getSplitTranslationUnits($source)) {
                    return false;
                }
                foreach ($this->getSplitTranslationUnits($source) as $part) {
                    if (!is_file($part)) {
                        return false;
                    }
                }
                if (!is_bool($emits)) {
                    return false;
                }
                if ($emits && !is_file($this->getCppFile($source))) {
                    return false;
                }
                // Different targets can share generated paths in one build
                // directory. A target's saved state alone does not prove that
                // the files still contain that target's declarations and code.
                $hashes = $metadata['generatedHashes'] ?? null;
                return is_array($hashes)
                    && $hashes === $this->getIncrementalOutputHashes($source, $emits);
            },
            $this->climate->arguments->defined('force'),
        );
        // Re-resolve dirty bodies from the current declarations. Cached body
        // edges are needed for planning, but must not survive regeneration if
        // a changed dependency now resolves a call to a different declaration.
        foreach ($this->incrementalDirtyFiles as $file => $_) {
            $this->clearFileSymbolUses($file);
            foreach ($this->incrementalPreparedSymbolUses[$file] as $symbol) {
                $this->recordSymbolUse($file, $symbol);
            }
        }
        $this->incrementalPlanInitialized = true;
    }

    /** @param list<string> $files */
    private function restoreConversionSymbolUsesForPlanning(array $files, IncrementalBuildState $state): void
    {
        $reuse = !$this->climate->arguments->defined('force')
            && $state->matchesGeneratorFingerprint($this->incrementalGeneratorFingerprint);
        foreach ($files as $file) {
            $this->incrementalPreparedSymbolUses[$file] = $this->getFileSymbolUses($file);
            $metadata = $reuse ? $state->metadata($file) : null;
            if (($metadata['hash'] ?? null) !== $this->incrementalEffectiveHashes[$file]
                || !is_array($metadata['conversionSymbolsUsed'] ?? null)) {
                continue;
            }
            // Resolve symbol ownership through the current declaration table;
            // moving/removing a declaration must still invalidate its callers.
            foreach ($metadata['conversionSymbolsUsed'] as $symbol) {
                if (is_string($symbol)) {
                    $this->recordSymbolUse($file, $symbol);
                }
            }
        }
    }

    protected function shouldRegeneratePhpFile(string $file): bool
    {
        if (!$this->incrementalPlanInitialized) {
            return true;
        }
        $path = realpath($file) ?: $file;
        return isset($this->incrementalDirtyFiles[$path]);
    }

    protected function incrementalTranslationUnitWasEmitted(string $file): bool
    {
        $path = realpath($file) ?: $file;
        return $this->incrementalTranslationUnits[$path]
            ?? (bool) ($this->getIncrementalBuildState()->metadata($path)['emitsTranslationUnit'] ?? false);
    }

    protected function registerGeneratedProjectSource(string $source): void
    {
        $this->generatedProjectSources[$source] = true;
    }

    /**
     * Restore conversion outputs which are consumed by whole-program generators.
     *
     * @param list<string> $files
     */
    protected function restoreCleanIncrementalMetadata(array $files): void
    {
        if (!$this->incrementalPlanInitialized) {
            return;
        }
        foreach ($this->getDeclarationInputFiles($files) as $file) {
            if (!FileScanner::isPhpFile($file)) {
                continue;
            }
            $file = realpath($file) ?: $file;
            if ($this->shouldRegeneratePhpFile($file)) {
                continue;
            }
            $metadata = $this->getIncrementalBuildState()->metadata($file);
            if (!is_array($metadata)) {
                continue;
            }
            $this->incrementalFileMetadata[$file] = $metadata;
            if (!empty($metadata['threadEntries'])) {
                $this->threadEntries[$file] = $metadata['threadEntries'];
            }
            if (!empty($metadata['stdJsonRoots'])) {
                $this->stdJsonRoots[$file] = $metadata['stdJsonRoots'];
            }
            $this->incrementalTranslationUnits[$file] = (bool) ($metadata['emitsTranslationUnit'] ?? false);
            $statistics = $metadata['statistics'] ?? [];
            if (is_array($statistics)) {
                $this->compilationStatistics->merge($statistics);
            }
            $globals = $metadata['globals'] ?? [];
            if (is_array($globals)) {
                foreach ($globals as $name => $type) {
                    if (is_string($name) && is_string($type)) {
                        $this->globalVarsInFile[$file][$name] = $type;
                    }
                }
            }
            $initializers = $metadata['nativeStaticInitializers'] ?? [];
            if (is_array($initializers)) {
                foreach ($initializers as $name) {
                    if (is_string($name)) {
                        $this->nativeStaticInitializersInFile[$file][$name] = true;
                    }
                }
            }
            $this->registerExistingArgInfoHeader($file);
        }
        $this->rebuildIncrementalGlobalState();
    }

    /** @param array<string, array<string, int>> $statistics */
    protected function recordIncrementalConversion(
        string $file,
        bool $emitsTranslationUnit,
        array $statistics,
    ): void {
        $path = realpath($file) ?: $file;
        $this->incrementalTranslationUnits[$path] = $emitsTranslationUnit;
        $this->incrementalFileMetadata[$path]['statistics'] = $statistics;
    }

    protected function rebuildIncrementalGlobalState(): void
    {
        $this->clearGlobalDependencyOwners();
        $this->nativeStaticInitializerDeclInFile = [];
        foreach ($this->globalVarsInFile as $file => $globals) {
            ksort($globals, SORT_STRING);
            foreach ($globals as $name => $type) {
                if (!isset($this->nativeGlobalObjects[$name])) {
                    $this->globalVars[$name] = $type;
                }
                $this->recordGlobalDependencyUsage($file, $name);
            }
        }
        foreach ($this->nativeStaticInitializersInFile as $file => $initializers) {
            foreach ($initializers as $name => $_) {
                $this->nativeStaticInitializers[$name] = true;
                $this->nativeStaticInitializerDeclInFile[$name] = $file;
            }
        }
    }

    /** @param list<string> $files */
    protected function finalizeIncrementalConversionMetadata(array $files): void
    {
        if (!$this->incrementalPlanInitialized) {
            return;
        }
        $this->rebuildIncrementalGlobalState();
        $phpFiles = [];
        foreach ($this->getDeclarationInputFiles($files) as $file) {
            if (!FileScanner::isPhpFile($file)) {
                continue;
            }
            $path = realpath($file);
            if ($path !== false) {
                $phpFiles[] = $path;
            }
        }
        $this->incrementalDependencies = $this->buildPhpFileDependencyGraph($phpFiles);
    }

    /** @param list<string> $files */
    protected function saveIncrementalCompilationState(array $files): void
    {
        if (!$this->incrementalPlanInitialized) {
            return;
        }
        $this->rebuildIncrementalGlobalState();
        $stateFiles = [];
        foreach ($this->getDeclarationInputFiles($files) as $file) {
            if (!FileScanner::isPhpFile($file)) {
                continue;
            }
            $path = realpath($file);
            if ($path === false || !isset($this->incrementalSourceHashes[$path])) {
                continue;
            }
            $previous = $this->incrementalFileMetadata[$path]
                ?? $this->getIncrementalBuildState()->metadata($path)
                ?? [];
            $declared = $this->getFileDeclaredSymbols($path);
            sort($declared, SORT_STRING);
            $used = $this->getFileSymbolUses($path);
            $conversionUses = array_values(array_diff($used, $this->incrementalPreparedSymbolUses[$path]));
            sort($used, SORT_STRING);
            $dependencies = $this->incrementalDependencies[$path] ?? [];
            sort($dependencies, SORT_STRING);
            $initializers = array_keys($this->nativeStaticInitializersInFile[$path] ?? []);
            sort($initializers, SORT_STRING);
            $emits = $this->incrementalTranslationUnits[$path]
                ?? (!$this->isStubFile($path) && (bool) ($previous['emitsTranslationUnit'] ?? false));
            $hashes = $this->getIncrementalOutputHashes($path, $emits);
            if ($hashes === null) {
                throw new \RuntimeException('Cannot hash generated outputs for PHP source: ' . $path);
            }
            $stateFiles[$path] = [
                'hash' => $this->incrementalEffectiveHashes[$path],
                'rawHash' => $this->incrementalSourceHashes[$path],
                'dependencies' => $dependencies,
                'symbolsDeclared' => $declared,
                'symbolsUsed' => $used,
                'conversionSymbolsUsed' => $conversionUses,
                'emitsTranslationUnit' => $emits,
                'generatedHashes' => $hashes,
                'header' => $this->getDeclarationHeaderFile($path),
                'cpp' => $this->getCppFile($path),
                'splitTranslationUnits' => $this->getSplitTranslationUnits($path),
                'statistics' => $this->incrementalFileMetadata[$path]['statistics']
                    ?? ($previous['statistics'] ?? []),
                'globals' => $this->globalVarsInFile[$path] ?? [],
                'nativeStaticInitializers' => $initializers,
                'threadEntries' => $this->threadEntries[$path] ?? [],
                'stdJsonRoots' => $this->stdJsonRoots[$path] ?? [],
            ];
        }
        $this->getIncrementalBuildState()->save(
            $this->incrementalGeneratorFingerprint,
            $stateFiles,
        );
    }

    /** @return array<string, string>|null */
    private function getIncrementalOutputHashes(string $source, bool $emits): ?array
    {
        $outputs = [$this->getDeclarationHeaderFile($source), $this->getArgInfoHeaderFile($source)];
        if ($emits) {
            $outputs[] = $this->getCppFile($source);
        }
        foreach ($this->getSplitTranslationUnits($source) as $part) {
            $outputs[] = $part;
        }
        $hashes = [];
        foreach ($outputs as $output) {
            if (!is_file($output)) {
                return null;
            }
            $hash = hash_file('sha256', $output);
            if (!is_string($hash)) {
                return null;
            }
            $hashes[$output] = $hash;
        }
        return $hashes;
    }

    /** @param list<string> $files @return array<string, list<string>> */
    private function buildPhpFileDependencyGraph(array $files): array
    {
        $known = array_fill_keys($files, true);
        $hierarchyDependencies = [];
        // Dispatch in a base class (and its typed callers) depends on whether
        // descendants override its methods. Keep these reverse inheritance
        // edges even before an override exists, so adding/removing one cannot
        // leave a cached direct call to the base implementation behind.
        // Direct children suffice: dirty propagation walks the whole graph.
        foreach ($this->classSubClasses as $class => $children) {
            $parentFile = $this->getSymbolDeclarationFile($this->getClassDependencySymbol($class));
            if (!is_string($parentFile) || !isset($known[$parentFile])) {
                continue;
            }
            foreach ($children as $child) {
                $childFile = $this->getSymbolDeclarationFile($this->getClassDependencySymbol($child));
                if (is_string($childFile) && $childFile !== $parentFile && isset($known[$childFile])) {
                    $hierarchyDependencies[$parentFile][$childFile] = true;
                }
            }
        }
        $dependencies = [];
        foreach ($files as $file) {
            $requirements = $hierarchyDependencies[$file] ?? [];
            foreach ($this->getFileSymbolUses($file) as $symbol) {
                $dependency = $this->getSymbolDeclarationFile($symbol);
                if (is_string($dependency)
                    && $dependency !== $file
                    && isset($known[$dependency])) {
                    $requirements[$dependency] = true;
                }
            }
            $list = array_keys($requirements);
            sort($list, SORT_STRING);
            $dependencies[$file] = $list;
        }
        return $dependencies;
    }

    private function getIncrementalBuildState(): IncrementalBuildState
    {
        $file = $this->getBuildDir() . '/cache/incremental/' . $this->targetName . '/build-state.json';
        if ($this->incrementalBuildState === null || $this->incrementalBuildStateFile !== $file) {
            $this->incrementalBuildState = new IncrementalBuildState($file);
            $this->incrementalBuildStateFile = $file;
        }
        return $this->incrementalBuildState;
    }

    /** @param list<string> $files */
    private function restoreGlobalDependencyOwnersForPlanning(
        array $files,
        IncrementalBuildState $state,
    ): void {
        $knownFiles = array_fill_keys($files, true);
        foreach ($files as $file) {
            $metadata = $state->metadata($file);
            if (!is_array($metadata)) {
                continue;
            }
            foreach ($metadata['symbolsDeclared'] ?? [] as $symbol) {
                if (is_string($symbol) && str_starts_with($symbol, 'global:')) {
                    $this->registerSymbolDeclaration($file, $symbol);
                }
            }
        }
        foreach ($files as $file) {
            foreach ($this->getFileSymbolUses($file) as $symbol) {
                if (!str_starts_with($symbol, 'global:')
                    || $this->getSymbolDeclarationFile($symbol) !== null) {
                    continue;
                }
                // A newly introduced global has no previous owner. Assign one
                // deterministically for this planning pass; conversion will
                // record the actual first declaration owner in sorted order.
                $this->registerSymbolDeclaration($file, $symbol);
            }
        }
        foreach ($this->getSymbolDeclarations() as $symbol => $file) {
            if (str_starts_with($symbol, 'global:') && !isset($knownFiles[$file])) {
                $this->forgetSymbolDeclaration($symbol);
            }
        }
    }

    private function getIncrementalGeneratorFingerprint(): string
    {
        $context = hash_init('sha256');
        if ($this->treeShakingResult !== null) {
            // A changed closed class hierarchy can alter dispatch even in unchanged bodies.
            hash_update($context, $this->treeShakingResult->fingerprint());
        }
        hash_update($context, serialize([
            'translator' => self::VERSION,
            'php' => $this->phpVersion,
            'mode' => $this->buildMode,
            'threads' => $this->usesThreads,
            'nano' => $this->isNanoMode(),
            'nanoPolicy' => $this->isNanoPolicyMode(),
            'wasi' => $this->isWasiTarget(),
            'platform' => $this->targetPlatform,
            'literalStrings' => !$this->noLiteralStrings,
            'debug' => $this->debug,
        ]));

        // New self-hosted compiler builds embed their immutable source snapshot.
        // Reading and hashing a 20+ MB executable on every tiny build costs more
        // than processing the consumer source. Keep the executable fallback for
        // binaries built before this metadata was introduced.
        if (!$this->compilerRuntime->sourceEntry
            && defined('TYPEPHP_COMPILER_BUILD_FINGERPRINT')) {
            $snapshot = constant('TYPEPHP_COMPILER_BUILD_FINGERPRINT');
            if (is_string($snapshot) && preg_match('/^[a-f0-9]{64}$/D', $snapshot) === 1) {
                hash_update($context, $snapshot);
                return hash_final($context);
            }
        }

        // A compiled tpc executable is an immutable snapshot of the generator.
        // Walking and hashing every compiler PHP source on each consumer build
        // is both unnecessary and disproportionately expensive through the AOT
        // Zend bridge. Fingerprint the executable snapshot with one native hash
        // operation instead. The interpreted development entry keeps the source
        // walk below so edits invalidate generated-code caches immediately.
        if (!$this->compilerRuntime->sourceEntry) {
            $executable = $this->compilerRuntime->executable;
            if (is_file($executable)) {
                hash_update($context, str_replace('\\', '/', $executable) . "\0");
                if (!hash_update_file($context, $executable)) {
                    throw new \RuntimeException(
                        'Cannot fingerprint TypePHP compiler executable: ' . $executable,
                    );
                }
                return hash_final($context);
            }
        }

        $sourceDirectory = dirname(__DIR__);
        $root = dirname($sourceDirectory);
        $sources = [$root . '/native/thread_runtime.inc'];
        foreach (self::ASYNC_SOURCES as $paths) {
            foreach ($paths as $path) {
                $sources[] = $root . '/native/' . $path;
            }
        }
        foreach ([$sourceDirectory, $root . '/parser/src'] as $directory) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iterator as $entry) {
                if ($entry->isFile() && $entry->getExtension() === 'php') {
                    $sources[] = $entry->getPathname();
                }
            }
        }
        sort($sources, SORT_STRING);
        foreach ($sources as $source) {
            hash_update($context, str_replace('\\', '/', $source) . "\0");
            hash_update_file($context, $source);
        }
        return hash_final($context);
    }

    protected function genCompiledGeneratorFingerprintRegistration(): string
    {
        // Only the compiler executable owns this runtime constant; ordinary
        // consumer binaries, libraries and extensions must not register it.
        if (!$this->isBuildModeBin()
            || !$this->incrementalPlanInitialized
            || !$this->hasFunction(self::ENTRY_FUNCTION)
            || !$this->hasClass('TypePhp\\Translator')
            || realpath($this->getFunction(self::ENTRY_FUNCTION)->sourceFile)
                !== realpath($this->rootPath . '/src/compiler.php')
            || realpath($this->getClass('TypePhp\\Translator')->sourceFile)
                !== realpath($this->rootPath . '/src/Translator.php')) {
            return '';
        }
        // Do not include the running generator's fingerprint: that would make
        // repeated self-hosted builds recursively fingerprint their predecessor.
        $snapshot = hash('sha256', serialize([
            'sources' => $this->incrementalSourceHashes,
            'php' => $this->phpVersion,
            'platform' => $this->targetPlatform,
            'cxxStd' => $this->cxxStd,
            'cxxFlags' => $this->cxxFlags,
            'optimize' => $this->optimizeLevel,
            'debug' => $this->debug,
        ]));
        // Embed mode activates this module after PHP startup has snapshotted
        // persistent_constants_count. A late persistent constant would be freed
        // as request memory by Zend shutdown. Publish the tiny value in RINIT.
        return 'php::fn::define("TYPEPHP_COMPILER_BUILD_FINGERPRINT", php::Str("'
            . $snapshot . '"));' . PHP_EOL;
    }
}
