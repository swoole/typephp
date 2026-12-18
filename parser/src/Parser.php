<?php declare(strict_types=1);

namespace TypePhp\Syntax;

use PhpParser\ErrorHandler;
use PhpParser\NodeTraverser;
use PhpParser\PhpVersion;

final class Parser extends GeneratedParser
{
    public function __construct(PhpVersion $version, private bool $lower)
    {
        parent::__construct(new Lexer($version), $version);
    }

    protected function createTokenMap(): array
    {
        return parent::createTokenMap() + [
            Lexer::STD_CONVERSION => $this->tokenToSymbol[self::X_STD_CONVERSION],
            Lexer::STD_GENERIC => $this->tokenToSymbol[self::X_STD_GENERIC],
            Lexer::ASYNC => $this->tokenToSymbol[self::X_ASYNC],
            Lexer::ASYNC_STATEMENT => $this->tokenToSymbol[self::X_ASYNC_STATEMENT],
            Lexer::AWAIT => $this->tokenToSymbol[self::X_AWAIT],
        ];
    }

    public function parse(string $code, ?ErrorHandler $errorHandler = null): ?array
    {
        $ast = parent::parse($code, $errorHandler);
        /** @var Lexer $lexer */
        $lexer = $this->lexer;
        if (!$this->lower || !$ast || (!$lexer->usesAsync() && stripos($code, 'std') === false)) {
            return $ast;
        }
        $lowering = new AsyncLowering();
        /** @var list<\PhpParser\Node\Stmt> $ast */
        $ast = (new NodeTraverser(new GenericLowering(), $lowering))->traverse($ast);
        $factories = $lowering->factories();
        if ($lexer->usesAsync() || $factories !== []) {
            $ast[0]->setAttribute('typephpAsyncRuntime', ['runtime', ...$factories]);
        }
        return $ast;
    }
}
