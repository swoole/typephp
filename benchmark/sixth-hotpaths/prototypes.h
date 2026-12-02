#pragma once
#include <phpx.h>
#include <climits>
extern "C" {
#include "ext/standard/php_math.h"
}

namespace typephp_sixth_audit {

// Benchmark-only overload: all dynamic/mixed inputs keep their existing PHPX
// conversion path. These checks match fn::intdiv for two native Int operands.
inline php::Int intdiv(php::Int value, php::Int divisor) {
    if (UNEXPECTED(divisor == 0)) {
        php::throwExceptionEx(zend_ce_division_by_zero_error, 0, "Division by zero");
        return 0;
    }
    if (UNEXPECTED(divisor == -1 && value == ZEND_LONG_MIN)) {
        php::throwExceptionEx(zend_ce_arithmetic_error, 0, "Division of PHP_INT_MIN by -1 is not an integer");
        return 0;
    }
    return value / divisor;
}

// Preserve the .cc library boundary and all rounding-mode/precision checks;
// only native numeric input skips Variant construction and numeric coercion.
__attribute__((noipa)) php::Float round(php::Float value, php::Int precision = 0, php::Int mode = PHP_ROUND_HALF_UP) {
    switch (mode) {
    case PHP_ROUND_HALF_UP:
    case PHP_ROUND_HALF_DOWN:
    case PHP_ROUND_HALF_EVEN:
    case PHP_ROUND_HALF_ODD:
    case PHP_ROUND_AWAY_FROM_ZERO:
    case PHP_ROUND_TOWARD_ZERO:
    case PHP_ROUND_CEILING:
    case PHP_ROUND_FLOOR:
        break;
    default:
        php::throwException(zend_ce_value_error, "round(): Argument #3 ($mode) must be a valid rounding mode (RoundingMode::*)");
        return 0.0;
    }
    const int places = precision > INT_MAX ? INT_MAX : (precision < INT_MIN ? INT_MIN : static_cast<int>(precision));
    return _php_math_round(value, places, static_cast<int>(mode));
}

inline bool is_finite(php::Float value) { return std::isfinite(value); }

}
