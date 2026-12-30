<?php
/**
 * This file is part of TypePHP.
 *
 * @link     https://www.swoole.com/
 * @contact  service@swoole.com
 */

namespace TypePhp\Context;

use PhpParser\Node;
use PhpParser\Node\Expr;
use SplObjectStorage;
use TypePhp\Analysis\LocalStdContainerAnalyzer;
use TypePhp\Analysis\LocalStringFacts;
use TypePhp\Analysis\NativeContainerStorage;
use TypePhp\Analysis\SsaBuilder;
use TypePhp\Analysis\StacklessGeneratorPlan;
use TypePhp\Type;

class FunctionContext
{
    public ?StacklessGeneratorPlan $stacklessGenerator = null;

    /** SSA builder for the current function. Built once per function, discarded with the context. */
    public ?SsaBuilder $ssaBuilder = null;

    /** Map of SSA-stable object variable name => class name (SsaPropOptimizer). */
    public array $stableObjects = [];

    /**
     * SSA-stable variables whose sole definition is a concrete `new ClassName()`.
     * Unlike a declared/returned object type, these entries prove the exact
     * runtime class and may be used for conservative method devirtualization.
     *
     * @var array<string, string>
     */
    public array $exactObjects = [];

    /** Map of hoisted property refs: objName => [propName => true] (SsaPropOptimizer). */
    public array $hoistedProps = [];

    /** Map of properties that must not be hoisted: objName => [propName|'*' => true] (SsaPropOptimizer). */
    public array $unsafeObjectProps = [];

    /**
     * @var array<string, string>
     */
    public array $objects = [];

    /** @var array<string, string> Native Object pointer variable => fully-qualified class name. */
    public array $nativeObjects = [];

    /** @var array<string, string>|null Compiler-owned roots in the innermost protected region. */
    private ?array $nativeExceptionCleanups = null;

    /**
     * Native pointer variables proven non-null at the current parse point.
     *
     * Non-null Native parameters enter this set after their single function
     * entry check. Any assignment or unset conservatively removes the proof.
     *
     * @var array<string, true>
     */
    public array $nonNullNativeObjects = [];

    /** @var array<int, true> Receiver expression IDs with all Native slots initialized. */
    public array $nonNullNativeSlots = [];

    /**
     * Native Object locals whose allocation is proven not to escape this
     * function and is therefore backed by a NativeStackSlot instead of Wren.
     *
     * @var array<string, array{class: string, slot: string, allocationId: int, repeated: bool}>
     */
    public array $nativeStackPromotions = [];

    /** @var array<int, string> Temporary new-expression receiver sites charged to the stack budget. */
    public array $nativeTemporaryReceivers = [];

    /** @var array<string, true> Local aliases and temporary pointers into block-scoped stack slots. */
    public array $nativeStackAliases = [];

    /**
     * Declared object constraints that are not used for native-call dispatch.
     *
     * @var array<string, string>
     */
    public array $declaredObjects = [];

    /**
     * @var array<string, array>
     */
    private array $stdStorage = [];

    /** @var array<string, int> Active foreach depth for resizable container bindings. */
    private array $stdContainerIterationDepths = [];
    /** @var array<string, array{kind: string, keyType: string, type: string, class: ?string}> */
    private array $typedArrays = [];
    public array $localVars = [];
    /** @var array<string, string> Local variable => forced fallback storage type. */
    public array $varTypeDegradations = [];
    /** @var array<string, true> Locals explicitly created through std::int/float/bool. */
    public array $explicitNativeTypeVars = [];
    /** @var array<string, string> C++ initializers folded into function-scope local declarations. */
    public array $localVarInitializers = [];
    public ?LocalStringFacts $localStrings = null;
    /**
     * Proven non-escaping local Closure candidates. These are declaration-site
     * plans only. Keep them after lowering so repeated parses of the same AST
     * still select the local lambda path; emitted bindings are tracked below.
     *
     * @var array<string, array{assignment: Expr\Assign, closure: Expr\Closure|Expr\ArrowFunction|Expr\FuncCall|Expr\StaticCall, calls: int}>
     */
    private array $localClosureCandidates = [];
    /** @var array<string, array{type: string, class: string}> Result contracts of emitted C++ lambdas. */
    private array $nativeLocalClosures = [];
    /** @var array<string, Expr\Assign> */
    private array $literalArrayCandidates = [];
    /** @var array<string, array{shape:array, initializer:?Expr\Array_}> */
    private array $literalArrayShapes = [];
    private array $constantLiteralCandidates = [];
    /** @var array<string, Expr\Array_> Compile-time bindings with no runtime CV. */
    private array $constantLiteralBindings = [];
    /** Bindings which may be replaced through a reference outside a branch. */
    private array $unsafeObjectBindings = [];
    private array $objectBindingWrites = [];
    private array $directAssignments = [];
    private array $unsetLocals = [];
    /** @var array<string, string> Scoped instanceof upper bounds. */
    private array $refinedObjectClasses = [];
    /** @var array<string, string> typed-ref local => directly referenced local. */
    public array $typedRefBindings = [];
    /** @var array<string, string> typed-ref local => canonical fixed-storage root. */
    public array $typedRefRoots = [];
    /** @var array<string, array<string, true>> canonical root => aliases. */
    public array $typedRefAliases = [];
    /** @var list<array<string, string>> active dynamic-call root => RefWrap variable scopes. */
    private array $typedRefBridgeScopes = [];
    public array $staticVars = [];
    public array $globalVars = [];

    /** @var array<string, string> Class name => Object local used as a static-call carrier. */
    private array $ceWrappers = [];
    /** @var array<string, string> Process-stable class name => function-local zend_class_entry* variable. */
    private array $classEntryPtrs = [];
    /** @var array<string, string> Per-invocation cache variables for calls inside loops. */
    public array $localCallCaches = [];
    /** @var array<string, string> Immutable literal lookup => local string pointer. */
    public array $loopLiteralKeys = [];
    /** @var array<string, string> Persistent property offset expression => local offset. */
    public array $loopPropertyOffsets = [];
    /** @var array<string,string> Reusable declaration caches, never live object or bucket addresses. */
    public array $indexedPropertyCaches = [];
    /** @var array<string, list<string>> Dispatch hints only, never static proofs. */
    public array $objectAlternatives = [];
    /** @var array<string, list<string>> Possible callable names, checked again at invocation. */
    public array $stringAlternatives = [];
    /** @var array<string, true> Hints only. Always guard the runtime class. */
    public array $weakReferenceLocals = [];
    /** Reusable php::CallableScope local, created only when this function performs scoped calls. */
    private ?string $callableScopeVar = null;
    /** This function reads the late-static-bound class entry. */
    private bool $needsCalledCe = false;
    /** This function reads the late-static-bound class name. */
    private bool $needsCalledClass = false;
    /** This generated body needs a temporary lexical scope on the nearest user-code frame. */
    private bool $needsUserCodeCallableScope = false;
    public int $tmpVarIndex = 0;
    public array $arguments = [];
    /** @var array<string, array{params: list<string>, result: string}> */
    public array $callbackSignatures = [];
    public array $functionStatements = [];
    private ?LocalStdContainerAnalyzer $localStdContainers = null;
    private ?NativeContainerStorage $nativeContainerStorage = null;
    /** @var array<string, \TypePhp\Analysis\NativeCallbackInitialization> */
    public array $callbackInitialization = [];
    public string $nativeCallbackReturnClass = '';
    /** Locals first declared in a sibling arm are still unbound in this arm. */
    public array $unboundBranchLocals = [];
    /** @var array<string, array{params: list<string>, writes: int}> Reference positions only, never a std::func type. */
    public array $callbackReferenceLayouts = [];
    /** @var array<string, true> Bindings protected by #[Immutable]. */
    public array $immutableVars = [];
    /** @var array<string, true> Immutable bindings which may contain object identity. */
    public array $immutableObjectVars = [];
    /** True while parsing a breakable loop or switch. */
    public bool $inLoop = false;
    /** True while parsing a for/foreach/while/do-while body. */
    public bool $inContinuableLoop = false;
    /** Number of breakable constructs (loops and switches) enclosing the statement being parsed. */
    public int $breakableDepth = 0;
    /** True when the innermost enclosing breakable construct is a switch, not a loop. */
    public bool $breakableIsSwitch = false;
    public bool $inClosure = false;
    public bool $inThreadEntry = false;

    /** Lexical PHP closure name; null for named functions, including generated callbacks. */
    public ?string $closureMagicName = null;
    public ?array $closureReturnTypeCheck = null;
    public string $closureReturnTypeStr = '';
    public ?string $closureNativeReturnType = null;
    public ?ClosureBodies $closureBodies = null;

    /** True if any break N (N > 1) appears in this function. */
    public bool $hasMultiLevelBreak = false;

    /** True if any continue N (N > 1) appears in this function. */
    public bool $hasMultiLevelContinue = false;

    public StatementBuffer $statements;
    /**
     * Materialized expression results belong to the context that emitted their
     * assignments. Repeated parses in this context reuse the same temporary;
     * another context lowering the same AST must emit its own assignment.
     *
     * @var SplObjectStorage<Node, string>
     */
    private SplObjectStorage $materializedExpressions;
    public array $objectProps;
    /** @var array<string, array{name: string, accessorName: string, resolver: string}> */
    private array $staticPropRefs = [];
    public int $scopeLevel = 0;
    /**
     * @var array<int, ScopeContext>
     */
    public array $scopeLayouts = [];

    public function __construct()
    {
        $this->statements = new StatementBuffer();
        $this->materializedExpressions = new SplObjectStorage();
        $this->localVars = [];
        $this->varTypeDegradations = [];
        $this->explicitNativeTypeVars = [];
        $this->localVarInitializers = [];
        $this->localClosureCandidates = [];
        $this->nativeLocalClosures = [];
        $this->typedRefBindings = [];
        $this->typedRefRoots = [];
        $this->typedRefAliases = [];
        $this->typedRefBridgeScopes = [];
        $this->staticVars = [];
        $this->arguments = [];
        $this->callbackSignatures = [];
        $this->functionStatements = [];
        $this->localStdContainers = null;
        $this->callbackInitialization = [];
        $this->nativeCallbackReturnClass = '';
        $this->unboundBranchLocals = [];
        $this->callbackReferenceLayouts = [];
        $this->immutableVars = [];
        $this->immutableObjectVars = [];
        $this->objects = [];
        $this->nativeObjects = [];
        $this->nonNullNativeObjects = [];
        $this->nonNullNativeSlots = [];
        $this->nativeStackPromotions = [];
        $this->nativeTemporaryReceivers = [];
        $this->nativeStackAliases = [];
        $this->declaredObjects = [];
        $this->stdStorage = [];
        $this->stdContainerIterationDepths = [];
        $this->objectProps = [];
        $this->ssaBuilder = null;
        $this->stableObjects = [];
        $this->exactObjects = [];
        $this->hoistedProps = [];
        $this->unsafeObjectProps = [];
        $this->staticPropRefs = [];
        $this->ceWrappers = [];
        $this->classEntryPtrs = [];
        $this->localCallCaches = [];
        $this->loopLiteralKeys = [];
        $this->loopPropertyOffsets = [];
        $this->indexedPropertyCaches = [];
        $this->objectAlternatives = [];
        $this->stringAlternatives = [];
        $this->weakReferenceLocals = [];
        $this->callableScopeVar = null;
        $this->needsCalledCe = false;
        $this->needsCalledClass = false;
        $this->tmpVarIndex = 0;
        $this->scopeLayouts = [];
        $this->scopeLevel = 0;
        $this->inLoop = false;
        $this->inContinuableLoop = false;
        $this->inClosure = false;
        $this->inThreadEntry = false;
        $this->closureMagicName = null;
        $this->closureReturnTypeCheck = null;
        $this->closureReturnTypeStr = '';
        $this->closureNativeReturnType = null;
        $this->closureBodies = null;
    }

    public function hasLocalExceptionHandler(): bool
    {
        return $this->nativeExceptionCleanups !== null;
    }

    public function trackNativeTemporary(string $name, string $cleanup): void
    {
        if ($this->nativeExceptionCleanups !== null) {
            $this->nativeExceptionCleanups[$name] = $cleanup;
        }
    }

    /** @return array{string, list<string>} */
    public function captureNativeExceptionCleanups(callable $lower): array
    {
        $outer = $this->nativeExceptionCleanups;
        $this->nativeExceptionCleanups = [];
        try {
            $code = $lower();
            return [$code, array_values($this->nativeExceptionCleanups)];
        } finally {
            $this->nativeExceptionCleanups = $outer;
        }
    }

    public function addLocalVar(string $name, string $type): void
    {
        $this->localVars[$name] = $this->varTypeDegradations[$name] ?? $type;
    }

    /** Look up only this AST object's result in the current emission scope. */
    public function getMaterializedExpression(Node $expression): ?string
    {
        return $this->materializedExpressions->offsetExists($expression)
            ? $this->materializedExpressions->offsetGet($expression)
            : null;
    }

    /** Publish the assignment and cached result together, after storage exists. */
    public function registerMaterializedExpression(Node $expression, string $temporary, string $assignment): void
    {
        if (!isset($this->localVars[$temporary]) || $assignment === '') {
            throw new \LogicException('Materialized expressions require local storage and an assignment');
        }
        $this->statements->addBefore($assignment);
        $this->materializedExpressions->offsetSet($expression, $temporary);
    }

    /** @param callable(): string $allocateName */
    public function getOrCreateCallableScope(callable $allocateName): string
    {
        if ($this->callableScopeVar === null) {
            $this->callableScopeVar = $allocateName();
        }
        return $this->callableScopeVar;
    }

    /** Inspect declarations without reserving or marking another scope. */
    public function getCallableScopeVariable(): ?string
    {
        return $this->callableScopeVar;
    }

    /**
     * Commit the guard requirement only after its declaration is reserved.
     *
     * @param callable(): string $allocateName
     */
    public function requireUserCodeCallableScope(callable $allocateName): void
    {
        $this->getOrCreateCallableScope($allocateName);
        $this->needsUserCodeCallableScope = true;
    }

    public function needsUserCodeCallableScope(): bool
    {
        return $this->needsUserCodeCallableScope;
    }

    public function requireCalledCe(): string
    {
        $this->needsCalledCe = true;
        return '_typephp_called_ce';
    }

    /** The called class name always depends on the called class entry. */
    public function requireCalledClass(): string
    {
        $this->needsCalledCe = true;
        $this->needsCalledClass = true;
        return '_typephp_called_class';
    }

    public function needsCalledCe(): bool
    {
        return $this->needsCalledCe;
    }

    public function needsCalledClass(): bool
    {
        return $this->needsCalledClass;
    }

    /**
     * Reserve a class-entry name lazily. The caller decides which classes can
     * be hoisted; these pointers have separate declarations, not Object storage.
     *
     * @param callable(): string $allocateName
     */
    public function getOrCreateLocalClassEntry(string $className, callable $allocateName): string
    {
        if (isset($this->classEntryPtrs[$className])) {
            return $this->classEntryPtrs[$className];
        }
        $entry = $allocateName();
        $this->classEntryPtrs[$className] = $entry;
        return $entry;
    }

    /** @return array<string, string> Entries in first-use declaration order. */
    public function getLocalClassEntries(): array
    {
        return $this->classEntryPtrs;
    }

    /**
     * Register the carrier's local storage with its class mapping. Initialization
     * belongs in the function preamble so it dominates all static-call branches.
     *
     * @param callable(): string $allocateName
     */
    public function getOrCreateClassWrapper(string $className, callable $allocateName): string
    {
        if (isset($this->ceWrappers[$className])) {
            return $this->ceWrappers[$className];
        }
        $object = $allocateName();
        $this->addLocalVar($object, Type::OBJECT);
        $this->ceWrappers[$className] = $object;
        return $object;
    }

    /** @return array<string, string> Carriers in first-use initialization order. */
    public function getClassWrappers(): array
    {
        return $this->ceWrappers;
    }

    /**
     * Install analysis plans before body lowering begins. Keys are PHP source
     * names, whereas emitted bindings use the caller's escaped C++ names.
     *
     * @param array<string, array{assignment: Expr\Assign, closure: Expr\Closure|Expr\ArrowFunction|Expr\FuncCall|Expr\StaticCall, calls: int}> $candidates
     */
    public function setLocalClosureCandidates(array $candidates): void
    {
        if ($this->nativeLocalClosures !== []) {
            throw new \LogicException('Cannot replace local Closure plans after lambda emission');
        }
        $this->localClosureCandidates = $candidates;
    }

    /** @return array{assignment: Expr\Assign, closure: Expr\Closure|Expr\ArrowFunction, calls: int}|null */
    public function getLocalClosureCandidate(Expr\Assign $assignment): ?array
    {
        if (!$assignment->var instanceof Expr\Variable || !is_string($assignment->var->name)) {
            return null;
        }
        $candidate = $this->localClosureCandidates[$assignment->var->name] ?? null;
        return $candidate !== null && $candidate['assignment'] === $assignment
            && !$candidate['closure'] instanceof Expr\CallLike ? $candidate : null;
    }

    public function localFunctionReference(string $name): ?Expr\CallLike
    {
        $target = $this->localClosureCandidates[$name]['closure'] ?? null;
        return $target instanceof Expr\CallLike ? $target : null;
    }

    /** Commit storage only after the matched candidate has lowered successfully. */
    public function registerNativeLocalClosure(
        string $name,
        Expr\Assign $assignment,
        array $result = ['type' => Type::VAR, 'class' => ''],
    ): void
    {
        if ($this->getLocalClosureCandidate($assignment) === null) {
            throw new \LogicException('Native local Closures require a matching assignment plan');
        }
        $this->addLocalVar($name, Type::OBJECT);
        $this->nativeLocalClosures[$name] = $result;
    }

    public function isNativeLocalClosure(string $name): bool
    {
        return isset($this->nativeLocalClosures[$name]);
    }

    public function registerRecursiveClosureParameter(string $name, array $result): void
    {
        $this->arguments[$name] = Type::OBJECT;
        $this->addLocalVar($name, Type::OBJECT);
        $this->nativeLocalClosures[$name] = $result;
    }

    /** @return array{type: string, class: string} */
    public function getNativeLocalClosureResult(string $name): array
    {
        return $this->nativeLocalClosures[$name] ?? ['type' => Type::VAR, 'class' => ''];
    }

    public function setLiteralArrayCandidates(array $candidates): void
    {
        $this->literalArrayCandidates = $candidates;
    }

    public function isLiteralArrayCandidate(Expr\Assign $assignment): bool
    {
        return $assignment->var instanceof Expr\Variable && is_string($assignment->var->name)
            && ($this->literalArrayCandidates[$assignment->var->name] ?? null) === $assignment;
    }

    public function registerLiteralArrayShape(string $name, array $shape, ?Expr\Array_ $initializer = null): void
    {
        $this->literalArrayShapes[$name] = ['shape' => $shape, 'initializer' => $initializer];
    }

    public function getLiteralArrayShape(string $name): ?array
    {
        return $this->literalArrayShapes[$name]['shape'] ?? null;
    }

    public function getLiteralArrayInitializer(string $name): ?Expr\Array_
    {
        return $this->literalArrayShapes[$name]['initializer'] ?? null;
    }

    public function setConstantLiteralCandidates(array $candidates): void
    {
        $this->constantLiteralCandidates = $candidates;
    }

    public function isConstantLiteralCandidate(Expr\Assign $assignment): bool
    {
        return ($this->constantLiteralCandidates[$assignment->var->name] ?? null) === $assignment;
    }

    public function bindConstantLiteral(string $name, Expr\Array_ $literal): void
    {
        $this->constantLiteralBindings[$name] = $literal;
    }

    public function getConstantLiteral(string $name): ?Expr\Array_
    {
        return $this->constantLiteralBindings[$name] ?? null;
    }

    public function setUnsafeObjectBindings(array $bindings): void
    {
        $this->unsafeObjectBindings = $bindings;
    }

    public function canRefineObjectBinding(string $name): bool
    {
        return !isset($this->unsafeObjectBindings['*']) && !isset($this->unsafeObjectBindings[$name]);
    }

    public function setObjectBindingWrites(array $writes, array $directAssignments, array $unsetLocals): void
    {
        $this->objectBindingWrites = $writes;
        $this->directAssignments = $directAssignments;
        $this->unsetLocals = $unsetLocals;
    }

    public function localStdContainers(callable $isBuiltin, array $imports): LocalStdContainerAnalyzer
    {
        return $this->localStdContainers ??= new LocalStdContainerAnalyzer($this->functionStatements, $isBuiltin, $imports);
    }

    public function nativeContainerStorage(callable $isBuiltin): NativeContainerStorage
    {
        return $this->nativeContainerStorage ??= new NativeContainerStorage($this->functionStatements, $isBuiltin);
    }

    public function hasUnstructuredBindings(): bool
    {
        return isset($this->objectBindingWrites['*']);
    }

    public function needsStdBindingSlot(string $name, bool $parameter = false): bool
    {
        return $this->hasUnstructuredBindings() || isset($this->unsetLocals[$name])
            || ($this->directAssignments[$name] ?? 0) !== ($parameter ? 0 : 1);
    }

    public function isStdBound(string $name): bool
    {
        return isset($this->scopeLayouts[$this->scopeLevel - 1]->boundStdContainers[$name]);
    }

    public function hasStdStorage(): bool
    {
        return $this->stdStorage !== [];
    }

    public function hasUnsetLocals(): bool
    {
        return $this->unsetLocals !== [];
    }

    /** A short-circuit operand shares its parent's lexical scope. */
    public function withStdBindings(array $bindings, callable $lower): mixed
    {
        if (!$bindings) {
            return $lower();
        }
        $scope = $this->currentScope();
        $saved = $scope->boundStdContainers;
        $scope->boundStdContainers += $bindings;
        try {
            return $lower();
        } finally {
            $scope->boundStdContainers = $saved;
        }
    }

    public function currentScope(): ScopeContext
    {
        return $this->scopeLayouts[$this->scopeLevel - 1];
    }

    public function setStdBound(string $name, bool $bound): void
    {
        $scope = $this->currentScope();
        if ($bound) {
            $scope->boundStdContainers[$name] = true;
        } else {
            unset($scope->boundStdContainers[$name]);
        }
    }

    public function getObjectBindingWriteCount(string $name): int
    {
        return isset($this->objectBindingWrites['*']) ? PHP_INT_MAX : ($this->objectBindingWrites[$name] ?? 0);
    }

    public function getRefinedObjectClass(string $name): string
    {
        return $this->refinedObjectClasses[$name] ?? '';
    }

    /** Restore only refined names, retaining facts for other branch locals. */
    public function withRefinedObjectClasses(array $bindings, callable $callback): mixed
    {
        $objects = $this->objects;
        $declared = $this->declaredObjects;
        $stable = $this->stableObjects;
        $exact = $this->exactObjects;
        $refined = $this->refinedObjectClasses;
        foreach ($bindings as $name => $binding) {
            $this->declaredObjects[$name] = $binding['class'];
            $this->refinedObjectClasses[$name] = $binding['class'];
            unset($this->objects[$name], $this->stableObjects[$name], $this->exactObjects[$name]);
            if ($binding['exact']) {
                $this->objects[$name] = $binding['class'];
                $this->stableObjects[$name] = $binding['class'];
                $this->exactObjects[$name] = $binding['class'];
            }
        }
        try {
            return $callback();
        } finally {
            $this->objects = array_diff_key($this->objects, $bindings) + array_intersect_key($objects, $bindings);
            $this->declaredObjects = array_diff_key($this->declaredObjects, $bindings) + array_intersect_key($declared, $bindings);
            $this->stableObjects = array_diff_key($this->stableObjects, $bindings) + array_intersect_key($stable, $bindings);
            $this->exactObjects = array_diff_key($this->exactObjects, $bindings) + array_intersect_key($exact, $bindings);
            $this->refinedObjectClasses = $refined;
        }
    }

    /**
     * Register one lazy static-property accessor per semantic key, retaining
     * its first resolver and declaration order within this function context.
     * Only the raw Zend slot is cached; each access still reads its live value.
     */
    public function registerStaticPropertySlot(string $key, string $resolver): string
    {
        if (isset($this->staticPropRefs[$key])) {
            return $this->staticPropRefs[$key]['accessorName'] . '()';
        }

        $index = count($this->staticPropRefs);
        $accessorName = '_typephp_static_property_' . $index;
        $this->staticPropRefs[$key] = [
            'name' => '_typephp_static_property_slot_' . $index,
            'accessorName' => $accessorName,
            'resolver' => $resolver,
        ];
        return $accessorName . '()';
    }

    /** @return array<string, array{name: string, accessorName: string, resolver: string}> */
    public function getStaticPropertySlots(): array
    {
        return $this->staticPropRefs;
    }

    public function getTypedArrayContract(string $name): ?array
    {
        return $this->typedArrays[$name] ?? null;
    }

    /** Attach a checked contract after the caller has registered fixed array storage. */
    public function registerTypedArrayContract(string $name, array $definition): void
    {
        if (!in_array($this->localVars[$name] ?? null, [Type::ARRAY, Type::ARRAY_REF], true)
            || isset($this->varTypeDegradations[$name])
            || isset($this->globalVars[$name])
            || isset($this->staticVars[$name])) {
            throw new \LogicException('Typed array contracts require fixed local array storage');
        }
        if (isset($this->typedArrays[$name]) && $this->typedArrays[$name] !== $definition) {
            throw new \LogicException('Typed array bindings must retain an identical list/dict contract');
        }
        if (isset($this->typedRefRoots[$name])
            && $this->getTypedArrayContract($this->getTypedRefRoot($name)) !== $definition) {
            throw new \LogicException('Typed array aliases must retain their root contract');
        }
        $this->typedArrays[$name] = $definition;
    }

    /** Import only the contract; destination storage and reference identity belong to its caller. */
    public function importTypedArrayContract(FunctionContext $source, string $name): void
    {
        $definition = $source->getTypedArrayContract($name);
        if ($definition !== null) {
            $this->registerTypedArrayContract($name, $definition);
        }
    }

    /** Commit container metadata and its local storage without changing parameter ABI. */
    public function registerStdStorage(string $name, array $info): void
    {
        $type = Type::stdContainerType($info['kind']);
        if (isset($this->varTypeDegradations[$name]) || $this->getTypedArrayContract($name) !== null) {
            throw new \LogicException('Std containers require fixed container storage');
        }
        $existingType = $this->localVars[$name] ?? null;
        if ($existingType !== null && $existingType !== $type
            && !($existingType === Type::VAR && ($this->arguments[$name] ?? null) === Type::VAR)) {
            throw new \LogicException('Std container metadata must match its local storage type');
        }
        $this->addLocalVar($name, $type);
        $this->stdStorage[$name] = $info;
    }

    /** Track aliases for foreach without allocating a local or duplicating the request root. */
    public function registerStdAccessor(string $key, array $info, string $accessor): void
    {
        $info['accessor'] = $accessor;
        $this->stdStorage[$key] = $info;
    }

    public function getStdStorageInfo(string $name): ?array
    {
        return $this->stdStorage[$name] ?? null;
    }

    public function isStdContainerIterating(string $name): bool
    {
        return !empty($this->stdContainerIterationDepths[$name]);
    }

    /** Protect all foreach lowering, including target validation before the body. */
    public function withStdContainerIteration(string $name, callable $callback): mixed
    {
        $info = $this->getStdStorageInfo($name);
        if ($info === null) {
            throw new \LogicException('Iteration requires registered std container storage');
        }
        // Rebinding a returned array can release its Box and invalidate iterators.
        if ($info['kind'] === 'array' && !isset($info['checkedBinding'])) {
            return $callback();
        }
        $depth = $this->stdContainerIterationDepths[$name] ?? 0;
        $this->stdContainerIterationDepths[$name] = $depth + 1;
        try {
            return $callback();
        } finally {
            if ($depth === 0) {
                unset($this->stdContainerIterationDepths[$name]);
            } else {
                $this->stdContainerIterationDepths[$name] = $depth;
            }
        }
    }

    /** Analysis types are provisional; they do not change the storage plan. */
    public function setInferredLocalType(string $name, string $type): void
    {
        $this->localVars[$name] = $type;
    }

    public function planVariantStorage(string $name): void
    {
        $this->varTypeDegradations[$name] = Type::VAR;
    }

    /**
     * Only the PHP-visible local copy loses its object contract. The original
     * parameter ABI in arguments and the FunctionDef signature remain intact.
     */
    public function degradeArgumentStorageToVariant(string $name): void
    {
        if (!isset($this->arguments[$name])) {
            throw new \LogicException('Argument storage degradation requires a registered parameter');
        }
        $storageType = $this->localVars[$name] ?? Type::VAR;
        if (isset($this->nativeObjects[$name])
            || $storageType === Type::REF
            || Type::isTypedRefType($storageType)
        ) {
            throw new \LogicException('Native pointers and reference bindings cannot degrade to Variant storage');
        }
        $this->planVariantStorage($name);
        $this->addLocalVar($name, Type::VAR);
        $this->forgetObjectDispatchClass($name);
        unset($this->declaredObjects[$name]);
        $this->invalidateObjectTypeProofs($name);
    }

    public function declareObjectClass(string $name, string $class): void
    {
        $this->declaredObjects[$name] = $class;
    }

    public function bindObjectDispatchClass(string $name, string $class): void
    {
        $this->objects[$name] = $class;
    }

    public function bindNativeObjectClass(string $name, string $class): void
    {
        $class = ltrim($class, '\\');
        $this->nativeObjects[$name] = $class;
        $this->bindObjectDispatchClass($name, $class);
    }

    /** Suppress native method dispatch without erasing a declared constraint or pointer ABI. */
    public function forgetObjectDispatchClass(string $name): void
    {
        unset($this->objects[$name]);
    }

    public function recordStableObjectClass(string $name, string $class, bool $exact): void
    {
        $this->stableObjects[$name] = $class;
        if ($exact) {
            $this->exactObjects[$name] = $class;
        } else {
            unset($this->exactObjects[$name]);
        }
    }

    /** Runtime proofs can expire while declared classes and native storage stay fixed. */
    public function invalidateObjectTypeProofs(string $name): void
    {
        unset($this->stableObjects[$name], $this->exactObjects[$name], $this->nonNullNativeObjects[$name]);
    }

    public function markNativeObjectNonNull(string $name): void
    {
        $this->nonNullNativeObjects[$name] = true;
    }

    public function forgetNativeObjectNonNull(string $name): void
    {
        unset($this->nonNullNativeObjects[$name]);
    }

    public function registerReferenceCaptureLocal(string $name): void
    {
        if (!isset($this->localVars[$name]) && !isset($this->staticVars[$name])) {
            $this->localVars[$name] = Type::REF;
        }
    }

    /**
     * Capture a standalone initializer's value, appended locals and statements.
     * Materialized expressions belong to that helper, never to its caller or
     * another helper lowering the same AST. Keep temporary numbering monotonic
     * and retain updates to existing bindings, as this is not analysis rollback.
     *
     * @return array{mixed, array<string, string>, list<string>, list<string>}
     */
    public function captureInitializer(callable $lower): array
    {
        $originalCount = count($this->localVars);
        $materializedExpressions = $this->materializedExpressions;
        $this->materializedExpressions = new SplObjectStorage();
        try {
            [$value, $before, $after] = $this->statements->capture($lower);
            $locals = array_slice($this->localVars, $originalCount, null, true);
            return [$value, $locals, $before, $after];
        } finally {
            $this->localVars = array_slice($this->localVars, 0, $originalCount, true);
            $this->materializedExpressions = $materializedExpressions;
        }
    }

    /** Object identity implies an immutable binding; weaker facts never erase it. */
    public function markImmutableBinding(string $name, bool $mayBeObject = false): void
    {
        $this->immutableVars[$name] = true;
        if ($mayBeObject) {
            $this->immutableObjectVars[$name] = true;
        }
    }

    /** Import only the selected binding; a mutable source cannot create a contract. */
    public function importImmutableBinding(FunctionContext $source, string $name, bool $mayBeObject = false): void
    {
        if (isset($source->immutableVars[$name])) {
            $this->markImmutableBinding($name, $mayBeObject || isset($source->immutableObjectVars[$name]));
        }
    }

    public function registerTypedRefLocal(string $name, string $target, string $type): void
    {
        if (!Type::isTypedRefType($type)) {
            throw new \LogicException('Typed reference local requires a typed-ref type');
        }
        $root = $this->getTypedRefRoot($target);
        $this->addLocalVar($name, $type);
        $this->localVarInitializers[$name] = $target;
        $this->typedRefBindings[$name] = $target;
        $this->typedRefRoots[$name] = $root;
        $this->typedRefAliases[$root][$name] = true;
    }

    public function getTypedRefRoot(string $name): string
    {
        return $this->typedRefRoots[$name] ?? $name;
    }

    public function withTypedRefBridgeScope(callable $lower): mixed
    {
        $this->typedRefBridgeScopes[] = [];
        try {
            return $lower();
        } finally {
            array_pop($this->typedRefBridgeScopes);
        }
    }

    public function findTypedRefBridge(string $name): ?string
    {
        $scope = $this->activeTypedRefBridgeScope();
        return $this->typedRefBridgeScopes[$scope][$this->getTypedRefRoot($name)] ?? null;
    }

    public function registerTypedRefBridge(string $name, string $wrapper): void
    {
        $scope = $this->activeTypedRefBridgeScope();
        $root = $this->getTypedRefRoot($name);
        $existing = $this->typedRefBridgeScopes[$scope][$root] ?? null;
        if ($existing !== null && $existing !== $wrapper) {
            throw new \LogicException('Typed reference aliases must reuse one bridge within a call');
        }
        $this->typedRefBridgeScopes[$scope][$root] = $wrapper;
    }

    private function activeTypedRefBridgeScope(): int
    {
        $scope = array_key_last($this->typedRefBridgeScopes);
        if ($scope === null) {
            throw new \LogicException('Typed reference bridge requires an active call-argument scope');
        }
        return $scope;
    }

    public function enterScope(?ScopeContext $scope = null): void
    {
        $this->scopeLayouts[$this->scopeLevel] = $scope ?? new ScopeContext();
        $this->scopeLevel++;
    }

    public function leaveScope(): void
    {
        $this->scopeLevel--;
        unset($this->scopeLayouts[$this->scopeLevel]);
    }

    /** Parse a lexical scope without leaking its layout on failure. */
    public function withScope(callable $callback, ?ScopeContext $scope = null): mixed
    {
        $this->enterScope($scope);
        try {
            return $callback();
        } finally {
            $this->leaveScope();
        }
    }

    /**
     * Switches count towards break/continue levels, but do not by themselves
     * permit continue. A switch inside a loop retains that enclosing loop.
     */
    public function withBreakableContext(bool $isSwitch, callable $callback): mixed
    {
        $inLoop = $this->inLoop;
        $inContinuableLoop = $this->inContinuableLoop;
        $breakableIsSwitch = $this->breakableIsSwitch;
        $breakableDepth = $this->breakableDepth;
        $this->inLoop = true;
        $this->inContinuableLoop = $inContinuableLoop || !$isSwitch;
        $this->breakableIsSwitch = $isSwitch;
        $this->breakableDepth = $breakableDepth + 1;
        try {
            return $callback();
        } finally {
            $this->inLoop = $inLoop;
            $this->inContinuableLoop = $inContinuableLoop;
            $this->breakableIsSwitch = $breakableIsSwitch;
            $this->breakableDepth = $breakableDepth;
        }
    }

    /**
     * Run function-entry analysis with provisional storage and emission state.
     * Restore the entry storage and discard lowering temporaries on every exit.
     * SSA, stable/exact class proofs, unsafe-property facts, storage degradation
     * plans and Immutable contracts intentionally survive this boundary.
     * Apply final loop-counter types to the restored storage after returning.
     */
    public function withAnalysisTemporaries(callable $callback): mixed
    {
        $checkpoint = new AnalysisCheckpoint($this);
        try {
            return $callback();
        } finally {
            $checkpoint->restore($this);
            $this->clearAnalysisTemporaries();
        }
    }

    private function clearAnalysisTemporaries(): void
    {
        $this->literalArrayShapes = [];
        $this->constantLiteralBindings = [];
        $this->localVarInitializers = [];
        $this->localClosureCandidates = [];
        $this->nativeLocalClosures = [];
        $this->typedRefBindings = [];
        $this->typedRefRoots = [];
        $this->typedRefAliases = [];
        $this->typedRefBridgeScopes = [];
        $this->nativeStackPromotions = [];
        $this->nativeTemporaryReceivers = [];
        $this->nativeStackAliases = [];
        $this->statements->clear();
        $this->materializedExpressions = new SplObjectStorage();
        $this->objectProps = [];
        $this->hoistedProps = [];
        $this->staticPropRefs = [];
        $this->classEntryPtrs = [];
        $this->localCallCaches = [];
        $this->loopLiteralKeys = [];
        $this->loopPropertyOffsets = [];
        $this->indexedPropertyCaches = [];
        $this->objectAlternatives = [];
        $this->stringAlternatives = [];
        $this->weakReferenceLocals = [];
        $this->needsCalledCe = false;
        $this->needsCalledClass = false;
        $this->scopeLayouts = [];
        $this->scopeLevel = 0;
        $this->inLoop = false;
        $this->inContinuableLoop = false;
    }
}
