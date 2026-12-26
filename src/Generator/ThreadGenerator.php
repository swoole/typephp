<?php

namespace TypePhp\Generator;

use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Transform\ThreadValidationVisitor;

trait ThreadGenerator
{
    // The first entry is the thread itself. Only the remaining types are shareable.
    private const array THREAD_TYPES = [
        'Thread', 'Thread\\Lock', 'Thread\\Atomic', 'Thread\\Atomic\\Long',
        'Thread\\Queue', 'Thread\\Map', 'Thread\\ArrayList', 'Thread\\Barrier',
    ];

    private function canonicalThreadClass(string $name): string
    {
        if (strncasecmp($name, 'Std\\Thread', 10) === 0) {
            foreach (self::THREAD_TYPES as $type) {
                if (strcasecmp($name, 'Std\\' . $type) === 0) {
                    return strtolower('Swoole\\' . $type);
                }
            }
        }
        return strtolower($name);
    }

    private function isInvalidThreadInput(Expr $value): bool
    {
        $class = $this->detectClassOfExpr($value);
        return $this->isNativeObjectClass($class)
            || in_array($this->canonicalThreadClass(ltrim($class, '\\')), [
                'closure', 'generator', 'swoole\\thread', 'socket', 'swoole\\coroutine\\socket',
            ], true);
    }

    /** @var array<string, string> Handler definitions local to the current source. */
    protected array $threadBodies = [];
    private ?string $threadRuntimeHeader = null;

    protected function genThreadCall(Expr\StaticCall $call): string
    {
        $entry = $call->args[0]->value;
        $instance = ThreadValidationVisitor::instanceUse(
            $entry,
            fn (Node $node, string $message) => $this->fatalError($node, $message),
        );
        if ($instance && (!$this->methodDef || ($this->methodDef->flags & Modifiers::STATIC)
            || $this->classDef?->isNative()
            || ($this->context->inClosure && !isset($this->context->arguments['this_'])))) {
            $this->fatalError($instance, 'Thread entry requires a serializable $this in an instance method');
        }
        if ($this->closureContainsYield($entry)) {
            $this->fatalError($entry, 'Thread entries cannot use yield or yield from');
        }
        $uses = $this->collectClosureUses($entry);
        $site = implode('|', [$this->targetName, str_replace('\\', '/', $this->getRelativePath($this->file)),
            $this->getFullClassName(), $this->function, $entry->getStartFilePos(), $entry->getStartTokenPos()]);
        $symbol = 'typephp_thread_' . substr(hash('sha256', $site), 0, 32);
        $launch = $this->genTmpVarName();
        // The lambda keeps all snapshots inside the original expression (including
        // short-circuit branches). Materialize operands before evaluating the next.
        $code = '([&]() -> php::Object {' . PHP_EOL
            . 'typephp_thread::Launch ' . $launch . '("' . $symbol . '", ZEND_FN(' . $symbol . '));' . PHP_EOL;
        foreach ($uses as $use) {
            $var = $this->parseIdentifier($use->var);
            $this->checkVarMustExist($use->var, $var);
            if ($this->isStdContainer($var) || isset($this->context->callbackSignatures[$var])
                || $this->isInvalidThreadInput($use->var)) {
                $this->fatalError($use, 'Thread captures require serializable PHP values');
            }
            $code .= $launch . '.capture(php::copyValue(' . $var . '), "capture $'
                . $this->escapeString($use->var->name) . '");' . PHP_EOL;
        }
        if ($instance) {
            $code .= $launch . '.capture(php::copyValue(this_), "capture $this");' . PHP_EOL;
        }
        $this->threadBodies[$symbol] = $this->withFunctionContext(
            $this->context,
            fn () => $this->doGenClosure($entry, $entry->params, $uses, $symbol, $instance !== null),
        );
        foreach (array_slice($call->args, 1) as $arg) {
            $value = $arg->value;
            if ($this->isReferenceWrapperCall($value)) {
                $this->fatalError($arg, 'Thread arguments cannot be passed by reference');
            }
            if ($arg->unpack && $value instanceof Expr\Array_) {
                foreach ($value->items as $item) {
                    if ($item->key !== null && $this->isExactStringKey($item->key)) {
                        $this->fatalError($item->key, 'Thread argument unpacking requires integer keys');
                    }
                }
            }
            if ($this->isInvalidThreadInput($value)
                || ($this->isVarExpr($value) && $this->isStdContainer($this->parseIdentifier($value)))
                || $this->isStdContainerType($this->detectTypeOfExpr($value))) {
                $this->fatalError($arg, 'Thread arguments require serializable PHP values');
            }
            $this->assertExprCanBeUsedAsValue($value, 'thread argument');
            [$input, $before, $after] = $this->captureStmtLines(fn () => $this->parseExpr($value));
            $code .= $this->formatCapturedStmtLines($before) . $launch
                . ($arg->unpack ? '.unpack(' : '.append(') . 'php::copyValue(' . $input . '));' . PHP_EOL
                . $this->formatCapturedStmtLines($after);
        }
        return $code . 'return ' . $launch . '.start();' . PHP_EOL . '}())';
    }

    private function renderThreadHandler(
        string $symbol,
        int $required,
        int $captures,
        bool $instance,
        string $nested,
        string $body,
    ): string {
        $slots = $captures + (int) $instance;
        $code = 'ZEND_FUNCTION(' . $symbol . ') {' . PHP_EOL . 'try {' . PHP_EOL
            . '[[maybe_unused]] const auto _typephp_argc = typephp_thread::inputs(' . $slots . ', ' . $required . ');' . PHP_EOL
            . 'php::Args vars_(' . $captures . ');' . PHP_EOL;
        if ($captures > 0) {
            $code .= 'for (uint32_t i = 0; i < ' . $captures . '; ++i) {'
                . ' vars_.append(php::getCallArg(_typephp_argc + i)); }' . PHP_EOL;
        }
        if ($instance) {
            $code .= 'php::Object this_(php::getCallArg(_typephp_argc + ' . $captures . '));' . PHP_EOL
                . 'if (!php::instanceOf(this_, ' . $this->getClassEntryPtr($this->getFullClassName())
                . ')) { php::throwError("Invalid thread receiver"); }' . PHP_EOL;
        } else {
            $code .= '[[maybe_unused]] php::Object this_;' . PHP_EOL;
        }
        return $code . $nested . PHP_EOL . 'auto _typephp_result = [&]() -> php::Var {' . PHP_EOL
            . $body . PHP_EOL . '}();' . PHP_EOL
            . 'typephp_thread::validate(_typephp_result.const_ptr(), "return value", false);' . PHP_EOL
            . '_typephp_result.returnValueTo(return_value);' . PHP_EOL
            . '} catch (zend_object *) { /* Swoole handles the pending Zend exception. */ }' . PHP_EOL
            . '}' . PHP_EOL;
    }

    /** @param list<string> $symbols */
    protected function threadDeclarations(array $symbols): string
    {
        $header = $this->getIncludeDir() . '/typephp_thread_runtime.h';
        if ($this->threadRuntimeHeader !== $header) {
            $runtime = file_get_contents(__DIR__ . '/../../native/thread_runtime.inc');
            if ($runtime === false) {
                throw new \RuntimeException('Missing TypePHP thread runtime');
            }
            $aliases = '';
            foreach (self::THREAD_TYPES as $type) {
                $name = str_replace('\\', '\\\\', $type);
                $aliases .= '    {"Std\\\\' . $name . '", "Swoole\\\\' . $name . '"},' . PHP_EOL;
            }
            $runtime = str_replace('/* TYPEPHP_THREAD_ALIASES */', $aliases, $runtime);
            $this->writeFile($header, '#pragma once' . PHP_EOL . $runtime);
            $this->threadRuntimeHeader = $header;
        }
        $code = '#include <typephp_thread_runtime.h>' . PHP_EOL;
        foreach ($symbols as $symbol) {
            $code .= 'ZEND_FUNCTION(' . $symbol . ');' . PHP_EOL;
        }
        return $code;
    }
}
