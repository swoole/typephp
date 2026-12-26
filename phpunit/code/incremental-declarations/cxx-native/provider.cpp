#include <php_nativecounter.h>
#include <php_nativelabel.h>
#include <php_nativelifetime.h>
#include <php_nativereader.h>

static_assert(!std::is_copy_constructible_v<php_nativelifetime>);
static_assert(!std::is_move_constructible_v<php_nativelifetime>);
static_assert(std::is_nothrow_destructible_v<php_nativelifetime>);
using Borrowed = int *;
using Managed = php::Var;
static_assert(!typephp_cxx_field<Borrowed>);
static_assert(!typephp_cxx_field<Managed>);
static_assert(!typephp_cxx_field<php::Str>);
static_assert(!typephp_cxx_field<zval>);

namespace {
thread_local php_nativelifetime *revived = nullptr;
}

php_nativelifetime::php_nativelifetime(php::Bool fail) : second(fail) {}

void php_nativelifetime::__destruct() {
    lib::events = lib::events * 10 + 4;
    php::nativeGcRegisterRequestRoot(&revived);
    revived = this;
}

php::Int php_nativecounter::collect(php::Bool release) {
    if (release) {
        revived = nullptr;
    }
    php::nativeGcCollect();
    const auto events = lib::events;
    lib::events = 0;
    return events;
}

php::Int php_nativecounter::add(php::Int delta) {
    return value += delta;
}

void php_storereader(php::StdMap<php::Str, php_nativereader *> &items, php_nativereader *reader) {
    items.offsetSet(php::Str("user", 4), reader);
}

void php_copyreaders(php::StdMap<php::Str, php_nativereader *> &result,
                     php::StdMap<php::Str, php_nativereader *> &items) {
    result = items;
}

void php_nativecounter::readers(php::StdVector<php_nativereader *> &result, php_nativereader *reader, php::Bool fail) {
    result.push_back(reader);
    if (fail) {
        throw std::runtime_error("partial result");
    }
}

void php_nativereader::indexed(php::StdOrderedMap<php::Int, php_nativereader *> &result) {
    save(result);
}

void php_nativereader::pair(php::StdArray<php_nativereader *, 2> &result, php_nativereader *reader) {
    result.offsetSet(1, reader);
}

php::Int php_nativecounter::readfirst(php::StdVector<php_nativereader *> &items) {
    return items.offsetGet(0)->read();
}

php_nativereader *php_nativereader::fromarray(php::StdArray<php_nativereader *, 2> &items) {
    return items.offsetGet(1);
}

void php_nativereader::save(php::StdOrderedMap<php::Int, php_nativereader *> &items) {
    items.offsetSet(1, this);
}

php_nativereader::php_nativereader(php::Int value) : lib::Reader<int, 4>(value) {}

php::Int php_nativereader::checked(php::Int value) {
    if (value < 0) {
        throw std::runtime_error("invalid static argument");
    }
    return value;
}

php::Int php_nativereader::read() {
    if (value == 0) {
        throw std::runtime_error("empty");
    }
    return result();
}

void php_nativereader::__destruct() {
    php_printf("finalized\n");
}

php_nativelabel::php_nativelabel() = default;

php::Int php_nativelabel::length() {
    return bytes.size();
}

php::Int php_nativelabel::last() {
    return matrix[1][1];
}
