<?php declare(strict_types=1);

namespace TypePhp\Syntax;

use PhpParser\PhpVersion;

final class ParserFactory extends \PhpParser\ParserFactory
{
    public function __construct(private bool $lower = false)
    {
    }

    public function createForVersion(PhpVersion $version): \PhpParser\Parser
    {
        return new Parser($version, $this->lower);
    }
}
