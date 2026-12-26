#include <php_nativecounter.h>
#include <php_nativelabel.h>
#include <php_nativereader.h>

php::Int php_nativecounter::add(php::Int delta) {
    return value += delta;
}

php_nativereader::php_nativereader(php::Int value) : lib::Reader<int, 4>(value) {}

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
