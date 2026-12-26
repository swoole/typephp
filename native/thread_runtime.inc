// Included only by programs using std::thread or the Std\Thread aliases.
#ifndef ZTS
#error "std::thread requires a ZTS PHP SDK and PHPX runtime"
#endif
#include <unordered_set>
#include <string>
#include <vector>
extern "C" {
#include <ext/standard/php_versioning.h>
}

namespace typephp_thread {
inline php::Var exitRequest(const php::Var &status = php::Var(0LL)) {
    if (tsrm_is_main_thread()) {
        return php::aotExit(status);
    }
    // PHP 8.4+ exposes exit as an internal function. Its unwind is consumed
    // by the Swoole worker's request boundary, including shutdown callbacks.
    return php::call(php::Str("exit"), php::VarList{status});
}

struct Alias {
    const char *name;
    const char *original;
};
inline constexpr Alias aliases[] = {
/* TYPEPHP_THREAD_ALIASES */
};

inline zend_class_entry *lookup(const char *name) {
    std::string key(name);
    zend_str_tolower(key.data(), key.size());
    return static_cast<zend_class_entry *>(zend_hash_str_find_ptr(CG(class_table), key.data(), key.size()));
}

inline bool startup() {
    auto *module = static_cast<zend_module_entry *>(zend_hash_str_find_ptr(&module_registry, ZEND_STRL("swoole")));
    if (!module || !module->version || strncmp(module->version, "6.3.", 4) != 0 ||
        php_version_compare(module->version, "6.3.2") < 0) {
        zend_error(E_WARNING, "std::thread requires Swoole 6.3.x >= 6.3.2, found %s",
                   module && module->version ? module->version : "none");
        return false;
    }
    for (auto alias : aliases) {
        auto *ce = lookup(alias.original);
        auto *prior = lookup(alias.name);
        if (!ce || ce->type != ZEND_INTERNAL_CLASS || ce->info.internal.module != module) {
            zend_error(E_WARNING, "std::thread requires %s (--enable-swoole-thread)", alias.original);
            return false;
        }
        if (prior && prior != ce) {
            zend_error(E_WARNING, "Conflicting thread alias %s", alias.name);
            return false;
        }
    }
    auto *thread = lookup("Swoole\\Thread");
    for (auto method : {"join", "getexitstatus", "getresult", "getarguments"}) {
        if (!zend_hash_str_exists(&thread->function_table, method, strlen(method))) {
            zend_error(E_WARNING, "Missing Swoole\\Thread::%s", method);
            return false;
        }
    }
    for (auto alias : aliases) {
        if (!lookup(alias.name) &&
            zend_register_class_alias_ex(alias.name, strlen(alias.name), lookup(alias.original), true) != SUCCESS) {
            return false;
        }
    }
    return true;
}

inline void reject(const std::string &path, const char *reason) {
    zend_type_error("std::thread %s: %s", path.c_str(), reason);
    php::throwErrorIfOccurred();
}

// Inspect ordinary arrays without invoking object serialization hooks. Swoole
// owns the single serialization pass, including all user-defined object state.
inline void validate(const zval *root, const char *label, bool allowShared) {
    if (Z_TYPE_P(root) >= IS_NULL && Z_TYPE_P(root) <= IS_STRING) {
        return;
    }
    struct Item {
        const zval *value;
        std::string path;
    };
    std::vector<Item> pending;
    std::unordered_set<const zend_array *> seen;
    pending.push_back({root, label});
    while (!pending.empty()) {
        auto item = std::move(pending.back());
        pending.pop_back();
        const zval *value = item.value;
        ZVAL_DEINDIRECT(value);
        ZVAL_DEREF(value);
        if (Z_TYPE_P(value) == IS_ARRAY) {
            auto *ht = Z_ARRVAL_P(value);
            if (!seen.insert(ht).second) {
                continue;
            }
            zend_ulong index;
            zend_string *key;
            zval *child;
            ZEND_HASH_FOREACH_KEY_VAL(ht, index, key, child) {
                if (Z_TYPE_P(child) >= IS_NULL && Z_TYPE_P(child) <= IS_STRING) {
                    continue;
                }
                auto part = key ? std::string(ZSTR_VAL(key), ZSTR_LEN(key)) : std::to_string(index);
                pending.push_back({child, item.path + "[" + part + "]"});
            } ZEND_HASH_FOREACH_END();
        } else if (Z_TYPE_P(value) == IS_OBJECT) {
            auto *ce = Z_OBJCE_P(value);
            if (allowShared && item.value == root) {
                bool shared = false;
                for (size_t i = 1; i < sizeof(aliases) / sizeof(aliases[0]); ++i) {
                    if (zend_string_equals_cstr(ce->name, aliases[i].original, strlen(aliases[i].original))) {
                        shared = true;
                        break;
                    }
                }
                if (shared) {
                    continue;
                }
            }
            if ((ce->ce_flags & ZEND_ACC_NOT_SERIALIZABLE) ||
                zend_string_equals_literal_ci(ce->name, "__PHP_Incomplete_Class") ||
                zend_string_equals_literal_ci(ce->name, "Socket") ||
                zend_string_equals_literal_ci(ce->name, "Swoole\\Coroutine\\Socket")) {
                reject(item.path, ZSTR_VAL(ce->name));
            }
        } else if (Z_TYPE_P(value) == IS_RESOURCE || Z_TYPE_P(value) == IS_UNDEF) {
            reject(item.path, "expected a serializable value");
        }
    }
}

struct Launch {
    php::Args args;
    php::Args captures;
    const char *entry;
    zif_handler handler;

    Launch(const char *name, zif_handler fn) : entry(name), handler(fn) {
        args.append(php::Str(name));
    }
    void capture(const php::Var &value, const char *label) {
        validate(value.const_ptr(), label, true);
        captures.append(value);
    }
    void append(const php::Var &value) {
        validate(value.const_ptr(), ("argument #" + std::to_string(args.count())).c_str(), true);
        args.append(value);
    }
    void unpack(const php::Var &value) {
        if (!value.isArray()) {
            reject("unpack", "expected a PHP array");
        }
        zend_string *key;
        zval *element;
        ZEND_HASH_FOREACH_STR_KEY_VAL(Z_ARRVAL_P(value.const_ptr()), key, element) {
            if (key) {
                reject("unpack", "named arguments are not supported");
            }
            append(php::copyValue(*element));
        } ZEND_HASH_FOREACH_END();
    }
    php::Object start() {
        // Swoole interprets unknown names as script paths. Never allow that fallback.
        auto *fn = static_cast<zend_function *>(zend_hash_str_find_ptr(EG(function_table), entry, strlen(entry)));
        if (!fn || fn->type != ZEND_INTERNAL_FUNCTION || fn->internal_function.handler != handler) {
            php::throwError("Missing compiled thread entry %s", entry);
        }
        for (uint32_t i = 0; i < captures.count(); ++i) {
            args.append(captures.ptr() + i);
        }
        return php::newObject(php::Str("Swoole\\Thread"), args);
    }
};

// Do not alter the Zend frame: even a bailout must release all physical slots.
inline uint32_t inputs(uint32_t captures, uint32_t required) {
    php::throwErrorIfOccurred();
    const auto total = php::getCallArgNum();
    if (tsrm_is_main_thread() || total < captures) {
        php::throwError("Invalid compiled thread entry invocation");
    }
    const auto count = total - captures;
    if (count < required) {
        zend_argument_count_error("Thread entry expects at least %u arguments, %u given", required, count);
        php::throwErrorIfOccurred();
    }
    for (uint32_t i = 0; i < total; ++i) {
        validate(ZEND_CALL_ARG(EG(current_execute_data), i + 1), "worker input", true);
    }
    return count;
}

inline php::Array arguments(uint32_t count) {
    php::Array result;
    for (uint32_t i = 0; i < count; ++i) {
        result.appendValue(php::getCallArg(i));
    }
    return result;
}

inline php::Var argument(uint32_t count, php::Int index) {
    if (index < 0 || static_cast<uint64_t>(index) >= count) {
        zend_value_error("Thread argument index out of range");
        php::throwErrorIfOccurred();
    }
    return php::getCallArg(static_cast<uint32_t>(index));
}
} // namespace typephp_thread
