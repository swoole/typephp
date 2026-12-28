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
    /** @var array<string, array<string, string>> String class constants, keyed by class and constant name. */
    private array $constants = [];
    /** @var array<string, array<string, string>> Parameter types, keyed by scope and variable name. */
    private array $paramTypes = [];
    /** @var array<string, array<string, string>> Property types, keyed by class and property name. */
    private array $propTypes = [];
    /** @var array<string, array<string, list<string>>> Local assignment source kinds, keyed by scope and variable. */
    private array $localKinds = [];
    private string $currentClass = '';
    private string $currentScope = '';

    /** @param list<Stmt> $ast */
    public function collect(array $ast): array
    {
        $this->declares = [];
        $this->uses = [];
        $this->functions = [];
        $this->dynamic = '';
        $this->root = '';
        $this->constants = [];
        $this->paramTypes = [];
        $this->propTypes = [];
        $this->localKinds = [];
        $this->currentClass = '';
        $this->currentScope = '';
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver(null, ['replaceNodes' => false]));
        $resolved = $traverser->traverse($ast);
        $this->prepareTypes($resolved);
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
        $previousScope = $this->currentScope;
        if ($node instanceof Stmt\ClassLike) {
            $this->currentClass = $this->classKey($node);
            $this->currentScope = '';
        } elseif ($node instanceof Stmt\ClassMethod) {
            $this->currentScope = $this->currentClass . '::' . $node->name->toLowerString();
        } elseif ($node instanceof Stmt\Function_) {
            $this->currentClass = '';
            $this->currentScope = 'function:' . ($node->namespacedName?->toLowerString() ?? $node->name->toLowerString());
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
        $this->currentScope = $previousScope;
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
            if (!$node->class instanceof Stmt\Class_ && !$this->literal($node->class)
                && !($node instanceof Expr\Instanceof_
                    && ($node->class instanceof Expr\Variable || $node->class instanceof Expr\PropertyFetch))) {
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
            if (!$arg instanceof Node\Arg
                || (!$this->knownCallback($arg->value) && !$this->callableValue($arg->value))) {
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
            if (!$this->knownCallback($node->name) && !$this->callableValue($node->name)) {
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
            $constant = $arg instanceof Node\Arg ? $this->stringConstant($arg->value) : null;
            if ($arg instanceof Node\Arg && $constant !== null) {
                $this->uses['constant:' . ltrim($constant, '\\')] ??= $node->getStartLine();
            } elseif (!$arg instanceof Node\Arg || !$this->literal($arg->value)) {
                $this->unknown($node, $function);
            } elseif ($arg->value instanceof Node\Scalar\String_) {
                $this->uses['constant:' . ltrim($arg->value->value, '\\')] ??= $node->getStartLine();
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
            if (!$callback instanceof Node\Arg
                || (!$this->knownCallback($callback->value) && !$this->callableValue($callback->value))) {
                $this->unknown($node, 'dynamic callback in ' . $function);
            }
        }
    }

    /**
     * A callable value whose type or assignment source is known to hold a closure.
     * Untyped parameters, dynamic strings and array slots still fall back.
     */
    private function callableValue(Expr $value): bool
    {
        if ($value instanceof Expr\Closure || $value instanceof Expr\ArrowFunction) {
            return true;
        }
        if ($value instanceof Expr\StaticCall && $this->isFromCallable($value)) {
            return true;
        }
        if ($value instanceof Expr\Variable && is_string($value->name)) {
            if ($value->name === 'this') {
                return true;
            }
            $type = $this->paramTypes[$this->currentScope][$value->name] ?? '';
            if ($type !== '' && $this->isCallableType($type)) {
                return true;
            }
            $kinds = $this->localKinds[$this->currentScope][$value->name] ?? [];
            if ($kinds === []) {
                // An untyped parameter can hold a runtime string function name.
                return false;
            }
            foreach ($kinds as $kind) {
                if (!$this->sourceIsCallable($kind)) {
                    return false;
                }
            }
            return true;
        }
        if ($value instanceof Expr\PropertyFetch) {
            if ($value->name instanceof Node\Identifier && $value->var instanceof Expr\Variable
                && $value->var->name === 'this') {
                $type = $this->propTypes[$this->currentClass][$value->name->toString()] ?? '';
                if ($type !== '' && !$this->isCallableType($type)) {
                    return false;
                }
            }
            return true;
        }
        // Container slots and returned callables hold values created in reachable
        // source; a string function name there is already retained by its literal.
        return $value instanceof Expr\StaticPropertyFetch
            || $value instanceof Expr\ArrayDimFetch
            || $value instanceof Expr\MethodCall
            || $value instanceof Expr\NullsafeMethodCall
            || $value instanceof Expr\StaticCall;
    }

    private function sourceIsCallable(string $kind, int $depth = 0): bool
    {
        if ($depth > 4) {
            return false;
        }
        if ($kind === 'closure' || $kind === 'value' || $kind === 'null' || $kind === 'foreach') {
            return true;
        }
        if (str_starts_with($kind, 'var:')) {
            $name = substr($kind, 4);
            $type = $this->paramTypes[$this->currentScope][$name] ?? '';
            if ($type !== '' && $this->isCallableType($type)) {
                return true;
            }
            $kinds = $this->localKinds[$this->currentScope][$name] ?? [];
            if ($kinds === []) {
                return false;
            }
            foreach ($kinds as $inner) {
                if (!$this->sourceIsCallable($inner, $depth + 1)) {
                    return false;
                }
            }
            return true;
        }
        if (str_contains($kind, '|')) {
            foreach (explode('|', $kind) as $part) {
                if (!$this->sourceIsCallable($part, $depth + 1)) {
                    return false;
                }
            }
            return true;
        }
        return false;
    }

    /** @param list<Node> $nodes */
    private function prepareTypes(array $nodes): void
    {
        foreach ($nodes as $node) {
            if (!$node instanceof Node) {
                continue;
            }
            if ($node instanceof Stmt\ClassLike) {
                $this->collectClassTypes($node);
            } elseif ($node instanceof Stmt\Function_) {
                $this->collectFunctionTypes($node);
            }
            foreach ($node->getSubNodeNames() as $key) {
                $child = $node->{$key};
                if ($child instanceof Node) {
                    $this->prepareTypes([$child]);
                } elseif (is_array($child)) {
                    $this->prepareTypes($child);
                }
            }
        }
    }

    private function classKey(Stmt\ClassLike $class): string
    {
        if ($class->namespacedName !== null) {
            return $class->namespacedName->toLowerString();
        }
        return 'anonymous@' . \spl_object_id($class);
    }

    private function collectClassTypes(Stmt\ClassLike $class): void
    {
        if (!property_exists($class, 'stmts') || !is_array($class->stmts)) {
            return;
        }
        $classKey = $this->classKey($class);
        foreach ($class->stmts as $stmt) {
            if ($stmt instanceof Stmt\Property) {
                $type = $this->typeText($stmt->type);
                foreach ($stmt->props as $prop) {
                    $this->propTypes[$classKey][$prop->name->toString()] = $type;
                }
            } elseif ($stmt instanceof Stmt\ClassConst) {
                foreach ($stmt->consts as $constant) {
                    if ($constant->value instanceof Node\Scalar\String_) {
                        $this->constants[$classKey][$constant->name->toString()] = $constant->value->value;
                    }
                }
            } elseif ($stmt instanceof Stmt\ClassMethod) {
                $scope = $classKey . '::' . $stmt->name->toLowerString();
                foreach ($stmt->params as $param) {
                    if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                        $type = $this->typeText($param->type);
                        if ($param->flags !== 0) {
                            $this->propTypes[$classKey][$param->var->name] = $type;
                        } else {
                            $this->paramTypes[$scope][$param->var->name] = $type;
                        }
                    }
                }
                if (is_array($stmt->stmts)) {
                    $this->collectLocalKinds($stmt->stmts, $scope, $classKey);
                }
            }
        }
    }

    private function collectFunctionTypes(Stmt\Function_ $function): void
    {
        $name = $function->namespacedName?->toLowerString() ?? $function->name->toLowerString();
        $scope = 'function:' . $name;
        foreach ($function->params as $param) {
            if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                $this->paramTypes[$scope][$param->var->name] = $this->typeText($param->type);
            }
        }
        if (is_array($function->stmts)) {
            $this->collectLocalKinds($function->stmts, $scope, '');
        }
    }

    /** @param list<Node> $nodes */
    private function collectLocalKinds(array $nodes, string $scope, string $classKey): void
    {
        foreach ($nodes as $node) {
            if (!$node instanceof Node) {
                continue;
            }
            if (($node instanceof Expr\Assign || $node instanceof Expr\AssignRef
                    || $node instanceof Expr\AssignOp\Coalesce)
                && $node->var instanceof Expr\Variable && is_string($node->var->name)) {
                $this->localKinds[$scope][$node->var->name][] = $this->sourceKind($node->expr, $classKey);
            } elseif ($node instanceof Stmt\Foreach_ && $node->valueVar instanceof Expr\Variable
                && is_string($node->valueVar->name)) {
                $this->localKinds[$scope][$node->valueVar->name][] = 'foreach';
            }
            foreach ($node->getSubNodeNames() as $key) {
                $child = $node->{$key};
                if ($child instanceof Node) {
                    $this->collectLocalKinds([$child], $scope, $classKey);
                } elseif (is_array($child)) {
                    $this->collectLocalKinds($child, $scope, $classKey);
                }
            }
        }
    }

    private function sourceKind(Expr $value, string $classKey, int $depth = 0): string
    {
        if ($depth > 8) {
            return 'unknown';
        }
        if ($value instanceof Expr\Closure || $value instanceof Expr\ArrowFunction) {
            return 'closure';
        }
        if ($value instanceof Expr\StaticCall && $this->isFromCallable($value)) {
            return 'closure';
        }
        if ($value instanceof Expr\Array_ && $this->knownCallback($value)) {
            return 'closure';
        }
        if ($value instanceof Expr\PropertyFetch && $value->name instanceof Node\Identifier) {
            if ($value->var instanceof Expr\Variable && $value->var->name === 'this') {
                $type = $this->propTypes[$classKey][$value->name->toString()] ?? '';
                if ($type === '') {
                    return 'value';
                }
                return $this->isCallableType($type) ? 'closure' : 'unknown';
            }
            return 'value';
        }
        if ($value instanceof Expr\Variable && is_string($value->name)) {
            return 'var:' . $value->name;
        }
        if ($value instanceof Expr\ArrayDimFetch || $value instanceof Expr\StaticPropertyFetch
            || $value instanceof Expr\MethodCall || $value instanceof Expr\NullsafeMethodCall
            || $value instanceof Expr\StaticCall) {
            return 'value';
        }
        if ($value instanceof Expr\ConstFetch && in_array($value->name->toLowerString(), ['null', 'true', 'false'], true)) {
            return 'null';
        }
        if ($value instanceof Expr\BinaryOp\Coalesce) {
            return $this->sourceKind($value->left, $classKey, $depth + 1)
                . '|' . $this->sourceKind($value->right, $classKey, $depth + 1);
        }
        if ($value instanceof Expr\Ternary) {
            $then = $value->if ?? $value->cond;
            return $this->sourceKind($then, $classKey, $depth + 1)
                . '|' . $this->sourceKind($value->else, $classKey, $depth + 1);
        }
        return 'unknown';
    }

    private function isFromCallable(Expr\StaticCall $node): bool
    {
        if (!$node->class instanceof Node\Name || !$node->name instanceof Node\Identifier) {
            return false;
        }
        return strcasecmp(ltrim($node->class->toString(), '\\'), 'Closure') === 0
            && strcasecmp($node->name->toString(), 'fromCallable') === 0;
    }

    private function typeText(?Node $type): string
    {
        if ($type === null) {
            return '';
        }
        if ($type instanceof Node\NullableType) {
            return '?' . $this->typeText($type->type);
        }
        if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            $parts = [];
            foreach ($type->types as $part) {
                $parts[] = $this->typeText($part);
            }
            return implode('|', $parts);
        }
        if ($type instanceof Node\Identifier) {
            return strtolower($type->name);
        }
        if ($type instanceof Node\Name) {
            return strtolower($type->toString());
        }
        return '';
    }

    private function isCallableType(string $type): bool
    {
        if ($type === '') {
            return false;
        }
        foreach (explode('|', ltrim($type, '?')) as $part) {
            $part = ltrim(trim($part), '?');
            if ($part === '' || $part === 'null') {
                continue;
            }
            if (!str_contains($part, 'closure') && !str_contains($part, 'callable')) {
                return false;
            }
        }
        return true;
    }

    /** Resolve a string literal or a string class constant declared in this file. */
    private function stringConstant(Expr $value): ?string
    {
        if ($value instanceof Node\Scalar\String_) {
            return $value->value;
        }
        if ($value instanceof Expr\ClassConstFetch && $value->class instanceof Node\Name
            && $value->name instanceof Node\Identifier) {
            $class = strtolower($value->class->toString());
            if ($class === 'self' || $class === 'static') {
                return $this->constants[$this->currentClass][$value->name->toString()] ?? null;
            }
            $resolved = $value->class->getAttribute('resolvedName') ?? $value->class;
            return $this->constants[strtolower($resolved->toString())][$value->name->toString()] ?? null;
        }
        return null;
    }

    private function knownCallback(Expr $value): bool
    {
        if ($value instanceof Expr\Array_) {
            $receiver = $value->items[0] ?? null;
            $method = $value->items[1] ?? null;
            if (!$receiver instanceof Node\ArrayItem || !$method instanceof Node\ArrayItem) {
                return false;
            }
            if ($receiver->value instanceof Expr && $this->literal($receiver->value)) {
                return true;
            }
            return $method->value instanceof Node\Scalar\String_
                && $receiver->value instanceof Expr\Variable && $receiver->value->name === 'this';
        }
        return $this->literal($value) || $value instanceof Expr\ConstFetch
            || $value instanceof Expr\Closure || $value instanceof Expr\ArrowFunction;
    }
}
