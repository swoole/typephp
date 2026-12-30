<?php
/**
 * This file is part of TypePHP.
 *
 * @link     https://www.swoole.com/
 * @contact  service@swoole.com
 */

namespace TypePhp\Optimizer;

use TypePhp\Analysis\CompactVariableNames;
use TypePhp\Generator\StringLiteralGenerator;
use TypePhp\Type;

use TypePhp\Resolver\Reflection;
use PhpParser\Node;

/**
 * Config-driven optimizer for built-in function calls.
 *
 * Used as a trait by CompilerBase. All method calls are direct (no __call/reflection).
 */
trait FuncCallOptimizer
{
    use SortCallbackOptimizer;

    protected const string ARG_TYPE_VAR = 'v';
    protected const string ARG_TYPE_STR = 's';
    protected const string ARG_TYPE_INT = 'i';
    protected const string ARG_TYPE_FLOAT = 'f';
    protected const string ARG_TYPE_BOOL = 'b';
    protected const string ARG_TYPE_REF = 'R';
    protected const string ARG_TYPE_ARRAY = 'A';
    protected const string ARG_OPTIONAL = '?';

    protected const int FOLD_STRING_LEN = 1;
    protected const int FOLD_STRING_CASE = 2;
    protected const int FOLD_CMP2 = 3;
    protected const int FOLD_CMP3 = 4;
    protected const int FOLD_COUNT_LITERAL = 5;
    protected const int FOLD_KNOWN_CLASS = 6;
    protected const int FOLD_KNOWN_CONSTANT = 7;
    protected const int FOLD_SSA_TYPE = 8;

    protected const array CTYPE_FUNCTIONS = [
        'ctype_alnum',
        'ctype_alpha',
        'ctype_cntrl',
        'ctype_digit',
        'ctype_lower',
        'ctype_graph',
        'ctype_print',
        'ctype_punct',
        'ctype_space',
        'ctype_upper',
        'ctype_xdigit',
    ];

    /** @var array<string,string|array>|null */
    protected ?array $_funcCallConfig = null;

    /** @var array<string,array> Cache for auto-detected arg reflection info */
    protected array $_autoArgTypes = [];

    // =========================================================================
    // Config
    // =========================================================================

    protected function getFuncCallConfig(): array
    {
        if ($this->_funcCallConfig !== null) {
            return $this->_funcCallConfig;
        }
        return $this->_funcCallConfig = $this->buildFuncCallConfig();
    }

    protected function buildFuncCallConfig(): array
    {
        $simple = [
            'method_exists', 'property_exists',
            'implode',
            'array_key_first', 'array_key_last',
            'version_compare', 'gettype',
            'is_array', 'is_string', 'is_object', 'is_resource',
            'is_scalar', 'is_numeric', 'is_countable', 'is_iterable',
            'is_dir', 'is_file', 'file_exists', 'realpath',
            'in_array', 'array_search',
            'md5', 'sha1', 'hash', 'print_r',
            'base64_encode', 'base64_decode', 'bin2hex',
            'urlencode', 'urldecode', 'rawurlencode', 'rawurldecode',
            // unserialize needs its Zend frame for warnings and user callbacks.
            'json_encode', 'json_decode', 'serialize',
            'is_a', 'is_subclass_of',
            'uniqid',
            'dirname', 'basename',
            // Math: trig, hyperbolic, exp/log, misc
            'sin', 'cos', 'tan', 'asin', 'acos', 'atan', 'atan2',
            'sinh', 'cosh', 'tanh', 'asinh', 'acosh', 'atanh',
            'pi', 'exp', 'expm1', 'log', 'log10', 'log1p',
            'hypot', 'deg2rad', 'rad2deg', 'fmod', 'fdiv', 'fpow', 'intdiv',
            // Math: is_* checks
            'is_finite', 'is_infinite', 'is_nan',
            // Math: base conversion
            'decbin', 'decoct', 'dechex', 'bindec', 'hexdec', 'octdec', 'base_convert',
        ];

        $extra = [
            'array_values' => ['handler' => 'genFilteredValues', 'mixedUnaryType' => Type::ARRAY],
            'array_replace' => ['handler' => 'genArrayMergeContext'],
            'array_merge_recursive' => ['handler' => 'genArrayMergeContext'],
            'array_replace_recursive' => ['handler' => 'genArrayMergeContext'],
            'array_combine' => ['handler' => 'genArrayMergeContext'],
            'array_intersect_key' => ['handler' => 'genArrayMergeContext'],
            'array_diff_key' => ['handler' => 'genArrayMergeContext'],
            'array_pad' => ['handler' => 'genArrayPad'],
            'array_slice' => ['handler' => 'genArrayTransform'],
            'array_reverse' => ['handler' => 'genArrayTransform'],
            'array_flip' => ['handler' => 'genArrayTransform'],
            'array_is_list' => ['mixedUnaryType' => Type::BOOL],
            'array_key_first' => ['handler' => 'genArrayBoundaryKey'],
            'array_key_last' => ['handler' => 'genArrayBoundaryKey'],
            'urlencode' => ['handler' => 'genUnaryStringTransform'],
            'rawurlencode' => ['handler' => 'genUnaryStringTransform'],
            'base64_encode' => ['handler' => 'genUnaryStringTransform'],
            'basename' => ['handler' => 'genUnaryStringTransform'],
            'min' => ['handler' => 'genIntegerMinMax'],
            'max' => ['handler' => 'genIntegerMinMax'],
            'dirname' => ['handler' => 'genDirnameContext'],
            'implode' => ['handler' => 'genKeyJoinContext'],
            'trim' => ['handler' => 'genSubstringConsumer'],
            'ltrim' => ['handler' => 'genSubstringConsumer'],
            'rtrim' => ['handler' => 'genSubstringConsumer'],
            'str_replace' => ['handler' => 'genSubstringConsumer'],
            'substr_replace' => ['handler' => 'genSubstrReplace'],
            'md5' => ['handler' => 'genDigestComposition'],
            'sha1' => ['handler' => 'genDigestComposition'],
            'hash' => ['handler' => 'genDigestComposition'],

            // Aliases (PHP function name → C++ target name)
            'join'             => ['target' => 'implode', 'handler' => 'genKeyJoinContext'],
            'stristr'          => 'stristr',

            'number_format'     => ['handler' => 'genNumberFormat'],
            'strlen'            => ['handler' => 'genStrlen', 'literalTrimMask' => true, 'constFold' => self::FOLD_STRING_LEN],
            'ord'               => ['handler' => 'genOrd'],
            'sprintf'           => ['handler' => 'genSprintf'],
            'preg_match'        => ['handler' => 'genPregMatch', 'output' => 2],
            'pack'              => ['handler' => 'genPack', 'returnType' => Type::STR],
            'unpack'            => ['handler' => 'genUnpackContext'],
            'ucfirst'           => ['handler' => 'genSubstringConsumer'],
            'lcfirst'           => ['handler' => 'genSubstringConsumer'],
            'strtolower'        => ['handler' => 'genSubstringConsumer', 'literalTrimMask' => true, 'constFold' => self::FOLD_STRING_CASE],
            'strtoupper'        => ['handler' => 'genSubstringConsumer', 'literalTrimMask' => true, 'constFold' => self::FOLD_STRING_CASE],
            'crc32'             => [],
            'chr'               => ['handler' => 'genChr'],
            'strcmp'            => ['constFold' => self::FOLD_CMP2],
            'strcasecmp'        => ['constFold' => self::FOLD_CMP2],
            'str_starts_with'   => ['handler' => 'genStringTest'],
            'str_ends_with'     => ['handler' => 'genStringTest'],
            'str_contains'      => ['handler' => 'genStringTest'],

            // Date/time core functions. Keep their ABI explicit so these
            // calls never depend on runtime Reflection metadata or fall back
            // to php::call() when the arguments have proven scalar types.
            'time'              => [
                'args' => '',
                'minArgs' => 0,
                'maxArgs' => 0,
                'returnType' => Type::INT,
                'intrinsic' => true,
            ],
            'date'              => [
                'args' => 's_?i',
                'minArgs' => 1,
                'maxArgs' => 2,
                'returnType' => Type::STR,
                'intrinsic' => true,
            ],
            'gmdate'            => [
                'args' => 's_?i',
                'minArgs' => 1,
                'maxArgs' => 2,
                'returnType' => Type::STR,
                'intrinsic' => true,
            ],

            // Random extension core functions. mt_rand()/rand() accept only
            // zero or two arguments; a min/max range cannot express that
            // discontinuous arity rule.
            'mt_rand'           => [
                'args' => '?i_?i',
                'argCounts' => [0, 2],
                'minArgs' => 0,
                'maxArgs' => 2,
                'returnType' => Type::INT,
                'intrinsic' => true,
            ],
            'rand'              => [
                'args' => '?i_?i',
                'argCounts' => [0, 2],
                'minArgs' => 0,
                'maxArgs' => 2,
                'returnType' => Type::INT,
                'intrinsic' => true,
            ],
            'random_int'        => [
                'args' => 'i_i',
                'minArgs' => 2,
                'maxArgs' => 2,
                'returnType' => Type::INT,
                'intrinsic' => true,
            ],
            'random_bytes'      => [
                'args' => 'i',
                'minArgs' => 1,
                'maxArgs' => 1,
                'returnType' => Type::STR,
                'intrinsic' => true,
            ],
            'mt_getrandmax'     => [
                'args' => '',
                'minArgs' => 0,
                'maxArgs' => 0,
                'returnType' => Type::INT,
                'constantResult' => $this->genIntegerLiteral(2147483647),
                'intrinsic' => true,
            ],
            'getrandmax'        => [
                'args' => '',
                'minArgs' => 0,
                'maxArgs' => 0,
                'returnType' => Type::INT,
                'constantResult' => $this->genIntegerLiteral(2147483647),
                'intrinsic' => true,
            ],

            // SPL and runtime constant queries. These wrappers preserve
            // Zend's runtime validation and iterator side effects while
            // avoiding zend_call_function for ordinary positional calls.
            'iterator_count'    => [
                'args' => 'v',
                'minArgs' => 1,
                'maxArgs' => 1,
                'returnType' => Type::INT,
                'intrinsic' => true,
            ],
            'iterator_to_array' => [
                'args' => 'v_?b',
                'minArgs' => 1,
                'maxArgs' => 2,
                'returnType' => Type::ARRAY,
                'intrinsic' => true,
            ],
            'spl_object_hash'   => [
                'args' => 'v',
                'minArgs' => 1,
                'maxArgs' => 1,
                'returnType' => Type::STR,
                'intrinsic' => true,
            ],
            'spl_object_id'     => [
                'args' => 'v',
                'minArgs' => 1,
                'maxArgs' => 1,
                'returnType' => Type::INT,
                'intrinsic' => true,
            ],
            'constant'          => [
                'args' => 's',
                'minArgs' => 1,
                'maxArgs' => 1,
                'returnType' => Type::ANY,
                'intrinsic' => true,
            ],

            'strncmp'           => ['constFold' => self::FOLD_CMP3],
            'strncasecmp'       => ['constFold' => self::FOLD_CMP3],
            'explode'           => ['handler' => 'genExplode'],
            'strpos'            => ['handler' => 'genStringSearch'],
            'stripos'           => ['handler' => 'genStringSearch'],
            'strrpos'           => ['handler' => 'genStringSearch'],
            'strstr'            => ['handler' => 'genStringSearch'],
            'substr_count'      => ['handler' => 'genStringSearch'],
            'substr'            => ['handler' => 'genSubstr'],
            // Types and required count after the source string.
            'str_repeat' => ['requiredOptions' => 1, 'stringOptions' => [Type::INT], 'typedFallback' => true],
            'str_pad' => ['requiredOptions' => 1, 'stringOptions' => [Type::INT, Type::STR, Type::INT]],
            'strtr' => ['requiredOptions' => 2, 'stringOptions' => [Type::STR, Type::STR]],
            'htmlspecialchars' => ['requiredOptions' => 0, 'stringOptions' => [Type::INT, Type::STR, Type::BOOL]],
            'array_fill'        => [],

            // Variadic
            'array_merge'        => ['variadic' => true, 'handler' => 'genArrayMergeContext'],

            // Compile-time fold with defaults
            'class_exists' => [
                'constFold' => self::FOLD_KNOWN_CLASS,
                'existenceFlags' => 'ZEND_ACC_LINKED, ZEND_ACC_INTERFACE | ZEND_ACC_TRAIT',
                'defaults' => [1 => 'true'],
            ],
            'interface_exists' => ['existenceFlags' => 'ZEND_ACC_LINKED | ZEND_ACC_INTERFACE, 0', 'defaults' => [1 => 'true']],
            'trait_exists' => ['existenceFlags' => 'ZEND_ACC_TRAIT, 0', 'defaults' => [1 => 'true']],
            'enum_exists' => ['existenceFlags' => 'ZEND_ACC_ENUM, 0', 'defaults' => [1 => 'true']],
            'defined'            => ['constFold' => self::FOLD_KNOWN_CONSTANT],

            // Big* dispatch
            'abs' => [
                'mixedUnaryType' => Type::VAR,
                'bigDispatch' => [
                    Type::BIGINT => 'php::BigInt::abs',
                    Type::BIGFLOAT => 'php::BigFloat::abs',
                    Type::DECIMAL => 'php::Decimal::abs',
                    'fallback' => 'php::fn::abs',
                ],
                'fallbackArgTypes' => [[Type::INT, Type::FLOAT]],
            ],
            'pow' => ['bigDispatch' => [
                Type::BIGINT => 'php::BigInt::pow',
                Type::DECIMAL => 'php::Decimal::pow',
                'fallback' => 'php::fn::pow',
            ]],
            'sqrt' => [
                'bigDispatch' => [
                    Type::BIGINT => 'php::BigInt::sqrt',
                    Type::DECIMAL => 'php::Decimal::sqrt',
                    Type::BIGFLOAT => 'php::BigFloat::sqrt',
                    'fallback' => 'php::fn::sqrt',
                ],
                'fallbackArgTypes' => [[Type::INT, Type::FLOAT]],
            ],
            'floor' => [
                'bigDispatch' => [
                    Type::DECIMAL => 'php::Decimal::floor',
                    'fallback' => 'php::fn::floor',
                ],
                'fallbackArgTypes' => [[Type::INT, Type::FLOAT]],
            ],
            'ceil' => [
                'bigDispatch' => [
                    Type::DECIMAL => 'php::Decimal::ceil',
                    'fallback' => 'php::fn::ceil',
                ],
                'fallbackArgTypes' => [[Type::INT, Type::FLOAT]],
            ],

            // Type conversions
            'strval'   => ['conversion' => self::ARG_TYPE_STR],
            'intval'   => ['conversion' => self::ARG_TYPE_INT],
            'floatval' => ['conversion' => self::ARG_TYPE_FLOAT],
            'boolval'  => ['conversion' => self::ARG_TYPE_BOOL],

            // SSA compile-time type checks
            'is_int'    => ['constFold' => self::FOLD_SSA_TYPE, 'constFoldExtra' => Type::INT],
            'is_float'  => ['constFold' => self::FOLD_SSA_TYPE, 'constFoldExtra' => Type::FLOAT],
            'is_bool'   => ['constFold' => self::FOLD_SSA_TYPE, 'constFoldExtra' => Type::BOOL],

            // Exact zval predicates shared by field reads and count-only fusion.
            'is_string' => ['predicateType' => Type::STR],
            'is_array' => ['predicateType' => Type::ARRAY],
            'is_numeric' => ['fieldTest' => 'php::fn::is_numeric_value'],
            'is_object' => ['fieldTest' => '(1U << IS_OBJECT)'],
            'is_scalar' => ['fieldTest' => 'MAY_BE_BOOL | MAY_BE_LONG | MAY_BE_DOUBLE | MAY_BE_STRING'],

            // Custom handlers
            'is_null'            => ['handler' => 'genIsNull', 'nativeReceiver' => true, 'predicateType' => 'null'],
            'get_class'          => ['handler' => 'genGetClassOptimized', 'nativeReceiver' => true],
            'get_parent_class'   => ['handler' => 'genGetParentClass', 'nativeReceiver' => true],
            'function_exists'    => ['handler' => 'genFunctionExists'],
            'func_get_arg'       => ['handler' => 'genFuncGetArg'],
            'func_get_args'      => ['handler' => 'genFuncGetArgs'],
            'func_num_args'      => ['handler' => 'genFuncNumArgs'],
            'compact'            => ['handler' => 'genCompact'],
            'in_array'           => ['handler' => 'genInArray'],

            'array_keys'         => ['handler' => 'genArrayKeys', 'mixedUnaryType' => Type::ARRAY],
            'array_reduce'       => ['handler' => 'genIntegerArrayReduce'],
            'array_sum'          => ['handler' => 'genArrayReduction'],
            'array_product'      => ['handler' => 'genArrayReduction'],
            'strtok'             => ['handler' => 'genStringToken'],
            'array_key_exists'   => ['handler' => 'genArrayKeyExists'],
            'round'              => ['handler' => 'genRound'],
            // count() is also a language-level Native operation when its
            // concrete receiver implements Countable.
            'count'              => ['handler' => 'genExplodeCountContext', 'nativeReceiver' => true],
            'define'             => ['handler' => 'genDefine'],
            'is_callable'        => ['handler' => 'genIsCallable'],
        ];

        foreach (['array_push', 'array_pop', 'array_shift', 'array_unshift', 'array_splice', 'shuffle',
            'reset', 'end', 'next', 'prev', 'current', 'key'] as $name) {
            $extra[$name] = ['handler' => 'genLocalArrayBuiltin'];
        }

        // PHPX implements these directly with <cctype>. They remain
        // available even when the target libphp has no ext/ctype.
        foreach (self::CTYPE_FUNCTIONS as $name) {
            $extra[$name] = [
                'args' => 'v',
                'minArgs' => 1,
                'maxArgs' => 1,
                'namedArgs' => ['text'],
                'returnType' => Type::BOOL,
                'intrinsic' => true,
            ];
        }

        $config = $extra;
        foreach ($simple as $name) {
            if (!isset($config[$name])) {
                $config[$name] = [];
            }
        }
        // These are C++ ABI declarations from PHPX std/*.h, not PHP return
        // annotations (md5/hash, for example, return Variant in PHPX).
        foreach ([
            Type::STR => [
                'number_format', 'implode', 'join', 'gettype', 'uniqid',
                'base64_encode', 'bin2hex', 'urlencode', 'urldecode', 'rawurlencode', 'rawurldecode',
                'serialize', 'dirname', 'basename', 'substr', 'trim', 'ltrim', 'rtrim',
                'strtolower', 'strtoupper', 'ucfirst', 'lcfirst', 'chr',
                'date', 'gmdate', 'random_bytes',
            ],
            Type::ARRAY => ['array_values', 'explode'],
        ] as $type => $names) {
            foreach ($names as $name) {
                if (isset($config[$name])) {
                    if (is_string($config[$name])) {
                        $config[$name] = ['target' => $config[$name]];
                    }
                    $config[$name]['cppReturnType'] = $type;
                }
            }
        }
        return $config;
    }

    // =========================================================================
    // Main entry point
    // =========================================================================

    protected function parseFuncCallWithOptimizer(string $name, Node\Expr\FuncCall $expr): string|false
    {
        if ($expr->getAttribute(self::ATTR_STRING_ASSIGN_TARGET) !== null && !$expr->getAttribute('rowBuiltinFallback')) {
            if (($chain = $this->stringAssignmentChain($name, $expr)) !== null) {
                // Keep all intermediate temporaries in the slow branch. Creating
                // one early can make an otherwise exclusive buffer shared.
                $fallback = $this->stringChainFallback($expr, Type::VAR);
                $expr->setAttribute(self::ATTR_STRING_ASSIGN_PROBE, $chain);
                return '(' . $fallback . ')()';
            }
            $this->markStringAssignmentProbe($name, $expr);
        }
        if (!$this->inStringChainFallback && !$expr->getAttribute('rowBuiltinFallback')
            && in_array($name, ['str_replace', 'str_ireplace', 'strtr', 'strtolower', 'strtoupper',
                'substr', 'trim', 'ltrim', 'rtrim'], true)
            && ($value = $this->stringValueChain($name, $expr)) !== null) {
            return $value;
        }
        if ($name === 'usort' || $name === 'uasort') {
            return $this->genRowSort($name, $expr);
        }
        if (in_array($name, ['array_values', 'array_keys', 'count', 'array_column', 'array_sum'], true)
            && ($expr->args[0]->value ?? null) instanceof Node\Expr\FuncCall
            && ($result = $this->genArrayCallbackConsumer($name, $expr)) !== false) {
            return $result;
        }
        if (($name === 'array_filter' || $name === 'array_flip') && count($expr->args) === 1
            && ($result = $this->propertyArrayBuiltin($name, $expr)) !== null) {
            return $result;
        }
        if (in_array($name, ['array_filter', 'array_map', 'array_find', 'array_find_key', 'array_any', 'array_all'], true)) {
            return $this->genRowCallback($name, $expr);
        }
        // A callback replay must warn about a missing offset before count()
        // checks the argument type. Leave coalescing and native receivers alone.
        if ($this->context->inClosure && ($name === 'count' || $name === 'sizeof')
            && $this->usesNativeScalarStorage(Type::INT) && $this->rowCall($expr, $name, 1, 1)
            && ($field = $expr->args[0]->value) instanceof Node\Expr\ArrayDimFetch
            && !$this->isNativeObjectClass($this->detectClassOfExpr($field))
            && ($read = $this->callbackTypeOperand($field)) !== null) {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
            return 'php::fn::count(' . $read . ')';
        }
        if (in_array($name, ['array_diff', 'array_intersect', 'array_diff_assoc', 'array_intersect_assoc', 'array_values'], true)
            && ($filter = $this->rowValueFilterResult($expr)) !== null) {
            return $filter;
        }
        if (in_array($name, ['array_unique', 'array_values', 'array_keys'], true)
            && ($unique = $this->rowUniqueResult($expr)) !== null) {
            return $unique;
        }
        if (in_array($name, ['array_flip', 'array_count_values', 'array_fill_keys'], true)
            && ($set = $this->rowValueSetResult($expr)) !== null) {
            return $set;
        }
        if (in_array($name, ['array_chunk', 'array_pad', 'array_combine'], true)
            && ($shape = $this->rowShapeResult($expr)) !== null) {
            return $shape;
        }
        $config = $this->getFuncCallConfig()[$name] ?? null;
        if ($config === null) {
            if ($name === 'array_walk') {
                return $this->integerPropertyWalk($expr) ?? false;
            }
            if ($name === 'array_column') {
                return $this->rowColumnResult($expr) ?? false;
            }
            if ($name === 'array_first' || $name === 'array_last') {
                return $this->rowBoundaryValue($name, $expr) ?? false;
            }
            if ($name === 'strspn' || $name === 'strcspn' || $name === 'strripos' || $name === 'strrchr') {
                return $this->rowBuiltin($name, $expr) ?? false;
            }
            return false;
        }
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, null);

        if ($name === 'serialize' && ($serialized = $this->serializeScalarArray($expr)) !== null) {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
            $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
            return $serialized;
        }

        // A packed literal of plain array locals has no named keys, references
        // or effects between the two reads. Reuse the ordinary pair lowering.
        if (!$this->isWasiTarget() && in_array($name, ['array_merge', 'array_replace', 'array_intersect_key'], true)
            && count($expr->args) === 1 && ($spread = $expr->args[0]) instanceof Node\Arg
            && $spread->unpack && !$spread->name && $spread->value instanceof Node\Expr\Array_
            && count($spread->value->items) === 2 && $this->context->getMaterializedExpression($spread->value) === null) {
            $pair = clone $expr;
            $pair->args = [];
            foreach ($spread->value->items as $item) {
                if (!$item || $item->key || $item->byRef || $item->unpack
                    || !$item->value instanceof Node\Expr\Variable || !$this->isPureCompositionValue($item->value, Type::ARRAY)
                    || $this->getTypedArrayDefinition($item->value) !== null
                    || $this->context->getMaterializedExpression($item->value) !== null) {
                    return false;
                }
                $pair->args[] = new Node\Arg($item->value);
            }
            $code = $this->parseFuncCallWithOptimizer($name, $pair);
            if ($code !== false) {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
                $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
            }
            return $code;
        }

        foreach ($expr->args as $arg) {
            if ($this->isPlaceholderExpr($arg)) {
                return false;
            }
            // Custom handlers, big-type dispatch and scalar conversions work
            // with the syntactic argument list. Named arguments and unpacking
            // require Zend's runtime binding/expansion semantics, so reject
            // them before any optimizer-specific handler can consume them.
            if ($arg instanceof Node\Arg) {
                if ($this->isVarExpr($arg->value) && !($name === 'count' && count($expr->args) === 1)) {
                    $this->assertStdContainerDoesNotEscapeNativeObjects($arg, $this->parseIdentifier($arg->value));
                }
                if ($arg->unpack) {
                    return false;
                }
                if ($arg->name !== null) {
                    $namedArgs = $config['namedArgs'] ?? null;
                    if ($namedArgs === null) {
                        return false;
                    }
                    $argName = $arg->name->toString();
                    if (!in_array($argName, $namedArgs, true)) {
                        $this->fatalError($arg, "Unknown named parameter \${$argName}");
                    }
                }
            }
        }

        // Optimized php::fn::* calls must obey the same ZendVM escape boundary
        // as the generic call generator. The four scalar conversions are
        // language-level Native keyword aliases and are lowered to an exact
        // Native method; every other PHP function rejects Native pointers.
        if (!isset($config['conversion'])) {
            foreach ($expr->args as $index => $arg) {
                if ($arg instanceof Node\Arg
                    && $this->isNativeObjectClass($this->detectClassOfExpr($arg->value))
                ) {
                    if (($config['nativeReceiver'] ?? false) && $index === 0) {
                        continue;
                    }
                    $this->fatalError(
                        $arg,
                        'Native objects cannot cross a dynamic PHP/ZendVM call boundary',
                    );
                }
            }
        }

        // The handler may declare its output argument. Missing inputs still
        // fall back to parseCallArgs() for the ordinary diagnostic.
        foreach ($expr->args as $index => $arg) {
            if (!$arg instanceof Node\Arg || ($config['output'] ?? null) === $index) {
                continue;
            }
            if ($this->isVarExpr($arg->value)
                && is_string($arg->value->name)
                && !$this->hasVar($this->parseIdentifier($arg->value))
            ) {
                return false;
            }
        }

        if (is_string($config)) {
            $targetName = $config;
            $config = ['target' => $targetName];
            $name = $targetName;
        }

        if (in_array($name, ['count', 'array_is_list', 'strlen', 'strpos', 'strrpos', 'stripos', 'strstr', 'substr_count',
            'min', 'max', 'abs', 'array_sum', 'array_product', 'in_array', 'intdiv',
            'array_search', 'array_key_exists', 'array_key_first', 'array_key_last',
            'floor', 'ceil', 'sqrt', 'log', 'round', 'is_finite', 'strcmp', 'strcasecmp'], true)
            && ($row = $this->rowBuiltin($name, $expr)) !== null) {
            return $row;
        }
        if (in_array($name, ['array_reverse', 'array_slice', 'array_keys', 'array_values'], true)
            && ($view = $this->rowArrayViewResult($name, $expr)) !== null) {
            return $view;
        }
        if (in_array($name, ['hexdec', 'octdec', 'bindec'], true)
            && ($decoded = $this->prefixedBaseConversion($name, $expr)) !== null) {
            return $decoded;
        }
        $test = $config['fieldTest'] ?? $this->predicateMask($config);
        if ($test !== null && $this->isContextBuiltinCall($expr, $name, 1, 1)) {
            $value = $expr->args[0]->value;
            // A replayed callback must report a missing key before applying
            // the predicate. A coalesced argument still uses BP_VAR_IS below.
            if ($this->context->inClosure && $value instanceof Node\Expr\ArrayDimFetch
                && ($read = $this->callbackTypeOperand($value)) !== null) {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::BOOL);
                return '[](const php::Var &input) { return ' . $this->slotTypeTest($test, 'input.unwrap_ptr()')
                    . '; }(' . $read . ')';
            }
            if (($probe = $this->rowTypePredicate($expr, $value, $test)) !== null) {
                return $probe;
            }
            if ($value instanceof Node\Expr\BinaryOp\Coalesce && $this->isNull($value->right)) {
                $args = $this->coalesceReadArguments($value);
                $test .= ', BP_VAR_IS';
            } else {
                $args = $this->fieldReadArguments($value);
            }
            if ($args !== null) {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::BOOL);
                return 'typephp_field_is<' . $test . '>(' . $args . ')';
            }
        }
        if (isset($config['stringOptions'])) {
            return $this->genStringOperation($name, $expr, $config);
        }
        if (isset($config['mixedUnaryType'])) {
            $call = $this->tryMixedUnaryCall($name, $expr, $config['mixedUnaryType']);
            if ($call !== false) {
                return $call;
            }
        }
        if (isset($config['handler'])) {
            return $this->{$config['handler']}($name, $expr, $config);
        }
        if (isset($config['bigDispatch'])) {
            return $this->dispatchBigType(
                $expr,
                $config['bigDispatch'],
                $config['fallbackArgTypes'] ?? [],
            );
        }
        if (isset($config['conversion'])) {
            return $this->dispatchConversion($expr, $config['conversion']);
        }

        return $this->dispatchFuncCall($name, $expr, $config);
    }

    /** Use Zend's ordinary read for each literal offset, including non-array intermediates. */
    private function callbackTypeOperand(Node\Expr\ArrayDimFetch $field, bool $silent = false): ?string
    {
        if ($this->noLiteralStrings || !$this->isRowFieldKey($field->dim)
            || $this->context->getMaterializedExpression($field) !== null
            || $this->getTypedArrayAccessDefinition($field) !== null) {
            return null;
        }
        if ($field->var instanceof Node\Expr\ArrayDimFetch) {
            if (($parent = $this->callbackTypeOperand($field->var, $silent)) === null) {
                return null;
            }
            $args = $parent . ', ' . $this->parseIdentifier($field->dim);
        } else {
            $direct = $this->mixedDimensionReadArguments($field, allowArray: true);
            if ($direct === null) {
                return null;
            }
            $args = $direct;
        }
        // The parent and result must remain owned across offsetGet and error handlers.
        $mode = $silent ? 'BP_VAR_IS' : 'BP_VAR_R';
        return '[](php::Var parent, php::Var key) { php::Var result; '
            . 'zend_fetch_dimension_const(result.ptr(), parent.unwrap_ptr(), key.unwrap_ptr(), ' . $mode . '); '
            . 'php::throwErrorIfOccurred(); return result; }(' . $args . ')';
    }

    // =========================================================================
    // Generic dispatcher
    // =========================================================================

    protected function dispatchFuncCall(string $name, Node\Expr\FuncCall $expr, array $config): string|false
    {
        // Unpack expansion and ordinary named arguments require runtime
        // handling. Single-argument intrinsics may opt in after validating
        // their stable PHP parameter name in parseFuncCallWithOptimizer().
        foreach ($expr->args as $arg) {
            if ($arg->unpack || ($arg->name !== null && !isset($config['namedArgs']))) {
                return false;
            }
        }

        $target = $config['target'] ?? null;
        if ($target === null) {
            $target = 'php::fn::' . $name;
        } elseif (!str_starts_with($target, 'php::')) {
            $target = 'php::fn::' . $target;
        }

        $refInfo = $this->getArgReflectionInfo($name);
        $argTypeStr = $config['args'] ?? ($refInfo['args'] ?? '');
        $defaults = $config['defaults'] ?? [];
        $variadicType = $config['variadicType'] ?? ($refInfo['variadicType'] ?? '');
        $nullables = $refInfo['nullables'] ?? [];

        if (!$this->hasUnpackCallArg($expr->args)) {
            $argCount = count($expr->args);
            $minArgs = $config['minArgs'] ?? ($refInfo['minArgs'] ?? 0);
            $maxArgs = $config['maxArgs'] ?? ($refInfo['maxArgs'] ?? 0);
            if ($argCount < $minArgs) {
                $this->fatalError($expr, "{$name}() expects at least {$minArgs} argument(s), {$argCount} given");
            }
            // An explicit zero is a real zero-argument limit (for example
            // time()). Reflection lookup failure also uses zero as its
            // unknown sentinel, so only enforce that implicit value when it
            // is greater than zero.
            $variadic = !empty($config['variadic']) || ($refInfo['variadic'] ?? false);
            if (!$variadic
                && (array_key_exists('maxArgs', $config) || $maxArgs > 0)
                && $argCount > $maxArgs
            ) {
                $this->fatalError($expr, "{$name}() expects at most {$maxArgs} argument(s), {$argCount} given");
            }
        }

        if (!$this->hasOptimizerSafeTypedArguments(
            $expr,
            $argTypeStr,
            $variadicType,
            $nullables,
        )) {
            return false;
        }

        if (isset($config['constantResult'])) {
            return $config['constantResult'];
        }

        // Both branches are stable strings. Pass the selection directly, but
        // always ask Zend again since a previous miss can become a hit.
        if ($name === 'defined' && count($expr->args) === 1 && !$this->noLiteralStrings && !$this->isWasiTarget()
            && ($choice = $expr->args[0]->value) instanceof Node\Expr\Ternary
            && $choice->if instanceof Node\Scalar\String_ && $choice->else instanceof Node\Scalar\String_
            && !$choice->if->hasAttribute('noLiteralString') && !$choice->else->hasAttribute('noLiteralString')
            && $this->context->getMaterializedExpression($choice) === null) {
            return $target . '(' . $this->parseExprAsValue($choice) . ')';
        }

        if (!empty($config['variadic']) || ($refInfo['variadic'] ?? false)) {
            $call = $this->genVariadicCall($target, $expr, $variadicType);
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, $config['cppReturnType'] ?? null);
            return $call;
        }

        if (isset($config['constFold'])) {
            $folded = $this->tryConstFold($name, $config['constFold'], $config['constFoldExtra'] ?? null, $expr);
            if ($folded !== false) {
                if (isset($config['cppReturnType'])) {
                    $expr->setAttribute(self::ATTR_LOWERED_TYPE, $config['cppReturnType']);
                }
                return $folded;
            }
        }

        if (($name === 'method_exists' || $name === 'property_exists') && !$this->isWasiTarget() && !$this->isNanoMode()
            && $this->usesNativeScalarStorage(Type::BOOL) && $this->isContextBuiltinCall($expr, $name, 2, 2)
            && $this->isStableStringSelection($className = $expr->args[0]->value)
            && $this->isStableStringSelection($method = $expr->args[1]->value)
            && ($slot = $this->localLoopCallCache('TypePhpClassNameCache')) !== null) {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::BOOL);
            return 'typephp_class_' . $name . '(' . $this->builtinResolver($name) . ', '
                . $this->parseExprAsValue($className) . ', ' . $this->parseExprAsValue($method) . ', ' . $slot . ')';
        }

        if (($name === 'is_a' || $name === 'is_subclass_of') && count($expr->args) === 2
            && !$this->isWasiTarget() && !$this->isNanoMode() && $this->usesNativeScalarStorage(Type::BOOL)
            && ($object = $expr->args[0]->value) instanceof Node\Expr\Variable && is_string($object->name)
            && ($this->isPureCompositionValue($object, Type::OBJECT)
                || $this->isPlainMixedLocal($object, $this->parseIdentifier($object)))
            && $this->isStableStringSelection($className = $expr->args[1]->value)
            && $this->context->getMaterializedExpression($object) === null
            && $this->context->getMaterializedExpression($className) === null
            && ($slot = $this->localLoopCallCache('TypePhpClassNameCache')) !== null) {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::BOOL);
            return 'typephp_class_relation<' . ($name === 'is_subclass_of' ? 'true' : 'false') . '>('
                . $this->builtinResolver($name) . ', ' . $this->parseExpr($object) . ', '
                . $this->parseExprAsValue($className) . ', ' . $slot . ')';
        }

        // A single class name needs no ordered temporary. The helper owns
        // the name during autoload and checks the runtime representation.
        if (isset($config['existenceFlags']) && count($expr->args) === 1 && !$this->isWasiTarget()
            && !$this->isNanoMode() && $this->usesNativeScalarStorage(Type::BOOL)) {
            $slot = $this->localLoopCallCache('TypePhpClassNameCache');
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::BOOL);
            return 'typephp_class_exists(' . $this->builtinResolver($name) . ', '
                . $this->parseExprAsValue($expr->args[0]->value) . ', ' . $config['existenceFlags']
                . ($slot ? ', &' . $slot : '') . ')';
        }

        if ($target === 'php::fn::implode' && count($expr->args) === 1) {
            if ($this->detectTypeOfExpr($expr->args[0]->value) === Type::ARRAY) {
                $call = $target . '(php::empty_string, ' . $this->resolveArg($expr, 0, self::ARG_TYPE_ARRAY) . ')';
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, $config['cppReturnType'] ?? null);
                return $call;
            }
            return $this->genRuntimeFunctionCall($this->getFuncPtr($name), $expr->args, $name);
        }

        $args = $this->buildArgList($expr, $argTypeStr, $defaults, $nullables);
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, $config['cppReturnType'] ?? null);
        return $target . '(' . implode(', ', $args) . ')';
    }

    protected function hasOptimizerSafeTypedArguments(
        Node\Expr\FuncCall $expr,
        string $argTypeStr,
        string $variadicType,
        array $nullables,
    ): bool
    {
        // The optimized ABI conversions are safe for exact types and for
        // strict PHP's int-to-float widening. Every other conversion would
        // erase the runtime zval type before Zend can validate the parameter,
        // so keep those calls on php::call().
        $types = $argTypeStr === '' ? [] : explode('_', $argTypeStr);
        foreach ($expr->args as $index => $arg) {
            // Custom handlers call this helper too. They cannot lower an
            // unpacked list as a fixed C++ ABI argument sequence.
            if ($arg->unpack) {
                return false;
            }
            $type = $types[$index] ?? $variadicType;
            $base = ($type[0] ?? '') === self::ARG_OPTIONAL ? substr($type, 1) : $type;
            if (!in_array($base, [
                self::ARG_TYPE_STR,
                self::ARG_TYPE_INT,
                self::ARG_TYPE_FLOAT,
                self::ARG_TYPE_BOOL,
                self::ARG_TYPE_ARRAY,
            ], true)) {
                continue;
            }
            if ($this->isNull($arg->value)) {
                if ($nullables[$index] ?? false) {
                    continue;
                }
                return false;
            }
            $expected = match ($base) {
                self::ARG_TYPE_STR => Type::STR,
                self::ARG_TYPE_INT => Type::INT,
                self::ARG_TYPE_FLOAT => Type::FLOAT,
                self::ARG_TYPE_BOOL => Type::BOOL,
                self::ARG_TYPE_ARRAY => Type::ARRAY,
            };
            $actual = $this->detectTypeOfExpr($arg->value);
            if ($actual === $expected) {
                continue;
            }
            if ($expected === Type::FLOAT && $actual === Type::INT) {
                continue;
            }
            return false;
        }

        return true;
    }

    protected function hasOptimizerSafeReflectedArguments(
        string $name,
        Node\Expr\FuncCall $expr,
        array $config,
    ): bool
    {
        $refInfo = $this->getArgReflectionInfo($name);
        return $this->hasOptimizerSafeTypedArguments(
            $expr,
            $config['args'] ?? ($refInfo['args'] ?? ''),
            $config['variadicType'] ?? ($refInfo['variadicType'] ?? ''),
            $refInfo['nullables'] ?? [],
        );
    }

    // =========================================================================
    // Auto-detect argument types from PHP reflection
    // =========================================================================

    protected function getArgReflectionInfo(string $funcName): array
    {
        if (isset($this->_autoArgTypes[$funcName])) {
            return $this->_autoArgTypes[$funcName];
        }

        $ref = Reflection::getFunction($funcName);
        if (!$ref) {
            return $this->_autoArgTypes[$funcName] = ['args' => '', 'variadic' => false, 'variadicType' => '', 'minArgs' => 0, 'maxArgs' => 0, 'nullables' => []];
        }

        $types = [];
        $nullables = [];
        $variadic = false;
        $variadicType = '';
        foreach ($ref->getParameters() as $param) {
            if ($param->isVariadic()) {
                $variadic = true;
                $variadicType = $this->phpParamToArgChar($param);
                continue;
            }
            $char = $this->phpParamToArgChar($param);
            if ($param->isOptional()) {
                $char = self::ARG_OPTIONAL . $char;
            }
            $types[] = $char;
            $nullables[] = $param->allowsNull();
        }

        return $this->_autoArgTypes[$funcName] = [
            'args' => implode('_', $types),
            'variadic' => $variadic,
            'variadicType' => $variadicType,
            'minArgs' => $ref->getNumberOfRequiredParameters(),
            'maxArgs' => $ref->getNumberOfParameters(),
            'nullables' => $nullables,
        ];
    }

    protected function phpParamToArgChar(\ReflectionParameter $param): string
    {
        if ($param->isPassedByReference()) {
            return self::ARG_TYPE_REF;
        }
        $type = $param->getType();
        if ($type instanceof \ReflectionNamedType) {
            return match ($type->getName()) {
                'string' => self::ARG_TYPE_STR,
                'int' => self::ARG_TYPE_INT,
                'float' => self::ARG_TYPE_FLOAT,
                'bool' => self::ARG_TYPE_BOOL,
                'array' => self::ARG_TYPE_ARRAY,
                default => self::ARG_TYPE_VAR,
            };
        }
        return self::ARG_TYPE_VAR;
    }

    // =========================================================================
    // Arg helpers
    // =========================================================================

    protected function getArg(Node\Expr\FuncCall $expr, int $i): string
    {
        $arg = $expr->args[$i]->value;
        if ($this->isVarExpr($arg) and $arg->name === 'GLOBALS') {
            return 'php::globalsArray()';
        }
        return $this->parseOrderedOperand($arg, false);
    }

    protected function getRefArg(Node\Expr\FuncCall $expr, int $i): string
    {
        $arg = $expr->args[$i]->value;
        if ($this->isArrayDimFetch($arg) and $this->isVarExpr($arg->var)) {
            $array = $this->parseIdentifier($arg->var);
            if ($arg->dim !== null) {
                $tmpRef = $this->genTmpVarName();
                $this->addBeforeStmtLine('auto&& ' . $tmpRef . ' = ' . $array . '.item(' . $this->identifierToStr($arg->dim) . ', true);');
                return $tmpRef;
            }
        }
        if ($this->isPropertyFetch($arg) and $this->isVarExpr($arg->var)) {
            $obj = $this->parseIdentifier($arg->var);
            $tmpRef = $this->genTmpVarName();
            $slot = $this->emitDynamicPropertySlotRead($obj, $this->propertyNameToStr($arg->name), true);
            $this->addBeforeStmtLine('auto&& ' . $tmpRef . ' = ' . $slot . ';');
            return $tmpRef;
        }
        return $this->getArg($expr, $i);
    }

    protected function resolveArg(Node\Expr\FuncCall $expr, int $index, string $type): string
    {
        $base = ($type[0] ?? '') === self::ARG_OPTIONAL ? substr($type, 1) : $type;
        $arg = $expr->args[$index]->value;
        $raw = ($base === self::ARG_TYPE_REF) ? $this->getRefArg($expr, $index) : $this->getArg($expr, $index);

        if ($base === self::ARG_TYPE_ARRAY) {
            if ($this->argumentAlreadyHasExactType($arg, Type::ARRAY)) {
                return $raw;
            }
            return $this->convertStdContainerArrayExpr($expr, $index, $raw);
        }

        $exactType = $this->scalarConversionType($base);
        if ($exactType !== null && $this->argumentAlreadyHasExactType($arg, $exactType)) {
            return $raw;
        }

        return $this->applyArgConversion($raw, $type);
    }

    private function scalarConversionType(string $base): ?string
    {
        return match ($base) {
            self::ARG_TYPE_STR => Type::STR,
            self::ARG_TYPE_INT => Type::INT,
            self::ARG_TYPE_FLOAT => Type::FLOAT,
            self::ARG_TYPE_BOOL => Type::BOOL,
            default => null,
        };
    }

    protected function argumentAlreadyHasExactType(Node\Expr $arg, string $type): bool
    {
        if ($this->isVarExpr($arg)) {
            return !$this->isStdContainer($arg->name)
                && $this->hasVar($arg->name)
                && $this->getVarType($arg->name) === $type;
        }

        if (($arg instanceof Node\Expr\FuncCall || $arg instanceof Node\Expr\MethodCall
                || $arg instanceof Node\Expr\StaticCall)
            && in_array($type, [Type::STR, Type::ARRAY], true)
            && $this->getLoweredExpressionType($arg) === $type) {
            return true;
        }

        // Semantic type information is not enough here: a dynamically read
        // typed property, for example, is still represented by php::Variant.
        // Limit the shortcut to expressions whose generated C++ value has a
        // fixed representation without an implicit PHPX conversion.
        $fixedRepresentation = $arg instanceof Node\Scalar
            || $arg instanceof Node\Expr\Cast
            || $arg instanceof Node\Expr\Array_
            || $arg instanceof Node\Expr\BinaryOp\Concat
            || $arg instanceof Node\Expr\ConstFetch;

        return $fixedRepresentation && $this->detectTypeOfExpr($arg) === $type;
    }

    protected function applyArgConversion(string $cxxExpr, string $type): string
    {
        $base = ($type[0] ?? '') === self::ARG_OPTIONAL ? substr($type, 1) : $type;

        return match ($base) {
            self::ARG_TYPE_STR => $this->convertStringExpr($cxxExpr),
            self::ARG_TYPE_INT => $this->convertIntExpr($cxxExpr),
            self::ARG_TYPE_FLOAT => $this->convertFloatExpr($cxxExpr),
            self::ARG_TYPE_BOOL => $this->convertBoolExpr($cxxExpr),
            self::ARG_TYPE_ARRAY => $this->convertArrayExpr($cxxExpr),
            default => $cxxExpr,
        };
    }

    protected function convertStdContainerArrayExpr(Node\Expr\FuncCall $expr, int $index, string $raw): string
    {
        $arg = $expr->args[$index]->value;
        if ($this->isVarExpr($arg) && $this->isStdContainer($name = $this->parseVariable($arg))) {
            return $this->convertArrayExpr($this->stdContainerRef($name));
        }
        return $this->convertArrayExpr($raw);
    }

    protected function buildArgList(Node\Expr\FuncCall $expr, string $argTypeStr, array $defaults = [], array $nullables = []): array
    {
        if ($argTypeStr === '') {
            return [];
        }

        $types = explode('_', $argTypeStr);
        $argCount = count($expr->args);
        $args = [];

        foreach ($types as $i => $type) {
            $optional = ($type[0] ?? '') === self::ARG_OPTIONAL;
            $nullable = $nullables[$i] ?? false;

            // Missing optional arg — use configured default or skip (C++ default handles it)
            if ($optional && $argCount <= $i) {
                if (isset($defaults[$i])) {
                    $args[] = $defaults[$i];
                }
                continue;
            }

            // Nullable param — pass raw Variant; C++ function checks isNull() at runtime
            if ($nullable) {
                $args[] = $this->getArg($expr, $i);
                continue;
            }

            $args[] = $this->resolveArg($expr, $i, $type);
        }

        return $args;
    }

    // =========================================================================
    // Variadic, conversion, Big* dispatch
    // =========================================================================

    protected function genVariadicCall(string $target, Node\Expr\FuncCall $expr, string $variadicType = ''): string
    {
        $base = ($variadicType !== '' && ($variadicType[0] ?? '') === self::ARG_OPTIONAL) ? substr($variadicType, 1) : $variadicType;
        $args = [];
        foreach ($expr->args as $index => $arg) {
            $raw = $this->parseOrderedOperand($arg->value, false);
            $args[] = match ($base) {
                self::ARG_TYPE_STR => $this->convertStringExpr($raw),
                self::ARG_TYPE_INT => $this->convertIntExpr($raw),
                self::ARG_TYPE_FLOAT => $this->convertFloatExpr($raw),
                self::ARG_TYPE_BOOL => $this->convertBoolExpr($raw),
                self::ARG_TYPE_ARRAY => $this->convertStdContainerArrayExpr($expr, $index, $raw),
                default => $raw,
            };
        }
        return $target . '(' . implode(', ', $args) . ')';
    }

    protected function dispatchConversion(Node\Expr\FuncCall $expr, string $convType): string|false
    {
        // These four are lowered as single-argument Native casts, which cannot
        // carry intval()'s $base. Any other arity must reach the runtime
        // function instead of silently dropping the extra argument.
        //
        // An unpacked or named argument is a single Node\Arg whatever its
        // runtime arity turns out to be, so neither may be read as the value
        // being converted; both stay on the dynamic path like dispatchFuncCall()
        // already does for every other builtin.
        if (count($expr->args) !== 1
            || !($expr->args[0] instanceof Node\Arg)
            || $expr->args[0]->unpack
            || $expr->args[0]->name !== null
        ) {
            return false;
        }
        $arg = $expr->args[0]->value;
        $type = $this->detectTypeOfExpr($arg);
        $nativeClass = $this->detectClassOfExpr($arg);
        if ($this->isNativeObjectClass($nativeClass)) {
            $method = match ($convType) {
                self::ARG_TYPE_STR => 'toString',
                self::ARG_TYPE_INT => 'toInt',
                self::ARG_TYPE_FLOAT => 'toFloat',
                self::ARG_TYPE_BOOL => 'toBool',
                default => null,
            };
            if ($method !== null) {
                return $this->parseMethodCall(new Node\Expr\MethodCall(
                    $arg,
                    new Node\Identifier($method),
                ));
            }
        }
        $target = $this->scalarConversionType($convType);
        if ($target !== null && ($cast = $this->tryFieldCast($arg, $target, $expr)) !== null) {
            return $cast;
        }
        $parsed = $this->parseExpr($arg);

        if ($convType === self::ARG_TYPE_STR) {
            return match ($type) {
                Type::BIGINT => 'php::BigInt::toString(' . $parsed . ')',
                Type::BIGFLOAT => 'php::BigFloat::toString(' . $parsed . ')',
                Type::DECIMAL => 'php::Decimal::toString(' . $parsed . ')',
                default => $this->convertStringExpr($parsed),
            };
        }

        return match ($convType) {
            self::ARG_TYPE_INT => $this->convertIntExpr($parsed, $type),
            self::ARG_TYPE_FLOAT => $this->convertFloatExpr($parsed, $type),
            self::ARG_TYPE_BOOL => $this->convertBoolExpr($parsed, $type),
            default => $parsed,
        };
    }

    protected function dispatchBigType(
        Node\Expr\FuncCall $expr,
        array $dispatch,
        array $fallbackArgTypes = [],
    ): string|false
    {
        $type = $this->detectTypeOfExpr($expr->args[0]->value);
        $target = $dispatch[$type] ?? null;
        if ($target === null) {
            foreach ($fallbackArgTypes as $index => $acceptedTypes) {
                $arg = $expr->args[$index] ?? null;
                if (!$arg instanceof Node\Arg
                    || !in_array($this->detectTypeOfExpr($arg->value), $acceptedTypes, true)
                ) {
                    return false;
                }
            }
            $target = $dispatch['fallback'] ?? null;
        }
        if (!$target) {
            return false;
        }

        $args = [$this->parseOrderedOperand($expr->args[0]->value, false)];
        if (count($expr->args) >= 2) {
            $args[] = $this->parseOrderedOperand($expr->args[1]->value, false);
        }

        return $target . '(' . implode(', ', $args) . ')';
    }

    // =========================================================================
    // Constant folding
    // =========================================================================

    protected function tryConstFold(string $name, int $rule, mixed $extra, Node\Expr\FuncCall $expr): string|false
    {
        return match ($rule) {
            self::FOLD_STRING_LEN => $this->doFoldStringLen($expr),
            self::FOLD_STRING_CASE => $this->doFoldStringCase($name, $expr),
            self::FOLD_CMP2 => $this->doFoldCmp2($name, $expr),
            self::FOLD_CMP3 => $this->doFoldCmp3($name, $expr),
            self::FOLD_COUNT_LITERAL => $this->doFoldCountLiteral($expr),
            self::FOLD_KNOWN_CLASS => $this->doFoldKnownClass($expr),
            self::FOLD_KNOWN_CONSTANT => $this->doFoldKnownConstant($expr),
            self::FOLD_SSA_TYPE => $this->doFoldSsaType($expr, $extra),
            default => false,
        };
    }

    protected function doFoldStringLen(Node\Expr\FuncCall $expr): string|false
    {
        $arg = $expr->args[0]->value;
        $length = $arg instanceof Node\Scalar\String_ ? strlen($arg->value)
            : $this->context->localStrings?->length($arg);
        if ($length === null) {
            return false;
        }
        if (!$arg instanceof Node\Scalar\String_) {
            $this->parseExpr($arg);
        }
        return $length . $this->getPlatform()->getIntegerLiteralSuffix();
    }

    protected function doFoldStringCase(string $name, Node\Expr\FuncCall $expr): string|false
    {
        $arg = $expr->args[0]->value;
        if (!$this->isScalarString($arg)) {
            return false;
        }
        $val = $name === 'strtoupper' ? strtoupper($arg->value) : strtolower($arg->value);
        return $this->getLiteralString($val);
    }

    protected function doFoldCmp2(string $name, Node\Expr\FuncCall $expr): string|false
    {
        $a0 = $expr->args[0]->value;
        $a1 = $expr->args[1]->value;
        if (!$this->isScalarString($a0) || !$this->isScalarString($a1)) {
            return false;
        }
        $result = $name === 'strcasecmp'
            ? strcasecmp($a0->value, $a1->value)
            : strcmp($a0->value, $a1->value);
        return $result . $this->getPlatform()->getIntegerLiteralSuffix();
    }

    protected function doFoldCmp3(string $name, Node\Expr\FuncCall $expr): string|false
    {
        $a0 = $expr->args[0]->value;
        $a1 = $expr->args[1]->value;
        $a2 = $expr->args[2]->value;
        if (!$this->isScalarString($a0) || !$this->isScalarString($a1) || !$this->isScalarInt($a2)) {
            return false;
        }
        $result = $name === 'strncasecmp'
            ? strncasecmp($a0->value, $a1->value, (int) $a2->value)
            : strncmp($a0->value, $a1->value, (int) $a2->value);
        return $result . $this->getPlatform()->getIntegerLiteralSuffix();
    }

    protected function doFoldCountLiteral(Node\Expr\FuncCall $expr): string|false
    {
        if (count($expr->args) !== 1 || !($expr->args[0] instanceof Node\Arg)) {
            return false;
        }
        $arg = $expr->args[0]->value;
        if ($arg instanceof Node\Expr\Array_) {
            if (!$this->isCountFoldableArray($arg)) {
                return false;
            }
            return count($arg->items) . $this->getPlatform()->getIntegerLiteralSuffix();
        }
        return $this->genStdContainerCount($arg);
    }

    /**
     * The number of AST items only equals the runtime element count when no
     * item spreads another array, no key can collide with another key, and
     * dropping the element expressions cannot lose an observable effect.
     * Anything else keeps the runtime php::fn::count() call.
     */
    protected function isCountFoldableArray(Node\Expr\Array_ $array): bool
    {
        foreach ($array->items as $item) {
            // [...$other] contributes an element count only known at runtime,
            // a key may collapse onto an earlier one (['a' => 1, 'a' => 2]
            // counts as one element, not two), and a by-reference item binds
            // its source variable instead of reading it.
            if ($item->unpack || $item->key !== null || $item->byRef) {
                return false;
            }
            if (!$this->isCountFoldableItem($item->value)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Only expressions whose evaluation is provably free of observable effects
     * may be discarded. Variables, general constant and class constant
     * fetches, interpolated strings and every other expression stay on the
     * runtime path: they can be undefined, autoload, throw or call __get().
     */
    protected function isCountFoldableItem(Node\Expr $value): bool
    {
        // Node\Scalar\String_ is the literal string only; an interpolated
        // string is a distinct Node\Scalar\InterpolatedString node.
        if ($value instanceof Node\Scalar\Int_
            || $value instanceof Node\Scalar\Float_
            || $value instanceof Node\Scalar\String_
        ) {
            return true;
        }
        // The language constants only. Any other name may be undefined and
        // must still raise the same Error PHP raises.
        if ($value instanceof Node\Expr\ConstFetch) {
            return in_array(strtolower($value->name->toString()), ['true', 'false', 'null'], true);
        }
        if ($value instanceof Node\Expr\UnaryMinus || $value instanceof Node\Expr\UnaryPlus) {
            return $value->expr instanceof Node\Scalar\Int_ || $value->expr instanceof Node\Scalar\Float_;
        }
        if ($value instanceof Node\Expr\Array_) {
            return $this->isCountFoldableArray($value);
        }
        return false;
    }

    protected function doFoldKnownClass(Node\Expr\FuncCall $expr): string|false
    {
        // An explicit $autoload argument must still be evaluated, including
        // any side effects or exception it produces. Leave that form on the
        // normal call path instead of duplicating argument semantics here.
        if (count($expr->args) !== 1 || !($expr->args[0] instanceof Node\Arg)) {
            return false;
        }
        $cn = $expr->args[0]->value;
        if (!$this->isScalarString($cn) || !$this->hasClass($cn->value)) {
            return false;
        }
        // The class table also carries traits, but a trait is not a class to
        // class_exists(): PHP answers false for it and true for an enum.
        if ($this->getClassDef($cn->value)?->trait !== null) {
            return 'false';
        }
        return $this->isNativeObjectClass($cn->value) ? 'false' : 'true';
    }

    protected function doFoldKnownConstant(Node\Expr\FuncCall $expr): string|false
    {
        $cn = $expr->args[0]->value;
        return ($this->isScalarString($cn) && $this->hasConstant($cn->value)) ? 'true' : false;
    }

    protected function doFoldSsaType(Node\Expr\FuncCall $expr, mixed $expectType): string|false
    {
        if (count($expr->args) !== 1 || !($expr->args[0] instanceof Node\Arg)) {
            return false;
        }
        $value = $expr->args[0]->value;
        if ($this->detectTypeOfExpr($value) !== $expectType) {
            return false;
        }
        if ($value instanceof Node\Expr\Variable || $value instanceof Node\Scalar) {
            return 'true';
        }
        // The argument can carry side effects (a call, an increment). Keep
        // evaluating it, as genIsNull does for native scalar operands.
        return '((void) (' . $this->parseExprAsValue($value) . '), true)';
    }

    // =========================================================================
    // Custom handlers
    // =========================================================================

    protected function genIsNull(string $n, Node\Expr\FuncCall $e, array $c): string
    {
        $value = $e->args[0]->value;
        if ($this->isNativeObjectClass($this->detectClassOfExpr($value))) {
            return '(' . $this->parseExprAsValue($value) . ' == nullptr)';
        }

        $type = $this->detectTypeOfExpr($value);
        $valueCode = $this->parseExprAsValue($value);
        if ($this->isNativeType($type)) {
            // Fixed native scalars cannot contain null. Keep evaluating the
            // operand because a call or increment may still have side effects.
            return '((void) (' . $valueCode . '), false)';
        }

        return '(' . $valueCode . ').isNull()';
    }

    protected function genIsCallable(string $n, Node\Expr\FuncCall $e, array $c): string|false
    {
        if (count($e->args) >= 3) {
            return false;
        }
        if (!$this->isWasiTarget() && !$this->isNanoMode() && $this->usesNativeScalarStorage(Type::BOOL)
            && $this->isContextBuiltinCall($e, $n, 1, 1)
            && ($pair = $e->args[0]->value) instanceof Node\Expr\Array_ && count($pair->items) === 2
            && $this->context->getMaterializedExpression($pair) === null) {
            [$object, $method] = $pair->items;
            if ($object && !$object->key && !$object->unpack && !$object->byRef
                && $method && !$method->key && !$method->unpack && !$method->byRef
                && $object->value instanceof Node\Expr\Variable
                && $this->isPureCompositionValue($object->value, Type::OBJECT)
                && !$this->isNativeObjectClass($this->detectClassOfExpr($object->value))
                && $this->isStableStringSelection($method->value)) {
                $e->setAttribute(self::ATTR_LOWERED_TYPE, Type::BOOL);
                return 'typephp_callable_method(' . $this->parseExprAsValue($object->value)
                    . ', ' . $this->parseExprAsValue($method->value) . ')';
            }
        }
        return $this->dispatchFuncCall('is_callable', $e, ['target' => 'php::fn::is_callable']);
    }

    private function tryMixedUnaryCall(string $name, Node\Expr\FuncCall $expr, string $type): string|false
    {
        if ($this->isWasiTarget() || !$this->isContextBuiltinCall($expr, $name, 1, 1)
            || ($input = $this->mixedCallbackArgument($expr->args[0]->value)) === null) {
            return false;
        }
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, $type);
        $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
        return 'typephp_mixed_' . $name . '(' . $this->builtinResolver($name) . ', ' . $input . ')';
    }

    protected function genGetClassOptimized(string $n, Node\Expr\FuncCall $e, array $c): string|false
    {
        if ($e->args === []) {
            if ($this->classDef?->nativeObject) {
                $this->fatalError(
                    $e,
                    'Native classes do not support runtime class introspection; use `self::class` or a concrete class name',
                );
            }
            return false;
        }
        $obj = $e->args[0]->value;
        if ($this->isNativeObjectClass($this->detectClassOfExpr($obj))) {
            $this->fatalError(
                $e,
                'Native classes do not support runtime class introspection; use `NativeClass::class`',
            );
        }
        if ($this->isVarExpr($obj) && isset($this->context->exactObjects[$obj->name])) {
            return $this->getLiteralString($this->context->exactObjects[$obj->name]);
        }
        return $this->tryMixedUnaryCall($n, $e, Type::STR);
    }

    protected function genGetParentClass(string $n, Node\Expr\FuncCall $e, array $c): string
    {
        if (count($e->args) === 0) {
            if ($this->classDef?->nativeObject) {
                $this->fatalError(
                    $e,
                    'Native classes do not support runtime class introspection; use `parent::class` or a concrete class name',
                );
            }
            if ($this->classDef && $this->classDef->extends) {
                return $this->getLiteralString($this->classDef->extends);
            }
            return 'false';
        }
        $arg = $e->args[0]->value;
        if ($this->isNativeObjectClass($this->detectClassOfExpr($arg))) {
            $this->fatalError(
                $e,
                'Native classes do not support runtime class introspection; use a concrete class name',
            );
        }
        if ($this->isScalarString($arg)) {
            $cls = $this->getClassDef($arg->value);
            if ($cls && $cls->extends) return $this->getLiteralString($cls->extends);
            if ($cls && !$cls->extends) return 'false';
        }
        return 'php::fn::get_parent_class(' . $this->parseIdentifier($arg) . ')';
    }

    protected function genOrd(string $name, Node\Expr\FuncCall $expr, array $config): string|false
    {
        $access = $expr->args[0]->value ?? null;
        if ($access instanceof Node\Expr\ArrayDimFetch && $access->var instanceof Node\Expr\ArrayDimFetch
            && $this->canOptimizeRowBuiltins() && $this->rowCall($expr, $name, 1, 1)
            && ($byte = $this->rowByteProbe($access,
                'if (i >= 0) return static_cast<unsigned char>(Z_STRVAL_P(field)[i]);',
                'php::call(' . $this->getFuncPtr($name)
                . ', php::VarList{' . $this->rowByteRead($access->var) . '}).toInt()', Type::INT)) !== null) {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
            return $byte;
        }
        if (!$this->isWasiTarget() && $this->usesNativeScalarStorage(Type::INT)
            && $access instanceof Node\Expr\ArrayDimFetch && $access->dim !== null
            && $access->var instanceof Node\Expr\Variable && $this->isContextBuiltinCall($expr, $name, 1, 1)
            && $this->context->getMaterializedExpression($access) === null
            && $this->getTypedArrayAccessDefinition($access) === null
            && $this->detectDeclaredClassOfExpr($access->var) === ''
            && $this->isSimpleIntegerOperand($access->dim)
            && ($source = $this->mixedReadValue($access->var)) !== null
        ) {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
            return 'typephp_mixed_ord_at(' . $this->builtinResolver($name) . ', '
                . $source . ', ' . $this->parseExpr($access->dim) . ')';
        }
        if (count($expr->args) !== 1
            || !$access instanceof Node\Expr\ArrayDimFetch || $access->dim === null
            || !$this->isVarExpr($access->var)
            || $this->getDirectArrayOperandType($access->var, $this->parseIdentifier($access->var)) !== Type::STR
            || !$this->usesNativeScalarStorage(Type::INT)
            || ($this->detectTypeOfExpr($access->dim) !== Type::INT
                && !$this->isNativeStringByteOffset($access->dim, ''))) {
            return $this->dispatchFuncCall($name, $expr, $config);
        }

        // Reuse the ordinary dimension reader and its capture/cleanup point.
        // Only a proven native String receiver may select the byte API.
        $access = clone $access;
        $access->setAttribute('aotOrdStringOffset', true);
        $value = $this->parseOrderedOperand($access, false);
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
        return $this->getLoweredExpressionType($access) === Type::INT
            ? $value : 'php::fn::ord(php::toString(' . $value . '))';
    }

    protected function genChr(string $name, Node\Expr\FuncCall $expr, array $config): string|false
    {
        if (count($expr->args) !== 1 || $this->hasOptimizerSafeReflectedArguments($name, $expr, $config)) {
            return $this->dispatchFuncCall($name, $expr, $config);
        }
        if (!in_array($this->detectTypeOfExpr($expr->args[0]->value), [Type::VAR, Type::REF], true)) {
            return false;
        }
        $value = $this->parseCallArgValue($expr->args[0]);
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
        return 'php::fn::chrChecked(' . $value . ')';
    }

    protected function genArrayKeys(string $n, Node\Expr\FuncCall $e, array $c): string|false
    {
        if (!$this->hasOptimizerSafeReflectedArguments($n, $e, $c)) {
            return false;
        }
        $cnt = count($e->args);
        if (($cnt === 2 || $cnt === 3) && !$this->isWasiTarget() && !$this->isNanoMode()
            && $this->usesNativeScalarStorage(Type::INT) && $this->isContextBuiltinCall($e, $n, 2, 3)
            && ($cnt === 2 || $this->nativeBoolLiteral($e->args[2]->value) !== null)
            && ($input = $e->args[0]->value) instanceof Node\Expr\Variable
            && $this->isPureCompositionValue($input, Type::ARRAY) && $this->getTypedArrayDefinition($input) === null
            && $this->context->getMaterializedExpression($input) === null
            && $this->isPureNativeIntegerExpression($e->args[1]->value)) {
            $e->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
            $loose = $cnt === 2 || $this->nativeBoolLiteral($e->args[2]->value) === 'false';
            return 'php::detail::keysForIntegerValue(' . $this->getArg($e, 0) . ', ' . $this->getArg($e, 1)
                . ($loose ? ', false)' : ')');
        }
        if ($cnt >= 3) {
            if ($this->detectTypeOfExpr($e->args[2]->value) !== Type::BOOL) {
                return false;
            }
            $call = 'php::fn::array_keys_filter(' . $this->getArg($e, 0) . ', ' . $this->getArg($e, 1) . ', '
                . $this->resolveArg($e, 2, self::ARG_TYPE_BOOL) . ')';
        } elseif ($cnt >= 2) {
            $call = 'php::fn::array_keys_filter(' . $this->getArg($e, 0) . ', ' . $this->getArg($e, 1) . ', false)';
        } else {
            $call = 'php::fn::array_keys(' . $this->getArg($e, 0) . ')';
        }
        $e->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
        return $call;
    }

    protected function genInArray(string $name, Node\Expr\FuncCall $expr, array $config): string|false
    {
        $flag = $expr->args[2]->value ?? null;
        if (!$this->isContextBuiltinCall($expr, $name, 2, 3) || ($flag !== null && !$this->isScalarBool($flag))) {
            return $this->dispatchFuncCall($name, $expr, $config);
        }
        $strict = $flag !== null && strtolower($flag->name->toString()) === 'true';
        if (!$strict && ($this->isWasiTarget() || $this->bigintTypes || $this->decimalTypes)) {
            return $this->dispatchFuncCall($name, $expr, $config);
        }
        $haystack = $expr->args[1]->value;
        if ($strict && !$expr->getAttribute('rowBuiltinFallback')
            && $this->canOptimizeRowBuiltins() && $this->rowCall($expr, $name, 3, 3)
            && $this->isPureNativeIntegerExpression($expr->args[0]->value)
            && ($arrayField = $this->arrayWithEmptyDefault($haystack)) instanceof Node\Expr\PropertyFetch
            && ($site = $this->arrayPropertySite($arrayField)) !== null) {
            return 'typephp_property_contains_int(' . $site . ', ' . $this->parseExpr($expr->args[0]->value)
                . ', ' . $this->rowBuiltinFallback($expr, Type::BOOL, true) . ')';
        }
        $haystack = $this->membershipConstantLiteral($haystack) ?? $haystack;
        if (!$haystack instanceof Node\Expr\Array_ || !$haystack->items || count($haystack->items) > 8) {
            return $this->dispatchFuncCall($name, $expr, $config);
        }
        $looseType = null;
        foreach ($haystack->items as $item) {
            if ($item === null || $item->byRef || $item->unpack || $item->key !== null) {
                return $this->dispatchFuncCall($name, $expr, $config);
            }
            $literal = $item->value;
            // Each direct string comparison embeds one C++ token. PHP also
            // compares numeric strings by value unless strict mode is set.
            if ($literal instanceof Node\Scalar\String_ && StringLiteralGenerator::fitsLiteral($literal->value)
                && ($strict || !is_numeric($literal->value))) {
                $type = Type::STR;
            } elseif ($literal instanceof Node\Scalar\Int_ && !$this->bigintTypes) {
                $type = Type::INT;
            } else {
                return $this->dispatchFuncCall($name, $expr, $config);
            }
            if (!$strict) {
                $looseType ??= $type;
                if ($type !== $looseType) {
                    return $this->dispatchFuncCall($name, $expr, $config);
                }
            }
        }

        $needle = $expr->args[0]->value;
        if ($strict && $this->canOptimizeRowBuiltins() && !$expr->getAttribute('typephpAsync')
            && ($field = $this->propertyProbeArguments($needle) ?? $this->dimensionReadArguments($needle)) !== null) {
            // Strict comparisons to literals cannot call PHP. Consume the
            // dereferenced field once, including on the ArrayAccess path.
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::BOOL);
            $tests = [];
            foreach ($haystack->items as $item) {
                $literal = $item->value;
                $tests[] = $literal instanceof Node\Scalar\Int_
                    ? '(Z_TYPE_P(field) == IS_LONG && Z_LVAL_P(field) == ' . $this->parseIdentifier($literal) . ')'
                    : '(Z_TYPE_P(field) == IS_STRING && zend_string_equals_literal(Z_STR_P(field), '
                        . $this->genCharPtr($literal->value, true) . '))';
            }
            return 'typephp_detail::consumeValue([](const zval *field) { return '
                . implode(' || ', $tests) . '; }, ' . $field . ')';
        }
        if ($looseType !== null) {
            $field = $this->propertyProbeArguments($needle) ?? $this->dimensionReadArguments($needle);
            if ($field !== null) {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::BOOL);
                return $this->guardedLiteralMembership($field, $haystack, $looseType);
            }
        }

        // Preserve the emitted type and evaluate the needle once, without
        // coercing a mixed/reference result to its inferred PHP scalar type.
        [$value, $before, $after] = $this->parseExprWithCapturedStmts($needle);
        $this->appendCapturedStmtLinesToContext($before);
        $type = $this->getLoweredExpressionType($needle);
        if (!in_array($type, [Type::INT, Type::FLOAT, Type::BOOL, Type::STR], true)) {
            $type = Type::VAR;
        }
        // Literal comparisons cannot invoke PHP code or change a CV. Read
        // ordinary variables directly; computed/borrowed values still need
        // one owned snapshot at their original evaluation point.
        if ($this->isVarExpr($needle) && !$before && !$after) {
            $temporary = $value;
        } else {
            $temporary = $this->addTmpVar($type);
            $this->materializeStatementTemporary(
                $temporary, $type === Type::VAR ? 'php::copyValue(' . $value . ')' : $value, $after,
            );
        }
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::BOOL);
        if ($looseType !== null && $type !== $looseType) {
            return $type === Type::VAR
                ? $this->guardedLiteralMembership($temporary, $haystack, $looseType)
                : 'php::fn::in_array(' . $temporary . ', ' . $this->parseArray($haystack) . ')';
        }
        $comparisons = [];
        foreach ($haystack->items as $item) {
            $literalType = $item->value instanceof Node\Scalar\Int_ ? Type::INT : Type::STR;
            if ($type !== Type::VAR && $type !== $literalType) {
                continue;
            }
            $literal = $literalType === Type::STR
                ? $this->genCharPtr($item->value->value, true)
                : $this->parseIdentifier($item->value);
            $comparisons[] = match ($type) {
                Type::INT => '(' . $temporary . ' == ' . $literal . ')',
                Type::STR => $temporary . '.equals(ZEND_STRL(' . $literal . '))',
                default => $literalType === Type::INT
                    ? '(' . $temporary . '.isInt() && ' . $temporary . '.toInt() == ' . $literal . ')'
                    : '(' . $temporary . '.isString() && zend_string_equals_literal(Z_STR_P(' . $temporary . '.unwrap_ptr()), ' . $literal . '))',
            };
        }
        return $comparisons ? '(' . implode(' || ', $comparisons) . ')' : 'false';
    }

    private function guardedLiteralMembership(string $args, Node\Expr\Array_ $haystack, string $type): string
    {
        $tag = $type === Type::STR ? 'IS_STRING' : 'IS_LONG';
        $tests = [];
        foreach ($haystack->items as $item) {
            $tests[] = $type === Type::STR
                ? 'zend_string_equals_literal(value, ' . $this->genCharPtr($item->value->value, true) . ')'
                : 'value == ' . $this->parseIdentifier($item->value);
        }
        return 'typephp_literal_contains<' . $tag . '>([](auto value) { return ' . implode(' || ', $tests)
            . '; }, [] { return ' . $this->parseArray($haystack) . '; }, ' . $args . ')';
    }

    protected function genArrayBoundaryKey(string $name, Node\Expr\FuncCall $expr, array $config): string|false
    {
        if (!$this->isWasiTarget() && !$this->isNanoMode() && $this->isContextBuiltinCall($expr, $name, 1, 1)
            && ($input = $expr->args[0]->value) instanceof Node\Expr\Variable && is_string($input->name)
            && $this->isPlainMixedLocal($input, $this->escapeVarName($input->name))) {
            // A mixed row is often an array. Keep Zend's argument validation
            // on the other branch, including the original function name.
            $value = $this->parseIdentifier($input);
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::VAR);
            return '(EXPECTED(' . $value . '.isArray()) ? php::fn::' . $name . '(php::Array(' . $value
                . '.unwrap_ptr())) : php::call(' . $this->getFuncPtr($name) . ', php::VarList{' . $value . '}))';
        }
        return $this->dispatchFuncCall($name, $expr, $config);
    }

    protected function genArrayKeyExists(string $n, Node\Expr\FuncCall $e, array $c): string|false
    {
        if (count($e->args) !== 2) {
            return false;
        }
        [$index, $base] = [$e->args[0]->value, $e->args[1]->value];
        if (!$e->getAttribute('rowBuiltinFallback')
            && $this->canOptimizeRowBuiltins() && $this->rowCall($e, $n, 2, 2)
            && ($this->isStableLocalIndex($index) || $this->isRowFieldKey($index))
            && $this->context->getMaterializedExpression($index) === null
            && ($arrayField = $this->arrayWithEmptyDefault($base)) instanceof Node\Expr\PropertyFetch
            && ($site = $this->arrayPropertySite($arrayField)) !== null) {
            return 'typephp_property_key_exists(' . $site . ', ' . $this->parseIdentifier($index)
                . ', ' . $this->rowBuiltinFallback($e, Type::BOOL, true) . ')';
        }
        if (!$this->isWasiTarget() && $base instanceof Node\Expr\Variable && is_string($base->name)
            && !$this->isSuperGlobal($base->name) && $this->isContextBuiltinCall($e, $n, 2, 2)) {
            $array = $this->parseIdentifier($base);
            $mixed = $this->isPlainMixedLocal($base, $array);
            if ($mixed || $this->getDirectArrayOperandType($base, $array) === Type::ARRAY) {
                // Only the key may invoke a handler. The second argument is a
                // stable local whose value is inspected after that read.
                $key = $this->mixedReadValue($index);
                if ($key === null && $index instanceof Node\Expr\Ternary && $this->isStableStringSelection($index)) {
                    $key = $this->parseExprAsValue($index);
                } elseif ($key === null && $mixed && ($this->isPureCompositionValue($index, Type::STR)
                    || ($this->usesNativeScalarStorage(Type::INT) && $this->isPureCompositionValue($index, Type::INT)))) {
                    $key = $this->getArg($e, 0);
                }
                if ($key === null && !$e->getAttribute('rowBuiltinFallback') && $this->rowCall($e, $n, 2, 2)
                    && ($lookup = $this->rowLookupProbe($base, $index)) !== null) {
                    // A nested or defaulted key may need ordered temporaries on a miss.
                    return '[](const zval *slot, auto fallback) { return slot ? slot != php::undef() : fallback(); }('
                        . $lookup . ', ' . $this->rowBuiltinFallback($e, Type::BOOL, true) . ')';
                }
                if ($key !== null) {
                    $e->setAttribute(self::ATTR_LOWERED_TYPE, Type::BOOL);
                    $fallback = 'typephp_array_key_exists(' . $this->builtinResolver($n) . ', ' . $key . ', ' . $array . ')';
                    if (($lookup = $this->rowLookupProbe($base, $index)) !== null) {
                        return '[](const zval *slot, auto fallback) { if (UNEXPECTED(!slot)) return fallback(); '
                            . 'return slot != php::undef(); }(' . $lookup . ', [&]() { return ' . $fallback . '; })';
                    }
                    return $fallback;
                }
            }
        }
        if (!$this->hasOptimizerSafeReflectedArguments($n, $e, $c)) {
            return false;
        }
        // offsetExists only matches PHP key semantics for integer/string keys.
        // Other keys need Zend's conversions, diagnostics and TypeErrors.
        if (!in_array($this->detectTypeOfExpr($e->args[0]->value), [Type::INT, Type::STR], true)) {
            return false;
        }
        // The C++ receiver is PHP's second argument, but PHP still evaluates
        // the key first. Resolve both in source order before rearranging them.
        $key = $this->getArg($e, 0);
        $array = $this->getArg($e, 1);
        return $array . '.offsetExists(' . $key . ')';
    }

    protected function genIntegerMinMax(string $name, Node\Expr\FuncCall $expr, array $config): string|false
    {
        // PHP also accepts arrays, mixed types and variadic arguments. Only
        // two proven integers have the same comparison and result semantics
        // as a native scalar selection; leave every other form to Zend.
        if (count($expr->args) !== 2) {
            return false;
        }
        if ($name === 'min' && ($pair = $this->cappedAbsOperands($expr)) !== null) {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
            return 'php::fn::cappedAbs(' . $this->parseIdentifier($pair[0]) . ', ' . $this->parseIdentifier($pair[1]) . ')';
        }
        foreach ($expr->args as $arg) {
            if (!$this->isExactIntegerMinMaxOperand($arg->value)) {
                return false;
            }
        }

        // Reuse ordinary call operand lowering: materialize side effects once,
        // but preserve PHP's deferred reads of simple variable arguments.
        // Computations and casts must finish before repeated comparisons;
        // ordinary CV reads retain the existing deferred-read ordering.
        $left = !$this->isVarExpr($expr->args[0]->value)
            ? $this->parseOrderedOperand($expr->args[0]->value, true, true)
            : $this->getArg($expr, 0);
        $right = !$this->isVarExpr($expr->args[1]->value)
            ? $this->parseOrderedOperand($expr->args[1]->value, true, true)
            : $this->getArg($expr, 1);
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
        $operator = $name === 'min' ? '<' : '>';
        return '(' . $left . ' ' . $operator . ' ' . $right . ' ? ' . $left . ' : ' . $right . ')';
    }

    /** @return array{Node\Expr, Node\Scalar\Int_}|null */
    private function cappedAbsOperands(Node\Expr\FuncCall $call): ?array
    {
        if (!$this->usesNativeScalarStorage(Type::INT) || $this->isWasiTarget()
            || !$this->rowCall($call, 'min', 2, 2)) {
            return null;
        }
        [$abs, $limit] = [$call->args[0]->value, $call->args[1]->value];
        if ($abs instanceof Node\Scalar\Int_) {
            [$abs, $limit] = [$limit, $abs];
        }
        // abs(PHP_INT_MIN) is a double. A cap rounding to that same double
        // can tie and make the result type depend on operand order.
        if (!$limit instanceof Node\Scalar\Int_ || (float) $limit->value >= -(float) PHP_INT_MIN
            || !$this->isNativeIntegerValue($limit) || !$this->rowCall($abs, 'abs', 1, 1)
            || !$this->isNativeIntegerValue($value = $abs->args[0]->value)) {
            return null;
        }
        return [$value, $limit];
    }

    protected function isExactIntegerMinMaxOperand(Node\Expr $expr): bool
    {
        if (!$this->usesNativeScalarStorage(Type::INT)
            || (!($expr instanceof Node\Expr\FuncCall) && $this->detectTypeOfExpr($expr) !== Type::INT)
        ) {
            return false;
        }
        if ($expr instanceof Node\Expr\Variable && is_string($expr->name)) {
            // Require actual native storage, not a flow-sensitive approximation
            // of the value held by a mixed/overflow-capable variable.
            return $this->getVarType($this->parseIdentifier($expr)) === Type::INT;
        }
        if ($expr instanceof Node\Expr\PropertyFetch && $expr->name instanceof Node\Identifier) {
            $property = $this->findReadablePropertyDefinition($expr, true);
            return $property !== null && $property->type === Type::INT && !$property->nullable
                && !$this->containsNullsafeChain($expr);
        }
        if ($expr instanceof Node\Expr\BinaryOp\Plus
            || $expr instanceof Node\Expr\BinaryOp\Minus
            || $expr instanceof Node\Expr\BinaryOp\Mul
            || $expr instanceof Node\Expr\BinaryOp\BitwiseAnd
            || $expr instanceof Node\Expr\BinaryOp\BitwiseOr
            || $expr instanceof Node\Expr\BinaryOp\BitwiseXor
        ) {
            return $this->isExactIntegerMinMaxOperand($expr->left)
                && $this->isExactIntegerMinMaxOperand($expr->right);
        }
        if ($expr instanceof Node\Expr\FuncCall && $expr->name instanceof Node\Name) {
            $target = $this->resolveStaticFunctionCallTarget($expr->name);
            $name = $target['lower'];
            if ($name === 'min' && $this->cappedAbsOperands($expr) !== null) {
                return true;
            }
            if (($name === 'strlen' || $name === 'count') && $this->rowCall($expr, $name, 1, 1)
                && ($input = $expr->args[0]->value) instanceof Node\Expr\Variable
                && $this->context->getMaterializedExpression($input) === null) {
                return $this->isPureCompositionValue($input, $name === 'strlen' ? Type::STR : Type::ARRAY)
                    && ($name !== 'count' || $this->getTypedArrayDefinition($input) === null);
            }
            if (!$target['definitelyGlobal'] || !in_array($target['lower'], ['min', 'max'], true)
                || $this->findNativeFunction($target['nativeLookup']) !== false
                || count($expr->args) !== 2) {
                return false;
            }
            foreach ($expr->args as $arg) {
                if (!$arg instanceof Node\Arg || $arg->unpack || $arg->name !== null
                    || !$this->isExactIntegerMinMaxOperand($arg->value)) {
                    return false;
                }
            }
            return true;
        }
        // Inference alone cannot prove mixed arithmetic or dynamic calls.
        return $expr instanceof Node\Scalar\Int_
            || $expr instanceof Node\Expr\Cast\Int_;
    }

    protected function genRound(string $n, Node\Expr\FuncCall $e, array $c): string|false
    {
        // An unpacked or named argument is a single Node\Arg whatever its
        // runtime arity turns out to be, so the syntactic count below cannot
        // stand in for the real one and no position may be read directly.
        foreach ($e->args as $arg) {
            if (!$arg instanceof Node\Arg || $arg->unpack || $arg->name !== null) {
                return false;
            }
        }
        $type = $this->detectTypeOfExpr($e->args[0]->value);
        if ($type === Type::DECIMAL) {
            // Decimal is a PHPX Box resource at the Zend boundary, so the
            // generic round() function cannot implement its rounding mode.
            // Reject the unsupported extension form instead of silently
            // dropping the explicit argument or producing a resource TypeError.
            if (count($e->args) > 2) {
                $this->fatalError($e, 'round() with Decimal supports at most 2 arguments');
            }
            $a0 = $this->parseExpr($e->args[0]->value);
            if (count($e->args) >= 2) {
                return 'php::Decimal::round(' . $a0 . ', ' . $this->parseExpr($e->args[1]->value) . ')';
            }
            return 'php::Decimal::round(' . $a0 . ')';
        }
        // Reflection reports int|float as a union, which is represented by a
        // raw Variant in the generic ABI metadata. The direct round() wrapper
        // accepts that Variant and performs its own numeric conversion, so it
        // is only strict-compatible when the source type is already proven.
        if (!in_array($type, [Type::INT, Type::FLOAT], true)) {
            return false;
        }
        // PHP 8.4+ also declares $mode as int|RoundingMode. The direct PHPX
        // wrapper takes an integer; enum objects must remain on Zend dispatch.
        if (count($e->args) >= 3
            && $this->detectTypeOfExpr($e->args[2]->value) !== Type::INT
        ) {
            return false;
        }
        if (!$this->hasOptimizerSafeReflectedArguments($n, $e, $c)) {
            return false;
        }
        $args = count($e->args);
        if ($args >= 3) {
            // php::fn::round() models the mode as an Int and calls
            // _php_math_round() directly, bypassing Zend's validation of the
            // parameter. A RoundingMode enum lowered to an int selects a
            // different mode, and an out-of-range int aborts the process in
            // php_round_helper instead of raising ValueError. A static int
            // type does not prove the runtime value is one of the eight valid
            // modes, so every explicit mode goes to the dynamic Zend path.
            return false;
        }
        if ($args >= 2) {
            return 'php::fn::round(' . $this->getArg($e, 0) . ', ' . $this->convertIntExpr($this->getArg($e, 1)) . ')';
        }
        return 'php::fn::round(' . $this->getArg($e, 0) . ')';
    }

    private function enumCaseCount(Node\Expr $value): ?int
    {
        if (!$value instanceof Node\Expr\StaticCall || !$value->class instanceof Node\Name
            || !$value->name instanceof Node\Identifier || strcasecmp($value->name->name, 'cases') !== 0
            || $value->args || $value->getAttribute('typephpAsync')
            || $this->context->getMaterializedExpression($value) !== null) {
            return null;
        }
        $class = $this->getNamespacedClassName($this->parseIdentifier($value->class));
        return $this->hasClass($class) && $this->getClass($class)->enum && !$this->isNativeEnum($class)
            ? count($this->getClass($class)->enumCases) : null;
    }

    protected function genCount(string $n, Node\Expr\FuncCall $e, array $c): string|false
    {
        $receiver = $e->args[0] ?? null;
        if ($receiver instanceof Node\Arg && !$receiver->unpack && count($e->args) === 1
            && ($class = $this->nativeEnumCasesClass($receiver->value)) !== '') {
            $e->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
            return $this->genIntegerLiteral(count($this->getClass($class)->enumCases));
        }
        $nativeClass = $receiver instanceof Node\Arg
            ? $this->detectClassOfExpr($receiver->value)
            : '';
        if ($this->isNativeObjectClass($nativeClass)) {
            if (count($e->args) !== 1) {
                $this->fatalError($e, 'count() accepts exactly one argument for native objects');
            }
            if (!$this->isObjectClassStaticallyAssignableTo($nativeClass, 'Countable')) {
                $this->fatalError($e, 'count() requires a native class implementing Countable');
            }

            // Native objects have no zend_class_entry/count_elements handler.
            // Countable gives us an exact compile-time target, so lower this
            // directly and retain the same zero-cost call path as $obj->count().
            return $this->parseMethodCall(new Node\Expr\MethodCall(
                $receiver->value,
                new Node\Identifier('count'),
                [],
                $e->getAttributes(),
            ));
        }

        if (!$this->hasOptimizerSafeReflectedArguments($n, $e, $c)) {
            return false;
        }

        $folded = $this->doFoldCountLiteral($e);
        if ($folded !== false) return $folded;
        if ($this->usesNativeScalarStorage(Type::INT) && $this->isContextBuiltinCall($e, $n, 1, 1)) {
            $value = $receiver->value;
            if (!$e->getAttribute('rowBuiltinFallback') && $this->canOptimizeRowBuiltins()
                && $this->rowCall($value, 'array_intersect', 2, 2)) {
                $arrays = [];
                foreach ($value->args as $arg) {
                    if (!$this->rowCall($arg->value, 'array_keys', 1, 1)
                        || !($input = $arg->value->args[0]->value) instanceof Node\Expr\Variable
                        || !$this->isPureCompositionValue($input, Type::ARRAY)
                        || $this->context->getMaterializedExpression($input) !== null) {
                        break;
                    }
                    $arrays[] = $this->parseIdentifier($input);
                }
                if (count($arrays) === 2) {
                    return 'typephp_count_common_keys(' . implode(', ', $arrays) . ', '
                        . $this->rowBuiltinFallback($e, Type::INT, true) . ')';
                }
            }
            if (($size = $this->enumCaseCount($value)) !== null) {
                $e->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
                return $this->genIntegerLiteral($size);
            }
            // Keep the original condition and evaluate it exactly once.
            if ($value instanceof Node\Expr\Ternary && $value->if
                && $this->context->getMaterializedExpression($value) === null
                && ($yes = $this->enumCaseCount($value->if)) !== null
                && ($no = $this->enumCaseCount($value->else)) !== null) {
                $e->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
                return $this->parseExpr(new Node\Expr\Ternary($value->cond, new Node\Scalar\Int_($yes), new Node\Scalar\Int_($no)));
            }
            if (!$e->getAttribute('rowBuiltinFallback')
                && ($site = $this->arrayPropertySite($this->arrayWithEmptyDefault($value))) !== null) {
                $e->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
                return 'typephp_count_array_property(' . $site . ', ' . $this->rowBuiltinFallback($e, Type::INT, true) . ')';
            }
            $args = $this->fieldReadArguments($receiver->value, allowArray: true);
            if ($args !== null) {
                $e->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
                return 'typephp_count_field(php::fn::count, ' . $args . ')';
            }
        }
        if (count($e->args) === 1
            && $receiver instanceof Node\Arg
            && $this->isVarExpr($receiver->value)
            && $this->hasLocalVar($receiver->value->name)
            && $this->argumentAlreadyHasExactType($receiver->value, Type::ARRAY)
        ) {
            return 'static_cast<' . Type::INT . '>(' . $this->getArg($e, 0) . '.count())';
        }
        if (count($e->args) >= 2) {
            return 'php::fn::count(' . $this->getArg($e, 0) . ', ' . $this->convertIntExpr($this->getArg($e, 1)) . ')';
        }
        return 'php::fn::count(' . $this->getArg($e, 0) . ')';
    }

    protected function genDefine(string $n, Node\Expr\FuncCall $e, array $c): string|false
    {
        if (!$this->hasOptimizerSafeReflectedArguments($n, $e, $c)) {
            return false;
        }
        $arg = $e->args[0]->value;
        if ($this->isScalarString($arg) && str_contains($arg->value, '::')) {
            $this->fatalError($e, 'Invalid define name `' . $arg->value . '`');
        }
        $args = count($e->args) >= 3 ? 3 : 2;
        if ($args == 3) {
            return 'php::fn::define(' . $this->getArg($e, 0) . ', ' . $this->getArg($e, 1) . ', ' . $this->getArg($e, 2) . ')';
        }
        return 'php::fn::define(' . $this->getArg($e, 0) . ', ' . $this->getArg($e, 1) . ')';
    }

    protected function genFuncGetArgs(string $name, Node\Expr\FuncCall $expr, array $config): string
    {
        if ($this->context->inThreadEntry) {
            return 'typephp_thread::arguments(_typephp_argc)';
        }
        $this->warningUndefinedBehavior($expr);
        $funcDef = $this->functionDef;
        $list = [];
        foreach ($funcDef->argInfoList as $i => $argInfo) {
            $this->assertStdContainerDoesNotEscapeNativeObjects($expr, $argInfo->name);
            if ($argInfo->variadic) {
                $tmpVar = $this->addTmpVar(Type::ARRAY);
                $this->addBeforeStmtLine($tmpVar . ' = ' . $this->genArray($list) . ';');
                $this->addBeforeStmtLine($tmpVar . '.merge(' . $argInfo->name . ');');
                return $tmpVar;
            }
            $list[] = $argInfo->name;
        }
        return $this->genArray($list);
    }

    protected function genFuncGetArg(string $name, Node\Expr\FuncCall $expr, array $config): string
    {
        if ($this->context->inThreadEntry) {
            return 'typephp_thread::argument(_typephp_argc, ' . $this->getArg($expr, 0) . ')';
        }
        $this->warningUndefinedBehavior($expr);
        $position = $expr->args[0]->value;
        if ($this->isScalarInt($position)) {
            $funcDef = $this->functionDef;
            $posInt = intval($position->value);
            foreach ($funcDef->argInfoList as $i => $argInfo) {
                if ($argInfo->variadic) {
                    return $argInfo->name . '.offsetGet(' . ($posInt - $i) . ')';
                }
                if ($i == $posInt) {
                    $this->assertStdContainerDoesNotEscapeNativeObjects($expr, $argInfo->name);
                    return $argInfo->name;
                }
            }
            $this->fatalError($expr, 'wrong parameter position `' . $posInt . '`');
        } else {
            $this->fatalError($expr, 'func_get_arg() only support scalar int');
        }
    }

    protected function genFuncNumArgs(string $name, Node\Expr\FuncCall $expr, array $config): string
    {
        if ($this->context->inThreadEntry) {
            return 'static_cast<php::Int>(_typephp_argc)';
        }
        $this->warningUndefinedBehavior($expr);
        $funcDef = $this->functionDef;
        foreach ($funcDef->argInfoList as $i => $argInfo) {
            if ($argInfo->variadic) {
                // Array::count() is size_t, while func_num_args() is a PHP
                // integer. Keep the folded expression in the exact native
                // type so a surrounding toInt() cannot hit ambiguous C++
                // scalar overloads.
                return '(static_cast<' . Type::INT . '>(' . $argInfo->name . '.count()) + '
                    . $this->genIntegerLiteral($i) . ')';
            }
        }
        return $this->genIntegerLiteral(count($funcDef->argInfoList));
    }

    protected function genFunctionExists(string $name, Node\Expr\FuncCall $expr, array $config): string|false
    {
        if (!$this->hasOptimizerSafeReflectedArguments($name, $expr, $config)) {
            return false;
        }
        $funcName = $expr->args[0]->value;
        if ($this->isScalarString($funcName)) {
            // Runtime function names are absolute, case-insensitive strings.
            // PHP accepts one leading slash, but neither namespace/import
            // resolution nor trimming other slashes applies to these names.
            $nameLower = strtolower($funcName->value);
            if (str_starts_with($nameLower, '\\')) {
                $nameLower = substr($nameLower, 1);
            }
            $nativeFunction = $this->escapeNamespace($nameLower);
            $this->checkFunction($nativeFunction);
            if ($this->hasFunction($nativeFunction)) {
                $function = $this->getFunction($nativeFunction);
                // Escaped C++ names are not an exact PHP-name lookup: a
                // namespace separator and literal underscores can collide.
                if (!$function->method && strtolower($function->getNamespacedName()) === $nameLower) {
                    // Native-pointer ABIs have no Zend wrapper and must
                    // remain invisible to function_exists().
                    return $this->functionRequiresNativeAbi($function) ? 'false' : 'true';
                }
            }
            $funcName = $this->getLiteralString($funcName->value);
            return 'php::fn::function_exists(' . $funcName . ')';
        }
        return 'php::fn::function_exists(' . $this->parseIdentifier($funcName) . ')';
    }

    protected function genCompact(string $name, Node\Expr\FuncCall $expr, array $config): string
    {
        $list = [];

        foreach ($expr->args as $arg) {
            $names = CompactVariableNames::resolve($arg->value, $this->fatalError(...));
            foreach ($names as $variable) {
                $var = $variable->value;
                $cVar = $this->escapeVarName($var);
                if (!$this->hasVar($cVar) && $var !== 'this') {
                    $this->fatalError($variable, "Undefined variable `{$var}` in compact()");
                }
                if ($this->isSuperGlobal($var)) {
                    $this->fatalError($expr, 'Cannot use super global variable `' . $var . '` in compact function');
                }
                // A literal name is an implicit read, invisible to the normal
                // expression checks on PHP array elements.
                if ($this->isNativeObjectVar($cVar) || ($var === 'this' && $this->classDef?->nativeObject)) {
                    $this->fatalError($variable, 'Native objects cannot be stored in PHP arrays');
                }

                $key = $this->getLiteralString($var);
                if ($var === 'this' && empty($this->class)) {
                    $this->fatalError($expr, 'Cannot use compact("this") outside of class method');
                }
                $list[] = '{' . $key . '.str(), php::Var(' . $cVar . ')}';
            }
        }

        return 'php::Array{' . implode(', ', $list) . '}';
    }

    // =========================================================================
    // Utility
    // =========================================================================

}
