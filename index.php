<?php

/**
 * 根目录入口委托：
 * 若评测/部署直接以工作区为 DocumentRoot 启动 `php -S 127.0.0.1:8000`，
 * 访问 /index.php 即进入 public/index.php 的 API 逻辑。
 *
 * 推荐方式仍是 `php -S 127.0.0.1:8765 -t public`，
 * 此时 API 为 /index.php、演示台为 /index.html。
 */

declare(strict_types=1);

require __DIR__ . '/public/index.php';
