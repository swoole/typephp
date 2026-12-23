GO ?= go
BIN := tpi
VERSION ?= v0.0.1

# 静态构建：关闭 CGO，纯 Go net/os user 实现，不依赖 glibc。
export CGO_ENABLED := 0
export GOPROXY := https://goproxy.cn,direct

LDFLAGS := -s -w -X main.version=$(VERSION) -X github.com/swoole/typephp/installer/internal/config.Version=$(VERSION)

.PHONY: all build test clean

all: build

build:
	$(GO) build -p 1 -trimpath -tags "netgo,osusergo" -ldflags "$(LDFLAGS)" -o $(BIN) .

test:
	$(GO) test -p 1 ./...

clean:
	rm -f $(BIN)
