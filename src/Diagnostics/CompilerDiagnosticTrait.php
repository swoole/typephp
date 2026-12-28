<?php
/**
 * This file is part of TypePHP.
 *
 * @link     https://www.swoole.com/
 * @contact  service@swoole.com
 */

namespace TypePhp\Diagnostics;

use PhpParser\Node;
use PhpParser\Node\Expr\Variable;

trait CompilerDiagnosticTrait
{
    protected int $preprocessingWarningCount = 0;

    /** @var array<string, true> */
    private array $reportedTraitWarnings = [];

    /**
     * Report a compiler fatal error.
     */
    public function error(string $msg): never
    {
        $this->getDiagnosticReporter()->fatal($msg);
    }

    public function fatalError(Node $node, string $msg): never
    {
        $this->error("{$msg} in {$this->file}:{$node->getStartLine()}");
    }

    protected function warning(Node $node, string $msg): void
    {
        $this->preprocessingWarningCount++;
        $origin = $this->methodDef?->traitOrigin ?? '';
        if ($origin !== '' && $this->hasClass($origin)) {
            // A trait method is translated once per consuming class.
            $file = $this->getClass($origin)->sourceFile;
            $key = $file . ':' . $node->getStartLine() . ':' . $node->getStartFilePos() . ':' . $msg;
            if (isset($this->reportedTraitWarnings[$key])) {
                return;
            }
            $this->reportedTraitWarnings[$key] = true;
        } else {
            $file = $this->file;
        }
        $this->getDiagnosticReporter()->warning($node, $file, $msg);
    }

    protected function warnDynamicLocalAssignment(Variable $left, string $type): void
    {
        $target = $this->staticTypeNameOfExpr($left, $type);
        $this->warning($left, "Warning: Assigning var to local \${$left->name} of type {$target} may change the value");
    }

    protected function fatalCompileTimeAttribute(
        Node $target,
        string $attribute,
        string $message,
        ?Node $source = null,
        ?string $conflictAttribute = null,
        ?Node $conflictSource = null,
    ): never {
        $this->error(CompileTimeAttributeDiagnostic::format(
            $message,
            $attribute,
            $target,
            $this->file,
            $source,
            $conflictAttribute,
            $conflictSource,
        ));
    }

    protected function errorUndefinedVariable(Variable $node): never
    {
        $this->fatalError($node, "The variable `\${$node->name}` is undefined");
    }

    protected function warningUndefinedBehavior(Node $expr): void
    {
        $this->warning($expr, 'Use this expression carefully, which may be inconsistent with the dynamic execution behavior');
    }

    protected function dump(Node $node): void
    {
        if ($this->debugLine == $node->getStartLine()) {
            var_dump($node);
        }
    }

    protected function foundStrayCode(Node $node): never
    {
        $this->fatalError($node, 'All execution code must be within a function, found stray code');
    }
}
