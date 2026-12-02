<?php

/**
 * 最小引导文件：定义常量并注册 ZhiChao\ 命名空间的 PSR-4 自动加载。
 * 不依赖 Composer 即可运行；若已 composer install，也可改用 vendor/autoload.php。
 */

declare(strict_types=1);

define('ZHICHAO_ROOT_DIR', dirname(__DIR__));
define('ZHICHAO_SRC_DIR', __DIR__);
define('ZHICHAO_CONFIG_FILE', ZHICHAO_ROOT_DIR . '/config/rules.php');

spl_autoload_register(function (string $class): void {
    $prefix = 'ZhiChao\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = ZHICHAO_SRC_DIR . '/' . $relative . '.php';
    if (is_file($file)) {
        require $file;
    }
});
