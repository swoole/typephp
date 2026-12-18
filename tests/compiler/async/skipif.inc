<?php
if (!extension_loaded('swoole') || version_compare(phpversion('swoole'), '6.3.0', '<')) {
    die('skip requires Swoole 6.3.0 or later');
}
