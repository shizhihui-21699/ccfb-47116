#!/usr/bin/env php
<?php

/**
 * 命令行判定工具。
 *
 * 用法：
 *   php bin/check.php                         依次运行 examples/ 下全部示例并打印中文报告
 *   php bin/check.php <payload.json>          判定指定请求文件，打印中文报告
 *   php bin/check.php <payload.json> --json   输出原始 JSON 报告
 *   php bin/check.php --json <payload.json>
 */

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use ZhiChao\OverloadService;
use ZhiChao\ValidationException;

$args = array_slice($argv, 1);
$asJson = false;
$path = null;
foreach ($args as $arg) {
    if ($arg === '--json') {
        $asJson = true;
    } elseif ($arg === '--help' || $arg === '-h') {
        fwrite(STDOUT, "用法: php bin/check.php [payload.json] [--json]\n");
        fwrite(STDOUT, "不带参数时运行 examples/ 下全部示例。\n");
        exit(0);
    } else {
        $path = $arg;
    }
}

$service = new OverloadService();

/**
 * 打印人类可读的中文判定报告。
 *
 * @param array<string,mixed> $r
 */
function printHumanReport(array $r): void
{
    $line = str_repeat('=', 72);
    echo "\n" . $line . "\n";
    echo " 公路治超 · 超限判定报告（PHP 简化标准服务）\n";
    echo $line . "\n";

    $v = $r['vehicle'];
    echo sprintf("站点: %s    车牌: %s\n", $v['station'] ?? '-', $v['plate'] ?? '-');
    echo sprintf("车型: %s（%s）    轴数: %d    联轴阈值: %dmm\n", $v['vehicle_type'], $v['vehicle_type_label'], $v['axle_count'], $v['tandem_gap_max_mm']);
    echo "规则版本: {$r['rules_version']}    判定时间: {$r['checked_at']}\n";

    $e = $r['scale_error'];
    echo sprintf("称重误差扣除: 速率 %s%% + 固定 %skg，合计扣除 %s kg（%s 吨）\n",
        rtrim(rtrim(number_format($e['rate'] * 100, 2, '.', ''), '0'), '.'),
        $e['fixed_kg'], $e['total_allowance_kg'], $e['total_allowance_tons']
    );

    echo "\n-- 车货总重判定 --\n";
    $t = $r['total_mass'];
    echo sprintf("  实测 %s t − 误差 %s t = 认定 %s t；限值 %s t（%s）\n",
        $t['measured_tons'], $t['allowance_tons'], $t['judged_tons'], $t['limit_tons'], $t['tier']);
    echo "  依据: {$t['basis']}\n";
    if ($t['violated']) {
        echo sprintf("  [超限] 总重超限 %s t（%d kg）\n", $t['excess_tons'], $t['excess_kg']);
    } else {
        echo sprintf("  [合格] 总重余量 %s t\n", $t['margin_kg'] / 1000);
    }

    echo "\n-- 轴组轴荷判定 --\n";
    foreach ($r['axle_groups'] as $g) {
        $flag = $g['violated'] ? '[超限]' : '[合格]';
        $drive = $g['drive_relaxed'] ? '，驱动轴放宽' : ($g['drive_axle_count'] > 0 ? sprintf('，含%d根驱动轴', $g['drive_axle_count']) : '');
        echo sprintf("  %s %s %s（%s%s）: 认定 %s t / 限 %s t",
            $flag, $g['group_id'], $g['kind_label'] . ' ' . $g['axle_range'], $g['tire_label'], $drive,
            $g['judged_tons'], $g['limit_tons']
        );
        if ($g['violated']) {
            echo sprintf("  超限 %s t", $g['excess_tons']);
        }
        echo "\n";
        echo "        依据: {$g['basis']}\n";
    }

    if (!empty($r['violations'])) {
        echo "\n-- 违规项 --\n";
        foreach ($r['violations'] as $i => $violation) {
            echo sprintf("  %d. [%s] %s\n", $i + 1, $violation['code'], $violation['message']);
        }
    }

    echo "\n-- 卸载建议 --\n";
    $u = $r['min_unload'];
    echo sprintf("  至少卸载: %s 吨（精确 %d kg）\n", $u['required_tons'], $u['required_kg']);
    echo sprintf("  现场建议: %s 吨（%s）\n", $u['recommend_tons'], $u['rounding']);
    if ($u['total_limit_need_kg'] > 0) {
        echo sprintf("  其中总重限值缺口: %s 吨\n", $u['total_limit_need_tons']);
    }
    foreach ($u['group_needs'] as $need) {
        echo sprintf("  轴组缺口 %s %s: 需从该轴位卸载 %s 吨\n", $need['group_id'], $need['group_label'], $need['need_tons']);
    }
    echo "  说明: {$u['model_note']}\n";

    if (!empty($r['warnings'])) {
        echo "\n-- 告警 --\n";
        foreach ($r['warnings'] as $w) {
            echo "  ! {$w}\n";
        }
    }

    echo "\n结论: {$r['conclusion']}\n";
    echo $line . "\n";
}

$runFile = function (string $file) use ($service, $asJson): void {
    if (!is_file($file)) {
        fwrite(STDERR, "找不到载荷文件: {$file}\n");
        exit(2);
    }
    $input = json_decode((string) file_get_contents($file), true);
    if (!is_array($input)) {
        fwrite(STDERR, "JSON 解析失败: {$file}\n");
        exit(2);
    }
    try {
        $report = $service->check($input);
    } catch (ValidationException $e) {
        fwrite(STDERR, "判定失败 [{$e->getErrorCode()}]: {$e->getMessage()}\n");
        foreach ($e->getErrors() as $err) {
            fwrite(STDERR, "  - {$err}\n");
        }
        exit(1);
    }

    if ($asJson) {
        echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
        return;
    }
    echo "示例文件: {$file}";
    printHumanReport($report);
};

if ($path !== null) {
    $runFile($path);
    exit(0);
}

// 无参数：运行 examples 目录全部示例
$examplesDir = ZHICHAO_ROOT_DIR . '/examples';
$files = glob($examplesDir . '/*.json') ?: [];
sort($files);
if ($files === []) {
    fwrite(STDERR, "未找到示例文件，也未指定 payload.json。\n");
    exit(2);
}
foreach ($files as $file) {
    $runFile($file);
}
