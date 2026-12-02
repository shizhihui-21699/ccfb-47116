<?php

/**
 * 公路治超 · 超限判定服务 HTTP 入口。
 *
 * 启动方式（开发/演示）：
 *   php -S 127.0.0.1:8765 -t public
 * 然后：
 *   POST http://127.0.0.1:8765/index.php
 *   Content-Type: application/json
 *   Body: 见 examples/*.json
 *
 * 生产环境可将本文件交由 Nginx + PHP-FPM 或 Apache + PHP 处理。
 */

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use ZhiChao\OverloadService;
use ZhiChao\ValidationException;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    echo json_encode([
        'service' => 'zhichao-overload-detector',
        'name' => '公路治超货车超限判定服务（PHP 简化标准版）',
        'usage' => 'POST /index.php，请求体为 JSON，字段见 README.md 与 examples/',
        'demo_page' => '打开 /index.html 使用可视化判定台',
        'cli' => 'php bin/check.php examples/sample-6axle-total-overload.json',
        'rules' => '总重分档：62号令；轴荷分档：GB 1589-2016 表3（简化口径）',
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    return;
}

if ($method !== 'POST') {
    http_response_code(405);
    header('Allow: GET, POST');
    echo json_encode([
        'ok' => false,
        'error' => ['code' => 'METHOD_NOT_ALLOWED', 'message' => '仅支持 GET（服务说明）与 POST（判定）。'],
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    return;
}

// 读取 JSON 请求体；同时兼容 application/x-www-form-urlencoded 的 payload 字段
$raw = file_get_contents('php://input');
$input = null;
if (is_string($raw) && trim($raw) !== '') {
    $input = json_decode($raw, true);
}
if (!is_array($input) && isset($_POST['payload'])) {
    $input = json_decode((string) $_POST['payload'], true);
}
if (!is_array($input)) {
    http_response_code(400);
    echo json_encode([
        'ok' => false,
        'error' => [
            'code' => 'BAD_REQUEST',
            'message' => '请求体必须是合法 JSON（Content-Type: application/json），或表单字段 payload 中携带 JSON。',
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    return;
}

try {
    $report = (new OverloadService())->check($input);
    http_response_code(200);
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
} catch (ValidationException $e) {
    http_response_code(422);
    echo json_encode([
        'ok' => false,
        'error' => [
            'code' => $e->getErrorCode(),
            'message' => $e->getMessage(),
            'errors' => $e->getErrors(),
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'error' => [
            'code' => 'INTERNAL_ERROR',
            'message' => $e->getMessage(),
            'file' => $e->getFile() . ':' . $e->getLine(),
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
}
