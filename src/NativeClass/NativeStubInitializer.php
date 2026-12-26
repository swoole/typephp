<?php

namespace TypePhp\NativeClass;

use PhpParser\Node\Expr;
use TypePhp\Type;

/** Literal initializers in external headers cannot use per-source literal tables. */
final class NativeStubInitializer
{
    /** @param \Closure(Expr): mixed $evaluate */
    public function __construct(private \Closure $evaluate)
    {
    }

    public static function isScalarType(string $type): bool
    {
        return preg_match('/^(?:std::)?(?:u?int(?:8|16|32|64)_t|size_t|bool|char|int|long|short|double|float)$/',
            ltrim($type, ':')) === 1;
    }

    public function render(Expr $expr, string $type): string
    {
        $type = ltrim(trim($type), ':');
        if (preg_match('/^std::(?:unique|shared|weak)_ptr\s*</', $type)) {
            throw new \InvalidArgumentException('Initialize smart pointers in the C++ constructor');
        }
        $container = trim(explode('<', $type, 2)[0]);
        $map = in_array($container, ['std::map', 'std::unordered_map'], true);
        if (!$expr instanceof Expr\Array_) {
            if ($map || in_array($container, ['std::array', 'std::vector', 'std::list', 'std::deque', 'std::set'], true)) {
                throw new \InvalidArgumentException("Expected an array literal for $container");
            }
            $value = ($this->evaluate)($expr);
            return $this->literal($value, $type);
        }

        if (self::isScalarType($type)) {
            throw new \InvalidArgumentException("Expected a scalar default for $type");
        }
        $args = self::templateArguments($type);
        $php = $type === Type::ARRAY || $type === Type::VAR;
        if ($container === 'std::array' && isset($args[1]) && ctype_digit($args[1])
            && count($expr->items) !== (int) $args[1]) {
            throw new \InvalidArgumentException('std::array default length must match its extent');
        }
        $items = [];
        $explicit = null;
        $keys = [];
        $keyType = null;
        foreach ($expr->items as $index => $item) {
            if (!$item || $item->unpack || $item->byRef) {
                throw new \InvalidArgumentException('Native stub defaults cannot contain references or unpacking');
            }
            $key = $item->key === null ? null : ($this->evaluate)($item->key);
            if ($php) {
                $value = $this->render($item->value, Type::VAR);
                $items[] = $item->key === null ? "a.append($value);" : 'a.set(' . $this->literal($key, Type::VAR) . ", $value);";
                continue;
            }
            if ($map) {
                if (!is_int($key) && !is_string($key)) {
                    throw new \InvalidArgumentException('Map defaults require explicit integer or string keys');
                }
                $keyType ??= gettype($key);
                if ($keyType !== gettype($key) || isset($keys[$key])) {
                    throw new \InvalidArgumentException('Mixed or duplicate map key on line ' . $item->getStartLine());
                }
                $keys[$key] = true;
                $target = ltrim($args[0] ?? '', ':');
                if (($target === 'std::string' && !is_string($key))
                    || (preg_match('/^(?:std::)?(?:u?int(?:\d+_t)?|long|short|size_t)$/', $target) && !is_int($key))) {
                    throw new \InvalidArgumentException('Map key does not match ' . $target);
                }
                $items[] = '{' . $this->literal($key, $target) . ', '
                    . $this->render($item->value, $args[1] ?? '') . '}';
                continue;
            }
            $explicit ??= $item->key !== null;
            if ($explicit !== ($item->key !== null) || ($explicit && $key !== $index)) {
                throw new \InvalidArgumentException('Expected a list or consecutive integer keys starting at zero');
            }
            $items[] = $this->render($item->value, $args[0] ?? '');
        }
        if ($php) {
            return '[] { php::Array a; ' . implode(' ', $items) . ' return a; }()';
        }
        $list = '{' . implode(', ', $items) . '}';
        // std::array wraps a built-in array. Explicitly initialize that member
        // so nested aggregate elements cannot consume the outer braces.
        return $container === 'std::array' && $items !== [] ? '{' . $list . '}' : $list;
    }

    /** @return list<string> Split only outer template arguments, preserving nested containers. */
    private static function templateArguments(string $type): array
    {
        $start = strpos($type, '<');
        if ($start === false) {
            return [];
        }
        $args = [];
        $depth = 0;
        $start++;
        for ($i = $start, $length = strlen($type); $i < $length; $i++) {
            $c = $type[$i];
            if ($depth === 0 && ($c === ',' || $c === '>')) {
                $args[] = trim(substr($type, $start, $i - $start));
                $start = $i + 1;
            } elseif ($c === '<') {
                $depth++;
            } elseif ($c === '>') {
                $depth--;
            }
        }
        return $args;
    }

    private function literal(mixed $value, string $type): string
    {
        if ($type === 'std::string' && !is_string($value)) {
            throw new \InvalidArgumentException('Expected a string default for std::string');
        }
        if (self::isScalarType($type)) {
            $valid = match ($type) {
                'bool' => is_bool($value),
                'float', 'double' => is_int($value) || is_float($value),
                default => is_int($value),
            };
            if (!$valid) {
                throw new \InvalidArgumentException("Invalid scalar default for $type");
            }
            if (($type === 'float' && abs($value) > 3.4028234663852886e38)
                || (in_array($type, ['size_t', 'std::size_t'], true) && $value < 0)
                || ($type === 'int' && ($value < -2147483648 || $value > 2147483647))
                || ($type === 'short' && ($value < -32768 || $value > 32767))) {
                throw new \InvalidArgumentException("Default value out of range for $type");
            }
        }
        if (is_string($value)) {
            $literal = '"';
            for ($i = 0, $length = strlen($value); $i < $length; $i++) {
                $byte = ord($value[$i]);
                $literal .= $byte < 32 || $byte >= 127 || $byte === 34 || $byte === 92
                    ? sprintf('\\%03o', $byte) : $value[$i];
            }
            $literal .= '"';
            if ($type === Type::STR || $type === Type::VAR) {
                return 'php::Str(' . $literal . ', ' . strlen($value) . ')';
            }
            if (str_contains($value, "\0")) {
                if ($type !== 'std::string') {
                    throw new \InvalidArgumentException('Embedded NUL needs a length-aware string target');
                }
                return 'std::string(' . $literal . ', ' . strlen($value) . ')';
            }
            return $literal;
        }
        if (is_int($value)) {
            if (preg_match('/^(?:std::)?(u?)int(8|16|32|64)_t$/', $type, $matches)) {
                $unsigned = $matches[1] === 'u';
                $bits = (int) $matches[2] - ($unsigned ? 0 : 1);
                if (($unsigned && $value < 0) || ($bits < 63 && ($value >= (1 << $bits) || $value < -(1 << $bits)))) {
                    throw new \InvalidArgumentException("Default value out of range for $type");
                }
            }
            return $value === PHP_INT_MIN ? '(-9223372036854775807LL - 1)' : (string) $value;
        }
        if (is_float($value) && is_finite($value)) {
            return json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if ($value === null) {
            return $type === Type::VAR ? 'php::null' : 'nullptr';
        }
        throw new \InvalidArgumentException('Expected a constant scalar or a literal array in Native stub');
    }
}
