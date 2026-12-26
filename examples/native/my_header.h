#pragma once

#include <cstddef>
#include <string>
#include <utility>
#include <vector>

// 示例第三方 / 自定义 C++ 类，不依赖 C++ 标准库容器以外的外部库。
// 通过 #[CxxInclude(["my_header.h"])] 提供给 Native Class 字段使用。
namespace my_lib {

class BufferBase {
protected:
    explicit BufferBase(std::size_t capacity) noexcept : capacity_(capacity) {}
    std::size_t capacity() const noexcept { return capacity_; }

private:
    std::size_t capacity_;
};

// 可默认构造、可拷贝的值类型，可作为 opaque 字段按值嵌入。
class Buffer {
public:
    Buffer() = default;
    explicit Buffer(std::size_t capacity) : data_(capacity) {}

    std::size_t size() const noexcept { return data_.size(); }

private:
    std::vector<std::byte> data_;
};

// 依赖 Buffer 构造，演示 C++ 成员初始化列表的写法。
class TcpSocket {
public:
    explicit TcpSocket(Buffer &buffer) noexcept : buffer_(buffer) {}
    TcpSocket(const TcpSocket &) = default;
    TcpSocket &operator=(const TcpSocket &) = delete;

    bool connected() const noexcept { return connected_; }

private:
    Buffer &buffer_;
    bool connected_ = false;
};

// 演示通过常量实参列表构造的非标准库 C++ 类。
class Widget {
public:
    Widget(int id, std::string name, float ratio)
        : id_(id), name_(std::move(name)), ratio_(ratio) {}

private:
    int id_;
    std::string name_;
    float ratio_;
};

}  // namespace my_lib
