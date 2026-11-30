extern "C" {
#include <php.h>
#include <sapi/embed/php_embed.h>
#include <Zend/zend_exceptions.h>
#include <Zend/zend_vm.h>
#include <Zend/Optimizer/zend_optimizer.h>
}

#include <cstdio>
#include <cstring>

#ifdef _WIN32
#include <windows.h>
#include <string>
#include <vector>
#endif

static decltype(zend_execute_internal) previous_execute_internal = nullptr;

static void execute_internal_with_frames(zend_execute_data *execute_data, zval *return_value) {
    if (previous_execute_internal != nullptr) {
        previous_execute_internal(execute_data, return_value);
    } else {
        execute_internal(execute_data, return_value);
    }
}

static void make_calls_portable(zend_op_array *op_array) {
    for (uint32_t i = 0; i < op_array->last; ++i) {
        zend_op *opline = &op_array->opcodes[i];
        if (opline->opcode == ZEND_INIT_FCALL && opline->op2_type == IS_CONST) {
            // Newer Zend versions also specialize framed calls using a
            // process-local function-table offset stored in the name literal.
            Z_EXTRA_P(RT_CONSTANT(opline, opline->op2)) = 0;
            ZEND_VM_SET_OPCODE_HANDLER(opline);
        }
    }
    for (uint32_t i = 0; i < op_array->num_dynamic_func_defs; ++i) {
        make_calls_portable(op_array->dynamic_func_defs[i]);
    }
}

static void portable_call_pass(zend_script *script, void *) {
    make_calls_portable(&script->main_op_array);
    void *entry;
    ZEND_HASH_FOREACH_PTR(&script->function_table, entry) {
        make_calls_portable(static_cast<zend_op_array *>(entry));
    } ZEND_HASH_FOREACH_END();
    zval *class_value;
    ZEND_HASH_FOREACH_VAL(&script->class_table, class_value) {
        if (Z_TYPE_P(class_value) == IS_ALIAS_PTR) {
            continue;
        }
        zend_class_entry *ce = Z_CE_P(class_value);
        ZEND_HASH_FOREACH_PTR(&ce->function_table, entry) {
            auto *function = static_cast<zend_function *>(entry);
            if (function->type == ZEND_USER_FUNCTION && function->common.scope == ce &&
                !(function->common.fn_flags & (ZEND_ACC_ABSTRACT | ZEND_ACC_TRAIT_CLONE))) {
                make_calls_portable(&function->op_array);
            }
        } ZEND_HASH_FOREACH_END();
        ZEND_HASH_FOREACH_PTR(&ce->properties_info, entry) {
            auto *property = static_cast<zend_property_info *>(entry);
            if (property->ce == ce && property->hooks != nullptr) {
                for (uint32_t i = 0; i < ZEND_PROPERTY_HOOK_COUNT; ++i) {
                    zend_function *hook = property->hooks[i];
                    if (hook != nullptr && hook->common.scope == ce &&
                        !(hook->common.fn_flags & ZEND_ACC_TRAIT_CLONE)) {
                        make_calls_portable(&hook->op_array);
                    }
                }
            }
        } ZEND_HASH_FOREACH_END();
    } ZEND_HASH_FOREACH_END();
}

static int compile_opcodes(int argc, char **argv) {
    if (argc < 4 || std::strcmp(argv[1], "-c") != 0) {
        std::fprintf(stderr, "Usage: typephp-opcode-compiler -c build.ini driver.php [source.php ...]\n");
        return 2;
    }
    // This build-only CLI adapter must use a SAPI supported by PHP 8.4 OPcache.
    php_embed_module.name = const_cast<char *>("cli");
    php_embed_module.pretty_name = const_cast<char *>("TypePHP Opcode Compiler");
    php_embed_module.php_ini_path_override = argv[2];
    php_embed_module.php_ini_ignore_cwd = 1;
    if (php_embed_init(argc - 3, argv + 3) != SUCCESS) {
        return 255;
    }

    // Run after all normal optimizer passes and before OPcache serializes the
    // script. Keep builtin metadata available throughout optimizer analysis.
    int pass = zend_optimizer_register_pass(portable_call_pass);
    if (pass < 0) {
        std::fprintf(stderr, "Cannot register the portable embedded-call optimizer pass\n");
        php_embed_shutdown();
        return 255;
    }

    // Zend skips frameless lowering whenever an internal execution hook is
    // installed. Forward every call normally: the complete function table
    // and the optimizer's indirect-variable/vararg analysis remain intact.
    previous_execute_internal = zend_execute_internal;
    zend_execute_internal = execute_internal_with_frames;
    int status = 0;
    zend_first_try {
        zend_file_handle script;
        zend_stream_init_filename(&script, argv[3]);
        if (!php_execute_script(&script)) {
            status = 1;
        }
        zend_destroy_file_handle(&script);
        if (EG(exit_status) != 0) {
            status = EG(exit_status);
        }
    }
    zend_catch {
        status = 255;
    }
    zend_end_try();
    zend_execute_internal = previous_execute_internal;
    zend_optimizer_unregister_pass(pass);
    php_embed_shutdown();
    return status;
}

#ifdef _WIN32
// Keep SDK, build and source paths in UTF-8, as expected by PHP's Windows API.
int wmain(int argc, wchar_t **argv) {
    std::vector<std::string> arguments;
    arguments.reserve(argc);
    for (int i = 0; i < argc; ++i) {
        int size = WideCharToMultiByte(CP_UTF8, WC_ERR_INVALID_CHARS, argv[i], -1, nullptr, 0, nullptr, nullptr);
        if (size == 0) {
            return 2;
        }
        std::string value(size, '\0');
        if (WideCharToMultiByte(CP_UTF8, WC_ERR_INVALID_CHARS, argv[i], -1, value.data(), size, nullptr, nullptr) ==
            0) {
            return 2;
        }
        value.pop_back();
        arguments.push_back(std::move(value));
    }
    std::vector<char *> pointers;
    for (auto &argument : arguments) {
        pointers.push_back(argument.data());
    }
    pointers.push_back(nullptr);
    return compile_opcodes(argc, pointers.data());
}
#else
int main(int argc, char **argv) {
    return compile_opcodes(argc, argv);
}
#endif
