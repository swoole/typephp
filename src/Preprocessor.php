<?php
/**
 * This file is part of TypePHP.
 *
 * @link     https://www.swoole.com/
 * @contact  service@swoole.com
 */

namespace TypePhp;

use TypePhp\Analysis\IntegerReferenceUpdate;
use TypePhp\Analysis\NativeObjectStackPromotionAnalyzer;
use TypePhp\Entity\ArgInfo;
use TypePhp\Entity\ArrayInitPlan;
use TypePhp\Entity\ClassDef;
use TypePhp\Entity\ConstantDef;
use TypePhp\Entity\FunctionDef;
use TypePhp\Entity\InterfaceDef;
use TypePhp\Entity\InterfacePropertyDef;
use TypePhp\Entity\MethodDef;
use TypePhp\Entity\PropertyDef;
use TypePhp\Diagnostics\CompileTimeAttributeDiagnostic;
use TypePhp\Exception\SyntaxError;
use TypePhp\Exception\CompileTimeAttributeError;
use TypePhp\NativeClass\NativeStubDeclaration;
use TypePhp\NativeClass\NativeStubInitializer;
use TypePhp\Transform\PropertyHookLowering;
use TypePhp\Transform\CompileTimeAttribute;
use TypePhp\Transform\NativeClassAttributeLowering;
use TypePhp\Transform\NativePropertyTypeLowering;
use TypePhp\Transform\NanoSyntaxValidationVisitor;
use TypePhp\Transform\PrinterLowering;
use TypePhp\Transform\ThreadValidationVisitor;
use TypePhp\Transform\ArrayableLowering;
use TypePhp\Transform\ClassFieldSelection;
use TypePhp\Transform\FunctionAttributeLowering;
use TypePhp\Transform\ConstantExpressionValidationVisitor;
use TypePhp\Transform\RuntimeAttributeFactoryLowering;
use TypePhp\Transform\Visitor;
use TypePhp\Transform\VoidCastValidationVisitor;
use TypePhp\NativeClass\NativeGlobalDiscovery;
use TypePhp\NativeClass\NativeGlobalTypeResolver;
use PhpParser\Modifiers;
use PhpParser\ConstExprEvaluator;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\IntersectionType;
use PhpParser\Node\NullableType;
use PhpParser\Node\UnionType;
use PhpParser\NodeAbstract;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use TypePhp\Syntax\NameResolver;
use TypePhp\Transform\KeywordMethodNameNormalizer;

abstract class Preprocessor extends CompilerBase
{
    private const array BUILTIN_CLASS_NAMES = [
        'std\\readbuffer', 'std\\writebuffer', 'std\\fibergenerator', 'bin',
    ];

    /**
     * Magic methods forbidden on PHP enums. Enum cases are runtime-managed
     * singletons, so construction, cloning, destruction, serialization and
     * magic property/string/debug handlers cannot be supplied by user code.
     * __call, __callStatic and __invoke remain valid enum methods.
     */
    private const array ENUM_FORBIDDEN_MAGIC_METHODS = [
        '__construct' => true,
        '__destruct' => true,
        '__clone' => true,
        '__get' => true,
        '__set' => true,
        '__unset' => true,
        '__isset' => true,
        '__sleep' => true,
        '__wakeup' => true,
        '__set_state' => true,
        '__serialize' => true,
        '__unserialize' => true,
        '__tostring' => true,
        '__debuginfo' => true,
    ];


    /**
     * Validate every method that will become part of an enum. This is shared
     * with the Trait-composition phase so a Trait method or alias cannot defer
     * the error to Zend class registration at runtime.
     */
    protected function assertEnumMayIncludeMethod(Node $node, string $name): void
    {
        if (!$this->classDef->enum) {
            return;
        }

        $lowerName = strtolower($name);
        $reserved = $lowerName === 'cases'
            || ($this->classDef->enumBackingType !== null
                && ($lowerName === 'from' || $lowerName === 'tryfrom'));
        if ($reserved) {
            $this->fatalError(
                $node,
                "Cannot redeclare {$this->classDef->getNamespacedName(false)}::{$name}()",
            );
        }

        if (!isset(self::ENUM_FORBIDDEN_MAGIC_METHODS[$lowerName])) {
            return;
        }

        $this->fatalError(
            $node,
            "Enum `{$this->classDef->getNamespacedName(false)}` cannot include magic method `{$name}`",
        );
    }

    /**
     * UnitEnum and BackedEnum are attached by Zend itself. User declarations
     * must not attach them a second time. Serializable is likewise forbidden
     * for enums, including through an intermediate user interface.
     */
    private function assertEnumAndUnitEnumInterfaceRules(Node\Stmt\Class_|Node\Stmt\Enum_ $class): void
    {
        $className = $this->classDef->getNamespacedName(false);
        if ($this->classDef->enum) {
            foreach ($this->classDef->implements as $interface) {
                if (strcasecmp($interface, 'UnitEnum') === 0
                    || ($this->classDef->enumBackingType !== null
                        && strcasecmp($interface, 'BackedEnum') === 0)
                ) {
                    $this->fatalError(
                        $class,
                        "Enum {$className} cannot implement previously implemented interface {$interface}",
                    );
                }
                if ($this->classDef->enumBackingType === null
                    && strcasecmp($interface, 'BackedEnum') === 0
                ) {
                    $this->fatalError($class, "Non-backed enum {$className} cannot implement interface BackedEnum");
                }
            }
            if ($this->isInheritedFrom($className, 'Serializable')) {
                $this->fatalError($class, "Enum {$className} cannot implement interface Serializable");
            }
            return;
        }
    }

    /**
     * Discover Native class names before parsing any signatures or fields.
     *
     * PHP permits forward class references across both declaration and file
     * order. Native fields need the same property while choosing a concrete
     * C++ pointer type, so waiting for prepareClass() would be order-dependent.
     * Only inspect files mentioning a native class marker, including imports
     * of CxxInclude and CxxExtends under aliases.
     *
     * @param list<string> $files
     */
    public function discoverNativeClassDeclarations(array $files): void
    {
        foreach ($files as $file) {
            if (!$this->isPhpFileForNativeDiscovery($file)) {
                continue;
            }
            $source = file_get_contents($file);
            if (!is_string($source)
                || !str_contains($source, '#[')
                || (stripos($source, 'native') === false && stripos($source, 'CxxInclude') === false
                    && stripos($source, 'CxxExtends') === false)
            ) {
                continue;
            }
            try {
                $ast = $this->getAstCache()->load($file, $source);
                $traverser = new NodeTraverser();
                $traverser->addVisitor(new NameResolver(null, ['replaceNodes' => false]));
                $ast = $this->requireStatementList($traverser->traverse($ast));
            } catch (\PhpParser\Error) {
                // prepareFile() owns the normal source diagnostic, including
                // the filename and compiler formatting. Avoid reporting a
                // syntax error twice from this declaration-only pass.
                continue;
            }
            $this->discoverNativeClassDeclarationsInAst($ast);
        }
    }

    private function isPhpFileForNativeDiscovery(string $file): bool
    {
        return str_ends_with(strtolower($file), '.php');
    }

    /** @param list<Node> $ast */
    private function discoverNativeClassDeclarationsInAst(array $ast): void
    {
        $finder = new NodeFinder();
        foreach ($finder->findInstanceOf($ast, Node\Stmt\ClassLike::class) as $class) {
            if ((!$class instanceof Node\Stmt\Class_ && !$class instanceof Node\Stmt\Enum_)
                || $class->name === null
                || !NativeClassAttributeLowering::declaresNativeClass($class)
            ) {
                continue;
            }
            $name = isset($class->namespacedName)
                ? $class->namespacedName->toString()
                : $class->name->toString();
            $name = ltrim($name, '\\');
            $this->nativeClassDeclarations[strtolower($name)] = $name;
            if ($class instanceof Node\Stmt\Enum_) {
                $this->nativeEnumDeclarations[strtolower($name)] = $name;
            }
        }
    }

    /**
     * Discover Native Object globals after all declarations have been prepared
     * but before the first translation unit is emitted.
     *
     * @param list<string> $files
     */
    public function discoverNativeGlobalObjects(array $files): void
    {
        $hasNativeClass = false;
        foreach ($this->symbols->classes() as $class) {
            if ($class->nativeObject) {
                $hasNativeClass = true;
                break;
            }
        }
        if (!$hasNativeClass) {
            return;
        }

        $candidateSources = [];
        foreach ($files as $file) {
            if (!$this->isPhpFileForNativeDiscovery($file)) {
                continue;
            }
            $source = file_get_contents($file);
            // PHP keywords are case-insensitive; this also includes $GLOBALS accesses.
            if (is_string($source) && stripos($source, 'global') !== false) {
                $candidateSources[$file] = $source;
            }
        }
        if ($candidateSources === []) {
            return;
        }

        $functionReturns = [];
        foreach ($this->symbols->functions() as $function) {
            if (!$function->method && $this->hasClass($function->returnClass)) {
                $functionReturns[strtolower(ltrim($function->getNamespacedName(), '\\'))]
                    = $this->getClass($function->returnClass)->getNamespacedName(false);
            }
        }

        $resolver = new NativeGlobalTypeResolver($this->symbols->classes(), $this->constants);
        $this->nativeGlobalTypeResolver = $resolver;
        $discovery = new NativeGlobalDiscovery($resolver, $functionReturns);

        foreach ($candidateSources as $file => $source) {
            try {
                $ast = $this->getAstCache()->load($file, $source);
                $traverser = new NodeTraverser();
                $traverser->addVisitor(new NameResolver(null, ['replaceNodes' => false]));
                $ast = $this->requireStatementList($traverser->traverse($ast));
            } catch (\PhpParser\Error) {
                // prepareFile() has already emitted the authoritative syntax
                // diagnostic. This pass must not report it a second time.
                continue;
            }
            foreach ($discovery->discover($ast) as $slot) {
                $this->registerNativeGlobalObject($slot['name'], $slot['class'], $slot['node']);
            }
        }
    }

    public function getSortedFiles(array $list): array
    {
        $fileDeps = [];

        // Build the dependency graph
        foreach ($this->getSymbolUsesByFile() as $file => $symbols) {
            $deps = [];
            foreach ($symbols as $symbol) {
                $depFile = $this->getSymbolDeclarationFile($symbol);
                if ($depFile !== null && $depFile !== $file) {
                    $deps[] = $depFile;
                }
            }
            $deps = array_unique($deps);
            $fileDeps[$file] = $deps;
        }

        // A source-level call graph may legally contain cycles (mutually
        // recursive functions in different files). Use a cycle-tolerant DFS:
        // acyclic dependencies still precede their consumers, while a back
        // edge simply keeps the strongly-connected component in stable input
        // order. Declaration collection has already completed for every file.
        $known = array_fill_keys($list, true);
        $visiting = [];
        $visited = [];
        $sortedFiles = [];
        $visit = function (string $file) use (&$visit, &$visiting, &$visited, &$sortedFiles, $fileDeps, $known): void {
            if (isset($visited[$file]) || isset($visiting[$file])) {
                return;
            }
            $visiting[$file] = true;
            foreach ($fileDeps[$file] ?? [] as $dependency) {
                if (isset($known[$dependency])) {
                    $visit($dependency);
                }
            }
            unset($visiting[$file]);
            $visited[$file] = true;
            if (!$this->isStubFile($file)) {
                $sortedFiles[] = $file;
            }
        };
        foreach ($list as $file) {
            $visit($file);
        }

        $this->climate->lightBlue('prepare completed: ' . count($sortedFiles) . ' source files in total');
        return $sortedFiles;
    }

    protected function genArgumentDeclaration(ArgInfo $argInfo): string
    {
        if (($callback = $this->nativeCallbackType($argInfo->callbackSignature)) !== null) {
            return $callback . ' ' . $argInfo->name;
        }
        if ($argInfo->stdContainer !== null && $this->isStdContainerType($argInfo->type)) {
            return $argInfo->stdContainer['decl'] . ' &' . $argInfo->name;
        }
        $nativeObjectType = $this->getNativeObjectArgumentType($argInfo);
        if ($nativeObjectType !== null) {
            return $nativeObjectType . ($this->isNativeEnum($argInfo->declaredClass ?: $argInfo->class) ? ' ' : '') . $argInfo->name;
        }
        $type = $argInfo->type;
        if ($type === Type::STREAM || $type === Type::BOX) {
            $type = Type::VAR;
        }
        return $type . ' ' . $argInfo->name;
    }

    public function getCppFile(string $file): string
    {
        $info = pathinfo($file);

        $separator = $this->getPlatform()->getPathSeparator();
        $relativePath = $this->removeCommonPrefix($this->buildDir, $info['dirname']);

        return $this->buildDir . $separator . $relativePath . $separator . $info['filename'] . '.cc';
    }

    public function getObjectFile(string $cppFile): string
    {
        $info = pathinfo($cppFile);
        $ext = $this->getPlatform()->getObjectExtension();

        // Composer packages are immutable build inputs. Keep their objects in
        // the project cache instead of writing beside vendor sources.
        if (isset($this->nanoRuntimeSources[$cppFile])) {
            $separator = $this->getPlatform()->getPathSeparator();
            $name = $info['filename'] . '-' . substr(sha1($cppFile), 0, 12) . $ext;
            return $this->cacheObjectFile(
                $this->buildDir . $separator . 'cache' . $separator . 'objects'
                    . $separator . 'nano' . $separator . $name,
                $this->buildDir . $separator . 'nano-objects' . $separator . $name,
            );
        }

        // Keep the same path separator as cppFile
        $normalizedFile = str_replace('\\', '/', $cppFile);
        $normalizedMiscDir = str_replace('\\', '/', $this->getPhpxDir() . '/src/misc/');
        if (str_starts_with($normalizedFile, $normalizedMiscDir)) {
            $separator = $this->getPlatform()->getPathSeparator();
            // Only typephp_main.cc contains project-specific symbols. All
            // other PHPX misc sources are target-independent and share their
            // cached object files within the build directory.
            $cacheScope = $this->isProjectRuntimeEntryFile($cppFile) ? $this->targetName : 'shared';
            $name = $info['filename'] . $ext;
            return $this->cacheObjectFile(
                $this->buildDir . $separator . 'cache' . $separator . 'objects'
                    . $separator . 'phpx-misc' . $separator . $cacheScope . $separator . $name,
                $this->buildDir . $separator . 'phpx-misc' . $separator . $cacheScope . $separator . $name,
            );
        }

        $filename = $info['filename'];
        if (!$this->isGeneratedCppFile($cppFile)) {
            // Native sources keep their original paths, so their extensions
            // distinguish files such as foo.c and foo.cpp in one directory.
            $filename .= '.' . $info['extension'];
        }

        $separator = $this->getPlatform()->getPathSeparator();
        $legacy = $info['dirname'] . $separator . $filename . $ext;
        $normalizedBuildDir = rtrim(str_replace('\\', '/', $this->buildDir), '/') . '/';
        if (str_starts_with($normalizedFile, $normalizedBuildDir)) {
            $relative = substr($normalizedFile, strlen($normalizedBuildDir));
            $relativeDir = dirname($relative);
            $objectDir = $this->buildDir . $separator . 'cache' . $separator . 'objects'
                . $separator . 'generated';
            if ($relativeDir !== '.') {
                $objectDir .= $separator . str_replace('/', $separator, $relativeDir);
            }
        } else {
            $objectDir = $this->buildDir . $separator . 'cache' . $separator . 'objects'
                . $separator . 'external' . $separator . substr(sha1($info['dirname']), 0, 16);
            // A legacy object beside an external source may belong to a
            // different build directory. Leave that file alone.
            $legacy = null;
        }
        return $this->cacheObjectFile($objectDir . $separator . $filename . $ext, $legacy);
    }

    private function cacheObjectFile(string $object, ?string $legacy): string
    {
        $directory = dirname($object);
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create object cache directory: ' . $directory);
        }
        if ($legacy !== null) {
            foreach (['', '.typephp-cache'] as $suffix) {
                if (!is_file($legacy . $suffix)) {
                    continue;
                }
                if (is_file($object . $suffix)) {
                    unlink($legacy . $suffix);
                } else {
                    rename($legacy . $suffix, $object . $suffix);
                }
            }
        }
        return $object;
    }

    private function isGeneratedCppFile(string $file): bool
    {
        if (pathinfo($file, PATHINFO_EXTENSION) !== 'cc') {
            return false;
        }

        $normalizedFile = str_replace('\\', '/', $file);
        $normalizedBuildDir = rtrim(str_replace('\\', '/', $this->buildDir), '/') . '/';
        return str_starts_with($normalizedFile, $normalizedBuildDir);
    }

    protected function isProjectRuntimeEntryFile(string $file): bool
    {
        $normalizedFile = str_replace('\\', '/', $file);
        $runtimeEntry = str_replace('\\', '/', $this->getPhpxDir() . '/src/misc/typephp_main.cc');
        if ($normalizedFile === $runtimeEntry) {
            return true;
        }
        if (!$this->isNanoMode() || !$this->isBuildModeLib()) {
            return false;
        }
        $nanoLibraryEntry = str_replace(
            '\\',
            '/',
            $this->getPhpxDir() . '/src/typephp/typephp_main_nano.cc',
        );
        return $normalizedFile === $nanoLibraryEntry
            || (isset($this->nanoRuntimeSources[$file])
                && str_ends_with($normalizedFile, '/src/typephp/typephp_main_nano.cc'));
    }

    public function prepareFile(string $file): void
    {
        $previousPhase = $this->enterCompilerPhase(self::PHASE_PREPARE);
        try {
            $phpCode = $this->loadFile($file);
            $this->clearFileSymbolUses($this->file);
            $this->resetFile();
            $this->resetFunction();
            $this->resetMethod();
            $this->resetClass();
            $this->resetNamespace();

            $this->climate->info('prepare: ' . $this->getRelativePath($this->file));
            try {
                $ast = $this->getAstCache()->load($this->file, $phpCode);
            } catch (\PhpParser\Error $error) {
                $this->fatalPhpParserError($error);
            }

            $components = isset($ast[0]) ? $ast[0]->getAttribute('typephpAsyncRuntime', []) : [];
            if ($components !== []) {
                if (!$this->isBuildModeBin() || !$this->hasSapi('embed') || $this->isSapiBuild()) {
                    $this->fatalError($ast[0], 'Async operations require bin mode with the embed SAPI');
                }
                if ($this->isNanoPolicyMode() || $this->isWasiTarget()) {
                    $this->fatalError($ast[0], 'async requires the Zend runtime and Swoole');
                }
                foreach ($components as $component) {
                    $this->asyncComponents[$component] = true;
                }
            }

            $this->stubImportLibrary = $this->stubFile && $this->hasLibraryImportAnnotation($ast)
                ? $this->getExternalImportLibraryName($this->file)
                : '';
            if ($this->stubImportLibrary !== '') {
                $this->externalImportStubFiles[$this->file] = true;
            }
            if ($this->stubImportLibrary !== '' && !in_array($this->stubImportLibrary, $this->linkLibs, true)) {
                $this->linkLibs[] = $this->stubImportLibrary;
            }

            $traverser = new NodeTraverser();
            $traverser->addVisitor(new NameResolver(null, ['replaceNodes' => false]));
            $threads = new ThreadValidationVisitor(
                fn (Node $node, string $message) => $this->fatalError($node, $message),
            );
            $traverser->addVisitor($threads);
            $traverser->addVisitor(new KeywordMethodNameNormalizer());
            if ($this->isNanoPolicyMode()) {
                $traverser->addVisitor(new NanoSyntaxValidationVisitor(
                    fn (Node $node, string $message) => $this->fatalError($node, $message),
                ));
            }
            $traverser->addVisitor(new VoidCastValidationVisitor(
                fn (Node $node, string $message) => $this->fatalError($node, $message),
            ));
            $traverser->addVisitor(new Visitor(
                fn (Node $node, string $message) => $this->warning($node, $message),
                $this->file,
            ));
            $traverser->addVisitor(new ConstantExpressionValidationVisitor($this->phpVersion));
            $traverser->addVisitor(new RuntimeAttributeFactoryLowering(
                $this->file,
                fn (string $class, string $case): bool => $this->isDeclaredEnumCase($class, $case),
            ));
            try {
                $stmts = $this->requireStatementList($traverser->traverse($ast));
            } catch (\PhpParser\Error $error) {
                $this->fatalPhpParserError($error);
            }
            if ($threads->firstUse !== null) {
                if (!$this->isBuildModeBin() || !$this->hasSapi('embed') || $this->isSapiBuild()
                    || $this->isNanoPolicyMode() || $this->isWasiTarget()) {
                    $this->fatalError($threads->firstUse, 'Threads require bin mode with the Zend embed SAPI');
                }
                $this->usesThreads = true;
            }
            // Keep the resolved declaration AST until convert. Defaults and
            // constants are validated here, but their C++ expressions are not
            // generated until the complete symbol table is available.
            $this->preparedFileAsts[$this->file] = $stmts;
            $this->traitDeclarationsComposed = false;
            $this->declarationExpressionsFinalized = false;
            // The prepared class graph changed; override flags must be
            // re-finalized before the next conversion.
            $this->methodOverrideFlagsFinalized = false;
            $this->methodDispatchAnalysis = null;
            // CompilerTest and embedding users may invoke prepareFile()
            // directly instead of the project pipeline. Preserve same-file
            // forward Native references for that public entry path as well.
            $this->discoverNativeClassDeclarationsInAst($stmts);

            foreach ($stmts as $v) {
                if ($v instanceof Node\Stmt\Namespace_) {
                    $this->prepareNamespace($v);
                } elseif ($v instanceof Node\Stmt\Class_ || $v instanceof Node\Stmt\Enum_ || $v instanceof Node\Stmt\Trait_) {
                    $this->prepareClass($v);
                } elseif ($v instanceof Node\Stmt\Interface_) {
                    $this->parseInterface($v);
                } elseif ($v instanceof Node\Stmt\Function_) {
                    $this->prepareFunction($v);
                } elseif ($v instanceof Node\Stmt\Use_) {
                    $this->parseUse($v);
                } elseif ($v instanceof Node\Stmt\GroupUse) {
                    $this->parseGroupUse($v);
                } elseif ($v instanceof Node\Stmt\Const_) {
                    $this->parseConstDef($v);
                } elseif ($v instanceof Node\Stmt\Expression) {
                    $this->foundStrayCode($v);
                } elseif (!$v instanceof Node\Stmt\Declare_ && !$v instanceof Node\Stmt\Nop) {
                    $this->fatalError($v, 'Unsupported statement: ' . $v->getType());
                }
            }
            $this->findSymbolUsing($stmts);
        } finally {
            $this->restoreCompilerPhase($previousPhase);
        }
    }

    /**
     * Compose Trait declarations after every source file has been prepared.
     *
     * A Trait may be declared after the class that uses it, so composition
     * cannot be performed safely by prepareFile(). This intermediate phase
     * runs against the complete declaration graph and makes the composed
     * method/property/constant signatures visible before any function body is
     * converted. Expression lowering remains a convert-phase responsibility.
     *
     * @param list<string> $files
     */
    public function composeTraitDeclarations(array $files): void
    {
        if ($this->traitDeclarationsComposed) {
            return;
        }

        $previousPhase = $this->enterCompilerPhase(self::PHASE_COMPOSE);
        try {
            foreach ($files as $file) {
                $path = realpath($file);
                if ($path === false || !isset($this->preparedFileAsts[$path])) {
                    continue;
                }
                $this->loadFile($path);
                $this->resetFile();
                $this->resetFunction();
                $this->resetMethod();
                $this->resetClass();
                $this->resetNamespace();
                $this->composeTraitDeclarationStatementList($this->preparedFileAsts[$path]);
            }
            $this->traitDeclarationsComposed = true;
            // Trait methods are real methods of their consuming classes and
            // therefore change virtual-dispatch analysis.
            $this->methodOverrideFlagsFinalized = false;
            $this->methodDispatchAnalysis = null;
        } finally {
            $this->restoreCompilerPhase($previousPhase);
        }
    }

    /** @param array<Node\Stmt> $statements */
    private function composeTraitDeclarationStatementList(array $statements): void
    {
        foreach ($statements as $statement) {
            if ($statement instanceof Node\Stmt\Namespace_) {
                $this->resetClass();
                $this->resetMethod();
                $this->resetFunction();
                $this->resetNamespace();
                $this->namespace = $statement->name ? $this->parseIdentifier($statement->name) : '';
                $this->composeTraitDeclarationStatementList($statement->stmts);
                continue;
            }
            if ($statement instanceof Node\Stmt\Use_) {
                $this->parseUse($statement);
                continue;
            }
            if ($statement instanceof Node\Stmt\GroupUse) {
                $this->parseGroupUse($statement);
                continue;
            }
            if ($statement instanceof Node\Stmt\Class_
                || $statement instanceof Node\Stmt\Trait_
                || $statement instanceof Node\Stmt\Enum_
            ) {
                $this->resetClass();
                $this->class = $this->parseIdentifier($statement->name);
                $this->classDef = $this->getClass($this->getFullClassName());
                $this->composePreparedTraitDeclarations($statement);
            }
        }
    }

    /**
     * Translator supplies Trait AST composition; the declaration collector
     * owns the phase and source/namespace traversal.
     */
    protected function composePreparedTraitDeclarations(
        Node\Stmt\Class_|Node\Stmt\Trait_|Node\Stmt\Enum_ $class,
    ): void {
    }

    protected function fatalPhpParserError(\PhpParser\Error $error): never
    {
        $location = $this->file;
        if ($error->getStartLine() > 0) {
            $location .= ':' . $error->getStartLine();
        }
        $this->error($error->getRawMessage() . ' in ' . $location);
    }

    /**
     * Root parser output must remain a statement list after declaration
     * visitors have run. Validate that invariant before storing the AST.
     *
     * @param list<Node> $nodes
     * @return list<Node\Stmt>
     */
    private function requireStatementList(array $nodes): array
    {
        foreach ($nodes as $node) {
            if (!$node instanceof Node\Stmt) {
                throw new \LogicException('Root AST traversal produced a non-statement node: ' . $node->getType());
            }
        }
        return $nodes;
    }

    /**
     * Lower declaration-only constant expressions after every symbol is known.
     *
     * @param list<string> $files
     */
    public function finalizeDeclarationExpressions(array $files): void
    {
        $this->assertCompilerPhase(self::PHASE_CONVERT, 'declaration expression finalization');
        if ($this->declarationExpressionsFinalized) {
            return;
        }
        $previousCacheSitePass = $this->cacheSitePass;
        $this->cacheSitePass = 'declaration';
        try {
            foreach ($files as $file) {
                $path = realpath($file);
                if ($path === false || !isset($this->preparedFileAsts[$path])) {
                    continue;
                }
                $this->loadFile($path);
                $this->resetFile();
                $this->resetFunction();
                $this->resetMethod();
                $this->resetClass();
                $this->resetNamespace();
                $this->finalizeDeclarationStatementList($this->preparedFileAsts[$path]);
            }
        } finally {
            $this->cacheSitePass = $previousCacheSitePass;
        }
        $this->declarationExpressionsFinalized = true;
    }

    /** @param array<Node\Stmt> $statements */
    private function finalizeDeclarationStatementList(array $statements): void
    {
        foreach ($statements as $statement) {
            if ($statement instanceof Node\Stmt\Namespace_) {
                $this->resetClass();
                $this->resetMethod();
                $this->resetFunction();
                $this->resetNamespace();
                $this->namespace = $statement->name ? $this->parseIdentifier($statement->name) : '';
                $this->finalizeDeclarationStatementList($statement->stmts);
                continue;
            }
            if ($statement instanceof Node\Stmt\Use_) {
                $this->parseUse($statement);
                continue;
            }
            if ($statement instanceof Node\Stmt\GroupUse) {
                $this->parseGroupUse($statement);
                continue;
            }
            if ($statement instanceof Node\Stmt\Class_
                || $statement instanceof Node\Stmt\Trait_
                || $statement instanceof Node\Stmt\Enum_
            ) {
                $this->finalizeClassDeclarationExpressions($statement);
                continue;
            }
            if ($statement instanceof Node\Stmt\Interface_) {
                $this->finalizeInterfaceDeclarationExpressions($statement);
                continue;
            }
            if ($statement instanceof Node\Stmt\Function_) {
                $this->resetClass();
                $this->resetMethod();
                $this->finalizePreparedFunctionDefaults(
                    $statement,
                    $this->getFunction($this->getFunctionName($statement)),
                );
                continue;
            }
            if ($statement instanceof Node\Stmt\Const_) {
                $this->finalizeGlobalConstantExpressions($statement);
            }
        }
    }

    protected function finalizeClassDeclarationExpressions(
        Node\Stmt\Class_|Node\Stmt\Trait_|Node\Stmt\Enum_ $class,
    ): void {
        $this->resetClass();
        $this->class = $this->parseIdentifier($class->name);
        $this->classDef = $this->getClass($this->getFullClassName());
        // Stub classes do not pass through the normal class conversion checks.
        // Resolve parents here, after all source files have been prepared.
        if ($class instanceof Node\Stmt\Class_ && $this->classDef->extends !== '') {
            $parent = $this->getClassDef($this->classDef->extends);
            if ($parent?->nativeStub?->isCxxNative()) {
                $this->fatalError($class, "Class {$this->class} cannot extend final class {$this->classDef->extends}");
            }
            if ($this->classDef->nativeStub !== null) {
                if (!$parent?->nativeObject) {
                    $this->fatalError($class, 'A Native stub can only extend another Native class');
                }
                if ($parent->flags & Modifiers::FINAL) {
                    $this->fatalError($class, "Class {$this->class} cannot extend final class {$this->classDef->extends}");
                }
            }
        }
        foreach ($class->stmts as $statement) {
            if ($statement instanceof Node\Stmt\ClassConst) {
                foreach ($statement->consts as $constant) {
                    $name = $this->parseIdentifier($constant->name);
                    $this->finalizePreparedConstant(
                        $this->classDef->getConstant($name),
                        $constant->value,
                    );
                }
                continue;
            }
            if ($statement instanceof Node\Stmt\Property) {
                foreach ($statement->props as $property) {
                    $name = $this->parseIdentifier($property->name);
                    if ($property->default !== null && $this->classDef->hasProperty($name)) {
                        $this->finalizePreparedProperty(
                            $this->classDef->getProperty($name),
                            $property->default,
                        );
                    }
                }
                continue;
            }
            if ($statement instanceof Node\Stmt\EnumCase) {
                $this->finalizePreparedEnumCase($statement);
                continue;
            }
            if (!$statement instanceof Node\Stmt\ClassMethod) {
                continue;
            }
            $name = $this->getMethodName($statement);
            $this->resetMethod();
            $this->method = $name;
            $this->methodDef = $this->classDef->hasMethod($name)
                ? $this->classDef->getMethod($name)
                : ($this->classDef->hasAbstractMethod($name)
                    ? $this->classDef->getAbstractMethod($name)
                    : null);
            if ($this->methodDef !== null && $this->methodDef->functionDef !== null) {
                $this->finalizePreparedFunctionDefaults($statement, $this->methodDef->functionDef);
            }
        }
        if ($class instanceof Node\Stmt\Enum_) {
            $this->assertUniqueEnumBackingValues($class);
        }
    }

    /**
     * Reject duplicate backed values once every case expression has been
     * folded. Scanning the declaration AST preserves source order even when a
     * forward reference caused a later case to be evaluated recursively.
     */
    private function assertUniqueEnumBackingValues(Node\Stmt\Enum_ $enum): void
    {
        if ($this->classDef->enumBackingType === null) {
            return;
        }

        /** @var array<string, string> $firstCaseByValue */
        $firstCaseByValue = [];
        foreach ($enum->stmts as $statement) {
            if (!$statement instanceof Node\Stmt\EnumCase) {
                continue;
            }
            $caseName = $this->parseIdentifier($statement->name);
            $value = $this->classDef->enumCases[$caseName] ?? null;
            if (!is_int($value) && !is_string($value)) {
                throw new \LogicException(
                    "Enum case `{$this->classDef->getNamespacedName(false)}::{$caseName}` was not finalized",
                );
            }

            // Prefix the scalar type so numeric strings can never become
            // integer array keys or collide with integer backing values.
            $key = is_int($value) ? 'i:' . $value : 's:' . $value;
            if (array_key_exists($key, $firstCaseByValue)) {
                $enumName = $this->classDef->getNamespacedName(false);
                $firstCase = $firstCaseByValue[$key];
                $this->fatalError(
                    $statement,
                    "Duplicate value in enum {$enumName} for cases {$firstCase} and {$caseName}",
                );
            }
            $firstCaseByValue[$key] = $caseName;
        }
    }

    /**
     * Resolve a backed enum case to its final scalar after every declaration
     * and composed Trait member is known. The source expression is retained
     * only until this point; no unresolved expression may reach codegen.
     */
    private function finalizePreparedEnumCase(Node\Stmt\EnumCase $case): void
    {
        $name = $this->parseIdentifier($case->name);
        $enumName = $this->classDef->getNamespacedName(false);
        $backingType = $this->classDef->enumBackingType;

        if ($backingType === null) {
            if ($case->expr !== null) {
                $this->fatalError(
                    $case,
                    "Case `{$name}` of non-backed enum `{$enumName}` must not have a value",
                );
            }
            $this->classDef->enumCases[$name] = null;
            unset($this->classDef->enumCaseExpressions[$name]);
            return;
        }

        if ($case->expr === null) {
            $this->fatalError(
                $case,
                "Case `{$name}` of backed enum `{$enumName}` must have a value",
            );
        }

        // A recursive dependency may already have finalized this case while
        // another case expression was being evaluated.
        if (!isset($this->classDef->enumCaseExpressions[$name])) {
            return;
        }

        $this->classDef->enumCases[$name] = $this->evaluatePreparedEnumCaseBackingValue(
            $case,
            $this->classDef,
            $name,
        );
        unset($this->classDef->enumCaseExpressions[$name]);
    }

    /**
     * Translator supplies the constant-expression evaluator. Keeping the hook
     * here makes the prepare/compose/finalize phase boundary explicit.
     */
    protected function evaluatePreparedEnumCaseBackingValue(
        Node\Stmt\EnumCase $case,
        ClassDef $classDef,
        string $caseName,
    ): int|string {
        throw new \LogicException('Enum case constant-expression evaluator is not available');
    }

    private function finalizeInterfaceDeclarationExpressions(Node\Stmt\Interface_ $interface): void
    {
        $this->resetClass();
        $this->interface = $this->parseIdentifier($interface->name);
        $this->interfaceDef = $this->getInterface($this->getFullClassLikeName());
        foreach ($interface->stmts as $statement) {
            if ($statement instanceof Node\Stmt\ClassConst) {
                foreach ($statement->consts as $constant) {
                    $name = $this->parseIdentifier($constant->name);
                    $this->finalizePreparedConstant(
                        $this->interfaceDef->constants[$name],
                        $constant->value,
                    );
                }
                continue;
            }
            if (!$statement instanceof Node\Stmt\ClassMethod) {
                continue;
            }
            $name = $this->getMethodName($statement);
            $this->resetMethod();
            $this->method = $name;
            $this->methodDef = $this->interfaceDef->methods[strtolower($name)] ?? null;
            if ($this->methodDef !== null && $this->methodDef->functionDef !== null) {
                $this->finalizePreparedFunctionDefaults($statement, $this->methodDef->functionDef);
            }
        }
        $this->interface = '';
        $this->interfaceDef = null;
    }

    protected function finalizePreparedFunctionDefaults(
        Node\Stmt\Function_|Node\Stmt\ClassMethod $function,
        FunctionDef $functionDef,
    ): void {
        $this->resetFunction();
        $this->function = $this->parseIdentifier($function->name);
        $this->functionDef = $functionDef;
        foreach ($function->params as $index => $parameter) {
            if ($parameter->default === null || !isset($functionDef->argInfoList[$index])) {
                continue;
            }
            $argument = $functionDef->argInfoList[$index];
            $argument->default = '';
            $argument->arrayInitPlan = null;
            $this->lowerArgumentDefault($parameter, $argument);
        }
    }

    protected function finalizePreparedProperty(PropertyDef $property, Node\Expr $expression): void
    {
        $this->resetFunction();
        if ($this->classDef?->nativeStub !== null && !$property->isStatic()) {
            $this->nativeGlobalTypeResolver ??= new NativeGlobalTypeResolver($this->symbols->classes(), $this->constants);
            $resolver = $this->nativeGlobalTypeResolver;
            $scope = $this->getFullClassName();
            $canAccess = function (string $owner, int $flags, string $scope): bool {
                $this->recordSymbolUse($this->file, $this->getClassDependencySymbol($owner));
                return $this->checkAccessibleByClassName($owner, $flags, $scope);
            };
            $initializer = new NativeStubInitializer(
                static fn (Node\Expr $expr): mixed => $resolver->stubConstant($expr, $scope, $canAccess),
            );
            try {
                $property->default = $initializer->render(
                    $expression, $property->cxxType ?? $this->getNativeObjectPropertyType($property),
                );
            } catch (\Throwable $error) {
                $this->fatalError($expression, 'Invalid Native stub default: ' . $error->getMessage());
            }
            return;
        }
        $property->arrayInitPlan = null;
        $property->defaultInit = '';
        $property->defaultClean = '';
        if ($this->isNativeEnum($property->class) && $this->isNull($expression)) {
            $property->default = $this->nativeNull($property->class);
            return;
        }
        if ($this->nativeEnumDeclarations && $this->isNativeEnum($enum = $this->detectClassOfExpr($expression))
            && strcasecmp($enum, $property->class) !== 0) {
            $this->fatalError($expression, 'Native enum defaults require a matching Native enum property');
        }
        if ($expression instanceof Node\Expr\Array_) {
            $property->arrayInitPlan = $this->buildLiteralArrayInitPlan($expression);
            $property->default = $property->arrayInitPlan->expr;
        } else {
            $plan = $this->buildExpressionInitPlan($expression);
            $property->default = $plan->expr;
            $property->defaultInit = $plan->init;
            $property->defaultClean = $plan->clean;
        }
    }

    protected function finalizePreparedConstant(ConstantDef $constant, Node\Expr $expression): void
    {
        $this->beginSymbolUseCapture();
        try {
            $this->finalizePreparedConstantExpression($constant, $expression);
        } finally {
            $constant->dependencySymbols = $this->endSymbolUseCapture();
        }
    }

    private function finalizePreparedConstantExpression(ConstantDef $constant, Node\Expr $expression): void
    {
        $this->resetFunction();
        if ($this->nativeEnumDeclarations && $this->isNativeEnum($enum = $this->detectClassOfExpr($expression))
            && (!$this->classDef?->nativeEnum || strcasecmp($enum, $this->getFullClassName()) !== 0)) {
            $this->fatalError($expression, 'Native enum cases cannot be exported as Zend constants');
        }
        $constant->arrayExpr = '';
        $constant->value = $this->parseIdentifier($expression);
        $constant->loweredType = $this->getLoweredExpressionType($expression)
            ?? $this->detectLiteralConstantType($expression);
        // resetFunction() installed a fresh context, so the temporary counter
        // reflects only this constant's lowering — a structural record of
        // whether the value depends on prelude temporaries.
        $constant->hasMaterializedTemporaries = $this->context->tmpVarIndex > 0
            || $this->context->statements->hasBefore();
        if ($this->context->statements->hasBefore()) {
            if ($this->context->localVars) {
                $constant->arrayExpr .= $this->genScopeVarDecl();
            }
            $constant->arrayExpr .= $this->parseBeforeStmtLines();
        }
        $constant->codegenFinalized = true;
    }

    private function finalizeGlobalConstantExpressions(Node\Stmt\Const_ $statement): void
    {
        foreach ($statement->consts as $constant) {
            $name = $this->parseIdentifier($constant->name);
            if ($this->namespace !== '') {
                $name = $this->namespace . '\\' . $name;
            }
            $key = $this->escapeConstVar($name);
            if (!isset($this->constants[$key])) {
                continue;
            }
            $this->finalizeGlobalConstantValue($this->constants[$key], $constant->value);
        }
    }

    /** @param array<Node> $stmts */
    private function hasLibraryImportAnnotation(array $stmts): bool
    {
        foreach ($stmts as $stmt) {
            foreach ($stmt->getComments() as $comment) {
                if (preg_match('/@import-library\b/', $comment->getText()) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    private function hasNoExportAttribute(
        Node\Stmt\Function_|Node\Stmt\ClassMethod|Node\Stmt\ClassLike $node,
    ): bool
    {
        foreach ($node->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if (!$this->isRootCompileTimeAttribute($attribute, 'NoExport')) {
                    continue;
                }
                if ($attribute->args !== []) {
                    $this->fatalCompileTimeAttribute(
                        $node,
                        'NoExport',
                        'NoExport does not accept arguments',
                        $attribute,
                    );
                }
                return true;
            }
        }

        return false;
    }

    private function parseWasmExportAttribute(Node\Stmt\Function_|Node\Stmt\ClassMethod $node): ?string
    {
        foreach ($node->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if (!$this->isRootCompileTimeAttribute($attribute, 'WasmExport')) {
                    continue;
                }
                if ($node instanceof Node\Stmt\ClassMethod) {
                    $this->fatalCompileTimeAttribute(
                        $node,
                        'WasmExport',
                        'WasmExport can only be applied to named functions',
                        $attribute,
                    );
                }
                if (count($attribute->args) > 1) {
                    $this->fatalCompileTimeAttribute(
                        $node,
                        'WasmExport',
                        'WasmExport accepts at most one string name',
                        $attribute,
                    );
                }
                if ($attribute->args === []) {
                    return '';
                }
                $argument = $attribute->args[0];
                if ($argument->name !== null && strcasecmp($argument->name->toString(), 'name') !== 0) {
                    $this->fatalCompileTimeAttribute(
                        $node,
                        'WasmExport',
                        'WasmExport only accepts the named argument `name`',
                        $attribute,
                    );
                }
                if (!$argument->value instanceof Node\Scalar\String_) {
                    $this->fatalCompileTimeAttribute(
                        $node,
                        'WasmExport',
                        'WasmExport name must be a constant string',
                        $attribute,
                    );
                }
                $name = $argument->value->value;
                if ($name === '') {
                    $this->fatalCompileTimeAttribute(
                        $node,
                        'WasmExport',
                        'WasmExport name must not be empty',
                        $attribute,
                    );
                }
                return $name;
            }
        }

        return null;
    }

    private function isRootCompileTimeAttribute(Node\Attribute $attribute, string $name): bool
    {
        return strcasecmp($this->getResolvedPhpName($attribute->name), $name) === 0;
    }

    private function getResolvedPhpName(Node\Name $name): string
    {
        $resolvedName = $name->getAttribute('resolvedName')
            ?? $name->getAttribute('namespacedName')
            ?? $name;

        return ltrim($resolvedName->toString(), '\\');
    }

    protected function getExternalImportLibraryName(string $stubFile): string
    {
        $name = basename($stubFile, '.stub.php');
        $name = str_replace(['-', '*'], '_', $name);
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
            throw new SyntaxError('Invalid external import stub filename `' . basename($stubFile) . '`');
        }

        return $name;
    }

    /**
     * Collect per-file symbol dependencies used by declaration headers.
     *
     * @param NodeAbstract|array<Node> $ast
     */
    protected function findSymbolUsing(NodeAbstract|array $ast): void
    {
        // NodeFinder performs a complete recursive walk for every requested
        // node type. Collect the same category groups in one depth-first walk,
        // then process them in the historical order so dependency/header order
        // and stable-ID allocation remain reproducible.
        $groups = array_fill(0, 13, []);
        $nodes = is_array($ast) ? array_reverse(array_values($ast)) : [$ast];
        while ($nodes !== []) {
            $node = array_pop($nodes);
            if (!$node instanceof NodeAbstract) {
                continue;
            }

            $group = match (true) {
                $node instanceof Node\Expr\FuncCall => 0,
                $node instanceof Node\Expr\ConstFetch => 1,
                $node instanceof Node\Expr\StaticCall => 2,
                $node instanceof Node\Expr\StaticPropertyFetch => 3,
                $node instanceof Node\Expr\ClassConstFetch => 4,
                $node instanceof Node\Expr\New_ => 5,
                $node instanceof Node\Expr\Instanceof_ => 6,
                $node instanceof Node\FunctionLike => 7,
                $node instanceof Node\Stmt\Property => 8,
                $node instanceof Node\Stmt\ClassConst => 9,
                $node instanceof Node\Stmt\Catch_ => 10,
                $node instanceof Node\Attribute => 11,
                $node instanceof Node\Stmt\Global_ => 12,
                default => null,
            };
            if ($group !== null) {
                $groups[$group][] = $node;
            }

            $children = [];
            foreach ($node->getSubNodeNames() as $name) {
                $child = $node->{$name};
                if ($child instanceof NodeAbstract) {
                    $children[] = $child;
                    continue;
                }
                if (!is_array($child)) {
                    continue;
                }
                foreach ($child as $item) {
                    if ($item instanceof NodeAbstract) {
                        $children[] = $item;
                    }
                }
            }
            for ($index = count($children) - 1; $index >= 0; --$index) {
                $nodes[] = $children[$index];
            }
        }
        foreach ($groups as $nodesInGroup) {
            foreach ($nodesInGroup as $node) {
                $this->recordSymbolUsingNode($node);
            }
        }
    }

    protected function recordSymbolUsingNode(Node $node): void
    {
        if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
            // Internal functions do not participate in dependency management
            $resolvedName = $node->name->getAttribute('resolvedName')
                ?? $node->name->getAttribute('namespacedName')
                ?? $node->name;
            $funcName = strtolower($resolvedName->toString());
            if (!$this->isInternalFunction($funcName)) {
                $this->recordSymbolUse($this->file, $this->getFunctionDependencySymbol($funcName));
            }
            // An unqualified call in a namespace also searches the global
            // function table. Providers can be prepared later, so retain both
            // AST lookup candidates for headers and incremental invalidation.
            // Imports, qualified and namespace-relative names have no fallback.
            if ($node->name->isUnqualified()
                && !$node->name instanceof Node\Name\FullyQualified
                && !$node->name instanceof Node\Name\Relative
                && $node->name->getAttribute('resolvedName') === null
                && $node->name->getAttribute('namespacedName') instanceof Node\Name
            ) {
                $globalName = strtolower($node->name->toString());
                if (!$this->isInternalFunction($globalName)) {
                    $this->recordSymbolUse($this->file, $this->getFunctionDependencySymbol($globalName));
                }
            }
        } elseif ($node instanceof Node\Expr\ConstFetch) {
            $resolvedName = $node->name->getAttribute('resolvedName')
                ?? $node->name->getAttribute('namespacedName')
                ?? $node->name;
            $constantName = $resolvedName->toString();
            if (!in_array(strtolower($constantName), ['true', 'false', 'null'], true)) {
                $this->recordSymbolUse($this->file, $this->getConstantDependencySymbol($constantName));
            }
        } elseif (($node instanceof Node\Expr\StaticCall
                || $node instanceof Node\Expr\StaticPropertyFetch
                || $node instanceof Node\Expr\ClassConstFetch
                || $node instanceof Node\Expr\New_)
            && $node->class instanceof Node\Name
        ) {
            $resolvedClass = $node->class->getAttribute('resolvedName')
                ?? $node->class->getAttribute('namespacedName')
                ?? $node->class;
            $className = $resolvedClass->toString();
            if ($className !== 'self' && $className !== 'static') {
                $this->recordSymbolUse($this->file, $this->getClassDependencySymbol($className));
            }
        } elseif ($node instanceof Node\Expr\Instanceof_ && $node->class instanceof Node\Name) {
            $this->recordClassTypeDependency($node->class);
        } elseif ($node instanceof Node\FunctionLike) {
            $this->recordClassTypeDependency($node->getReturnType());
            foreach ($node->getParams() as $parameter) {
                $this->recordClassTypeDependency($parameter->type);
            }
        } elseif ($node instanceof Node\Stmt\Property) {
            $this->recordClassTypeDependency($node->type);
        } elseif ($node instanceof Node\Stmt\ClassConst) {
            $this->recordClassTypeDependency($node->type);
        } elseif ($node instanceof Node\Stmt\Catch_) {
            foreach ($node->types as $type) {
                $this->recordClassTypeDependency($type);
            }
        } elseif ($node instanceof Node\Attribute) {
            $this->recordClassTypeDependency($node->name);
        } elseif ($node instanceof Node\Stmt\Global_) {
            foreach ($node->vars as $variable) {
                if (!$variable instanceof Node\Expr\Variable || !is_string($variable->name)) {
                    continue;
                }
                $this->recordSymbolUse($this->file, $this->getGlobalDependencySymbol(
                    $this->escapeVarName($variable->name),
                ));
            }
        }
    }

    protected function recordClassTypeDependency(?NodeAbstract $type): void
    {
        if ($type instanceof Node\Name) {
            if ($type->isSpecialClassName()) {
                return;
            }
            $resolvedName = $type->getAttribute('resolvedName')
                ?? $type->getAttribute('namespacedName')
                ?? $type;
            $this->recordSymbolUse($this->file, $this->getClassDependencySymbol(
                $resolvedName->toString(),
            ));
            return;
        }
        if ($type instanceof Node\NullableType) {
            $this->recordClassTypeDependency($type->type);
            return;
        }
        if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            foreach ($type->types as $member) {
                $this->recordClassTypeDependency($member);
            }
        }
    }

    protected function prepareNamespace(Node\Stmt\Namespace_ $node): void
    {
        $this->resetClass();
        $this->resetMethod();
        $this->resetFunction();
        $this->resetNamespace();

        $this->namespace = $node->name ? $this->parseIdentifier($node->name) : '';
        foreach ($node->stmts as $v2) {
            if ($v2 instanceof Node\Stmt\Class_ || $v2 instanceof Node\Stmt\Enum_ || $v2 instanceof Node\Stmt\Trait_) {
                $this->prepareClass($v2);
            } elseif ($v2 instanceof Node\Stmt\Function_) {
                $this->prepareFunction($v2);
            } elseif ($v2 instanceof Node\Stmt\Use_) {
                $this->parseUse($v2);
            } elseif ($v2 instanceof Node\Stmt\GroupUse) {
                $this->parseGroupUse($v2);
            } elseif ($v2 instanceof Node\Stmt\Const_) {
                $this->parseConstDef($v2);
            } elseif ($v2 instanceof Node\Stmt\Interface_) {
                $this->parseInterface($v2);
            } elseif (!$v2 instanceof Node\Stmt\Nop) {
                $this->foundStrayCode($v2);
            }
        }
    }

    protected function parseParameterType(Node\Param $param, ArgInfo $argInfo, string $var): string
    {
        $this->markLateBoundTypeNodes($param->type);
        // Capture the late-bound parameter type keyword *before* resolveTypeDecl
        // runs, because resolveTypeDecl mutates the `self`/`static`/`parent` node
        // name to the declaring class when the method belongs to a trait.
        $typeKeyword = '';
        if ($param->type instanceof Node\Name) {
            $ptLower = strtolower($param->type->toString());
            if ($ptLower === 'self' || $ptLower === 'static' || $ptLower === 'parent') {
                $typeKeyword = $ptLower;
            }
        }
        [$type, $class] = $this->resolveTypeDecl($param->type, self::DECL_TYPE_OF_PARAM);
        $this->assertSupportedNativeObjectTypeNode($param->type, self::DECL_TYPE_OF_PARAM, $param);
        $nullableNative = $this->resolveNullableNativeObjectType($param->type, self::DECL_TYPE_OF_PARAM);
        if ($nullableNative !== null) {
            [$type, $class] = $nullableNative;
            $argInfo->nullable = true;
        }
        $argInfo->undeclared = $param->type === null;
        $argInfo->acceptsCallable = $param->type !== null
            && $this->typeNodeContainsCallable($param->type);
        if (
            $param->type !== null
            && !$param->type instanceof NullableType
            && !$param->type instanceof UnionType
            && !$param->type instanceof IntersectionType
        ) {
            $argInfo->explicitMixed = in_array(strtolower($this->parseIdentifier($param->type)), ['mixed', 'any'], true);
        }
        if ($class) {
            $argInfo->declaredClass = $class;
        }
        if ($class and !$this->hasInterface($class)) {
            $argInfo->class = $class;
        }
        // Record late-bound parameter type keywords so they can be re-resolved
        // to the consuming class when a trait method is flattened into a class.
        $argInfo->typeKeyword = $typeKeyword;
        if (!$param->byRef) {
            return $type;
        }

        // Nullable object references retain the existing Zend reference ABI:
        // aliases may replace the handle, so they cannot be fixed Object slots.
        if ($this->getNullableObjectTypeNode($param->type) !== null
            && !$this->isNativeObjectClass($class)) {
            $argInfo->class = '';
            return Type::REF;
        }

        // A precise scalar/string/array reference is represented by a C++ T&.
        // Nullable, union, variadic and defaulted reference parameters still
        // require a Zend reference because their active value/storage cannot
        // be represented by one fixed native ABI type.
        $referenceType = Type::getReferenceType($type);
        if (!$param->variadic
            && $param->default === null
            && !$param->type instanceof NullableType
            && !$param->type instanceof UnionType
            && !$param->type instanceof IntersectionType
            && $referenceType !== null
        ) {
            return $referenceType;
        }

        // The same five value families may still need the ordinary Zend
        // reference ABI when a default, nullable/union declaration, or
        // variadic collection prevents a single C++ T& signature.
        if ($referenceType !== null) {
            return Type::REF;
        }

        // Keep Native-object references on the ordinary reference ABI long
        // enough for assertNativeObjectFunctionSignature() to issue the more
        // precise Native-class diagnostic. They are still rejected before
        // code generation.
        if ($class !== '' && $this->isNativeObjectClass($class)) {
            return Type::REF;
        }

        // Object-like values already have identity/reference semantics. A PHP
        // reference would expose replacement of the strongly typed handle and
        // is deliberately unsupported by TypePHP.
        if ($class !== '' || (!in_array($type, [Type::VAR, Type::REF], true)
                && !$param->type instanceof NullableType
                && !$param->type instanceof UnionType
                && !$param->type instanceof IntersectionType
        )) {
            $this->fatalError($param, 'References are only supported for int, string, float, bool, array, mixed, or union types');
        }

        return Type::REF;
    }

    /**
     * @param $params array<Node\Param>
     */
    protected function parseParams(array $params, FunctionDef $functionDef): void
    {
        $list                          = [];
        $functionDef->argCountRequired = count($params);
        $lastRequiredIndex = -1;
        $lastRequiredName = '';
        $last = array_key_last($params);
        foreach ($params as $i => $param) {
            if (!$param->default && !$param->variadic) {
                $lastRequiredIndex = $i;
                if (is_string($param->var->name)) {
                    $lastRequiredName = $param->var->name;
                }
            }
        }

        foreach ($params as $i => $param) {
            if (!is_string($param->var->name)) {
                $this->fatalError($param, 'Parameter name must be a string');
            }
            $phpName = $param->var->name;
            $name = $this->escapeVarName($phpName);
            // Constructor property promotion syntax
            if ($param->isPromoted()) {
                if (!$this->classDef or !$this->methodDef or $this->methodDef->name !== '__construct') {
                    $this->fatalError($param, 'Promoted properties are not supported');
                }
                // A variadic parameter collects arguments into an array, so no
                // single value exists to promote into the property.
                if ($param->variadic) {
                    $this->fatalError($param, 'Cannot declare variadic promoted property');
                }
                $nullable = $param->type instanceof NullableType;
                // Promoted property defaults belong to the constructor parameter,
                // not to the property default table. The property itself must stay
                // uninitialized until __construct assigns it.
                $promotedProperty = $this->addClassProperty($phpName, $param->flags, $param->type, null, $nullable, $param, true);
            }
            if ($param->variadic) {
                if ($i !== $last) {
                    $this->fatalError($param, 'Variadic parameters must be the last parameter');
                }
            }
            if ($param->default && $i < $lastRequiredIndex) {
                $this->fatalError(
                    $param,
                    $this->getFunctionDisplayName($functionDef)
                    . '(): optional parameter `$' . $phpName . '` cannot be declared before required parameter `$'
                    . $lastRequiredName . '`'
                );
            }
            if ($this->method and $name === 'this_') {
                $this->fatalError($param, 'Cannot use `$this` as parameter of class method');
            }
            $argInfo = new ArgInfo();
            [$argInfo->stdContainer, $argInfo->typedArray] = $this->parseContainerDeclaration($param);
            if ($argInfo->typedArray !== null && $functionDef->generator) {
                $this->fatalError($param, 'Typed array parameters are not supported on generators');
            }
            if ($argInfo->stdContainer !== null && $functionDef->generator) {
                $this->fatalError($param, 'Std container parameters are not supported on generators');
            }
            $type = $this->parseParameterType($param, $argInfo, $name);
            if ($argInfo->typedArray !== null) {
                $type = $param->byRef ? Type::ARRAY_REF : Type::ARRAY;
                $argInfo->undeclared = false;
            }
            if ($argInfo->stdContainer !== null) {
                if ($this->isNativeObjectClass($argInfo->stdContainer['class'] ?? '')) {
                    if ($param->type !== null) {
                        $this->fatalError($param, 'Std containers holding Native objects cannot be declared as box');
                    }
                    $type = Type::stdContainerType($argInfo->stdContainer['kind']);
                } else {
                    $type = Type::VAR;
                }
                $argInfo->undeclared = false;
            }
            // Generic syntax lowers to an attribute. A Native container already
            // has an explicit C++ reference ABI even though the PHP type is absent.
            if ($this->stubFile && $this->stubImportLibrary === '' && !$param->type
                && !$this->isStdContainerType($type)
            ) {
                throw new \RuntimeException('No type for ' . $phpName);
            }
            $argInfo->name = $name;
            $argInfo->phpName = $phpName;
            $argInfo->type = $type;
            $argInfo->byRef = $param->byRef;
            $argInfo->variadic = $param->variadic;
            $argInfo->property = $param->isPromoted();
            $argInfo->callbackSignature = $this->parseCallbackSignature($param);
            $argInfo->immutable = CompileTimeAttribute::consume($param, 'Immutable');
            if ($argInfo->callbackSignature !== null && $functionDef->generator) {
                $this->fatalError($param, 'std::func parameters are not supported on generators');
            }
            if ($param->type === null || $this->typeDeclarationAllowsNull($param->type)) {
                $argInfo->nullable = $argInfo->stdContainer === null && $argInfo->typedArray === null;
            }
            if (($param->byRef && $param->type !== null && !Type::isTypedRefType($type))
                || $param->type instanceof NullableType
                || $param->type instanceof UnionType
                || $param->type instanceof IntersectionType
            ) {
                $typeInfo = $this->buildTypeCheckFromNode($param->type, $param->byRef);
                if (!empty($typeInfo['check']) && !$this->isNativeObjectClass($argInfo->declaredClass)) {
                    $argInfo->typeCheck = $typeInfo['check'];
                    $argInfo->typeStr = $typeInfo['typeStr'];
                    $argInfo->typeNode = $param->type;
                }
            }
            if ($param->variadic) {
                $list[] = Type::ARRAY . ' ' . $name;
            } else {
                $list[] = $this->genArgumentDeclaration($argInfo);
            }
            if ($param->default) {
                $argInfo->defaultExpr = $param->default;
                $argInfo->defaultValue = $param->default;
                if ($this->compilerPhase === self::PHASE_CONVERT) {
                    $this->lowerArgumentDefault($param, $argInfo);
                }
            } elseif ($param->variadic) {
                // A variadic parameter can be treated as an empty-array default value
                $argInfo->default = '{}';
                $argInfo->defaultType = Type::ARRAY;
                $argInfo->defaultValue = new Node\Expr\Array_();
            }
            $functionDef->argInfoList[] = $argInfo;
        }
        $functionDef->params = implode(', ', $list);
        $functionDef->argCountRequired = $lastRequiredIndex + 1;
    }

    protected function lowerArgumentDefault(Node\Param $param, ArgInfo $argInfo): void
    {
        if ($param->default === null) {
            return;
        }
        $this->beginSymbolUseCapture();
        try {
            $this->lowerArgumentDefaultExpression($param, $argInfo);
        } finally {
            $argInfo->defaultDependencySymbols = $this->endSymbolUseCapture();
        }
    }

    private function lowerArgumentDefaultExpression(Node\Param $param, ArgInfo $argInfo): void
    {
        if ($this->nativeEnumDeclarations && $this->isNativeEnum($enum = $this->detectClassOfExpr($param->default))
            && strcasecmp($enum, $argInfo->declaredClass ?: $argInfo->class) !== 0) {
            $this->fatalError($param, 'Native enum defaults require a matching Native enum parameter');
        }
        $arrayInitPlan = $param->default instanceof Node\Expr\Array_
            ? $this->withoutLocalClassEntryHoisting(
                fn (): ArrayInitPlan => $this->buildLiteralArrayInitPlan($param->default),
            )
            : null;
        $argInfo->arrayInitPlan = $arrayInitPlan;
        if ($param->byRef) {
            $argInfo->defaultType = Type::REF;
            if ($this->isEmptyArray($param->default)) {
                $argInfo->default = 'php::getEmptyArrayRef()';
                return;
            }
            if ($this->isNull($param->default)) {
                $argInfo->default = 'nullptr';
                return;
            }
            $value = $arrayInitPlan?->expr ?? $this->parseParamDefaultValue($param->default);
            $argInfo->default = 'php::newReference(' . $value . ')';
            return;
        }
        $argInfo->default = $arrayInitPlan?->expr ?? $this->parseParamDefaultValue($param->default);
        $argInfo->defaultType = $this->getLoweredExpressionType($param->default);
    }

    protected function getFunctionDisplayName(FunctionDef $functionDef): string
    {
        if ($this->class) {
            return $this->class . '::' . $functionDef->name;
        }
        return $functionDef->getNamespacedName();
    }

    /**
     * self/parent/static in named declarations are resolved against the
     * lexical class-like scope. Closures are intentionally excluded: PHP lets
     * an otherwise global closure acquire such a scope through bindTo().
     */
    private function validateClassScopeTypeKeywords(?NodeAbstract $type, bool $classScope, bool $hasParent): void
    {
        if ($type === null) {
            return;
        }
        if ($type instanceof NullableType) {
            $this->validateClassScopeTypeKeywords($type->type, $classScope, $hasParent);
            return;
        }
        if ($type instanceof UnionType || $type instanceof IntersectionType) {
            foreach ($type->types as $member) {
                $this->validateClassScopeTypeKeywords($member, $classScope, $hasParent);
            }
            return;
        }
        if (!$type instanceof Node\Name) {
            return;
        }

        $name = strtolower($type->toString());
        if (!in_array($name, ['self', 'parent', 'static'], true)) {
            return;
        }
        if (!$classScope) {
            $this->fatalError($type, "Cannot use \"{$name}\" when no class scope is active");
        }
        if ($name === 'parent' && !$hasParent) {
            $this->fatalError($type, 'Cannot use "parent" when current class scope has no parent');
        }
    }

    private function currentClassScopeHasParent(): bool
    {
        // A trait does not know its eventual parent during preprocessing; PHP
        // therefore permits parent in the trait and validates it when used.
        return $this->classDef !== null
            && ($this->classDef->extends !== '' || $this->classDef->trait !== null);
    }

    protected function parseFunctionDecl(Node\Stmt\Function_|Node\Stmt\ClassMethod $v): FunctionDef
    {
        // Local stubs define C++ native functions and require an explicit ABI return type.
        // Generated external stubs may preserve an untyped PHP declaration as php::Var.
        if ($this->stubFile && $this->stubImportLibrary === '' && !$v->returnType) {
            // The following magic methods must not declare a return type: __construct()/__destruct()/__clone()
            if (($this->method and !in_array($this->method, ['__construct', '__destruct', '__clone'])) or !$this->method) {
                $name = $this->class ? $this->class . '::' . $v->name : $v->name;
                $this->fatalError($v, 'The return type of the function `' . $name . '` must be specified');
            }
        }
        if ($this->method and $v->returnType !== null) {
            $methodName = $this->class . '::' . $this->method;
            if (in_array($this->method, ['__construct', '__destruct'], true)) {
                $this->fatalError($v, 'Method `' . $methodName . '()` cannot declare a return type');
            }
            if ($this->method === '__clone'
                and (!$v->returnType instanceof Node\Identifier or strtolower($v->returnType->name) !== 'void')) {
                $this->fatalError($v, 'Method `' . $methodName . '()` return type must be void when declared');
            }
        }

        $classScope = $v instanceof Node\Stmt\ClassMethod;
        $hasParent = $classScope && $this->currentClassScopeHasParent();
        $this->validateClassScopeTypeKeywords($v->returnType, $classScope, $hasParent);
        foreach ($v->params as $param) {
            $this->validateClassScopeTypeKeywords($param->type, $classScope, $hasParent);
        }

        $fnName = $this->parseIdentifier($v->name);
        $this->markLateBoundTypeNodes($v->returnType);
        // Capture the late-bound return type keyword *before* resolveTypeDecl runs,
        // because resolveTypeDecl mutates the `self`/`static`/`parent` node name to
        // the declaring class when the method belongs to a trait.
        $returnTypeKeyword = '';
        if ($v->returnType instanceof Node\Name) {
            $rtLower = strtolower($v->returnType->toString());
            if ($rtLower === 'self' || $rtLower === 'static' || $rtLower === 'parent') {
                $returnTypeKeyword = $rtLower;
            }
        }
        [$returnType, $class] = $this->resolveTypeDecl($v->returnType, self::DECL_TYPE_OF_RETURN);
        $this->assertSupportedNativeObjectTypeNode($v->returnType, self::DECL_TYPE_OF_RETURN, $v);
        $nullableNativeReturn = $this->resolveNullableNativeObjectType(
            $v->returnType,
            self::DECL_TYPE_OF_RETURN,
        );
        if ($nullableNativeReturn !== null) {
            [$returnType, $class] = $nullableNativeReturn;
        }
        // Constructor, destructor, and clone methods cannot have a return value
        if ($this->method and in_array($this->method, ['__construct', '__destruct', '__clone'])) {
            $returnType = Type::VOID;
        }

        $functionDef = new FunctionDef($fnName, $returnType, $this->namespace);
        $functionDef->nativeOnly = $v instanceof Node\Stmt\Function_ && NativeClassAttributeLowering::isNative($v);
        if ($functionDef->nativeOnly && !$this->namespace && strcasecmp($fnName, self::ENTRY_FUNCTION) === 0) {
            $this->fatalCompileTimeAttribute($v, 'Native', 'main() cannot be #[Native] because it initializes the Zend call stack');
        }
        $functionDef->mustUse = (bool) $v->getAttribute(FunctionAttributeLowering::MUST_USE_ATTRIBUTE, false);
        $functionDef->immutable = (bool) $v->getAttribute(FunctionAttributeLowering::IMMUTABLE_ATTRIBUTE, false);
        $functionDef->overrideRequired = (bool) $v->getAttribute(FunctionAttributeLowering::OVERRIDE_ATTRIBUTE, false);
        $functionDef->hot = (bool) $v->getAttribute(FunctionAttributeLowering::HOT_ATTRIBUTE, false);
        $functionDef->cold = (bool) $v->getAttribute(FunctionAttributeLowering::COLD_ATTRIBUTE, false);
        $wasmExportName = $this->parseWasmExportAttribute($v);
        $functionDef->wasmExport = $wasmExportName !== null;
        $functionDef->wasmExportName = $wasmExportName ?? '';
        if ($functionDef->mustUse && $returnType === Type::VOID) {
            $this->fatalCompileTimeAttribute(
                $v,
                'MustUse',
                'MustUse cannot be applied to a function or method returning void',
            );
        }
        $functionDef->exported = !($this->classDef?->exported === false || $this->hasNoExportAttribute($v));
        $functionDef->returnClass = $class;
        $functionDef->returnNullable = $nullableNativeReturn !== null
            || $this->typeDeclarationAllowsNull($v->returnType);
        $functionDef->returnTypeStr = $v->returnType === null
            ? ''
            : $this->typeCheckNodeToString($v->returnType);
        // Record late-bound return type keywords so they can be re-resolved to
        // the consuming class when a trait method is flattened into a class.
        $functionDef->returnTypeKeyword = $returnTypeKeyword;
        $functionDef->stub = $this->stubFile;
        $functionDef->importLibrary = $this->stubImportLibrary;
        $functionDef->returnTypeUndeclared = $v->returnType === null;
        $functionDef->returnsByRef = $v->byRef;
        if ($this->containsYield($v)) {
            if ($functionDef->nativeOnly) {
                $this->fatalError($v, 'Native functions cannot be generators because yield requires a Zend closure');
            }
            $this->prepareGeneratorFunction($v, $functionDef);
        }

        if (!$functionDef->generator
            && !$this->isNativeObjectClass($functionDef->returnClass)
            && ($v->returnType instanceof NullableType
                || $v->returnType instanceof UnionType
                || $v->returnType instanceof IntersectionType)) {
            $typeInfo = $this->buildTypeCheckFromNode($v->returnType);
            if (!empty($typeInfo['check'])) {
                $functionDef->returnTypeCheck = $typeInfo['check'];
                $functionDef->returnTypeNode = $v->returnType;
            }
        }

        $this->prepareContainerReturn($v, $functionDef);
        $this->prepareCallbackReturn($v, $functionDef);
        $multiReturn = !$this->method && !$functionDef->containerReturn ? $this->getOptimizableMultiReturn($v, $functionDef) : null;
        if ($multiReturn !== null) {
            $functionDef->multiReturnCount = count($multiReturn->items);
            // The fixed tuple is an internal ABI detail. PHP and ordinary native
            // callers continue to observe an array return value.
            $functionDef->returnType = Type::ARRAY;
        }

        $this->parseParams($v->params, $functionDef);
        if ($v instanceof Node\Stmt\Function_ && !$this->bigintTypes && !$this->decimalTypes
            && !$functionDef->stub && $functionDef->returnType === Type::VOID
            && count($v->params) === 1 && $v->params[0]->byRef && !$v->params[0]->type
            && !$v->params[0]->variadic) {
            $functionDef->integerReferenceUpdate = IntegerReferenceUpdate::detect($v->stmts, $v->params[0]);
        }
        if ($v instanceof Node\Stmt\Function_ && !$functionDef->stub && !$functionDef->generator && !$v->byRef) {
            $functionDef->throwFactory = $this->canSplitThrowFactory($v, $functionDef);
            $functionDef->integerLookupLeaf = $this->isIntegerLookupLeaf($v, $functionDef);
            $functionDef->stringLengthLeaf = $this->isStringLengthLeaf($v, $functionDef);
            $functionDef->indexReferenceUpdate = IntegerReferenceUpdate::detectIndex($v, $functionDef);
            $functionDef->arrayReferenceOperation = $this->detectArrayReferenceOperation($v, $functionDef);
            if (!$v->attrGroups && $functionDef->returnType === Type::VOID && in_array(count($v->params), [1, 2], true)
                && $v->params[0]->byRef && !($v->params[1]->byRef ?? false)) {
                $plain = true;
                foreach ($v->params as $param) {
                    if ($param->variadic || $param->default || $param->attrGroups
                        || !$param->type instanceof Node\Identifier || $param->type->toLowerString() !== 'int') {
                        $plain = false;
                        break;
                    }
                }
                if ($plain) {
                    $functionDef->walkReferenceUpdate = IntegerReferenceUpdate::detect($v->stmts, $v->params[0]);
                    if (isset($v->params[1])) {
                        $functionDef->integerParameterUpdate = IntegerReferenceUpdate::operation(
                            $v->stmts, $v->params[0], $v->params[1]
                        );
                    }
                }
            }
            $functionDef->staticIntegerLookup = $this->staticIntegerLookup($v, $functionDef);
            $functionDef->integerLeafCallback = $this->canCallPackedLeaf($v, $functionDef);
            if ($functionDef->integerLeafCallback && $functionDef->returnType === Type::VAR) {
                $body = $v->stmts[0]->expr;
                if ($body instanceof Node\Expr\BinaryOp && $body->left instanceof Node\Expr\Variable
                    && $body->right instanceof Node\Expr\Variable) {
                    $positions = $this->getFunctionArgNameIndex($functionDef);
                    $functionDef->integerBinaryLeaf = [
                        $body->getOperatorSigil(), $positions[$body->left->name], $positions[$body->right->name],
                    ];
                }
            }
            foreach ($functionDef->argInfoList as $argument) {
                if (!$argument->byRef && !$argument->variadic && $argument->declaredClass !== '' && $argument->phpName !== '') {
                    $argument->borrowedNativeFields = NativeObjectStackPromotionAnalyzer::borrowedFields(
                        $v->stmts,
                        $argument->phpName,
                    );
                }
            }
        }
        $this->assertNativeObjectFunctionSignature($v, $functionDef);
        if ($functionDef->generator
            && ($this->classDef?->nativeObject || $this->functionUsesNativeObject($functionDef))
        ) {
            // FiberGenerator lowers the body to a Zend Closure and captures all
            // parameters through php::Args. Native pointers deliberately have
            // no zval representation, and a Native method's `this` cannot be
            // bound to that Closure either.
            $this->fatalError(
                $v,
                'Generator functions cannot accept, capture, or return Native objects',
            );
        }

        if ($this->classDef !== null
            && !$this->classDef->nativeObject
            && strtolower($fnName) === '__construct'
            && $this->functionUsesNativeObject($functionDef)
        ) {
            $this->fatalError($v, 'Zend-backed constructors cannot accept or return native objects');
        }

        // The main function must return void and take either no parameters or the two parameters argc and argv
        if (!$this->class and !$this->namespace and $fnName === self::ENTRY_FUNCTION) {
            if (count($v->params) > 0) {
                if (count($v->params) != 2) {
                    $this->fatalError($v, 'The parameters of the main function must be `(int $argc, array $argv)`.');
                }
                if ($returnType !== Type::VOID) {
                    $this->fatalError($v, 'main function must return void');
                }
                if (!$this->checkArgType($functionDef->argInfoList[0]->type, Type::INT)) {
                    $this->fatalError($v, 'The first parameter of the main function must be of type `int`.');
                }
                if (!$this->checkArgType($functionDef->argInfoList[1]->type, Type::ARRAY)) {
                    $this->fatalError($v, 'The second parameter of the main function must be of type `array`.');
                }
            }
        }

        return $functionDef;
    }

    private function getOptimizableMultiReturn(
        Node\Stmt\Function_|Node\Stmt\ClassMethod $function,
        FunctionDef $functionDef,
    ): ?Node\Expr\Array_
    {
        if ($functionDef->stub || $functionDef->generator || $functionDef->returnsByRef
            || ($functionDef->returnType !== Type::ARRAY && !$functionDef->returnTypeUndeclared)
            || !$function->stmts) {
            return null;
        }

        $return = $function->stmts[array_key_last($function->stmts)] ?? null;
        if (!$return instanceof Node\Stmt\Return_ || !$return->expr instanceof Node\Expr\Array_
            || count($return->expr->items) < 2) {
            return null;
        }

        $returns = (new NodeFinder())->findInstanceOf($function->stmts, Node\Stmt\Return_::class);
        if (count($returns) !== 1) {
            return null;
        }

        foreach ($return->expr->items as $item) {
            if ($item->key !== null || $item->unpack || $item->byRef) {
                return null;
            }
            $value = $item->value;
            if (($value instanceof Node\Expr\Variable && is_string($value->name))
                || $value instanceof Node\Scalar
                || $value instanceof Node\Expr\ConstFetch) {
                continue;
            }
            return null;
        }
        return $return->expr;
    }

    protected function prepareFunction(Node\Stmt\ClassMethod|Node\Stmt\Function_ $v): void
    {
        $this->resetFunction();
        $this->function = $this->parseIdentifier($v->name);
        $name = $this->getFunctionName($v);
        if ($this->hasFunction($name)) {
            $existing = $this->getFunction($name);
            $currentIsMethod = $this->methodDef !== null;
            if ($existing->method !== $currentIsMethod) {
                $currentDisplayName = $currentIsMethod
                    ? $this->classDef->getNamespacedName(false) . '::' . $this->function
                    : ltrim($this->namespace . '\\' . $this->function, '\\');
                $existingDisplayName = $existing->displayName !== ''
                    ? $existing->displayName
                    : $existing->getNamespacedName();
                $existingLocation = $existing->sourceFile !== ''
                    ? " (previously declared in {$existing->sourceFile}:{$existing->startLine})"
                    : '';
                $this->fatalError(
                    $v,
                    "C++ symbol collision: `{$existingDisplayName}()` and `{$currentDisplayName}()` "
                    . "both map to `" . self::PREFIX . "{$name}`{$existingLocation}; rename one of them",
                );
            }
            $this->fatalError($v, "Duplicate function `{$name}`");
        }
        // Forbid redefining built-in functions
        if (!$this->methodDef and $this->isInternalFunction($name)) {
            $this->fatalError($v, "The function `{$name}` is a built-in function and cannot be redefined");
        }
        $functionDef = $this->parseFunctionDecl($v);
        $functionDef->attributeFactory = (bool) $v->getAttribute(
            RuntimeAttributeFactoryLowering::FACTORY_FUNCTION_ATTRIBUTE,
            false,
        );
        if ($functionDef->attributeFactory) {
            $functionDef->exported = false;
            $functionDef->attributeFactoryScope = (string) $v->getAttribute(
                RuntimeAttributeFactoryLowering::FACTORY_SCOPE_ATTRIBUTE,
                '',
            );
        }
        $functionDef->sourceFile = $this->file;
        $functionDef->startLine = $v->getStartLine();
        $functionDef->method = $this->methodDef !== null;
        $functionDef->declaringClass = $functionDef->method
            ? $this->classDef->getNamespacedName(false)
            : '';
        $functionDef->displayName = $functionDef->method
            ? $this->classDef->getNamespacedName(false) . '::' . $functionDef->name
            : $functionDef->getNamespacedName();
        $this->addFunction($name, $functionDef);
        $this->registerSymbolDeclaration($this->file, $this->getNativeFunctionDependencySymbol($name));
        if (!$functionDef->method) {
            $this->registerSymbolDeclaration($this->file, $this->getFunctionDependencySymbol(
                $functionDef->getNamespacedName(),
            ));
        }
        if ($this->methodDef) {
            $this->methodDef->functionDef = $functionDef;
        }
    }

    protected function prepareClass(Node\Stmt\Class_|Node\Stmt\Trait_|Node\Stmt\Enum_ $class): string
    {
        $this->resetClass();
        $this->class = $this->parseIdentifier($class->name);
        $fullClassName = $this->getFullClassName();
        $fullClassNameLower = strtolower($fullClassName);

        if ($class instanceof Node\Stmt\Class_) {
            $flags = $class->flags;
        } elseif ($class instanceof Node\Stmt\Enum_) {
            // PHP lowers every enum declaration as ZEND_ACC_ENUM | ZEND_ACC_FINAL.
            // Keep the compiler model equally final for inheritance checks and
            // only-safe-when-final static dispatch decisions.
            $flags = Modifiers::PUBLIC | Modifiers::FINAL;
        } else {
            $flags = Modifiers::PUBLIC;
        }
        if (in_array($fullClassNameLower, self::BUILTIN_CLASS_NAMES, true)) {
            $this->fatalError($class, $fullClassName . ' is a built-in type');
        }
        $classDependencySymbol = $this->getClassDependencySymbol($fullClassNameLower);
        if ($this->getSymbolDeclarationFile($classDependencySymbol) !== null) {
            $this->fatalError($class, "Duplicate class `{$fullClassName}`");
        }
        // Dynamic properties are forbidden on readonly classes and enums.
        // every property of a readonly class is readonly and declared, so
        // Zend rejects the attribute at compile time.
        if (($class instanceof Node\Stmt\Class_ && ($flags & Modifiers::READONLY))
            || $class instanceof Node\Stmt\Enum_
        ) {
            foreach ($class->attrGroups as $group) {
                foreach ($group->attrs as $attribute) {
                    if (strcasecmp($this->getResolvedPhpName($attribute->name), 'AllowDynamicProperties') === 0) {
                        $this->fatalError(
                            $attribute,
                            $class instanceof Node\Stmt\Enum_
                                ? "Cannot apply #[AllowDynamicProperties] to enum `{$fullClassName}`"
                                : "Cannot apply #[AllowDynamicProperties] to readonly class `{$fullClassName}`",
                        );
                    }
                }
            }
        }

        $stub = null;
        if ($class instanceof Node\Stmt\Class_) {
            try {
                $stub = NativeStubDeclaration::analyze($class, $this->stubFile);
                $stub?->resolveHeaders($class, $this->file);
            } catch (CompileTimeAttributeError $error) {
                $this->fatalCompileTimeAttribute(
                    $error->target, $error->attribute ?? 'Native', $error->getMessage(), $error->attributeSource,
                );
            }
            foreach (['CxxExtends', 'CxxInclude'] as $attribute) {
                if ($stub === null && ($source = CompileTimeAttribute::find($class, $attribute))) {
                    $this->fatalCompileTimeAttribute($class, $attribute, "$attribute requires a class in .stub.php", $source);
                }
            }
        }
        $this->classDef = new ClassDef($this->class, $stub?->flags ?? $flags, $this->namespace);
        $this->classDef->nativeStub = $stub;
        $this->classDef->allowsDynamicProperties = CompileTimeAttribute::has($class, 'AllowDynamicProperties');
        $this->classDef->sourceFile = $this->file;
        $native = NativeClassAttributeLowering::isNative($class);
        $this->classDef->nativeObject = $native && $class instanceof Node\Stmt\Class_;
        $this->classDef->nativeEnum = $native && $class instanceof Node\Stmt\Enum_;
        if ($this->classDef->nativeEnum) {
            $this->nativeEnumDeclarations[$fullClassNameLower] = $fullClassName;
            $this->nativeClassDeclarations[$fullClassNameLower] = $fullClassName;
        }
        $this->classDef->exported = !$this->hasNoExportAttribute($class);
        if ($native && $this->stubFile && $stub === null) {
            $this->fatalCompileTimeAttribute(
                $class,
                'Native',
                'Native enums cannot be declared in .stub.php',
            );
        }
        if ($native
            && $this->classDef->exported
            && $this->isBuildModeLib()
            && !$this->isWasiTarget()
        ) {
            $this->fatalCompileTimeAttribute(
                $class,
                'Native',
                "Native class `{$fullClassName}` cannot be exported through a library stub; mark it with #[NoExport]",
            );
        }
        $this->classDef->methodsForTarget = $this->parseMethodsForTarget($class);
        $this->addClass($fullClassName, $this->classDef);

        if (!empty($class->extends)) {
            $this->parentClass = $this->getNamespacedClassName($this->parseIdentifier($class->extends));
            $parentClassLower = strtolower($this->parentClass);
            if ($parentClassLower === $fullClassNameLower) {
                $this->fatalError($class, "Class {$fullClassName} cannot extend itself");
            }
            $this->symbols->setParent($fullClassNameLower, $parentClassLower);
            $this->classSubClasses[$parentClassLower][] = $fullClassNameLower;
            if (!$this->isInternalClass($parentClassLower)) {
                $this->recordSymbolUse($this->file, $this->getClassDependencySymbol($parentClassLower));
            }
            $this->classDef->extends = $this->parentClass;
            // Whether it inherits from an internal class
            $this->classDef->inheritedFromInternalClass = $this->isInternalClass($parentClassLower);
        }

        if ($class instanceof Node\Stmt\Enum_) {
            $this->classDef->enum = true;
            if ($class->scalarType !== null) {
                $backingType = strtolower($class->scalarType->name);
                if ($backingType !== 'int' && $backingType !== 'string') {
                    $this->fatalError(
                        $class->scalarType,
                        "Enum backing type must be int or string, {$class->scalarType->name} given",
                    );
                }
                $this->classDef->enumBackingType = $backingType;
            }
        }
        if (!$class instanceof Node\Stmt\Trait_) {
            $this->classDef->implements = $this->parseImplements($class->implements);
            $this->assertEnumAndUnitEnumInterfaceRules($class);
        } else {
            $this->classDef->trait = $class;
            // Trait members are compiled later in the consuming class, but
            // names inside them retain the lexical imports of the trait
            // declaration.
            $this->classDef->traitUseNamespaces = $this->useNamespaces;
            $this->classDef->traitUseAliases = $this->useAliases;
            $this->classDef->traitUseFunctions = $this->useFunctions;
            $this->classDef->traitUseConstants = $this->useConstants;
        }
        $this->registerSymbolDeclaration($this->file, $classDependencySymbol);

        if ($class instanceof Node\Stmt\Class_) {
            $generatedPrinter = null;
            $generatedArrayable = null;
            foreach ($class->getMethods() as $method) {
                if ($method->getAttribute(PrinterLowering::GENERATED_ATTRIBUTE)) {
                    $generatedPrinter = $method;
                }
                if ($method->getAttribute(ArrayableLowering::GENERATED_ATTRIBUTE)) {
                    $generatedArrayable = $method;
                }
            }
            if ($generatedPrinter !== null) {
                $this->classDef->printerGenerated = true;
                $this->classDef->printerFields = $generatedPrinter->getAttribute(PrinterLowering::FIELDS_ATTRIBUTE);
                $properties = $this->classDef->printerFields
                    ?? [...$this->parentPublicProperties($this->classDef->extends), ...ClassFieldSelection::ownPublicProperties($class)];
                PrinterLowering::rebuildGeneratedMethod(
                    $class,
                    $properties,
                    $this->classDef->printerFields,
                    $this->classStringProperties($this->classDef),
                );
            }
            if ($generatedArrayable !== null) {
                $this->classDef->arrayableGenerated = true;
                $this->classDef->arrayableFields = $generatedArrayable->getAttribute(ArrayableLowering::FIELDS_ATTRIBUTE);
                $properties = $this->classDef->arrayableFields
                    ?? [...$this->parentPublicProperties($this->classDef->extends), ...ClassFieldSelection::ownPublicProperties($class)];
                ArrayableLowering::rebuildGeneratedMethod(
                    $class,
                    $properties,
                    $this->classDef->arrayableFields,
                );
            }
        }

        // Property defaults may reference class constants declared later in the
        // class body. Collect every constant first so default-value validation
        // is independent of declaration order, matching PHP's class semantics.
        foreach ($class->stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\ClassConst) {
                $this->parseClassConstDef($stmt);
            }
        }

        $code = '';
        foreach ($class->stmts as $v) {
            if ($v instanceof Node\Stmt\ClassConst || $v instanceof Node\Stmt\Nop) {
                continue;
            }
            if ($stub !== null && $v instanceof Node\Stmt\ClassMethod && $v->stmts) {
                $this->fatalError($v, 'Native stub methods must have empty bodies');
            }
            if ($v instanceof Node\Stmt\Property) {
                if ($this->classDef->enum) {
                    $this->fatalError($v, "Enum {$fullClassName} cannot include properties");
                }
                $this->parseClassPropertyDef($v);
                continue;
            }
            if ($v instanceof Node\Stmt\TraitUse) {
                $this->prepareTraitUse($v);
                continue;
            }
            if ($v instanceof Node\Stmt\EnumCase) {
                $caseName = $this->parseIdentifier($v->name);
                if (array_key_exists($caseName, $this->classDef->enumCases)
                    || $this->classDef->hasConstant($caseName)
                ) {
                    $enumName = $this->classDef->getNamespacedName(false);
                    $this->fatalError($v, "Cannot redefine class constant {$enumName}::{$caseName}");
                }
                // Keep every backing expression until declaration
                // finalization. Literal values also seed enumCases for
                // declaration consumers, but code generation only accepts
                // values finalized after the complete symbol graph exists.
                $this->classDef->enumCases[$caseName] =
                    $v->expr instanceof Node\Scalar\Int_ || $v->expr instanceof Node\Scalar\String_
                        ? $v->expr->value
                        : null;
                if ($v->expr !== null) {
                    $this->classDef->enumCaseExpressions[$caseName] = $v->expr;
                }
                continue;
            }
            if ($v instanceof Node\Stmt\ClassMethod) {
                $this->prepareClassMethod($v, $class);
                continue;
            }
            if ($v instanceof Node\Stmt\Expression) {
                $this->foundStrayCode($v);
                continue;
            }
            $this->unsupportedSyntax($v);
        }

        // Trait members are later injected into the consuming class for stub
        // generation. Fully qualify every declared class type while the
        // trait's own namespace/import context is still active.
        if ($class instanceof Node\Stmt\Trait_) {
            foreach ($class->stmts as $v) {
                if ($v instanceof Node\Stmt\ClassMethod) {
                    $v->returnType = $this->upgradeToFullyQualifiedName($v->returnType);
                    foreach ($v->params as $param) {
                        $param->type = $this->upgradeToFullyQualifiedName($param->type);
                    }
                } elseif ($v instanceof Node\Stmt\Property || $v instanceof Node\Stmt\ClassConst) {
                    $v->type = $this->upgradeToFullyQualifiedName($v->type);
                }
            }
        }

        $this->resetClass();

        return $code;
    }

    /** @return list<string> */
    protected function parentPublicProperties(string $parent): array
    {
        if ($parent === '') {
            return [];
        }
        $classDef = $this->getClassDef($parent);
        if ($classDef === null) {
            return [];
        }
        $properties = $this->parentPublicProperties($classDef->extends);
        foreach ($classDef->properties as $property) {
            if ($property->isPublic() && !$property->isStatic()) {
                $properties[] = $property->name;
            }
        }
        return array_values(array_unique($properties));
    }

    /** @return list<string> */
    protected function selectableProperties(ClassDef $classDef): array
    {
        $properties = [];
        $parent = $classDef->extends;
        while ($parent !== '') {
            $parentDef = $this->getClassDef($parent);
            if ($parentDef === null) {
                break;
            }
            foreach ($parentDef->properties as $property) {
                if (!$property->isStatic() && !$property->isPrivate()) {
                    $properties[] = $property->name;
                }
            }
            $parent = $parentDef->extends;
        }
        foreach ($classDef->properties as $property) {
            if (!$property->isStatic()) {
                $properties[] = $property->name;
            }
        }
        return array_values(array_unique($properties));
    }

    /** @return list<string> */
    protected function classStringProperties(ClassDef $classDef): array
    {
        $types = [];
        if ($classDef->extends !== '') {
            $parent = $this->getClassDef($classDef->extends);
            if ($parent !== null) {
                foreach ($this->classStringProperties($parent) as $property) {
                    $types[$property] = true;
                }
            }
        }
        foreach ($classDef->properties as $property) {
            if (!$property->isStatic()) {
                $types[$property->name] = $property->type === Type::STR;
            }
        }
        return array_keys(array_filter($types));
    }

    protected function parseMethodsForTarget(Node\Stmt\Class_|Node\Stmt\Trait_|Node\Stmt\Enum_ $class): ?string
    {
        foreach ($class->attrGroups as $groupIndex => $group) {
            foreach ($group->attrs as $attributeIndex => $attribute) {
                if (!$this->isRootCompileTimeAttribute($attribute, 'MethodsFor')) {
                    continue;
                }
                if (!$class instanceof Node\Stmt\Class_) {
                    $this->fatalCompileTimeAttribute(
                        $class,
                        'MethodsFor',
                        'MethodsFor can only be applied to classes',
                        $attribute,
                    );
                }
                if (count($attribute->args) !== 1) {
                    $this->fatalCompileTimeAttribute(
                        $class,
                        'MethodsFor',
                        'MethodsFor expects exactly one target',
                        $attribute,
                    );
                }
                $target = $this->parseMethodsForTargetValue($attribute->args[0]->value, $attribute, $class);
                unset($group->attrs[$attributeIndex]);
                $group->attrs = array_values($group->attrs);
                if (empty($group->attrs)) {
                    unset($class->attrGroups[$groupIndex]);
                    $class->attrGroups = array_values($class->attrGroups);
                }
                return $target;
            }
        }
        return null;
    }

    private function parseMethodsForTargetValue(
        Node\Expr $value,
        NodeAbstract $errorNode,
        Node\Stmt\Class_ $class,
    ): string
    {
        if ($value instanceof Node\Scalar\String_ && $value->value === '*') {
            return '*';
        }
        if ($value instanceof Node\Expr\ClassConstFetch
            && $this->isNameExpr($value->class)
            && $this->isIdExpr($value->name)) {
            $targetClass = $this->getResolvedPhpName($value->class);
            $constant = $value->name->toString();
            if (strtolower($constant) === 'class') {
                return $targetClass;
            }
            $targets = [
                'Int' => Type::INT,
                'Float' => Type::FLOAT,
                'Bool' => Type::BOOL,
                'BigInt' => Type::BIGINT,
                'BigFloat' => Type::BIGFLOAT,
                'Decimal' => Type::DECIMAL,
                'String' => Type::STR,
                'Array' => Type::ARRAY,
                'Object' => Type::OBJECT,
                'Any' => Type::VAR,
                'Stream' => Type::STREAM,
                'Box' => Type::BOX,
            ];
            if (strcasecmp($targetClass, 'Type') === 0 && isset($targets[$constant])) {
                return $targets[$constant];
            }
        }
        $this->fatalCompileTimeAttribute(
            $class,
            'MethodsFor',
            "MethodsFor target must be '*', Type::*, or ClassName::class",
            $errorNode,
        );
    }

    protected function buildLiteralArrayInitPlan(Node\Expr\Array_ $defaultNode): ArrayInitPlan
    {
        return $this->buildExpressionInitPlan($defaultNode);
    }

    protected function buildExpressionInitPlan(Node\Expr $defaultNode): ArrayInitPlan
    {
        [$expr, $newLocalVars, $newBeforeStmtLines, $newAfterStmtLines] = $this->context->captureInitializer(
            fn() => $this->parseIdentifier($defaultNode),
        );

        $init = '';
        $clean = '';

        if ($newLocalVars) {
            $init .= $this->genLocalVarDecl($newLocalVars);
        }
        if ($newBeforeStmtLines) {
            $init .= implode(PHP_EOL, $newBeforeStmtLines) . PHP_EOL;
        }
        if ($newAfterStmtLines) {
            $clean .= implode(PHP_EOL, $newAfterStmtLines) . PHP_EOL;
        }

        return new ArrayInitPlan($expr, $init, $clean);
    }

    protected function getMethodName(Node\Stmt\ClassMethod $v): string
    {
        return $this->parseIdentifier($v->name);
    }

    protected function parseClassConstDef(Node\Stmt\ClassConst $v): void
    {
        $this->resetFunction();
        $flags = $this->parseModifiers($v->flags);
        $this->validateClassScopeTypeKeywords($v->type, true, $this->currentClassScopeHasParent());
        [$declaredType, $class] = $v->type
            ? $this->resolveTypeDecl($v->type, self::DECL_TYPE_OF_CONST)
            : [null, ''];
        if ($v->type !== null && $this->typeNodeContainsCallable($v->type)) {
            $constName = $v->consts !== [] ? $this->parseIdentifier($v->consts[0]->name) : '';
            $this->fatalError(
                $v,
                "Class constant `{$this->classDef->getNamespacedName(false)}::{$constName}` cannot have type `{$this->typeCheckNodeToString($v->type)}`",
            );
        }

        foreach ($v->consts as $const) {
            $type = $declaredType;
            if ($type === null) {
                $type = match ($const->value->getType()) {
                    'Expr_Array' => Type::ARRAY,
                    'Scalar_String' => Type::STR,
                    default => $this->detectLiteralConstantType($const->value),
                };
                // `::class` is a compile-time magic constant that always yields a string,
                // so a constant declared as `X = self::class` (or `Foo::class`) must be
                // typed as a string rather than a generic variant.
                if ($type === Type::VAR
                    && $const->value instanceof Node\Expr\ClassConstFetch
                    && strtolower((string) $const->value->name) === 'class') {
                    $type = Type::STR;
                }
                // A constant whose value references another class constant
                // (e.g. `X = ParentClass::Y` or `X = self::Y`) must take the referenced
                // constant's type. This keeps override compatibility checks and the C++
                // declaration correct, mirroring PHP where overriding an untyped constant
                // with a value of any (compatible) type is allowed.
                if ($type === Type::VAR
                    && $const->value instanceof Node\Expr\ClassConstFetch
                    && $const->value->class instanceof Node\Name) {
                    $refType = $this->resolveReferencedConstantType($const->value, $this->getFullClassName());
                    if ($refType !== null) {
                        $type = $refType;
                    }
                }
            }
            $constName = $this->parseIdentifier($const->name);
            if ($this->classDef->hasConstant($constName)) {
                $this->fatalError($v, "Duplicate constant `{$constName}`");
            }
            $constInfo = $this->parseClassLikeConstant($const, $flags, $type, $class, $declaredType);
            $constInfo->class = $class;
            $this->classDef->constants[$constInfo->name] = $constInfo;
        }
    }

    /**
     * Resolve the compile-time type of a class constant whose value is a
     * `ClassConstFetch` referencing another constant (e.g. `X = ParentClass::Y`
     * or `X = self::Y`). Returns the referenced constant's type, or null when
     * the reference cannot be resolved yet (for instance when the referenced
     * class has not been prepared). `::class` always resolves to a string.
     */
    protected function resolveReferencedConstantType(Node\Expr\ClassConstFetch $fetch, string $currentClass): ?string
    {
        $constName = $fetch->name->toString();
        if (strcasecmp($constName, 'class') === 0) {
            return Type::STR;
        }
        if (!($fetch->class instanceof Node\Name)) {
            return null;
        }
        $className = $fetch->class->toString();
        if (strcasecmp($className, 'self') === 0 || strcasecmp($className, 'static') === 0) {
            $targetClass = $currentClass;
        } elseif (strcasecmp($className, 'parent') === 0) {
            $targetClass = $this->getParentClass($currentClass);
        } else {
            $targetClass = $this->getNamespacedClassName($className);
        }
        if ($targetClass === '' || !$this->hasClass($targetClass)) {
            return null;
        }
        $def = $this->getClass($targetClass);
        if (!$def->hasConstant($constName)) {
            return null;
        }
        $refConst = $def->getConstant($constName);
        // Follow the chain in case the referenced constant is itself an
        // expression that resolves to another constant.
        if ($refConst->type !== Type::VAR) {
            return $refConst->type;
        }
        if ($refConst->valueExpr instanceof Node\Expr\ClassConstFetch) {
            return $this->resolveReferencedConstantType($refConst->valueExpr, $targetClass);
        }
        return null;
    }

    private function parseClassLikeConstant(Node\Const_ $const, int $flags, string $type, string $class = '', ?string $declaredType = null): ConstantDef
    {
        $constName = $this->parseIdentifier($const->name);
        $constValue = $this->compilerPhase === self::PHASE_CONVERT
            ? $this->parseIdentifier($const->value)
            : '';

        $constInfo = new ConstantDef($constName, $flags, $type, $constValue);
        $constInfo->valueExpr = $const->value;
        $constInfo->declaredType = $declaredType;
        $constInfo->codegenFinalized = $this->compilerPhase === self::PHASE_CONVERT;
        if ($constInfo->codegenFinalized) {
            $constInfo->loweredType = $this->getLoweredExpressionType($const->value)
                ?? $this->detectLiteralConstantType($const->value);
            // Structural dependency record: computed from the lowering context
            // (temporary counter / captured prelude), not from the value text.
            $constInfo->hasMaterializedTemporaries = $this->context->tmpVarIndex > 0
                || $this->context->statements->hasBefore();
        }

        if ($constInfo->codegenFinalized && $this->context->statements->hasBefore()) {
            $arrayExpr = '';
            if ($this->context->localVars) {
                $arrayExpr .= $this->genScopeVarDecl();
            }
            $arrayExpr .= $this->parseBeforeStmtLines();
            $constInfo->arrayExpr = $arrayExpr;
        }
        $constInfo->class = $class;
        return $constInfo;
    }

    /**
     * Create and register a class property with type normalization, shared by
     * regular property declarations and constructor property promotion.
     */
    protected function addClassProperty(string $name, int $flags, ?NodeAbstract $typeNode, $defaultNode, bool $nullable, NodeAbstract $errorNode, bool $promoted = false): PropertyDef
    {
        if ($promoted
            && ($flags & Modifiers::FINAL)
            && !($flags & Modifiers::VISIBILITY_MASK)
        ) {
            $this->fatalError(
                $errorNode,
                'Final promoted property must explicitly declare public, protected, or private visibility',
            );
        }
        $this->validateClassScopeTypeKeywords($typeNode, true, $this->currentClassScopeHasParent());
        $flags = $this->parseModifiers($flags);
        // A `readonly class` marks every property readonly, so the class-level
        // flag participates in the same Zend declaration rules as an explicit
        // per-property `readonly` modifier.
        if (($flags | $this->classDef->flags) & Modifiers::READONLY) {
            $className = $this->classDef->getNamespacedName(false);
            if ($flags & Modifiers::STATIC) {
                $this->fatalError($errorNode, "Static property `{$className}::\${$name}` cannot be readonly");
            }
            if ($typeNode === null) {
                $this->fatalError($errorNode, "Readonly property `{$className}::\${$name}` must have type");
            }
            if ($defaultNode !== null) {
                $this->fatalError($errorNode, "Readonly property `{$className}::\${$name}` cannot have default value");
            }
        }
        $this->validateAsymmetricPropertyDeclaration($name, $flags, $typeNode, $errorNode);
        // Resolving the declaration also runs the common compound-type
        // validation (callable as an intersection/DNF member is rejected
        // there, ahead of the property-specific rule, matching Zend).
        [$type, $class] = $this->resolveTypeDecl($typeNode, self::DECL_TYPE_OF_PROPERTY);
        $nullable = $nullable || $this->typeDeclarationAllowsNull($typeNode);
        // `callable` is a runtime-context type (a string or array may or may
        // not be callable depending on scope), so Zend forbids it in property
        // types entirely - bare, nullable, or as a union member.
        if ($typeNode !== null && $this->typeNodeContainsCallable($typeNode)) {
            $this->fatalError(
                $errorNode,
                "Property `{$this->classDef->getNamespacedName(false)}::\${$name}` cannot have type `{$this->typeCheckNodeToString($typeNode)}`",
            );
        }
        $this->assertSupportedNativeObjectTypeNode($typeNode, self::DECL_TYPE_OF_PROPERTY, $errorNode);
        $nullableNative = $this->resolveNullableNativeObjectType(
            $typeNode,
            self::DECL_TYPE_OF_PROPERTY,
        );
        if ($nullableNative !== null) {
            [$type, $class] = $nullableNative;
            $nullable = true;
        }
        if ($this->isNativeObjectClass($class) && !$this->classDef->nativeObject) {
            $this->fatalError(
                $errorNode,
                'Native object types can only be used as properties of native classes',
            );
        }

        $default = null;
        $arrayInitPlan = null;
        if ($defaultNode !== null) {
            $this->checkPropertyDefaultType($name, $typeNode, $defaultNode, $errorNode);
            if ($defaultNode instanceof Node\Expr\Array_) {
                if ($this->compilerPhase === self::PHASE_CONVERT) {
                    $arrayInitPlan = $this->buildLiteralArrayInitPlan($defaultNode);
                    $default = $arrayInitPlan->expr;
                }
                // Only narrow the property type to `array` when the declared type
                // cannot already hold an array. `mixed`/`iterable`/union/nullable
                // types are represented as php::Var and can legally store an array,
                // so forcing `array` here would wrongly reject non-array assignments
                // (e.g. `mixed $value = []` followed by `$this->value = 123`).
                if ($type !== Type::VAR) {
                    $type = Type::ARRAY;
                }
            } elseif ($this->compilerPhase === self::PHASE_CONVERT) {
                $default = $this->parseIdentifier($defaultNode);
            }
        }

        if ($this->classDef->hasProperty($name)) {
            $this->fatalError($errorNode, "Duplicate property `{$name}`");
        }

        $propDef = new PropertyDef($name, $flags, $type, $default, $nullable);
        $propDef->overrideRequired = (bool) $errorNode->getAttribute(
            FunctionAttributeLowering::OVERRIDE_ATTRIBUTE,
            false,
        );
        $propDef->node = $errorNode;
        $propDef->nativeStorageType = NativePropertyTypeLowering::getStorageType($errorNode);
        if ($typeNode !== null
            && !$typeNode instanceof NullableType
            && !$typeNode instanceof UnionType
            && !$typeNode instanceof IntersectionType
        ) {
            $propDef->explicitAny = strtolower($this->parseIdentifier($typeNode)) === 'any';
        }
        $propDef->readonly = (bool) (($flags | $this->classDef->flags) & Modifiers::READONLY);
        $propDef->class = $class;
        $propDef->defaultExpr = $defaultNode;
        $propDef->arrayInitPlan = $arrayInitPlan;
        $propDef->requiresRuntimeDefaultInit = $this->propertyDefaultRequiresRuntimeInit($defaultNode);
        $propDef->promoted = $promoted;
        if ($typeNode instanceof NullableType || $typeNode instanceof UnionType || $typeNode instanceof IntersectionType) {
            $typeInfo = $this->buildTypeCheckFromNode($typeNode);
            $propDef->typeCheck = $typeInfo['check'];
            $propDef->typeStr = $typeInfo['typeStr'];
        }
        $this->classDef->properties[$name] = $propDef;
        return $propDef;
    }

    private function validateAsymmetricPropertyDeclaration(
        string $name,
        int $flags,
        ?NodeAbstract $typeNode,
        NodeAbstract $errorNode,
    ): void {
        if (!($flags & (Modifiers::PRIVATE_SET | Modifiers::PROTECTED_SET))) {
            return;
        }

        $className = $this->classDef->getNamespacedName(false);
        if ($typeNode === null) {
            $this->fatalError(
                $errorNode,
                "Property with asymmetric visibility {$className}::\${$name} must have type",
            );
        }

        $readVisibility = $flags & Modifiers::PRIVATE
            ? 1
            : ($flags & Modifiers::PROTECTED ? 2 : 3);
        $setVisibility = $flags & Modifiers::PRIVATE_SET ? 1 : 2;
        if ($readVisibility < $setVisibility) {
            $this->fatalError(
                $errorNode,
                "Visibility of property {$className}::\${$name} must not be weaker than set visibility",
            );
        }
    }

    /**
     * gen_stub emits compile-time scalar values and empty arrays exactly into
     * the internal class default-property table. Non-empty arrays are emitted
     * there as an empty-array placeholder, while enum cases need a live object;
     * both must therefore be restored by create_object. Keep an unresolved
     * expression on that conservative runtime path as well.
     */
    private function propertyDefaultRequiresRuntimeInit(?NodeAbstract $default): bool
    {
        if ($default === null) {
            return false;
        }
        if ($default instanceof Node\Expr\Array_) {
            return $default->items !== [];
        }

        // A null result includes enum cases and constants which cannot be
        // resolved safely during preprocessing. Their runtime initialization
        // must not be removed merely because their source syntax resembles a
        // scalar constant expression.
        $type = $this->detectDefaultValueType($default);
        return $type === null || $type === 'array' || str_starts_with($type, 'enum:');
    }

    /**
     * Diagnose, during preprocessing, whether a property's default value is
     * compatible with its declared type.
     *
     * TypePHP rejects obvious mismatches such as `int $a = []` at compile time
     * instead of silently coercing the declared type or deferring to a runtime
     * TypeError, matching the static-compilation principles in CLAUDE.md.
     */
    protected function checkPropertyDefaultType(string $name, ?NodeAbstract $typeNode, NodeAbstract $defaultNode, NodeAbstract $errorNode): void
    {
        if ($typeNode === null) {
            // Untyped property accepts any default value.
            return;
        }

        $valueType = $this->detectDefaultValueType($defaultNode);
        if ($valueType === null) {
            // The value type is not statically decidable (e.g. user or class
            // constant references); leave it to later stages.
            return;
        }

        if (str_starts_with($valueType, 'enum:')) {
            $enumClass = substr($valueType, strlen('enum:'));
            if ($this->propertyTypeAcceptsEnumCase($typeNode, $enumClass)) {
                return;
            }
            $className = $this->getFullClassName();
            $typeStr = $this->propertyTypeDeclToString($typeNode);
            $this->fatalError(
                $errorNode,
                "Cannot use {$enumClass} as default value for property {$className}::\${$name} of type {$typeStr}",
            );
        }

        $allowed = $this->collectAllowedDefaultTypes($typeNode);
        if ($allowed === null) {
            // mixed / callable / otherwise unconstrained type declaration.
            return;
        }

        if (in_array($valueType, $allowed, true)) {
            return;
        }

        $className = $this->getFullClassName();
        $typeStr   = $this->propertyTypeDeclToString($typeNode);
        $this->fatalError(
            $errorNode,
            "Cannot use {$valueType} as default value for property {$className}::\${$name} of type {$typeStr}"
        );
    }

    /**
     * Determine the PHP value type of a constant expression used as a default
     * value. Returns one of int/float/string/true/false/array/null, an
     * `enum:ClassName` marker, or null when the type cannot be decided
     * statically.
     */
    protected function detectDefaultValueType(NodeAbstract $node, ?string $scopeClass = null, int $depth = 0): ?string
    {
        if ($depth > 16) {
            return null;
        }
        $scopeClass ??= $this->getFullClassName();

        if ($node instanceof Node\Scalar\Int_) {
            return 'int';
        }
        if ($node instanceof Node\Scalar\Float_) {
            return 'float';
        }
        if ($node instanceof Node\Scalar\String_
            || $node instanceof Node\Scalar\InterpolatedString
            || $node instanceof Node\Expr\BinaryOp\Concat
        ) {
            return 'string';
        }
        if ($node instanceof Node\Expr\Array_) {
            return 'array';
        }
        if ($node instanceof Node\Expr\UnaryMinus) {
            return $this->detectDefaultValueType($node->expr, $scopeClass, $depth + 1);
        }
        if ($node instanceof Node\Expr\ConstFetch) {
            return match (strtolower($node->name->toString())) {
                'true' => 'true',
                'false' => 'false',
                'null' => 'null',
                default => null,
            };
        }
        if ($node instanceof Node\Expr\ClassConstFetch) {
            if (!$node->class instanceof Node\Name || !$node->name instanceof Node\Identifier) {
                return null;
            }
            $constName = $node->name->toString();
            if (strcasecmp($constName, 'class') === 0) {
                return 'string';
            }
            $className = $node->class->toString();
            if (strcasecmp($className, 'self') === 0 || strcasecmp($className, 'static') === 0) {
                $targetClass = $scopeClass;
            } elseif (strcasecmp($className, 'parent') === 0) {
                $targetClass = $this->getParentClass($scopeClass);
            } else {
                $targetClass = $this->getNamespacedClassName($className);
            }
            if ($targetClass === '' || !$this->hasClass($targetClass)) {
                return null;
            }
            $targetDef = $this->getClass($targetClass);
            if ($targetDef->enum && array_key_exists($constName, $targetDef->enumCases)) {
                return 'enum:' . $targetDef->getNamespacedName(false);
            }
            if (!$targetDef->hasConstant($constName)) {
                return null;
            }
            return $this->detectDefaultValueType(
                $targetDef->getConstant($constName)->valueExpr,
                $targetClass,
                $depth + 1,
            );
        }

        if (!$node instanceof Node\Expr) {
            return null;
        }
        try {
            $value = (new ConstExprEvaluator(
                static function (Node\Expr $expr): never {
                    throw new \RuntimeException('Unresolved constant expression');
                },
            ))->evaluateDirectly($node);
        } catch (\Throwable) {
            return null;
        }
        return match (true) {
            is_int($value) => 'int',
            is_float($value) => 'float',
            is_string($value) => 'string',
            $value === true => 'true',
            $value === false => 'false',
            is_array($value) => 'array',
            $value === null => 'null',
            default => null,
        };
    }

    private function propertyTypeAcceptsEnumCase(NodeAbstract $typeNode, string $enumClass): bool
    {
        if ($typeNode instanceof NullableType) {
            return $this->propertyTypeAcceptsEnumCase($typeNode->type, $enumClass);
        }
        if ($typeNode instanceof UnionType) {
            foreach ($typeNode->types as $member) {
                if ($this->propertyTypeAcceptsEnumCase($member, $enumClass)) {
                    return true;
                }
            }
            return false;
        }
        if ($typeNode instanceof IntersectionType) {
            foreach ($typeNode->types as $member) {
                if (!$this->propertyTypeAcceptsEnumCase($member, $enumClass)) {
                    return false;
                }
            }
            return true;
        }

        $typeName = $this->parseIdentifier($typeNode);
        $lower = strtolower($typeName);
        if ($lower === 'mixed' || $lower === 'any' || $lower === 'object') {
            return true;
        }
        if (isset($this->zendTypeMap[$lower])) {
            return false;
        }
        if ($lower === 'self') {
            $expected = $this->getFullClassName();
        } elseif ($lower === 'parent') {
            $expected = $this->classDef->extends;
        } else {
            $expected = $this->getNamespacedClassName($typeName);
        }
        return $expected !== '' && $this->isInheritedFrom($enumClass, $expected);
    }

    /**
     * Collect the set of value types accepted as a default for a declared type
     * node. Returns null when the type imposes no statically-checkable
     * constraint (mixed / callable / unknown).
     *
     * @return array<int, string>|null
     */
    protected function collectAllowedDefaultTypes(NodeAbstract $typeNode): ?array
    {
        if ($typeNode instanceof NullableType) {
            $inner = $this->collectAllowedDefaultTypes($typeNode->type);
            if ($inner === null) {
                return null;
            }
            return array_values(array_unique(array_merge($inner, ['null'])));
        }

        if ($typeNode instanceof UnionType) {
            $all = [];
            foreach ($typeNode->types as $sub) {
                $part = $this->collectAllowedDefaultTypes($sub);
                if ($part === null) {
                    // A mixed-like member accepts any default value.
                    return null;
                }
                $all = array_merge($all, $part);
            }
            return array_values(array_unique($all));
        }

        if ($typeNode instanceof IntersectionType) {
            // Intersection types are object-only; no scalar/array default valid.
            return [];
        }

        return match (strtolower($this->parseIdentifier($typeNode))) {
            'int'                      => ['int'],
            'float', 'double'          => ['float', 'int'], // int coerces to float
            'string'                   => ['string'],
            'bool'                     => ['true', 'false'],
            'true'                     => ['true'],
            'false'                    => ['false'],
            'array'                    => ['array'],
            'iterable'                 => ['array'],
            'null'                     => ['null'],
            'object'                   => [], // no literal object default exists
            'self', 'parent', 'static' => [],
            'mixed', 'any'             => null,
            'callable'                 => null, // string/array/closure — not checkable
            default                    => [],   // class type: only null via ?Type
        };
    }

    protected function propertyTypeDeclToString(NodeAbstract $typeNode): string
    {
        if ($typeNode instanceof NullableType) {
            return '?' . $this->propertyTypeDeclToString($typeNode->type);
        }
        if ($typeNode instanceof UnionType) {
            $parts = [];
            foreach ($typeNode->types as $t) {
                $parts[] = $this->propertyTypeDeclToString($t);
            }
            return implode('|', $parts);
        }
        if ($typeNode instanceof IntersectionType) {
            $parts = [];
            foreach ($typeNode->types as $t) {
                $parts[] = $this->propertyTypeDeclToString($t);
            }
            return implode('&', $parts);
        }
        return $this->parseIdentifier($typeNode);
    }

    protected function parseClassPropertyDef(Node\Stmt\Property $v): void
    {
        if (($attribute = CompileTimeAttribute::find($v, 'CxxType')) !== null) {
            $stub = $this->classDef->nativeStub;
            if ($stub === null) {
                $this->fatalCompileTimeAttribute($v, 'CxxType', 'CxxType requires a #[Native] class in .stub.php', $attribute);
            }
            foreach ($v->props as $prop) {
                $name = $prop->name->toString();
                if ($this->escapeVarName($name) !== $name || !preg_match('/\A[a-zA-Z_]\w*\z/', $name)
                    || str_contains($name, '__') || preg_match('/^_[A-Z]/', $name)
                    || $name === $this->getNativeObjectCppName($this->classDef)
                ) {
                    $this->fatalError($prop, "Invalid or reserved C++ field name $name");
                }
                $field = $this->addClassProperty($name, $v->flags, null, null, false, $v);
                $field->cxxType = $stub->fields[$name];
                $field->defaultExpr = $prop->default;
            }
            return;
        }
        $this->validateClassPropertyHookPlacement($v);
        [$stdContainer, $typedArray] = $this->parseContainerDeclaration($v);
        $callback = $this->parseCallbackProperty($v);
        $nativeStatic = $this->classDef->nativeObject && $v->isStatic();
        $nativeContainer = $this->classDef->nativeObject && $stdContainer !== null;
        if (!$nativeContainer && $this->isNativeObjectClass($stdContainer['class'] ?? '')) {
            $this->fatalError($v, 'Zend class properties cannot hold Native objects in Std containers');
        }
        if ($nativeContainer) {
            if ($v->hooks !== []) {
                $this->fatalError($v, 'Native container properties cannot declare hooks');
            }
            foreach ($v->props as $prop) {
                if ($prop->default !== null) {
                    $this->fatalError($prop, 'Native class containers are initialized automatically and cannot declare defaults');
                }
            }
        }
        if ($this->classDef->nativeObject) {
            if (!$nativeStatic && $v->type === null && $typedArray === null && $stdContainer === null) {
                $this->fatalError($v, 'Native class properties must declare a type');
            }
            // A Zend readonly property carries runtime initialization state.
            // Native fields deliberately have no Zend property slot, so a raw
            // C++ assignment would silently bypass the readonly contract.
            // Reject it until Native objects have an equally explicit state
            // representation instead of emitting behavior that only appears
            // readonly at compile time.
            if ($v->isReadonly() || ($this->classDef->flags & Modifiers::READONLY)) {
                $this->fatalError($v, 'Native class readonly properties are not supported');
            }
        }
        $this->withFunctionContext($this->classDef->propertyContext, function () use ($v, $typedArray, $stdContainer, $nativeStatic, $nativeContainer, $callback): void {
            $nullable = $v->type instanceof NullableType || $callback !== null;

            foreach ($v->props as $prop) {
                $propName = $this->parseIdentifier($prop->name);
                $propertyType = $v->type ?? ($typedArray !== null ? new Node\Identifier('array') : null);
                if ($propertyType === null && $stdContainer !== null && !$nativeContainer) {
                    $propertyType = new Node\Name('box');
                }
                if ($typedArray !== null && $prop->default instanceof Node\Expr\Array_) {
                    $this->checkStdFlatInitializer($prop->default, 'std::' . $typedArray['kind'],
                        $typedArray['kind'] === 'list' ? 'integer' : 'map', $typedArray);
                }
                $propDef = $this->addClassProperty($propName, $v->flags, $propertyType, $prop->default, $nullable, $v);
                $propDef->callbackSignature = $callback;
                $propDef->typedArray = $typedArray;
                $propDef->stdContainer = $stdContainer;
                if ($nativeContainer) {
                    $propDef->type = Type::stdContainerType($stdContainer['kind']);
                    $propDef->nullable = false;
                } elseif (!$nativeStatic && $this->classDef->nativeObject && $this->isNativeObjectForbiddenPropertyType($propDef)) {
                    $message = $propDef->type === Type::BOX
                        ? 'Native class properties cannot use Box types'
                        : 'Native class properties cannot use Std Container types';
                    $this->fatalError($v, $message);
                }
                $hookMetadata = $v->getAttribute(PropertyHookLowering::PROPERTY_ATTRIBUTE, []);
                $propDef->virtual = (bool) ($hookMetadata['virtual'] ?? false);
                foreach ($v->hooks as $hook) {
                    $kind = strtolower($hook->name->toString());
                    if ($kind === 'get') {
                        if ($hook->byRef) {
                            $this->fatalError($hook, 'Property get hooks returning by reference are not supported');
                        }
                        $propDef->getter = PropertyHookLowering::getterName($propName);
                    } elseif ($kind === 'set') {
                        $propDef->setter = PropertyHookLowering::setterName($propName);
                    }
                }
            }
        });
    }

    /**
     * Mirror Zend's compile-time placement rules for property hooks on class
     * (and trait) properties; the interface path enforces its own subset in
     * prepareInterfaceProperty(). Check order follows Zend 8.4 precedence:
     * static, readonly, then the abstract-property rules.
     */
    private function validateClassPropertyHookPlacement(Node\Stmt\Property $v): void
    {
        $abstract = (bool) ($v->flags & Modifiers::ABSTRACT);
        if ($v->hooks === [] && !$abstract) {
            return;
        }

        $className = $this->classDef->getNamespacedName(false);
        $propName = $v->props !== [] ? $this->parseIdentifier($v->props[0]->name) : '';
        if ($v->hooks !== []) {
            if ($v->flags & Modifiers::STATIC) {
                $this->fatalError($v, 'Cannot declare hooks for static property');
            }
            // A readonly class marks every property readonly, exactly like an
            // explicit per-property modifier.
            if (($v->flags | $this->classDef->flags) & Modifiers::READONLY) {
                $this->fatalError($v, 'Hooked properties cannot be readonly');
            }
            // Zend checks hook-level modifier conflicts right after the
            // property-level placement rules, before any abstract-property
            // rule: a final hook on a private property is rejected first even
            // when the hook is also bodiless (probed:
            // `abstract private int $x { final get; }` reports final+private).
            // A private property cannot be overridden, so a final hook on it
            // is meaningless; the rule applies in traits as well.
            foreach ($v->hooks as $hook) {
                if (($hook->flags & Modifiers::FINAL) && ($v->flags & Modifiers::PRIVATE)) {
                    $this->fatalError($hook, 'Property hook cannot be both final and private');
                }
            }
        }

        if ($abstract) {
            if ($v->hooks === []) {
                $this->fatalError($v, 'Only hooked properties may be declared abstract');
            }
            // A bodiless hook of an abstract property is itself abstract. An
            // abstract hook must be implementable by a subclass, which a
            // private property forbids, and must be overridable, which final
            // forbids. Zend reports these per hook, before the default-value
            // and abstract-hook-presence rules (probed on 8.4.13), and —
            // unlike abstract private trait METHODS — does not exempt traits.
            foreach ($v->hooks as $hook) {
                if ($hook->body !== null) {
                    continue;
                }
                if ($v->flags & Modifiers::PRIVATE) {
                    $this->fatalError($hook, 'Property hook cannot be both abstract and private');
                }
                if ($hook->flags & Modifiers::FINAL) {
                    $this->fatalError($hook, 'Property hook cannot be both abstract and final');
                }
            }
            foreach ($v->props as $prop) {
                if ($prop->default !== null) {
                    $this->fatalError(
                        $v,
                        "Cannot specify default value for virtual hooked property {$className}::\${$propName}",
                    );
                }
            }
            $hasAbstractHook = false;
            foreach ($v->hooks as $hook) {
                if ($hook->body === null) {
                    $hasAbstractHook = true;
                    break;
                }
            }
            if (!$hasAbstractHook) {
                $this->fatalError(
                    $v,
                    "Abstract property `{$className}::\${$propName}` must specify at least one abstract hook",
                );
            }
            if (!$this->classDef->trait && !($this->classDef->flags & Modifiers::ABSTRACT)) {
                $this->fatalError(
                    $v,
                    "Non-abstract class `{$className}` contains abstract hooked property `\${$propName}`",
                );
            }
            return;
        }

        // Without the abstract modifier every declared hook needs a body.
        foreach ($v->hooks as $hook) {
            if ($hook->body === null) {
                $this->fatalError($hook, 'Non-abstract property hook must have a body');
            }
        }
    }

    protected function prepareClassMethod(Node\Stmt\ClassMethod $v, Node\Stmt\Class_|Node\Stmt\Trait_|Node\Stmt\Enum_ $class): void
    {
        $this->resetMethod();
        $name = $this->getMethodName($v);
        $this->method = $name;
        $this->assertKeywordMethodMayBeDeclared($v, $name, $this->classDef->nativeObject);
        $this->assertNativeMethodSupported($v, $name);
        $this->assertEnumMayIncludeMethod($v, $name);
        $flags = $this->parseModifiers($v->flags);
        $keywordName = KeywordMethodNameNormalizer::canonicalName($name);
        if ($this->classDef->methodsForTarget === '*'
            && ($flags & Modifiers::PUBLIC)
            && $keywordName !== null
        ) {
            $this->fatalError(
                $v,
                "Keyword extension method *::{$name}() conflicts with the builtin keyword method {$keywordName}()",
            );
        }
        $abstract = $flags & Modifiers::ABSTRACT;
        if ($class instanceof Node\Stmt\Enum_ && $abstract) {
            $enumName = $this->classDef->getNamespacedName(false);
            $this->fatalError($v, "Enum method {$enumName}::{$name}() must not be abstract");
        }
        if (!$abstract) {
            $this->methodDef = new MethodDef($flags, $name);
            $this->methodDef->node = $v;
            $traitOrigin = $v->getAttribute('typephp_trait_origin');
            if (is_string($traitOrigin)) {
                $this->methodDef->traitOrigin = $traitOrigin;
            }
            if ($this->classDef->hasMethod($name)) {
                $generatedBy = $v->getAttribute(CompileTimeAttributeDiagnostic::GENERATED_BY);
                $generatedTarget = $v->getAttribute(CompileTimeAttributeDiagnostic::GENERATED_TARGET);
                if (is_string($generatedBy) && $generatedTarget instanceof Node) {
                    $this->fatalCompileTimeAttribute(
                        $generatedTarget,
                        $generatedBy,
                        "Duplicate method `{$this->method}`",
                        $generatedTarget,
                        null,
                        $this->classDef->getMethod($name)->node,
                    );
                }
                $this->fatalError($v, "Duplicate method `{$this->method}`");
            }
            $this->prepareFunction($v);
            if ($class instanceof Node\Stmt\Trait_) {
                // Trait functions are templates, not native symbols. The
                // FunctionDef remains owned by MethodDef and is cloned into
                // every class that composes the trait.
                $this->symbols->removeFunction($this->getFunctionName($v));
            }
            $this->checkRequiredArgNum($name, $this->methodDef, $v);
            $this->classDef->addMethod($this->methodDef);
        } else {
            if ($this->classDef->hasMethod($name) || $this->classDef->hasAbstractMethod($name)) {
                $this->fatalError($v, "Duplicate method `{$this->method}`");
            }
            // A private method cannot be overridden, so an abstract private
            // method could never be implemented. Traits are exempt since PHP
            // 8.0: the consuming class provides the private implementation.
            if (!$class instanceof Node\Stmt\Trait_ && ($flags & Modifiers::PRIVATE)) {
                $this->fatalError($v, "Abstract function `{$this->class}::{$name}()` cannot be declared private");
            }
            // An abstract method declares a signature only; Zend rejects a body
            // instead of silently discarding it.
            if ($v->stmts !== null) {
                $this->fatalError($v, "Abstract function `{$this->class}::{$name}()` cannot contain body");
            }
            if (!$class instanceof Node\Stmt\Trait_ && isset($class->flags) && !($class->flags & Modifiers::ABSTRACT)) {
                $this->fatalError($v, "Non-abstract class {$this->class} contains abstract method {$v->name}");
            }
            $this->methodDef = new MethodDef($flags, $name);
            $this->methodDef->node = $v;
            $traitOrigin = $v->getAttribute('typephp_trait_origin');
            if (is_string($traitOrigin)) {
                $this->methodDef->traitOrigin = $traitOrigin;
            }
            // Keep abstract method metadata in the symbol repository as well.
            // Native virtual calls need the same argument/default lowering as
            // concrete calls, even though no free-function body is emitted.
            $this->prepareFunction($v);
            $this->methodDef->functionDef->abstractMethod = true;
            $this->checkRequiredArgNum($name, $this->methodDef, $v);
            if ($this->method === '__construct') {
                foreach ($v->params as $param) {
                    if ($param->isPromoted()) {
                        $this->fatalError($v, 'Cannot declare promoted property in an abstract constructor');
                    }
                }
            }
            $this->classDef->addAbstractMethod($name, $flags, $this->methodDef);
        }

        $normalizedMethod = strtolower($name);
        if ($this->classDef->nativeObject && $normalizedMethod === 'toany') {
            $this->assertKeywordConversionMethodSignature(
                $v,
                $this->classDef->getNamespacedName(false),
                $name,
                $this->methodDef->functionDef,
                Type::VAR,
                true,
            );
        } else {
            $this->assertCustomKeywordMethod($v, $this->classDef->getNamespacedName(false), $name, $flags, $this->methodDef->functionDef, $this->classDef->nativeObject);
        }

        $fullClassName = $this->getFullClassName();

        $fullMethodName = $fullClassName . '::' . $this->method;
        $fullMethodNameLower = strtolower($fullMethodName);
        $fullClassNameLower = strtolower($fullClassName);

        // Check whether a subclass already overrides this method (when the subclass is preprocessed before the parent)
        $isOverridden = $this->isMethodOverriddenInSubClasses($fullClassNameLower, $this->method);
        $this->classMethodOverride[$fullMethodNameLower] = $isOverridden;

        // Find whether a parent class has a method with the same name, and recursively mark the parent method as overridden
        while (($parentClass = $this->symbols->parent($fullClassNameLower)) !== '') {
            $parentMethodLower = strtolower($parentClass . '::' . $this->method);
            if (isset($this->classMethodOverride[$parentMethodLower])) {
                $this->classMethodOverride[$parentMethodLower] = true;
            }
            $fullClassNameLower = strtolower($parentClass);
        }

        $this->resetMethod();
    }

    /**
     * Finalize the classMethodOverride flags once the complete class graph is
     * known.
     *
     * The incremental registration in prepareClassMethod() depends on file
     * preprocessing order: with a "sandwich" order (ancestor first, leaf
     * second, intermediate class last), the ancestor method's override flag is
     * missed, causing MethodCallTrait::findNativeMethod() to devirtualize a
     * call that should be dynamically dispatched.
     *
     * Runs once per class-graph change, before conversion starts. For every
     * declared method it walks the complete parent chain and marks each
     * ancestor method of the same name as overridden, following the existing
     * upward-marking semantics. This is order-independent and costs roughly
     * method count x inheritance depth.
     */
    protected function finalizeMethodOverrideFlags(): void
    {
        $this->assertCompilerPhase(self::PHASE_CONVERT, 'method override flag finalization');
        if ($this->methodOverrideFlagsFinalized) {
            return;
        }
        $this->methodOverrideFlagsFinalized = true;

        // Trait composition introduces real methods into the consuming class.
        // They participate in virtual dispatch exactly like methods declared
        // in the class body, so mark them before any method body is lowered.
        // This is deliberately conservative: an extra mark only disables a
        // native direct-call optimization, while a missing mark bypasses the
        // trait override at runtime.
        foreach ($this->symbols->classes() as $classDef) {
            if ($classDef->trait !== null || $classDef->usedTraits === []) {
                continue;
            }
            $traitMethods = [];
            $visitedTraits = [];
            $this->collectComposedTraitMethodNames($classDef, $traitMethods, $visitedTraits);
            $className = strtolower($classDef->getNamespacedName(false));
            foreach (array_keys($traitMethods) as $method) {
                $this->classMethodOverride[$className . '::' . $method] ??= false;
            }
        }

        foreach (array_keys($this->classMethodOverride) as $fullMethodNameLower) {
            $pos = strrpos($fullMethodNameLower, '::');
            if ($pos === false) {
                continue;
            }
            $methodLower = substr($fullMethodNameLower, $pos + 2);
            $classLower = substr($fullMethodNameLower, 0, $pos);
            while (($parentClass = $this->symbols->parent($classLower)) !== '') {
                $parentMethodLower = strtolower($parentClass) . '::' . $methodLower;
                if (isset($this->classMethodOverride[$parentMethodLower])) {
                    $this->classMethodOverride[$parentMethodLower] = true;
                }
                $classLower = strtolower($parentClass);
            }
        }
    }

    /**
     * Collect every concrete method a class may receive through direct or
     * nested trait composition. Conflict suppression may make this set larger
     * than the final method table; those false positives safely retain Zend
     * dynamic dispatch.
     *
     * @param array<string, true> $methods
     * @param array<string, true> $visitedTraits
     */
    private function collectComposedTraitMethodNames(
        ClassDef $owner,
        array &$methods,
        array &$visitedTraits,
    ): void {
        foreach ($owner->usedTraits as $traitName) {
            $traitKey = strtolower($traitName);
            if (isset($visitedTraits[$traitKey]) || !$this->hasClass($traitName)) {
                continue;
            }
            $visitedTraits[$traitKey] = true;
            $traitDef = $this->getClass($traitName);
            if ($traitDef->trait === null) {
                continue;
            }
            foreach ($traitDef->methods as $method) {
                if (!($method->flags & Modifiers::ABSTRACT)) {
                    $methods[strtolower($method->name)] = true;
                }
            }
            foreach ($owner->traitAliases as $aliases) {
                foreach ($aliases as $alias) {
                    $methods[strtolower($alias['newName'])] = true;
                }
            }
            $this->collectComposedTraitMethodNames($traitDef, $methods, $visitedTraits);
        }
    }

    /**
     * A class may implement a keyword conversion method itself, but never
     * change its contract: public, non-static, no parameters and the exact
     * return type of the keyword.
     */
    private function assertCustomKeywordMethod(
        Node\Stmt\ClassMethod $method,
        string $class,
        string $name,
        int $flags,
        FunctionDef $function,
        bool $nativeClass,
    ): void {
        $keyword = KeywordMethodNameNormalizer::canonicalName($name);
        if ($keyword === null || !isset(self::KEYWORD_METHOD_CUSTOMIZABLE[$keyword])) {
            return;
        }
        if ($flags & Modifiers::STATIC) {
            $this->fatalError($method, "Keyword method `{$class}::{$name}()` must not be static");
        }
        if (!($flags & Modifiers::PUBLIC)) {
            $this->fatalError($method, "Keyword method `{$class}::{$name}()` must be public");
        }
        $this->assertKeywordConversionMethodSignature(
            $method,
            $class,
            $name,
            $function,
            self::KEYWORD_METHOD_MAP[$keyword],
            $nativeClass,
        );
    }

    private function assertKeywordMethodMayBeDeclared(
        Node\Stmt\ClassMethod $method,
        string $name,
        bool $nativeClass,
    ): void {
        $normalized = strtolower($name);
        // toInt/toFloat/toString/toBool/toArray may be implemented by a class
        // with the exact keyword signature (assertCustomKeywordMethod).
        if (!in_array($normalized, [
            'toany', 'toref', 'instanceof', 'toobject', 'tostdlist', 'tostddict',
            'tostream', 'tobigint', 'tobigfloat', 'todecimal',
        ], true)) {
            return;
        }
        // A Native class supplies the explicit conversion for these keywords
        // (resolved and validated at the call site).
        $nativeConversions = $normalized !== 'toref' && $normalized !== 'instanceof';
        if ($nativeClass && $nativeConversions) {
            return;
        }

        $this->fatalError(
            $method,
            "Method name `{$name}()` is reserved for a TypePHP keyword method and cannot be declared here",
        );
    }

    /**
     * Recursively check whether any subclass (and its subclasses) has defined a method with the same name; handles the case where a subclass is preprocessed before its parent.
     */
    private function isMethodOverriddenInSubClasses(string $classNameLower, string $method): bool
    {
        if (!isset($this->classSubClasses[$classNameLower])) {
            return false;
        }
        $stack = $this->classSubClasses[$classNameLower];
        while (!empty($stack)) {
            $subClass = array_shift($stack);
            $subMethodLower = $subClass . '::' . strtolower($method);
            if (isset($this->classMethodOverride[$subMethodLower])) {
                return true;
            }
            if (isset($this->classSubClasses[$subClass])) {
                foreach ($this->classSubClasses[$subClass] as $grandChild) {
                    $stack[] = $grandChild;
                }
            }
        }
        return false;
    }

    protected function parseInterface(Node\Stmt\Interface_ $v): void
    {
        $this->resetClass();
        $this->resetMethod();
        $this->resetFunction();
        $name = $this->parseIdentifier($v->name);
        $this->interface = $name;
        $this->interfaceDef = new InterfaceDef($name, $this->namespace);
        $this->interfaceDef->sourceFile = $this->file;
        $interfaceName = $this->interfaceDef->getNamespacedName(false);
        $interfaceNameLower = strtolower($interfaceName);
        if (in_array($interfaceNameLower, self::BUILTIN_CLASS_NAMES, true)) {
            $this->fatalError($v, $interfaceName . ' is a built-in type');
        }

        $extendedInterfaces = [];
        foreach ($v->extends as $parent) {
            $parentName = $this->getNamespacedClassName($this->parseIdentifier($parent));
            // An interface may only extend interfaces. The parent's kind is
            // only known once its declaration has been prepared; a parent
            // declared later is validated by the Translator instead.
            if ($this->hasClass($parentName) || $this->isInternalClass($parentName)) {
                $this->fatalError($parent, "`{$interfaceName}` cannot implement `{$parentName}` - it is not an interface");
            }
            $parentNameLower = strtolower($parentName);
            if (isset($extendedInterfaces[$parentNameLower])) {
                $this->fatalError(
                    $parent,
                    "Interface `{$interfaceName}` cannot implement previously implemented interface `{$parentName}`",
                );
            }
            $extendedInterfaces[$parentNameLower] = true;
            $this->interfaceDef->extendsList[] = $parentName;
            if ($this->interfaceDef->extends === '') {
                $this->interfaceDef->extends = $parentName;
            }
            if (!$this->isInternalInterface($parentName)) {
                $this->recordSymbolUse($this->file, $this->getClassDependencySymbol($parentName));
            }
        }

        $interfaceDependencySymbol = $this->getClassDependencySymbol($interfaceNameLower);
        if ($this->getSymbolDeclarationFile($interfaceDependencySymbol) !== null) {
            $this->fatalError($v, "Duplicate interface `{$interfaceName}`");
        }

        $this->registerSymbolDeclaration($this->file, $interfaceDependencySymbol);
        $this->symbols->putInterface($this->escapeClass($interfaceName), $this->interfaceDef);
        $this->interfacesDefineInFile[$interfaceName] = $this->interfaceDef;

        foreach ($v->stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\ClassConst) {
                foreach ($stmt->consts as $const) {
                    $constName = $this->parseIdentifier($const->name);
                    if ($stmt->flags & (Modifiers::PRIVATE | Modifiers::PROTECTED)) {
                        $this->fatalError(
                            $stmt,
                            "Access type for interface constant `{$interfaceName}::{$constName}` must be public",
                        );
                    }
                    if ($stmt->type) {
                        $this->validateClassScopeTypeKeywords($stmt->type, true, false);
                        [$type, $class] = $this->resolveTypeDecl($stmt->type, self::DECL_TYPE_OF_CONST);
                        if ($this->typeNodeContainsCallable($stmt->type)) {
                            $this->fatalError(
                                $stmt,
                                "Class constant `{$interfaceName}::{$constName}` cannot have type `{$this->typeCheckNodeToString($stmt->type)}`",
                            );
                        }
                    } else {
                        $class = '';
                        $type = match ($const->value->getType()) {
                            'Expr_Array' => Type::ARRAY,
                            'Scalar_String' => Type::STR,
                            default => $this->detectLiteralConstantType($const->value),
                        };
                    }
                    if ($this->interfaceDef->hasConstant($constName)) {
                        $this->fatalError($stmt, "Duplicate constant `{$constName}`");
                    }
                    $constInfo = $this->parseClassLikeConstant($const, $this->parseModifiers($stmt->flags), $type, $class, $stmt->type ? $type : null);
                    $this->interfaceDef->constants[$constName] = $constInfo;
                }
                continue;
            }

            if ($stmt instanceof Node\Stmt\ClassMethod) {
                $methodName = $this->getMethodName($stmt);
                $this->assertKeywordMethodMayBeDeclared($stmt, $methodName, false);
                // Interface methods are implicitly public and abstract; Zend
                // rejects the modifiers below in this exact precedence order.
                if ($stmt->flags & (Modifiers::PRIVATE | Modifiers::PROTECTED)) {
                    $this->fatalError($stmt, "Access type for interface method `{$interfaceName}::{$methodName}()` must be public");
                }
                if ($stmt->flags & Modifiers::ABSTRACT) {
                    $this->fatalError($stmt, "Interface method `{$interfaceName}::{$methodName}()` must not be abstract");
                }
                if ($stmt->flags & Modifiers::FINAL) {
                    $this->fatalError($stmt, "Interface method `{$interfaceName}::{$methodName}()` must not be final");
                }
                if ($stmt->stmts !== null) {
                    $this->fatalError($stmt, "Interface function `{$interfaceName}::{$methodName}()` cannot contain body");
                }
                if ($this->interfaceDef->hasMethod($methodName)) {
                    $this->fatalError($stmt, "Duplicate method `{$methodName}`");
                }
                $this->method = $methodName;
                $methodDef = new MethodDef($this->parseModifiers($stmt->flags), $methodName);
                $methodDef->node = $stmt;
                $methodDef->functionDef = $this->parseFunctionDecl($stmt);
                $methodDef->functionDef->method = true;
                $this->assertCustomKeywordMethod(
                    $stmt,
                    $this->interfaceDef->getNamespacedName(false),
                    $methodName,
                    $methodDef->flags,
                    $methodDef->functionDef,
                    false,
                );
                $this->interfaceDef->addMethod($methodDef);
                $this->resetMethod();
                $this->resetFunction();
                continue;
            }

            if ($stmt instanceof Node\Stmt\Property) {
                $this->prepareInterfaceProperty($stmt);
                continue;
            }

            if (!$stmt instanceof Node\Stmt\Nop) {
                $this->fatalError($stmt, 'Unsupported interface statement: ' . $stmt->getType());
            }
        }

        $this->resetMethod();
        $this->resetFunction();
        $this->interface = '';
        $this->interfaceDef = null;
    }

    private function prepareInterfaceProperty(Node\Stmt\Property $property): void
    {
        if ($property->hooks === []) {
            $this->fatalError($property, 'Interfaces may only include hooked properties');
        }
        if ($property->flags & Modifiers::ABSTRACT) {
            $this->fatalError(
                $property,
                'Property in interface cannot be explicitly abstract. All interface members are implicitly abstract',
            );
        }
        if ($property->flags & (Modifiers::PRIVATE | Modifiers::PROTECTED)) {
            $this->fatalError($property, 'Property in interface cannot be protected or private');
        }
        if ($property->flags & Modifiers::FINAL) {
            $this->fatalError($property, 'Property in interface cannot be final');
        }
        if ($property->flags & Modifiers::STATIC) {
            $this->fatalError($property, 'Cannot declare hooks for static property');
        }
        if ($property->flags & Modifiers::READONLY) {
            $this->fatalError($property, 'Hooked properties cannot be readonly');
        }

        $readable = false;
        $writable = false;
        foreach ($property->hooks as $hook) {
            if ($hook->body !== null) {
                $this->fatalError($hook, 'Abstract property hook cannot have body');
            }
            $kind = strtolower($hook->name->toString());
            if ($kind === 'get') {
                if ($hook->byRef) {
                    $this->fatalError($hook, 'Property get hooks returning by reference are not supported');
                }
                if ($readable) {
                    $this->fatalError($hook, 'Cannot redeclare property hook "get"');
                }
                $readable = true;
            } elseif ($kind === 'set') {
                if ($writable) {
                    $this->fatalError($hook, 'Cannot redeclare property hook "set"');
                }
                if ($hook->params !== []) {
                    $this->fatalError(
                        $hook,
                        'Explicit setter parameters in interface property hooks are not supported yet',
                    );
                }
                $writable = true;
            } else {
                $this->fatalError($hook, "Unknown hook `{$kind}`, expected `get` or `set`");
            }
        }

        $this->validateClassScopeTypeKeywords($property->type, true, false);
        [$type, $class] = $this->resolveTypeDecl($property->type, self::DECL_TYPE_OF_PROPERTY);
        $nullable = $property->type instanceof NullableType;
        foreach ($property->props as $prop) {
            $name = $this->parseIdentifier($prop->name);
            if ($property->type !== null && $this->typeNodeContainsCallable($property->type)) {
                $this->fatalError(
                    $property,
                    "Property `{$this->interfaceDef->getNamespacedName(false)}::\${$name}` cannot have type `{$this->typeCheckNodeToString($property->type)}`",
                );
            }
            if ($property->getAttribute(FunctionAttributeLowering::OVERRIDE_ATTRIBUTE, false)) {
                $this->fatalCompileTimeAttribute(
                    $property,
                    'Override',
                    "{$this->interfaceDef->getNamespacedName(false)}::\${$name} has #[\\Override] attribute, "
                        . 'but no matching parent class property exists',
                );
            }
            if ($this->interfaceDef->hasProperty($name)) {
                $this->fatalError($property, "Duplicate property `{$name}`");
            }
            if ($prop->default !== null) {
                $this->fatalError($property, "Cannot specify default value for virtual hooked property {$this->interfaceDef->getNamespacedName(false)}::\${$name}");
            }

            $definition = new InterfacePropertyDef(
                $name,
                $this->parseModifiers($property->flags),
                $type,
                $nullable,
                $readable,
                $writable,
                $property,
            );
            $definition->class = $class;
            if ($property->type instanceof NullableType
                || $property->type instanceof UnionType
                || $property->type instanceof IntersectionType
            ) {
                $typeInfo = $this->buildTypeCheckFromNode($property->type);
                $definition->typeCheck = $typeInfo['check'];
                $definition->typeStr = $typeInfo['typeStr'];
            }
            $this->interfaceDef->properties[$name] = $definition;
        }
    }

    protected function parseTraitUseOptions(Node\Stmt\TraitUse $traitUse, array &$aliases, array &$ignored): void
    {
        foreach ($traitUse->adaptations as $index => $adaptation) {
            if ($adaptation instanceof Node\Stmt\TraitUseAdaptation\Alias) {
                $traits = [];
                $requestedTrait = null;
                if (!$adaptation->trait) {
                    // use THello1, THello2 {
                    //    hello as hello3;
                    // }
                    // No trait specified: add alias mappings for all traits, since the trait's method list is unavailable during preprocessing
                    $traits = $traitUse->traits;
                } else {
                    $traits[] = $adaptation->trait;
                    $requestedTrait = $this->getNamespacedClassName($this->parseIdentifier($adaptation->trait));
                }
                $methodName = $adaptation->method->toString();
                $group = $traitUse->getStartFilePos() . ':' . $index;
                foreach ($traits as $trait) {
                    $traitName = $this->getNamespacedClassName($this->parseIdentifier($trait));
                    /*
                     * For example:
                     * use TraitA { TraitA::method as newMethod}
                     * This means TraitA::method() is renamed to TraitA::newMethod()
                     */
                    $aliases[$this->getFullMethodName($traitName, $methodName)][] = [
                        'group' => $group,
                        'trait' => $requestedTrait,
                        'method' => $methodName,
                        'newName' => $adaptation->newName ? $adaptation->newName->toString() : $methodName,
                        'newModifier' => $adaptation->newModifier ?: 0,
                    ];
                }
            }
            if ($adaptation instanceof Node\Stmt\TraitUseAdaptation\Precedence) {
                if (!$adaptation->trait) {
                    $this->fatalError($traitUse, 'Trait precedence cannot be used without a trait');
                }
                $methodName = $adaptation->method->toString();
                $winnerTrait = $this->getNamespacedClassName($this->parseIdentifier($adaptation->trait));
                /*
                 * For example:
                 * use TraitA { TraitA::method insteadof TraitB}
                 * This means TraitB::method() is ignored, and TraitA::method() is actually executed
                 */
                foreach ($adaptation->insteadof as $trait2) {
                    $loserTrait = $this->getNamespacedClassName($this->parseIdentifier($trait2));
                    $ignored[$this->getFullMethodName($loserTrait, $methodName)][] = [
                        'winnerTrait' => $winnerTrait,
                        'loserTrait' => $loserTrait,
                        'method' => $methodName,
                    ];
                }
            }
        }
    }

    protected function prepareTraitUse(Node\Stmt\TraitUse $v): void
    {
        $aliases = [];
        $ignored = [];
        if ($v->adaptations) {
            $this->parseTraitUseOptions($v, $aliases, $ignored);
        }
        foreach ($v->traits as $trait) {
            $traitName = $this->getNamespacedClassName($this->parseIdentifier($trait));
            $this->classDef->usedTraits[] = $traitName;
            if (!$this->isInternalClass($traitName)) {
                $this->recordSymbolUse($this->file, $this->getClassDependencySymbol($traitName));
            }
        }
        foreach ($aliases as $fullMethodName => $aliasList) {
            foreach ($aliasList as $alias) {
                $this->classDef->traitAliases[$fullMethodName][] = $alias;
            }
        }
        foreach ($ignored as $fullMethodName => $rules) {
            foreach ($rules as $rule) {
                $this->classDef->traitIgnored[$fullMethodName][] = $rule;
            }
        }
    }
}
