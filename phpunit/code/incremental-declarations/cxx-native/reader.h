#pragma once
#include <stdexcept>

namespace lib {
template<class T, int N>
class Reader {
protected:
    T value;
    explicit Reader(T n) : value(n) {
        if (n < 0) {
            throw std::invalid_argument("negative");
        }
    }
    T result() const { return value + N; }
public:
    virtual php::Int read() = 0;
    virtual ~Reader() noexcept = default;
};
}  // namespace lib
