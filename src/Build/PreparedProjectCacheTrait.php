<?php

namespace TypePhp\Build;

/** Conservative whole-project cache: any input change repeats preprocessing. */
trait PreparedProjectCacheTrait
{
    private const array PREPARED_PROJECT_FIELDS = [
        'symbols', 'preparedFileAsts', 'asyncComponents', 'usesThreads', 'constants', 'symbolDeclInFile', 'symbolCallInFile',
        'classMethodOverride', 'classSubClasses', 'internalFunctions',
        'stdTypeMap', 'nativeClassDeclarations', 'nativeEnumDeclarations', 'nativeGlobalObjects', 'nativeGlobalTypeResolver',
        'globalVars', 'globalVarsInFile', 'globalVarDeclInFile', 'linkLibs',
        'traitDeclarationsComposed', 'declarationExpressionsFinalized', 'methodOverrideFlagsFinalized',
    ];

    private function preparedProjectKey(array $files): string
    {
        $sources = [];
        foreach ($files as $file) {
            $sources[realpath($file) ?: $file] = hash_file('sha256', $file);
        }
        ksort($sources, SORT_STRING);
        $extensions = [];
        foreach (get_loaded_extensions() as $extension) {
            $extensions[$extension] = phpversion($extension);
        }
        $initialState = $this->capturePreparedProjectState();
        // Resources serialize as integer zero. They belong to this compiler
        // process and must never be restored from a preprocessing snapshot.
        // Keep their kind in the key without including process-local handles.
        $runtimeConstants = [];
        foreach ($this->internalConstants as $name => $value) {
            $runtimeConstants[$name] = [
                get_debug_type($value),
                is_resource($value) ? get_resource_type($value) : $value,
            ];
        }
        return hash('sha256', serialize([
            5, $this->getIncrementalGeneratorFingerprint(), $this->sapiTargets, $sources, PHP_VERSION,
            $extensions, get_defined_constants(), $this->linkLibs,
            $this->varIntTypes, $this->decimalTypes, $this->bigintTypes, $initialState, $runtimeConstants,
        ]));
    }

    private function preparedProjectCacheFile(): string
    {
        return $this->buildDir . '/cache/prepared/' . hash('sha256', $this->targetName) . '.bin';
    }

    private function capturePreparedProjectState(): array
    {
        $dependencies = $this->exportSymbolDependencyState();
        $state = [];
        foreach (self::PREPARED_PROJECT_FIELDS as $field) {
            $state[$field] = $dependencies[$field] ?? $this->{$field};
        }
        return $state;
    }

    private function restorePreparedProject(string $key): bool
    {
        if ($this->climate->arguments->defined('force') || $this->preparedFileAsts !== []
            || $this->symbols->functions() !== [] || $this->symbols->classes() !== []
            || $this->symbols->interfaces() !== []) {
            return false;
        }
        $file = $this->preparedProjectCacheFile();
        if (!is_file($file)) {
            return false;
        }
        $stream = @fopen($file, 'rb');
        if ($stream === false) {
            return false;
        }
        try {
            // Reject changed inputs before deserializing the large AST graph.
            if (fgets($stream) !== $key . "\n") {
                return false;
            }
            $contents = stream_get_contents($stream);
            $state = is_string($contents) ? @unserialize($contents) : false;
            if (!is_array($state) || array_keys($state) !== self::PREPARED_PROJECT_FIELDS
                || !($state['symbols'] instanceof \TypePhp\Symbol\SymbolRepository)
                || ($state['nativeGlobalTypeResolver'] !== null
                    && !($state['nativeGlobalTypeResolver'] instanceof \TypePhp\NativeClass\NativeGlobalTypeResolver))) {
                return false;
            }
            $currentState = $this->capturePreparedProjectState();
            foreach (self::PREPARED_PROJECT_FIELDS as $field) {
                if (get_debug_type($state[$field]) !== get_debug_type($currentState[$field])
                    && $field !== 'nativeGlobalTypeResolver') {
                    return false;
                }
            }
            $this->restoreSymbolDependencyState($state);
            $dependencies = $this->exportSymbolDependencyState();
            foreach (self::PREPARED_PROJECT_FIELDS as $field) {
                if (!array_key_exists($field, $dependencies)) {
                    $this->{$field} = $state[$field];
                }
            }
            $this->resetFile();
            $this->resetNamespace();
            $this->resetClass();
            $this->resetMethod();
            $this->resetFunction();
            $this->climate->darkGray('[cached] project preprocessing');
            return true;
        } catch (\Throwable) {
            return false;
        } finally {
            fclose($stream);
        }
    }

    private function storePreparedProject(string $key): void
    {
        // Imported stubs can live outside the scanned input set. Do not cache
        // them until they are included in the snapshot's dependency manifest.
        if ($this->externalImportStubFiles !== []) {
            return;
        }
        $bodies = [];
        try {
            $this->prunePreparedProjectBodies($bodies);
            $state = $this->capturePreparedProjectState();
            $file = $this->preparedProjectCacheFile();
            AtomicFile::write($file, $key . "\n" . serialize($state), '.prepared-');
        } catch (\Throwable) {
            // Optional cache failures must not fail a valid compilation.
        } finally {
            foreach ($bodies as [$node, $statements]) {
                $node->stmts = $statements;
            }
        }
    }

    /** @param array<int, array{\PhpParser\Node, array}> $bodies */
    private function prunePreparedProjectBodies(array &$bodies): void
    {
        $stack = [];
        foreach ($this->preparedFileAsts as $statements) {
            array_push($stack, ...$statements);
        }
        $retained = [];
        foreach ($this->symbols->classes() as $class) {
            foreach ([$class->methods, $class->abstractMethodDefs] as $methods) {
                foreach ($methods as $method) {
                    if ($method->node === null) {
                        continue;
                    }
                    if ($class->nativeObject || $class->trait !== null) {
                        // Native receiver escape analysis needs bodies even
                        // when its defining translation unit is cached. Trait
                        // templates also need full bodies for dirty consumers.
                        $retained[spl_object_id($method->node)] = true;
                    } else {
                        // Trait composition clones methods into the symbol
                        // graph. They are not necessarily reachable from the
                        // prepared file ASTs; conversion reloads their bodies.
                        $stack[] = $method->node;
                    }
                }
            }
        }
        $visited = [];
        while ($stack !== []) {
            $node = array_pop($stack);
            if (!($node instanceof \PhpParser\Node) || $node instanceof \PhpParser\Node\Stmt\Trait_) {
                continue;
            }
            $id = spl_object_id($node);
            if (isset($retained[$id]) || isset($visited[$id])) {
                continue;
            }
            $visited[$id] = true;
            if (($node instanceof \PhpParser\Node\Stmt\Function_ || $node instanceof \PhpParser\Node\Stmt\ClassMethod)
                && $node->stmts !== null && $node->stmts !== []) {
                $bodies[$id] = [$node, $node->stmts];
                $node->stmts = [];
            }
            foreach ($node->getSubNodeNames() as $name) {
                $child = $node->{$name};
                if (is_array($child)) {
                    array_push($stack, ...$child);
                } elseif ($child instanceof \PhpParser\Node) {
                    $stack[] = $child;
                }
            }
        }
    }
}
