extern "C" {
#include <php.h>
#include <sapi/embed/php_embed.h>
#include <Zend/zend_exceptions.h>
#include <Zend/zend_vm.h>
#include <Zend/Optimizer/zend_optimizer.h>
}

#include <algorithm>
#include <cerrno>
#include <climits>
#include <csignal>
#include <cstdio>
#include <cstdlib>
#include <cstring>
#include <filesystem>
#include <fstream>
#include <stdexcept>
#include <string>
#include <vector>

#ifdef _WIN32
#include <windows.h>
#include <io.h>
#else
#include <spawn.h>
#include <sys/wait.h>
#include <unistd.h>
extern char **environ;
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

namespace fs = std::filesystem;

struct OpcodePoolOptions {
    int jobs = 1;
    int worker = -1;
    std::string manifest;
    std::string results;
};

static int parse_count(const char *text, bool zero = false) {
    char *end;
    errno = 0;
    long count = std::strtol(text, &end, 10);
    if (errno != 0 || *text == '\0' || *end != '\0' || count < (zero ? 0 : 1) || count > INT_MAX) {
        throw std::runtime_error("Invalid OPcache worker count or index");
    }
    return static_cast<int>(count);
}

static std::vector<std::string> read_manifest(const std::string &path) {
    std::ifstream input(fs::u8path(path), std::ios::binary);
    char magic[8];
    if (!input.read(magic, 8) || std::memcmp(magic, "TPOPC001", 8) != 0) {
        throw std::runtime_error("Invalid OPcache task manifest");
    }
    auto read_size = [&]() -> uint32_t {
        unsigned char bytes[4];
        if (!input.read(reinterpret_cast<char *>(bytes), 4)) {
            throw std::runtime_error("Truncated OPcache task manifest");
        }
        return uint32_t(bytes[0]) | (uint32_t(bytes[1]) << 8) | (uint32_t(bytes[2]) << 16)
            | (uint32_t(bytes[3]) << 24);
    };
    uint32_t count = read_size();
    std::vector<std::string> files;
    // Bound allocations by the manifest itself, not an unchecked file count.
    for (uint32_t index = 0; index < count; ++index) {
        uint32_t size = read_size();
        if (size == 0 || size > 1048576) throw std::runtime_error("Invalid OPcache source path size");
        std::string file(size, '\0');
        if (!input.read(file.data(), size) || file.find('\0') != std::string::npos) {
            throw std::runtime_error("Invalid OPcache source path");
        }
        files.push_back(std::move(file));
    }
    if (input.peek() != std::char_traits<char>::eof()) {
        throw std::runtime_error("Trailing data in OPcache task manifest");
    }
    return files;
}

static void redirect_worker_stream(const fs::path &path, FILE *stream) {
#ifdef _WIN32
    FILE *output = _wfopen(path.c_str(), L"wb");
#else
    FILE *output = std::fopen(path.c_str(), "wb");
#endif
    if (output == nullptr) throw std::runtime_error("Cannot open OPcache task output");
#ifdef _WIN32
    bool failed = _dup2(_fileno(output), _fileno(stream)) != 0;
#else
    bool failed = dup2(fileno(output), fileno(stream)) < 0;
#endif
    std::fclose(output);
    if (failed) throw std::runtime_error("Cannot redirect OPcache task output");
    std::setvbuf(stream, nullptr, _IONBF, 0);
}

static void redirect_worker_output(fs::path path) {
    path.replace_extension(".out");
    redirect_worker_stream(path, stdout);
    path.replace_extension(".err");
    redirect_worker_stream(path, stderr);
}

static void publish_task_status(const fs::path &directory, size_t index, int status) {
    fs::path target = directory / (std::to_string(index) + ".status");
    fs::path temporary = directory / (std::to_string(index) + ".pending");
    {
        std::ofstream output(temporary, std::ios::binary);
        output << status << '\n';
        output.close();
        if (!output) throw std::runtime_error("Cannot write OPcache task status");
    }
    fs::rename(temporary, target);
}

static int execute_opcode_driver(const char *driver) {
    int status = 0;
    EG(exit_status) = 0;
    zend_first_try {
        zend_file_handle script;
        zend_stream_init_filename(&script, driver);
        if (!php_execute_script(&script)) status = 1;
        zend_destroy_file_handle(&script);
        if (EG(exit_status) != 0) status = EG(exit_status);
    }
    zend_catch {
        status = 255;
    }
    zend_end_try();
    return status;
}

static int opcode_worker(char **argv, const OpcodePoolOptions &options, std::vector<std::string> &files) {
    fs::path directory = fs::u8path(options.results);
    fs::path cache = directory / ("cache-" + std::to_string(options.worker));
    fs::create_directories(cache);
#ifdef _WIN32
    if (_wputenv_s(L"TYPEPHP_OPCACHE_FILE_CACHE", cache.c_str()) != 0) {
#else
    if (setenv("TYPEPHP_OPCACHE_FILE_CACHE", cache.c_str(), 1) != 0) {
#endif
        throw std::runtime_error("Cannot configure OPcache worker cache");
    }
    size_t index = static_cast<size_t>(options.worker);
    redirect_worker_output(directory / (std::to_string(index) + ".log"));
    php_embed_module.name = const_cast<char *>("cli");
    php_embed_module.pretty_name = const_cast<char *>("TypePHP Opcode Worker");
    php_embed_module.php_ini_path_override = argv[2];
    php_embed_module.php_ini_ignore_cwd = 1;
    char *request_argv[] = {argv[3], files[index].data(), nullptr};
    if (php_embed_init(2, request_argv) != SUCCESS) return 255;
    int pass = zend_optimizer_register_pass(portable_call_pass);
    if (pass < 0) {
        std::fprintf(stderr, "Cannot register the portable embedded-call optimizer pass\n");
        php_embed_shutdown();
        return 255;
    }
    previous_execute_internal = zend_execute_internal;
    zend_execute_internal = execute_internal_with_frames;
    while (true) {
        int status = execute_opcode_driver(argv[3]);
        bool last = files.size() - index <= static_cast<size_t>(options.jobs);
        if (last) {
            zend_execute_internal = previous_execute_internal;
            zend_optimizer_unregister_pass(pass);
            php_embed_shutdown();
        } else {
            // Tear down all request-local declarations and compiler state.
            // Module/extension startup and the portability hook stay alive.
            php_request_shutdown(nullptr);
        }
        std::fflush(stdout);
        std::fflush(stderr);
        publish_task_status(directory, index, status);
        if (last) return 0;
        index += static_cast<size_t>(options.jobs);
        redirect_worker_output(directory / (std::to_string(index) + ".log"));
        request_argv[1] = files[index].data();
        SG(request_info).argc = 2;
        SG(request_info).argv = request_argv;
        if (php_request_startup() == FAILURE) return 255;
        SG(headers_sent) = 1;
        SG(request_info).no_headers = 1;
    }
}

static volatile std::sig_atomic_t opcode_cancelled = 0;
static void cancel_opcode_pool(int) { opcode_cancelled = 1; }

static std::vector<std::string> worker_arguments(char **argv, const OpcodePoolOptions &options, int worker) {
    return {argv[0], "-c", argv[2], argv[3], "--worker", std::to_string(worker), "--job",
        std::to_string(options.jobs), "--manifest", options.manifest, "--results", options.results};
}

#ifdef _WIN32
static std::wstring wide_argument(const std::string &argument) {
    int count = MultiByteToWideChar(CP_UTF8, MB_ERR_INVALID_CHARS, argument.data(),
        static_cast<int>(argument.size()), nullptr, 0);
    if (count == 0 && !argument.empty()) throw std::runtime_error("Invalid UTF-8 worker argument");
    std::wstring value(count, L'\0');
    MultiByteToWideChar(CP_UTF8, MB_ERR_INVALID_CHARS, argument.data(),
        static_cast<int>(argument.size()), value.data(), count);
    return value;
}

static std::wstring quote_argument(const std::string &argument) {
    std::wstring result = L"\"";
    size_t slashes = 0;
    for (wchar_t character : wide_argument(argument)) {
        if (character == L'\\') { ++slashes; continue; }
        result.append(slashes * (character == L'"' ? 2 : 1), L'\\');
        slashes = 0;
        if (character == L'"') result += L'\\';
        result += character;
    }
    result.append(slashes * 2, L'\\');
    return result + L'"';
}

static BOOL WINAPI cancel_opcode_console(DWORD) { opcode_cancelled = 1; return TRUE; }

static int opcode_pool(char **argv, const OpcodePoolOptions &options) {
    // Kernel closes this non-inherited handle even if the coordinator is
    // forcibly terminated by proc_terminate(), killing all owned children.
    HANDLE job = CreateJobObjectW(nullptr, nullptr);
    if (job == nullptr) throw std::runtime_error("Cannot create OPcache worker Job Object");
    JOBOBJECT_EXTENDED_LIMIT_INFORMATION limits{};
    limits.BasicLimitInformation.LimitFlags = JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE;
    if (!SetInformationJobObject(job, JobObjectExtendedLimitInformation, &limits, sizeof(limits))) {
        CloseHandle(job);
        throw std::runtime_error("Cannot configure OPcache worker Job Object");
    }
    SetConsoleCtrlHandler(cancel_opcode_console, TRUE);
    std::vector<HANDLE> running;
    bool failed = false;
    for (int index = 0; index < options.jobs && !failed && !opcode_cancelled; ++index) {
        std::wstring command;
        for (const auto &argument : worker_arguments(argv, options, index)) {
            if (!command.empty()) command += L' ';
            command += quote_argument(argument);
        }
        STARTUPINFOW startup{};
        startup.cb = sizeof(startup);
        startup.dwFlags = STARTF_USESTDHANDLES;
        startup.hStdInput = GetStdHandle(STD_INPUT_HANDLE);
        startup.hStdOutput = GetStdHandle(STD_OUTPUT_HANDLE);
        startup.hStdError = GetStdHandle(STD_ERROR_HANDLE);
        PROCESS_INFORMATION process{};
        if (!CreateProcessW(nullptr, command.data(), nullptr, nullptr, TRUE, CREATE_SUSPENDED,
            nullptr, nullptr, &startup, &process)) {
            failed = true;
            break;
        }
        if (!AssignProcessToJobObject(job, process.hProcess)) {
            TerminateProcess(process.hProcess, 255);
            WaitForSingleObject(process.hProcess, INFINITE);
            CloseHandle(process.hProcess);
            CloseHandle(process.hThread);
            failed = true;
            break;
        }
        if (ResumeThread(process.hThread) == static_cast<DWORD>(-1)) failed = true;
        CloseHandle(process.hThread);
        running.push_back(process.hProcess);
    }
    while (!running.empty()) {
        if (failed || opcode_cancelled) TerminateJobObject(job, 255);
        for (auto entry = running.begin(); entry != running.end();) {
            DWORD state = WaitForSingleObject(*entry, 0);
            if (state == WAIT_TIMEOUT) { ++entry; continue; }
            DWORD status = 255;
            if (state != WAIT_OBJECT_0 || !GetExitCodeProcess(*entry, &status) || status != 0) failed = true;
            CloseHandle(*entry);
            entry = running.erase(entry);
        }
        if (!running.empty()) Sleep(10);
    }
    CloseHandle(job);
    return failed || opcode_cancelled ? 255 : 0;
}
#else
static int opcode_pool(char **argv, const OpcodePoolOptions &options) {
    std::signal(SIGINT, cancel_opcode_pool);
    std::signal(SIGTERM, cancel_opcode_pool);
    std::vector<pid_t> running;
    bool failed = false;
    for (int index = 0; index < options.jobs && !failed && !opcode_cancelled; ++index) {
        auto arguments = worker_arguments(argv, options, index);
        std::vector<char *> pointers;
        for (auto &argument : arguments) pointers.push_back(argument.data());
        pointers.push_back(nullptr);
        pid_t pid;
        if (posix_spawnp(&pid, pointers[0], nullptr, nullptr, pointers.data(), environ) != 0) {
            failed = true;
            break;
        }
        running.push_back(pid);
    }
    bool terminated = false;
    while (!running.empty()) {
        if ((failed || opcode_cancelled) && !terminated) {
            for (pid_t pid : running) kill(pid, SIGTERM);
            terminated = true;
        }
        for (auto entry = running.begin(); entry != running.end();) {
            int status;
            pid_t result = waitpid(*entry, &status, WNOHANG);
            if (result == 0 || (result < 0 && errno == EINTR)) { ++entry; continue; }
            if (result < 0 || !WIFEXITED(status) || WEXITSTATUS(status) != 0) failed = true;
            entry = running.erase(entry);
        }
        if (!running.empty()) usleep(10000);
    }
    return failed || opcode_cancelled ? 255 : 0;
}
#endif

static int compile_opcode_pool(int argc, char **argv) {
    OpcodePoolOptions options;
    for (int index = 4; index < argc; index += 2) {
        if (index + 1 == argc) throw std::runtime_error("Missing OPcache worker option value");
        if (std::strcmp(argv[index], "--job") == 0) options.jobs = parse_count(argv[index + 1]);
        else if (std::strcmp(argv[index], "--worker") == 0) options.worker = parse_count(argv[index + 1], true);
        else if (std::strcmp(argv[index], "--manifest") == 0) options.manifest = argv[index + 1];
        else if (std::strcmp(argv[index], "--results") == 0) options.results = argv[index + 1];
        else throw std::runtime_error("Unknown OPcache worker option");
    }
    if (options.manifest.empty() || options.results.empty()) throw std::runtime_error("Missing OPcache manifest/results");
    auto files = read_manifest(options.manifest);
    if (files.empty()) return 0;
    options.jobs = static_cast<int>(std::min<size_t>(options.jobs, files.size()));
    if (options.worker >= options.jobs) throw std::runtime_error("Invalid OPcache worker index");
    fs::create_directories(fs::u8path(options.results));
    if (options.worker >= 0 || options.jobs == 1) {
        if (options.worker < 0) options.worker = 0;
        return opcode_worker(argv, options, files);
    }
    return opcode_pool(argv, options);
}

static int compile_opcodes(int argc, char **argv) {
    if (argc < 4 || std::strcmp(argv[1], "-c") != 0) {
        std::fprintf(stderr, "Usage: typephp-opcode-compiler -c build.ini driver.php [source.php ...]\n");
        return 2;
    }
    if (argc > 4 && std::strncmp(argv[4], "--", 2) == 0) {
        try {
            return compile_opcode_pool(argc, argv);
        } catch (const std::exception &error) {
            std::fprintf(stderr, "OPcache worker failure: %s\n", error.what());
            return 255;
        }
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
