<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace TypePhp\Optimizer;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Analysis\BinaryFormat;
use TypePhp\Type;

/** Literal formats become direct operations, rather than a runtime descriptor VM. */
trait BinaryFormatOptimizer
{
    private function binaryFormatLiteral(Expr $expr): ?string
    {
        if ($expr instanceof Node\Scalar\String_) {
            return $expr->value;
        }
        if ($expr instanceof Expr\ConstFetch && $this->isHoistSafeConstFetch($expr)) {
            [$name, $fallback] = $this->resolveConstantFetchName($expr, ltrim($this->parseIdentifier($expr->name), '\\'));
            if (!$fallback && $this->hasConstant($name)) {
                $value = $this->constants[$this->escapeConstVar($name)]->valueExpr;
                if ($value instanceof Node\Scalar\String_) {
                    return $value->value;
                }
            }
        }
        if ($expr instanceof Expr\ClassConstFetch && $this->isHoistSafeClassConstFetch($expr)) {
            $this->parseIdentifier($expr);
            $value = $expr->getAttribute('nativeConst')?->valueExpr;
            if ($value instanceof Node\Scalar\String_) {
                return $value->value;
            }
        }
        return null;
    }

    /** A format-independent eligibility proof, including actual CV storage. */
    private function binaryPackArgumentType(Expr $expr): ?string
    {
        if ($expr instanceof Node\Scalar\Int_) {
            return $this->usesNativeScalarStorage(Type::INT) ? Type::INT : null;
        }
        if ($expr instanceof Node\Scalar\Float_) {
            return Type::FLOAT;
        }
        if ($expr instanceof Node\Scalar\String_) {
            return Type::STR;
        }
        if ($this->isScalarBool($expr)) {
            return Type::BOOL;
        }
        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            $name = $this->parseIdentifier($expr);
            if (!$this->hasVar($name) || $this->hasScopeGlobalVar($name) || $this->hasStaticVar($name)) {
                return null;
            }
            $type = $this->getRawVarType($name);
            if (in_array($type, [Type::STR, Type::FLOAT, Type::BOOL], true)
                || ($type === Type::INT && $this->usesNativeScalarStorage($type))) {
                return $type;
            }
            if ($type === Type::VAR || $type === Type::REF) {
                return Type::VAR;
            }
        }
        // Arbitrary value expressions are evaluated once, then guarded. Only
        // already-native values participate in concatenation fusion below.
        return Type::VAR;
    }

    /** Keep argument snapshots and their cleanup at ordinary call boundaries. */
    private function binaryArgument(Node\Arg $arg, string $type, bool $snapshotString = false): string
    {
        [$value, $before, $after] = $this->captureStmtLines(fn () => $this->parseCallArgValue($arg));
        $this->appendCapturedStmtLinesToContext($before);
        $temporary = $this->addTmpVar($type);
        $capturedValue = $type === Type::VAR ? 'php::copyValue(' . $value . ')'
            : ($snapshotString ? 'php::binary::snapshot(' . $value . ')' : $this->convertExprFromType($type, $value));
        $this->materializeStatementTemporary($temporary, $capturedValue, $after);
        return $temporary;
    }

    private function binaryCodec(string $code): string
    {
        $order = match ($code) {
            'n', 'N', 'J', 'G', 'E' => 'Big',
            'v', 'V', 'P', 'g', 'e' => 'Little',
            default => 'Native',
        };
        $width = BinaryFormat::width($code);
        return (str_contains('fgGdeE', $code) ? ($width === 4 ? 'float' : 'double') : 'uint' . ($width * 8) . '_t')
            . ', php::binary::Order::' . $order;
    }

    private function packPlan(Expr\FuncCall $expr): ?array
    {
        if ($this->isWasiTarget() || PHP_INT_SIZE !== 8 || $expr->args === []) {
            return null;
        }
        foreach ($expr->args as $arg) {
            if (!$arg instanceof Node\Arg || $arg->unpack || $arg->name !== null) {
                return null;
            }
        }
        $format = $this->binaryFormatLiteral($expr->args[0]->value);
        if ($format === null || ($ops = BinaryFormat::pack($format, count($expr->args) - 1)) === null) {
            return null;
        }
        $types = [];
        foreach (array_slice($expr->args, 1) as $arg) {
            $type = $this->binaryPackArgumentType($arg->value);
            if ($type === null) {
                return null;
            }
            $types[] = $type;
        }
        // String conversion of objects has separate prepass/destructor timing.
        // The guarded path only accepts existing strings and native numbers.
        foreach ($ops as $op) {
            if (str_contains(BinaryFormat::TEXT, $op['code'])
                && !in_array($types[$op['arg']], [Type::STR, Type::VAR], true)) {
                return null;
            }
        }
        $extent = 0;
        $dynamicSize = false;
        $position = 0;
        foreach ($ops as $op) {
            if ($op['count'] < 0) {
                $dynamicSize = true;
                break;
            }
            if ($op['code'] === 'X') {
                // Keep warning timing on the native path.
                if ($position < $op['count']) {
                    return null;
                }
                $position -= $op['count'];
            } elseif ($op['code'] === '@') {
                $position = $op['count'];
            } else {
                $position += str_contains('hH', $op['code']) ? intdiv($op['count'] + 1, 2)
                    : $op['count'] * max(1, BinaryFormat::width($op['code']));
                if ($position > 2147483647) {
                    return null;
                }
            }
            $extent = max($extent, $position);
        }
        return ['format' => $format, 'ops' => $ops, 'types' => $types, 'extent' => $extent, 'dynamic' => $dynamicSize];
    }

    protected function genPack(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        $plan = $this->packPlan($expr);
        return $plan === null ? false : $this->emitPack($expr, $plan);
    }

    /** Fuse a whole pure concatenation, including pack calls between strings. */
    private function tryPackConcat(array $items): ?string
    {
        if (count($items) < 2) {
            return null;
        }
        $segments = [];
        $packed = false;
        foreach ($items as $item) {
            if ($item instanceof Expr\FuncCall && $item->name instanceof Node\Name) {
                $target = $this->resolveStaticFunctionCallTarget($item->name);
                if (!$target['definitelyGlobal'] || $target['lower'] !== 'pack'
                    || $this->findNativeFunction($target['nativeLookup']) !== false
                    || ($plan = $this->packPlan($item)) === null || in_array(Type::VAR, $plan['types'], true)) {
                    return null;
                }
                foreach ($plan['ops'] as $op) {
                    // These can warn, or move relative to an individual packet.
                    if (str_contains('hHX@', $op['code'])) {
                        return null;
                    }
                }
                $segments[] = ['item' => $item, 'plan' => $plan];
                $packed = true;
            } else {
                if ($this->binaryPackArgumentType($item) !== Type::STR) {
                    return null;
                }
                $segments[] = ['item' => $item, 'plan' => null];
            }
        }
        if (!$packed) {
            return null;
        }
        $sizes = [];
        $fixedSize = 0;
        $before = ['size_t cursor = 0;'];
        $writes = [];
        foreach ($segments as $index => $segment) {
            if ($segment['plan'] === null) {
                $value = $this->binaryArgument(new Node\Arg($segment['item']), Type::STR);
                $sizes[] = $value . '.length()';
                $writes[] = 'memcpy(output + cursor, ' . $value . '.data(), ' . $value . '.length()); cursor += ' . $value . '.length();';
                continue;
            }
            $plan = $segment['plan'];
            $values = $this->packArguments($segment['item'], $plan);
            $strings = $this->packStrings($plan, $values);
            $extent = 'extent_' . $index;
            $before = array_merge($before, $this->packSizeOperations($plan, $strings, $extent));
            if ($plan['dynamic']) {
                $sizes[] = $extent;
            } else {
                $fixedSize += $plan['extent'];
            }
            $writes = array_merge($writes, $this->packWriteOperations($plan, $values, $strings));
        }
        $code = array_merge($before, [
            'php::Str result = php::binary::allocateSegments({' . implode(', ', array_merge([$fixedSize], $sizes)) . '});',
            'char *output = ZSTR_VAL(result.str()); cursor = 0;',
        ], $writes, ['php::binary::finish(result, cursor); return result;']);
        return '([&]() -> php::Str {' . implode("\n", $code) . '})()';
    }

    private function packArguments(Expr\FuncCall $expr, array $plan): array
    {
        if (!$expr->args[0]->value instanceof Node\Scalar\String_) {
            $this->parseCallArgValue($expr->args[0]);
        }
        $values = [];
        foreach ($plan['types'] as $i => $type) {
            $values[] = $this->binaryArgument($expr->args[$i + 1], $type);
        }
        return $values;
    }

    private function packStrings(array $plan, array $values): array
    {
        $strings = [];
        foreach ($plan['ops'] as $op) {
            if (str_contains(BinaryFormat::TEXT, $op['code'])) {
                $index = $op['arg'];
                $strings[$index] = $plan['types'][$index] === Type::STR ? $values[$index] : 'php::toString(' . $values[$index] . ')';
            }
        }
        return $strings;
    }

    private function packSizeOperations(array $plan, array $strings, string $extent): array
    {
        if (!$plan['dynamic']) {
            return [];
        }
        $code = ['size_t ' . $extent . ' = 0; cursor = 0;'];
        foreach ($plan['ops'] as $op) {
            $c = $op['code'];
            $n = $op['count'];
            if ($c === 'X') {
                $code[] = 'cursor = php::binary::packBack(cursor, ' . $n . ');';
            } elseif ($c === '@') {
                $code[] = 'cursor = ' . $n . ';';
            } else {
                $size = $n < 0 ? '(' . $strings[$op['arg']] . ').length()' . ($c === 'Z' ? ' + 1' : '')
                    : (string) ($n * max(1, BinaryFormat::width($c)));
                if (str_contains('hH', $c)) {
                    $size = '((' . $size . ') + 1) / 2';
                }
                $code[] = 'cursor = php::binary::checkedSize(cursor, ' . $size . ", '" . $c . "');";
            }
            $code[] = $extent . ' = std::max(' . $extent . ', cursor);';
        }
        return $code;
    }

    private function emitPack(Expr\FuncCall $expr, array $plan): string
    {
        $values = $this->packArguments($expr, $plan);
        $code = [];
        $guards = [];
        foreach ($plan['ops'] as $op) {
            if (str_contains('xX@', $op['code'])) {
                continue;
            }
            $text = str_contains(BinaryFormat::TEXT, $op['code']);
            $count = $text ? 1 : $op['count'];
            for ($i = 0; $i < $count; $i++) {
                $index = $op['arg'] + $i;
                if (($plan['types'][$index] ?? null) === Type::VAR) {
                    $guards[] = $values[$index] . ($text ? '.isString()' : '.isInt()');
                }
            }
        }
        if ($guards !== []) {
            $args = [$this->getLiteralString($plan['format'])];
            foreach ($values as $value) {
                $args[] = 'std::move(' . $value . ')';
            }
            $code[] = 'if (!(' . implode(' && ', $guards) . ')) { return php::toString(php::call('
                . $this->getFuncPtr('pack') . ', php::VarList{' . implode(', ', $args) . '})); }';
        }
        $strings = $this->packStrings($plan, $values);
        $code[] = 'size_t cursor = 0;';
        $code = array_merge($code, $this->packSizeOperations($plan, $strings, 'extent'));
        $code[] = 'php::Str result = php::binary::allocate(' . ($plan['dynamic'] ? 'extent' : $plan['extent']) . ');';
        $code[] = 'char *output = ZSTR_VAL(result.str()); cursor = 0;';
        $code = array_merge($code, $this->packWriteOperations($plan, $values, $strings));
        $code[] = 'php::binary::finish(result, cursor); return result;';
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
        return '([&]() -> php::Str {' . implode("\n", $code) . '})()';
    }

    private function packWriteOperations(array $plan, array $values, array $strings): array
    {
        $code = [];
        foreach ($plan['ops'] as $op) {
            $c = $op['code'];
            $n = $op['count'];
            if (str_contains(BinaryFormat::NUMERIC, $c)) {
                for ($i = 0; $i < $n; $i++) {
                    $index = $op['arg'] + $i;
                    $float = str_contains('fgGdeE', $c);
                    $code[] = 'php::binary::write' . ($float ? 'Float' : 'Integer') . '<' . $this->binaryCodec($c)
                        . '>(output + cursor, php::' . ($float ? 'toFloat' : 'toInt') . '(' . $values[$index] . '));';
                    $code[] = 'cursor += ' . BinaryFormat::width($c) . ';';
                }
            } elseif (str_contains(BinaryFormat::TEXT, $c)) {
                $value = $strings[$op['arg']];
                $width = $n < 0 ? '(' . $value . ').length()' . ($c === 'Z' ? ' + 1' : '') : (string) $n;
                if (str_contains('hH', $c)) {
                    $code[] = 'cursor += php::binary::writeHex' . ($c === 'H' ? 'High' : 'Low') . '(output + cursor, ' . $width . ', ' . $value . ');';
                } else {
                    $code[] = "php::binary::writeText<'{$c}'>(output + cursor, {$width}, {$value});";
                    $code[] = 'cursor += ' . $width . ';';
                }
            } elseif ($c === 'x') {
                $code[] = 'memset(output + cursor, 0, ' . $n . '); cursor += ' . $n . ';';
            } elseif ($c === 'X') {
                $code[] = 'cursor = cursor < ' . $n . ' ? 0 : cursor - ' . $n . ';';
            } else {
                $code[] = 'if (cursor < ' . $n . ') { memset(output + cursor, 0, ' . $n . ' - cursor); } cursor = ' . $n . ';';
            }
        }
        return $code;
    }

    /** Every output key must be fixed, distinct and remain a PHP string key. */
    private function unpackStringLayout(array $ops): bool
    {
        $keys = [];
        foreach ($ops as $op) {
            if (str_contains('xX@', $op['code'])) {
                continue;
            }
            $numeric = str_contains(BinaryFormat::NUMERIC, $op['code']);
            if ($numeric && $op['count'] < 0) {
                return false;
            }
            $count = $numeric ? $op['count'] : 1;
            for ($i = 0; $i < $count; $i++) {
                $name = $op['name'];
                if ($name === '') {
                    return false;
                }
                $key = $numeric && $count !== 1 ? $name . ($i + 1) : $name;
                if ((string) (int) $key === $key || isset($keys[$key])) {
                    return false;
                }
                $keys[$key] = true;
            }
        }
        return $keys !== [];
    }

    /** Every emitted key must be the next integer, starting at PHP's key 1. */
    private function unpackPackedLayout(array $ops): bool
    {
        $next = 1;
        foreach ($ops as $op) {
            if (str_contains('xX@', $op['code'])) {
                continue;
            }
            $numeric = str_contains(BinaryFormat::NUMERIC, $op['code']);
            $count = $numeric ? $op['count'] : 1;
            if ($count === 0) {
                continue;
            }
            if ($op['name'] !== '' || $count < 0) {
                return false;
            }
            // Each unnamed format field restarts its keys at one. A second
            // nonempty field therefore overlaps the existing result keys.
            if ($next !== 1) {
                return false;
            }
            $next += $count;
        }
        return $next > 1;
    }

    protected function genUnpack(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        if ($this->isWasiTarget() || PHP_INT_SIZE !== 8 || count($expr->args) < 2 || count($expr->args) > 3) {
            return false;
        }
        $format = $this->binaryFormatLiteral($expr->args[0]->value);
        if ($format === null || ($ops = BinaryFormat::unpack($format)) === null) {
            return false;
        }
        if (!$this->hasOptimizerSafeReflectedArguments('unpack', $expr, $config)) {
            return false;
        }
        if (!$expr->args[0]->value instanceof Node\Scalar\String_) {
            $this->parseCallArgValue($expr->args[0]);
        }
        $data = $this->binaryArgument($expr->args[1], Type::STR, true);
        $offset = isset($expr->args[2]) ? $this->binaryArgument($expr->args[2], Type::INT) : '0';
        $capacity = 0;
        foreach ($ops as $op) {
            $capacity += str_contains(BinaryFormat::NUMERIC, $op['code']) ? max(0, $op['count']) : (str_contains(BinaryFormat::TEXT, $op['code']) ? 1 : 0);
        }
        $stringLayout = $this->unpackStringLayout($ops);
        $packedLayout = $this->unpackPackedLayout($ops);
        $code = ['php::binary::Reader reader(' . $data . ', ' . $offset . ');',
            'php::binary::Result result(' . ($capacity + ($packedLayout ? 1 : 0)) . ', ' . ($stringLayout ? 'true' : 'false') . ');',
            'zend_array *table = result.table();'];
        foreach ($ops as $fieldIndex => $op) {
            $c = $op['code'];
            $n = $op['count'];
            $key = $op['name'];
            if ($c === 'x') {
                $code[] = 'if (!reader.skip(' . ($n < 0 ? 'reader.remaining(), true' : $n) . ')) { return false; }';
                continue;
            }
            if ($c === 'X') {
                $code[] = 'reader.back(' . $n . ');';
                continue;
            }
            if ($c === '@') {
                if ($n > 0) {
                    $code[] = 'reader.seek(' . $n . ');';
                } continue;
            }
            if (str_contains(BinaryFormat::TEXT, $c)) {
                $textWidth = $n < 0 ? 'reader.remaining()' : (string) (str_contains('hH', $c) ? intdiv($n + 1, 2) : $n);
                $code[] = "if (!reader.need({$textWidth}, '{$c}'" . ($n < 0 ? ', false' : '') . ')) { return false; }';
                $value = str_contains('hH', $c)
                    ? 'reader.hex(' . ($n < 0 ? 'reader.remaining() * 2' : $n) . ', ' . ($c === 'H' ? 'true' : 'false') . ')'
                    : "reader.text({$textWidth}, '{$c}')";
                $code[] = $this->unpackPut($key === '' ? 1 : $key, $value, $stringLayout, $packedLayout);
                continue;
            }
            $width = BinaryFormat::width($c);
            $float = str_contains('fgGdeE', $c);
            $value = 'php::binary::read' . ($float ? 'Float' : 'Integer') . '<' . $this->binaryCodec($c)
                . ($float ? '' : (str_contains('csilq', $c) ? ', true' : ', false')) . '>(reader.current())';
            if ($n < 0) {
                if ($key !== '') {
                    $code[] = 'zend_string *prefix_' . $fieldIndex . ' = (' . $this->getLiteralString($key) . ').str();';
                }
                $code[] = 'for (size_t index = 1; ; ++index) {';
                $code[] = "if (!reader.range({$width}, '{$c}')) { return false; }";
                $code[] = 'if (reader.remaining() < ' . $width . ') { break; }';
                if ($key === '') {
                    $code[] = 'php::binary::put(table, static_cast<zend_ulong>(index), ' . $value . ');';
                } else {
                    $code[] = 'zend_string *key = php::binary::numberedKey(prefix_' . $fieldIndex . ', index);';
                    $code[] = 'php::binary::put(table, key, ' . $value . ');';
                    $code[] = 'zend_string_release(key);';
                }
                $code[] = 'reader.advance(' . $width . '); }';
            } else {
                for ($i = 0; $i < $n; $i++) {
                    $code[] = "if (!reader.need({$width}, '{$c}')) { return false; }";
                    $code[] = $this->unpackPut($key === '' ? $i + 1 : ($n === 1 ? $key : $key . ($i + 1)), $value, $stringLayout, $packedLayout);
                    $code[] = 'reader.advance(' . $width . ');';
                }
            }
        }
        $code[] = 'return result.release();';
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::VAR);
        $expr->setAttribute(self::ATTR_KNOWN_RESULT_KINDS, ['isArray', 'isFalse']);
        return '([&]() -> php::Var {' . implode("\n", $code) . '})()';
    }

    private function unpackPut(string|int $key, string $value, bool $unique = false, bool $packed = false): string
    {
        if ($packed) {
            return 'php::binary::putPacked<' . $key . '>(table, ' . $value . ');';
        }
        $keyCode = is_int($key) ? 'static_cast<zend_ulong>(' . $key . ')' : '(' . $this->getLiteralString($key) . ').str()';
        return 'php::binary::' . ($unique ? 'putUnique' : 'put') . '(table, ' . $keyCode . ', ' . $value . ');';
    }
}
