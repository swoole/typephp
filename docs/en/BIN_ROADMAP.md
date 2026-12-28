# Binary encoding roadmap for Bin

`Bin` is a global compile-time enum. A case specifies the byte encoding of one value. AOT selects a C++ template or a specialized function and erases the argument. The PHP and IDE polyfill is a pure enum. AOT does not register it with Zend.

## First release

The 12 new cases bring the total to 40. See the [buffer reference](../zh-cn/BUFFER.md) for ranges and cursor behavior.

| Bytes | Signed | Unsigned | Example fields |
|---|---|---|---|
| 3 | `Int24`, `Int24LE`, `Int24BE` | `UInt24`, `UInt24LE`, `UInt24BE` | [MySQL packet lengths](https://dev.mysql.com/doc/dev/mysql-server/latest/page_protocol_basic_packets.html), [TLS handshake lengths](https://www.rfc-editor.org/rfc/rfc8446.html#section-4), [linear audio samples](https://www.rfc-editor.org/rfc/rfc3190.html) |
| 6 | `Int48`, `Int48LE`, `Int48BE` | `UInt48`, `UInt48LE`, `UInt48BE` | [UUIDv7 timestamps](https://www.rfc-editor.org/rfc/rfc9562.html#section-5.7), [DTLS 1.2 sequence numbers](https://www.rfc-editor.org/rfc/rfc6347.html#section-4.1) |

Use explicit byte order for wire formats. Unsuffixed cases use native order. A [MySQL fixed-width integer](https://dev.mysql.com/doc/dev/mysql-server/latest/page_protocol_basic_dt_integers.html) is little-endian. The packet sequence byte separates its length from the payload.

```php
$length = $r->readInt(Bin::UInt24LE);
$sequence = $r->readByte();
$payload = $r->slice($length);
```

Each operation preserves the cursor and contents on underflow or range failure. If the last call fails, the preceding reads remain consumed.

## Priorities for future work

These proposals are not available yet. The initial search covered 635 tracked PHP and PHPT files in `examples` (229), `benchmark` (238) and `tests/project` (168). Searches for candidate names and common call patterns did not yield enough evidence to measure adoption. The ranking estimates likely use in application code from protocol coverage and the cost of existing workarounds. It uses no production telemetry. Reassess by counting distinct projects, excluding generated code, tests and benchmarks.

| Rank | Proposal | Demand and constraints |
|---|---|---|
| 1 | `readString()`, `writeString()` | High. [Protobuf LEN](https://protobuf.dev/programming-guides/encoding/#length-types), [TLS byte vectors](https://www.rfc-editor.org/rfc/rfc8446.html#section-3.4) and [Wasm byte lists](https://webassembly.github.io/spec/core/binary/conventions.html) use a length followed by bytes. Reuse unsigned cases. |
| 2 | `Float16`, `Float16LE`, `Float16BE` | Medium. [CBOR half precision](https://www.rfc-editor.org/rfc/rfc8949.html#section-3.3) and graphics. Define rounding, subnormals, infinities, NaN and negative zero. |
| 3 | `SLEB128` | Medium. [WebAssembly signed integers](https://webassembly.github.io/spec/core/binary/values.html) encode −1 as `7f`. Existing ZigZag `VarInt` encodes it as `01`. Check truncation and overflow. |
| 4 | `QuicInt` | Specialized. [QUIC](https://www.rfc-editor.org/rfc/rfc9000.html#section-16) and [HTTP/3 frames](https://www.rfc-editor.org/rfc/rfc9114.html#section-7.1) usually go through transport libraries. The top two bits select 1, 2, 4 or 8 bytes, up to 62 value bits. |
| 5 | `VLQ`, `BCD` | Specialized. Specify unsigned, most-significant group first for MIDI-style VLQ. Specify digit count, padding, sign and invalid nibble handling for industrial BCD. |
| 6 | 40- and 56-bit integers | Low. Reuse narrow integer support when protocols justify 12 more cases. |
| 7 | `BFloat16`, fixed point, 128-bit integers | Wait for concrete users. BFloat16 differs from binary16. Fixed point needs scaling and rounding. Full-width 128-bit integers need a wider value type. |

### Proposed length-prefixed strings

```php
// Proposed API only
$w->writeString("hello", Bin::UInt16BE);  // 00 05 68 65 6c 6c 6f
$text = $r->readString(Bin::UInt16BE);
```

Use unsigned fixed-width cases or `UVarInt`. Count payload bytes only. Validate the length before reserving the prefix and payload together. On read, validate the prefix, caller limit and available input before advancing. Keep raw bytes on `readBytes()` and `writeBytes()`. Use `slice()` to share an existing payload.

### Separate APIs

Keep MySQL length-encoded integers and CompactSize in protocol libraries pending demand. Consider separate text conversion APIs for Hex, Base64, Base64Url, Base32, Base58, ASCII and UTF encodings. Leave complete serialization formats, compression, checksums, digests and semantic types such as UUIDs, addresses and timestamps to dedicated libraries.
