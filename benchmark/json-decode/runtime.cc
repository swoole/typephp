// CLI-only driver to compare PHPX and Zend inside the same PHP request.
#include "phpx.h"
#include "phpx_std.h"
#include "sapi/embed/php_embed.h"

static PHP_FUNCTION(tp_phpx) {
    zend_string *input;
    bool assoc;
    zend_long depth, flags;
    ZEND_PARSE_PARAMETERS_START(4, 4)
        Z_PARAM_STR(input)
        Z_PARAM_BOOL(assoc)
        Z_PARAM_LONG(depth)
        Z_PARAM_LONG(flags)
    ZEND_PARSE_PARAMETERS_END();
    try {
        auto result = php::fn::json_decode(php::String(input), assoc, depth, flags);
        ZVAL_COPY(return_value, result.const_ptr());
    } catch (zend_object *) {
        RETURN_THROWS();
    }
}

static PHP_FUNCTION(tp_fast_path) {
    zend_string *input;
    bool assoc;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_STR(input)
        Z_PARAM_BOOL(assoc)
    ZEND_PARSE_PARAMETERS_END();
    zval result;
    ZVAL_NULL(&result);
    const bool hit = php::fn::detail::tryDecodeJson(&result, ZSTR_VAL(input), ZSTR_LEN(input), 512, assoc);
    zval_ptr_dtor(&result);
    RETURN_BOOL(hit);
}

ZEND_BEGIN_ARG_INFO_EX(args, 0, 0, 4)
    ZEND_ARG_INFO(0, input)
    ZEND_ARG_INFO(0, assoc)
    ZEND_ARG_INFO(0, depth)
    ZEND_ARG_INFO(0, flags)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_INFO_EX(input_arg, 0, 0, 2)
    ZEND_ARG_INFO(0, input)
    ZEND_ARG_INFO(0, assoc)
ZEND_END_ARG_INFO()
static const zend_function_entry functions[] = {
    ZEND_FE(tp_phpx, args)
    ZEND_FE(tp_fast_path, input_arg)
    ZEND_FE_END
};

int main(int argc, char **argv) {
    if (php_embed_init(argc, argv) == FAILURE) return 1;
    php::request_init();
    int status = 1;
    zend_first_try {
        if (zend_register_functions(nullptr, functions, nullptr, MODULE_TEMPORARY) == SUCCESS) {
            zval inputs;
            array_init(&inputs);
            for (int i = 0; i < argc; ++i) add_next_index_string(&inputs, argv[i]);
            zend_hash_str_update(&EG(symbol_table), ZEND_STRL("argv"), &inputs);
            if (zend_eval_string_ex("require 'benchmark/json-decode/compare.php';", nullptr, "JSON benchmark", true) == SUCCESS) {
                status = EG(exit_status);
            }
            zend_unregister_functions(functions, -1, nullptr);
        }
    } zend_catch {
        status = 1;
    } zend_end_try();
    php::request_shutdown();
    php_embed_shutdown();
    return status;
}
