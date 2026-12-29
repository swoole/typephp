<?php

namespace TypePhp\Analysis\Reachability;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use TypePhp\Syntax\NameResolver;
use TypePhp\Transform\CompileTimeAttribute;
use TypePhp\Transform\ThreadValidationVisitor;

/** One pristine AST per file. No registrations in the compiler's symbol repository. */
final class FileDependencyCollector
{
    /** @var list<string> */
    private array $declares = [];
    /** @var array<string, int> First source line for each referenced symbol. */
    private array $uses = [];
    /** @var array<string, string> Imports for TypePHP bare callable arguments. */
    private array $functions = [];
    private string $dynamic = '';
    private string $root = '';
    private ?Stmt\Class_ $currentClass = null;
    private ?Expr\Variable $entryCallback = null;

    /** @param list<Stmt> $ast */
    public function collect(array $ast): array
    {
        $this->declares = [];
        $this->uses = [];
        $this->functions = [];
        $this->dynamic = '';
        $this->root = '';
        $this->currentClass = null;
        $this->entryCallback = null;
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver(null, ['replaceNodes' => false]));
        $resolved = $traverser->traverse($ast);
        if (isset($resolved[0]) && $resolved[0]->getAttribute('typephpAsyncRuntime', []) !== []) {
            $this->unknown($resolved[0], 'async runtime');
        }
        foreach ($resolved as $node) {
            foreach ($node->getComments() as $comment) {
                if (str_contains($comment->getText(), '@import-library')) {
                    $this->root = 'external library';
                    $this->unknown($node, 'external library may call PHP');
                }
            }
            $this->visit($node, null);
        }
        return [
            'declares' => $this->declares,
            'uses' => $this->uses,
            'dynamic' => $this->dynamic,
            'root' => $this->root,
        ];
    }

    private function unknown(Node $node, string $reason): void
    {
        if ($this->dynamic === '') {
            $this->dynamic = $node->getStartLine() . ': ' . $reason;
        }
    }

    private function visit(Node $node, ?Node $parent): void
    {
        if ($node instanceof Stmt\Namespace_) {
            $this->functions = [];
        }
        if ($node instanceof Stmt\Use_ || $node instanceof Stmt\GroupUse) {
            $prefix = $node instanceof Stmt\GroupUse ? $node->prefix->toLowerString() . '\\' : '';
            foreach ($node->uses as $use) {
                if (($node->type | $use->type) === Stmt\Use_::TYPE_FUNCTION) {
                    $this->functions[$use->getAlias()->toLowerString()] = $prefix . $use->name->toLowerString();
                }
            }
            return;
        }
        if (($parent === null || $parent instanceof Stmt\Namespace_)
            && !$node instanceof Stmt\Namespace_ && !$node instanceof Node\Name
            && !$node instanceof Stmt\ClassLike && !$node instanceof Stmt\Function_
            && !$node instanceof Stmt\Const_ && !$node instanceof Stmt\Nop && !$node instanceof Stmt\Declare_) {
            // Do not hide the compiler's stray-code diagnostic or discard initialization.
            $this->root = 'top-level statement';
            $this->unknown($node, 'top-level statement');
        }
        if ($node instanceof Node\Name) {
            $this->reference($node, $parent);
            return;
        }
        if ($node instanceof Stmt\ClassLike && $node->namespacedName !== null) {
            $this->declares[] = 'class:' . $node->namespacedName->toLowerString();
        } elseif ($node instanceof Stmt\Function_) {
            $this->declares[] = 'function:' . $node->namespacedName->toLowerString();
        } elseif ($node instanceof Stmt\Const_) {
            foreach ($node->consts as $constant) {
                $this->declares[] = 'constant:' . $constant->namespacedName->toString();
            }
        } elseif ($node instanceof Expr\ConstFetch && $parent instanceof Node\Arg) {
            // TypePHP may resolve an identifier in a callable slot as a function. Preserve
            // both possibilities before the callee's parameter types are available.
            $name = $node->name;
            $short = $name->toLowerString();
            $this->uses['function:' . ($this->functions[$short] ?? $short)] ??= $node->getStartLine();
            $candidate = $name->getAttribute('resolvedName') ?? $name->getAttribute('namespacedName');
            if ($candidate instanceof Node\Name) {
                $this->uses['function:' . $candidate->toLowerString()] ??= $node->getStartLine();
            }
        } elseif ($node instanceof Node\Attribute) {
            $attribute = strtolower(CompileTimeAttribute::resolvedName($node));
            if (in_array($attribute, ['native', 'cxxinclude', 'cxxtype'], true)) {
                $this->root = 'native declaration';
            }
        } elseif ($node instanceof Expr\FuncCall) {
            $this->functionCall($node);
        } elseif ($node instanceof Expr\Include_ || $node instanceof Expr\Eval_) {
            $this->unknown($node, 'runtime PHP code');
        } elseif ($node instanceof Expr\New_ || $node instanceof Expr\StaticCall
            || $node instanceof Expr\ClassConstFetch || $node instanceof Expr\StaticPropertyFetch
            || $node instanceof Expr\Instanceof_) {
            $this->classReference($node);
        } elseif ($node instanceof Node\Scalar\String_) {
            // String callbacks can be stored in arrays or passed to user-defined event APIs.
            // Retain matching declarations, without treating arbitrary text as an unknown call.
            $name = ltrim($node->value, '\\');
            if (preg_match('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff\\\\]*(?:::[a-zA-Z0-9_\x80-\xff]+)?$/D', $name)) {
                $this->uses['class:' . strtolower(explode('::', $name)[0])] ??= $node->getStartLine();
                $this->uses['function:' . strtolower($name)] ??= $node->getStartLine();
            }
        }

        $previousClass = $this->currentClass;
        $previousCallback = $this->entryCallback;
        if ($node instanceof Stmt\ClassLike) {
            $this->currentClass = $node instanceof Stmt\Class_ ? $node : null;
            $this->entryCallback = null;
        } elseif ($node instanceof Node\FunctionLike) {
            // Closures can be rebound to a different object and class scope.
            if (!$node instanceof Stmt\ClassMethod) {
                $this->currentClass = null;
            }
            $this->entryCallback = $this->findEntryCallback($node);
        }
        foreach ($node->getSubNodeNames() as $key) {
            $child = $node->{$key};
            if ($child instanceof Node) {
                $this->visit($child, $node);
            } elseif (is_array($child)) {
                foreach ($child as $item) {
                    if ($item instanceof Node) {
                        $this->visit($item, $node);
                    }
                }
            }
        }
        $this->currentClass = $previousClass;
        $this->entryCallback = $previousCallback;
    }

    private function reference(Node\Name $name, ?Node $parent): void
    {
        if ($parent instanceof Stmt\Namespace_ || $name->isSpecialClassName()) {
            return;
        }
        $kind = match (true) {
            $parent instanceof Expr\FuncCall => 'function:',
            $parent instanceof Expr\ConstFetch => 'constant:',
            default => 'class:',
        };
        $resolved = $name->getAttribute('resolvedName');
        $candidates = [$resolved ?? $name];
        // Unqualified functions and constants can fall back to the global namespace.
        if ($resolved === null && $name->getAttribute('namespacedName') instanceof Node\Name) {
            $candidates[] = $name->getAttribute('namespacedName');
        }
        foreach ($candidates as $candidate) {
            $value = $kind === 'constant:' ? $candidate->toString() : $candidate->toLowerString();
            $this->uses[$kind . $value] ??= $name->getStartLine();
            if ($value === 'std\\thread' || str_starts_with($value, 'std\\thread\\')) {
                $this->unknown($name, 'thread runtime');
            }
        }
    }

    private function classReference(
        Expr\New_|Expr\StaticCall|Expr\ClassConstFetch|Expr\StaticPropertyFetch|Expr\Instanceof_ $node,
    ): void {
        if (!$node->class instanceof Node\Name) {
            if (!$node->class instanceof Stmt\Class_ && !$this->literal($node->class)) {
                $this->unknown($node, 'dynamic class');
            }
            return;
        }
        $name = $node->class->getAttribute('resolvedName') ?? $node->class;
        if ($node instanceof Expr\StaticCall && ThreadValidationVisitor::isFactory($node)) {
            $this->unknown($node, 'thread runtime');
        }
        if ($node instanceof Expr\StaticCall && $name->toLowerString() === 'closure'
            && $node->name instanceof Node\Identifier && $node->name->toLowerString() === 'fromcallable') {
            $arg = $node->args[0] ?? null;
            if (!$arg instanceof Node\Arg || !$this->knownCallback($arg->value)) {
                $this->unknown($node, 'dynamic Closure::fromCallable');
            }
        }
        if ($node instanceof Expr\New_ && str_starts_with($name->toLowerString(), 'reflection')) {
            foreach ($node->args as $arg) {
                if (!$arg instanceof Node\Arg || !$this->literal($arg->value)) {
                    $this->unknown($node, 'dynamic reflection');
                }
            }
        }
    }

    private function literal(Expr $value): bool
    {
        return $value instanceof Node\Scalar\String_
            || ($value instanceof Expr\ClassConstFetch && $value->class instanceof Node\Name
                && $value->name instanceof Node\Identifier && $value->name->toLowerString() === 'class');
    }

    private function functionCall(Expr\FuncCall $node): void
    {
        if (!$node->name instanceof Node\Name) {
            if (!$this->knownCallback($node->name)) {
                $this->unknown($node, 'dynamic function');
            }
            return;
        }
        $name = $node->name->getAttribute('resolvedName') ?? $node->name;
        $function = $name->toLowerString();
        if (in_array($function, [
            'get_declared_classes', 'get_declared_interfaces', 'get_declared_traits', 'get_defined_functions',
            'get_defined_constants', 'get_extension_funcs', 'unserialize', 'spl_autoload_register',
        ], true)) {
            $this->unknown($node, $function);
        }
        $arg = $node->args[0] ?? null;
        if (in_array($function, [
            'class_exists', 'interface_exists', 'trait_exists', 'enum_exists', 'function_exists',
            'constant', 'defined', 'class_alias', 'class_parents', 'class_implements', 'class_uses',
            'method_exists', 'property_exists', 'get_class_methods', 'get_class_vars',
        ], true)) {
            $value = $arg instanceof Node\Arg ? $arg->value : null;
            if ($value instanceof Expr\ClassConstFetch) {
                $value = $this->selfString($value) ?? $value;
            }
            if ($value === null || !$this->literal($value)) {
                $this->unknown($node, $function);
            } elseif ($value instanceof Node\Scalar\String_) {
                $this->uses['constant:' . ltrim($value->value, '\\')] ??= $node->getStartLine();
            }
        }
        if ($function === 'is_a' || $function === 'is_subclass_of') {
            $type = $node->args[1] ?? null;
            if (!$type instanceof Node\Arg || !$this->literal($type->value)) {
                $this->unknown($node, $function);
            }
        }
        $position = match ($function) {
            'call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array',
            'is_callable', 'register_shutdown_function', 'set_error_handler', 'set_exception_handler',
            'array_map' => 0,
            'array_filter', 'array_walk', 'array_walk_recursive', 'array_reduce', 'usort', 'uasort',
            'uksort', 'preg_replace_callback' => 1,
            default => null,
        };
        if ($position !== null && isset($node->args[$position])) {
            $callback = $node->args[$position];
            if (!$callback instanceof Node\Arg || !$this->knownCallback($callback->value)) {
                $this->unknown($node, 'dynamic callback in ' . $function);
            }
        }
    }

    private function selfString(Expr\ClassConstFetch $fetch): ?Node\Scalar\String_
    {
        if ($this->currentClass === null || !$fetch->class instanceof Node\Name
            || $fetch->class->toLowerString() !== 'self' || !$fetch->name instanceof Node\Identifier) {
            return null;
        }
        // The normal visit of the literal also retains matching class and function providers.
        foreach ($this->currentClass->getConstants() as $declaration) {
            foreach ($declaration->consts as $constant) {
                if ($constant->name->name === $fetch->name->name && $constant->value instanceof Node\Scalar\String_) {
                    return $constant->value;
                }
            }
        }
        return null;
    }

    private function isClosureType(?Node $type): bool
    {
        if (!$type instanceof Node\Name) {
            return false;
        }
        $resolved = $type->getAttribute('resolvedName') ?? $type;
        return $resolved->toLowerString() === 'closure';
    }

    private function isClosureProperty(Expr\PropertyFetch $fetch): bool
    {
        if ($this->currentClass === null || !$fetch->var instanceof Expr\Variable
            || $fetch->var->name !== 'this' || !$fetch->name instanceof Node\Identifier) {
            return false;
        }
        $name = $fetch->name->name;
        $property = $this->currentClass->getProperty($name);
        if ($property !== null) {
            return !$property->isStatic() && $this->isClosureType($property->type);
        }
        foreach ($this->currentClass->getMethod('__construct')->params ?? [] as $param) {
            if ($param->isPromoted() && $param->var instanceof Expr\Variable && $param->var->name === $name) {
                return $this->isClosureType($param->type);
            }
        }
        return false;
    }

    private function isThisMethodCallback(Expr\Array_ $value): bool
    {
        if (count($value->items) !== 2) {
            return false;
        }
        foreach ($value->items as $item) {
            if ($item->unpack || $item->byRef || $item->key !== null) {
                return false;
            }
        }
        $receiver = $value->items[0]->value;
        return $receiver instanceof Expr\Variable && $receiver->name === 'this'
            && $value->items[1]->value instanceof Node\Scalar\String_;
    }

    /**
     * Only prove the exact use at entry, before any other statement can overwrite
     * or alias the value. A type on a parameter is not an invariant of the local.
     */
    private function findEntryCallback(Node\FunctionLike $scope): ?Expr\Variable
    {
        if ($scope instanceof Node\PropertyHook) {
            return null;
        }
        $body = $scope->getStmts() ?? [];
        $first = $body[0] ?? null;
        $assignment = $first instanceof Stmt\Expression && $first->expr instanceof Expr\Assign ? $first->expr : null;
        $statement = $body[$assignment === null ? 0 : 1] ?? null;
        if (!$statement instanceof Stmt\Expression && !$statement instanceof Stmt\Return_) {
            return null;
        }
        $call = $statement->expr;
        if ($call instanceof Expr\FuncCall && $call->name instanceof Expr\Variable) {
            $use = $call->name;
        } elseif (($call instanceof Expr\FuncCall && $call->name instanceof Node\Name)
            || ($call instanceof Expr\StaticCall && $call->class instanceof Node\Name
                && $call->name instanceof Node\Identifier)) {
            $arg = $call->args[0] ?? null;
            $use = $arg instanceof Node\Arg && !$arg->unpack ? $arg->value : null;
        } else {
            return null;
        }
        if (!$use instanceof Expr\Variable || !is_string($use->name)) {
            return null;
        }
        foreach ($scope->getParams() as $param) {
            if ($param->var instanceof Expr\Variable && $param->var->name === $use->name) {
                return $assignment === null && !$param->byRef && !$param->variadic
                    && $this->isClosureType($param->type) ? $use : null;
            }
        }
        // Require a fresh local. Overwriting a capture or a global can run a
        // destructor that writes through an alias before the next statement.
        if ($assignment === null || !$assignment->var instanceof Expr\Variable
            || $assignment->var->name !== $use->name || in_array($use->name, [
                'GLOBALS', '_SERVER', '_GET', '_POST', '_FILES', '_COOKIE', '_SESSION', '_REQUEST', '_ENV',
            ], true)) {
            return null;
        }
        if ($scope instanceof Expr\Closure) {
            foreach ($scope->uses as $capture) {
                if ($capture->var->name === $use->name) {
                    return null;
                }
            }
        }
        $source = $assignment->expr;
        if ($source instanceof Expr\Closure || $source instanceof Expr\ArrowFunction
            || ($source instanceof Expr\Array_ && $this->isThisMethodCallback($source))
            || ($source instanceof Expr\PropertyFetch && $this->isClosureProperty($source))) {
            return $use;
        }
        return null;
    }

    private function knownCallback(Expr $value): bool
    {
        if ($value === $this->entryCallback || ($value instanceof Expr\PropertyFetch && $this->isClosureProperty($value))) {
            return true;
        }
        if ($value instanceof Expr\Array_) {
            if ($this->isThisMethodCallback($value)) {
                return true;
            }
            $receiver = $value->items[0] ?? null;
            return $receiver !== null && $this->literal($receiver->value);
        }
        return $this->literal($value) || $value instanceof Expr\ConstFetch
            || $value instanceof Expr\Closure || $value instanceof Expr\ArrowFunction;
    }
}
