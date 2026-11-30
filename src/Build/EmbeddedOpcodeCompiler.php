<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace TypePhp\Build;

use TypePhp\Backend\CompilerBackend;

/** Builds the isolated native process used to compile portable OPcache blobs. */
final class EmbeddedOpcodeCompiler
{
    public function __construct(
        private CompilerBackend $backend,
        private CompileOptions $compileOptions,
        private LinkOptions $linkOptions,
        private string $buildDirectory,
        private string $phpSignature,
    ) {
    }

    public function prepare(): string
    {
        // This file is also embedded in packaged compilers. Materialize it for
        // the external C++ compiler rather than requiring a source checkout.
        $source = file_get_contents(__DIR__ . '/../../native/embedded_opcode_compiler.cc');
        if (!is_string($source)) {
            throw new \RuntimeException('Cannot read the embedded opcode compiler source');
        }
        $compile = $this->compileOptions->toArray();
        $link = $this->linkOptions->toArray();
        unset($link['response_file']);
        $identity = hash('sha256', serialize([
            $source, $this->phpSignature, $this->backend->getCompilerCommand(),
            $this->backend->getLinkerCommand(), $compile, $link,
        ]));
        $directory = $this->buildDirectory . '/cache/opcache/native-compiler/' . substr($identity, 0, 24);
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create embedded opcode compiler directory: ' . $directory);
        }
        $executable = $directory . '/typephp-opcode-compiler' . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
        $marker = $directory . '/ready.sha256';
        $lock = fopen($directory . '/build.lock', 'c+');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Cannot lock embedded opcode compiler build: ' . $directory);
        }
        try {
            if (is_file($marker) && is_file($executable)
                && trim((string) file_get_contents($marker)) === hash_file('sha256', $executable)
            ) {
                return $executable;
            }
            $sourceFile = $directory . '/compiler.cc';
            $object = $directory . (PHP_OS_FAMILY === 'Windows' ? '/compiler.obj' : '/compiler.o');
            AtomicFile::write($sourceFile, $source);
            $builder = new NativeBuilder($this->backend);
            $result = $builder->compile($sourceFile, $object, $this->compileOptions, null, true);
            $log = $result['command'] . PHP_EOL . implode(PHP_EOL, $result['output']) . PHP_EOL;
            AtomicFile::write($directory . '/build.log', $log);
            if ($result['status'] !== 0) {
                throw new \RuntimeException("Cannot build embedded opcode compiler:\n" . $log);
            }
            $link['response_file'] = $directory . '/link.rsp';
            $result = $builder->link([$object], $executable, new LinkOptions($link));
            $log .= $result['command'] . PHP_EOL . implode(PHP_EOL, $result['output']) . PHP_EOL;
            AtomicFile::write($directory . '/build.log', $log);
            if ($result['status'] !== 0 || !$result['generated']) {
                throw new \RuntimeException("Cannot link embedded opcode compiler:\n" . $log);
            }
            $hash = hash_file('sha256', $executable);
            if (!is_string($hash)) {
                throw new \RuntimeException('Cannot hash embedded opcode compiler: ' . $executable);
            }
            AtomicFile::write($marker, $hash . PHP_EOL);
            return $executable;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
