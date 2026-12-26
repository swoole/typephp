<?php
if (!PHP_ZTS || !class_exists('Swoole\Thread', false)
    || version_compare(phpversion('swoole'), '6.3.2', '<')
    || !str_starts_with(phpversion('swoole'), '6.3.')) {
    die('skip requires PHP ZTS and Swoole 6.3.2+ with thread support');
}
