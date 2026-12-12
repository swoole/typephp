<?php

namespace TypePhp\Optimizer;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Analysis\LocalStringConstantAnalyzer;
use TypePhp\Resolver\Reflection;
use TypePhp\Type;

trait LocalStringConstantOptimizer
{
    protected function prepareLocalStringConstants(array $statements): void
    {
        if ($this->isWasiTarget()) {
            return;
        }
        $references = array_keys($this->superGlobalVars);
        $stringParameters = [];
        foreach ($this->functionDef->argInfoList as $parameter) {
            if ($parameter->byRef || $parameter->variadic || !in_array($parameter->type, [Type::STR, Type::VAR], true)) {
                $references[] = $parameter->phpName ?: $parameter->name;
            } else {
                $stringParameters[] = $parameter->phpName ?: $parameter->name;
            }
        }
        $this->context->localStrings = (new LocalStringConstantAnalyzer(
            fn (Expr\CallLike $call, Node\Arg $argument, int $index): bool =>
                $this->constantStringArgumentIsReadOnly($call, $argument, $index),
            fn (Expr\FuncCall $call): ?string => $this->constantStringFoldableCall($call),
        ))->analyze($statements, $references, $stringParameters);
    }

    /** Only standalone statements may skip the assignment's result. */
    protected function guardRepeatedStringStore(Expr\Assign $assign, string $statement): string
    {
        $constant = $this->context->localStrings?->repeatedStore($assign);
        if ($constant === null || $this->noLiteralStrings || !$assign->var instanceof Expr\Variable
            || (!$assign->expr instanceof Node\Scalar\String_ && !$assign->expr instanceof Expr\BinaryOp\Concat
                && !$assign->expr instanceof Node\Scalar\InterpolatedString)) {
            return $statement;
        }
        $local = $this->parseIdentifier($assign->var);
        if (!$this->hasLocalVar($local) || $this->getRawVarType($local) !== Type::STR
            || $this->hasArgument($local) || $this->hasScopeGlobalVar($local) || $this->hasStaticVar($local)) {
            return $statement;
        }
        // Only elide a self-copy of the same zend_string. The first write
        // stays at its original site, including conditional and zero-trip loops.
        return 'if (' . $local . '.str() != ' . $this->getLiteralString($constant) . '.str()) { ' . $statement . ' }';
    }

    private function constantStringFoldableCall(Expr\FuncCall $call): ?string
    {
        if (!$call->name instanceof Node\Name || $call->isFirstClassCallable()
            || count($call->args) !== 1 || !$call->args[0] instanceof Node\Arg
            || $call->args[0]->byRef || $call->args[0]->unpack
            || ($call->args[0]->name !== null && $call->args[0]->name->name !== 'string')) {
            return null;
        }
        $target = $this->resolveStaticFunctionCallTarget($call->name);
        return $target['definitelyGlobal'] && $target['lower'] === 'strlen'
            && $this->findNativeFunction($target['nativeLookup']) === false ? 'strlen' : null;
    }

    private function constantStringArgumentIsReadOnly(Expr\CallLike $call, Node\Arg $argument, int $index): bool
    {
        if (!$call instanceof Expr\FuncCall || !$call->name instanceof Node\Name) {
            return false;
        }
        $target = $this->resolveStaticFunctionCallTarget($call->name);
        $native = $this->findNativeFunction($target['nativeLookup']);
        if ($native !== false) {
            $parameter = $argument->name === null
                ? $this->getAotCallArgInfo($native, '', $index)
                : $this->getAotCallArgInfoByName($native, '', $argument->name->name);
            return $parameter !== null && !$parameter->byRef;
        }
        // A namespaced fallback can resolve to a later user declaration.
        if (!$target['definitelyGlobal']) {
            return false;
        }
        $function = Reflection::getFunction($target['lower']);
        if ($function === null || !$function->isInternal()) {
            return false;
        }
        foreach ($function->getParameters() as $position => $parameter) {
            if (($argument->name === null && ($position === $index || $parameter->isVariadic()))
                || ($argument->name !== null && $argument->name->name === $parameter->getName())) {
                return !$parameter->isPassedByReference();
            }
        }
        return false;
    }
}
