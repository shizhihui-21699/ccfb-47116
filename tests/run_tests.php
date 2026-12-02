#!/usr/bin/env php
<?php

/**
 * 超限判定服务测试（零依赖，直接 php tests/run_tests.php 运行）。
 * 退出码 0 全部通过，1 存在失败。
 */

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use ZhiChao\Axle;
use ZhiChao\AxleGrouper;
use ZhiChao\OverloadService;
use ZhiChao\RuleBook;
use ZhiChao\ValidationException;
use ZhiChao\WeightAdjuster;

$passed = 0;
$failed = 0;
$failures = [];

function check(bool $cond, string $name): void
{
    global $passed, $failed, $failures;
    if ($cond) {
        $passed++;
        echo "  PASS  {$name}\n";
    } else {
        $failed++;
        $failures[] = $name;
        echo "  FAIL  {$name}\n";
    }
}

function assertSame($expected, $actual, string $name): void
{
    check($expected === $actual, $name . "（期望 " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "，实际 " . json_encode($actual, JSON_UNESCAPED_UNICODE) . "）");
}

function expectException(string $code, callable $fn, string $name): void
{
    try {
        $fn();
        check(false, $name . '（未抛出异常）');
    } catch (ValidationException $e) {
        check($e->getErrorCode() === $code, $name . "（异常码 {$e->getErrorCode()}，期望 {$code}）");
    } catch (\Throwable $e) {
        check(false, $name . '（抛出了非预期异常 ' . get_class($e) . ': ' . $e->getMessage() . '）');
    }
}

function loadExample(string $file): array
{
    $path = ZHICHAO_ROOT_DIR . '/examples/' . $file;
    return json_decode((string) file_get_contents($path), true);
}

function service(): OverloadService
{
    return new OverloadService();
}

echo "\n== 1. 规则表：总重分档限值 ==\n";
$rb = RuleBook::default();
assertSame(18000, $rb->totalLimit('truck', 2)['limit_kg'], '二轴货车总限 18t');
assertSame(25000, $rb->totalLimit('truck', 3)['limit_kg'], '三轴货车总限 25t');
assertSame(31000, $rb->totalLimit('truck', 4)['limit_kg'], '四轴货车总限 31t');
assertSame(27000, $rb->totalLimit('train', 3)['limit_kg'], '三轴汽车列车总限 27t');
assertSame(36000, $rb->totalLimit('train', 4)['limit_kg'], '四轴汽车列车总限 36t');
assertSame(43000, $rb->totalLimit('train', 5)['limit_kg'], '五轴汽车列车总限 43t');
assertSame(49000, $rb->totalLimit('train', 6)['limit_kg'], '六轴汽车列车总限 49t');
assertSame(49000, $rb->totalLimit('train', 9)['limit_kg'], '九轴列车归并六轴及以上档 49t');
check($rb->totalLimit('truck', 5) === null, '五轴刚性货车无简化分档 → null（由服务层报 UNSUPPORTED_VEHICLE_CLASS）');

echo "\n== 2. 联轴分组：轴距阈值与链式归并 ==\n";
$grouper = new AxleGrouper();
$axles = [
    new Axle(1, 6000, 4000),
    new Axle(2, 9000, 1300),
    new Axle(3, 9000, 6000),
    new Axle(4, 8000, 1300),
    new Axle(5, 8000, 1300),
    new Axle(6, 8000, null),
];
$groups = $grouper->group($axles, 1300);
assertSame(3, count($groups), '6 轴车按 1300mm 阈值分为 3 组');
assertSame('single', $groups[0]->kind, 'G1 为单轴');
assertSame('dual', $groups[1]->kind, 'G2 为双联轴（间隙恰为 1300 含边界）');
assertSame([2, 3], array_map(fn($a) => $a->index, $groups[1]->axles), 'G2 包含第2、3轴');
assertSame('tri', $groups[2]->kind, 'G3 为三联轴（连续两个 1300 间隙链式归并）');

$axlesBoundary = [
    new Axle(1, 100, 1301), // 轴1→2 间隙 1301，超过阈值
    new Axle(2, 100, 1300), // 轴2→3 间隙 1300，恰等于阈值（含边界）
    new Axle(3, 100, null),
];
$groupsBoundary = (new AxleGrouper())->group($axlesBoundary, 1300);
assertSame(2, count($groupsBoundary), '1301 间隙断开首对轴，其后 1300 间隙仍归并 → 共 2 组');
assertSame('single', $groupsBoundary[0]->kind, '间隙 1301mm > 1300 → 第1轴独立为单轴');
assertSame('dual', $groupsBoundary[1]->kind, '间隙 1300mm = 阈值（含边界）→ 第2、3轴归为双联轴');

$groupsStrict = (new AxleGrouper())->group([
    new Axle(1, 100, 1299),
    new Axle(2, 100, null),
], 1300);
assertSame('dual', $groupsStrict[0]->kind, '间隙 1299mm ≤ 阈值 → 双联轴');

$groupsCustom = (new AxleGrouper())->group($axlesBoundary, 1400);
// 三根轴两个间隙 1301、1300：阈值 1400 下链式归并，全部并入同一组 → 三联轴
assertSame(1, count($groupsCustom), '阈值放宽到 1400 后，1301/1300 连续间隙链式归并为 1 个轴组');
assertSame('tri', $groupsCustom[0]->kind, '阈值 1400 时 1301/1300 连续间隙链式归并为三联轴');

echo "\n== 3. 称重误差扣除 ==\n";
$adj = new WeightAdjuster();
$r = $adj->calculate(50500, 0.01, 0);
assertSame(505, $r['allowance_kg'], '50500kg × 1% 允许误差 = 505kg');
assertSame(49995, $r['judged_kg'], '扣除后认定总重 49995kg');
$r2 = $adj->calculate(10000, 0.01, 200);
assertSame(300, $r2['allowance_kg'], '百分比+固定误差叠加：100+200=300kg');
assertSame(9700, $r2['judged_kg'], '认定轴重 9700kg');

echo "\n== 4. 示例 A：六轴列车总重超限，轴组均合格，卸载量由总重缺口决定 ==\n";
$reportA = service()->check(loadExample('sample-6axle-total-overload.json'));
assertSame('OVERLOAD', $reportA['verdict'], '示例A 判定超限');
check($reportA['is_overload'] === true, 'is_overload=true');
assertSame(50500, $reportA['total_mass']['measured_kg'], '实测总重 50500kg');
assertSame(505, $reportA['scale_error']['total_allowance_kg'], '误差合计 505kg');
assertSame(49995, $reportA['total_mass']['judged_kg'], '认定总重 49995kg');
assertSame(49000, $reportA['total_mass']['limit_kg'], '六轴列车限值 49000kg');
assertSame(995, $reportA['total_mass']['excess_kg'], '总重超限 995kg');
assertSame(3, count($reportA['axle_groups']), '识别出 3 个轴组');
$groupViolationsA = array_filter($reportA['axle_groups'], fn($g) => $g['violated']);
check(count($groupViolationsA) === 0, '三个轴组轴荷均未超限');
assertSame(995, $reportA['min_unload']['required_kg'], '至少卸载 995kg');
assertSame(0.995, $reportA['min_unload']['required_tons'], '精确卸载量 0.995 吨');
assertSame(1.0, $reportA['min_unload']['recommend_tons'], '现场建议向上取整 1.0 吨');
assertSame('TOTAL_MASS_OVER_LIMIT', $reportA['violations'][0]['code'], '首违规项为总重超限');

echo "\n== 5. 示例 B：三轴货车总重+双联轴双超限，卸载量由轴组缺口控制 ==\n";
$reportB = service()->check(loadExample('sample-3axle-axle-overload.json'));
assertSame('OVERLOAD', $reportB['verdict'], '示例B 判定超限');
assertSame(26334, $reportB['total_mass']['judged_kg'], '示例B 认定总重 26334kg');
assertSame(1334, $reportB['total_mass']['excess_kg'], '总重缺口 1334kg');
$g2 = $reportB['axle_groups'][1];
assertSame('dual', $g2['kind'], '第二组为双联轴');
assertSame(19404, $g2['judged_kg'], '双联轴认定轴荷 19404kg');
assertSame(18000, $g2['limit_kg'], '双联轴限值 18000kg');
assertSame(1404, $g2['excess_kg'], '双联轴超限 1404kg');
assertSame(1404, $reportB['min_unload']['required_kg'], '最小卸载 = max(总缺1334, 组缺合计1404) = 1404kg');
assertSame(1.5, $reportB['min_unload']['recommend_tons'], '建议卸载 1.5 吨（向上取整0.1t）');
$codesB = array_map(fn($v) => $v['code'], $reportB['violations']);
check(in_array('TOTAL_MASS_OVER_LIMIT', $codesB, true) && in_array('AXLE_GROUP_OVER_LIMIT', $codesB, true), '同时给出总重与轴荷违规码');

echo "\n== 6. 示例 C：合规车辆放行 ==\n";
$reportC = service()->check(loadExample('sample-pass.json'));
assertSame('PASS', $reportC['verdict'], '示例C 判定合格');
check($reportC['violations'] === [], '无违规项');
assertSame(0, $reportC['min_unload']['required_kg'], '合格车辆卸载量为 0');
assertSame(45936, $reportC['total_mass']['judged_kg'], '示例C 认定总重 45936kg');
check($reportC['total_mass']['margin_kg'] === 3064, '总重余量 3064kg');

echo "\n== 7. 示例 D：驱动轴放宽（11.2t 驱动轴合格，非驱动则超限）==\n";
$reportD = service()->check(loadExample('sample-2axle-drive-relax.json'));
assertSame('PASS', $reportD['verdict'], '11.2t 单驱动轴按 11.5t 放宽后合格');
$driveAxleGroup = $reportD['axle_groups'][1];
assertSame(11500, $driveAxleGroup['limit_kg'], '驱动单轴适用限值 11500kg');
check($driveAxleGroup['drive_relaxed'] === true, '该组标记 drive_relaxed=true');
assertSame(11088, $driveAxleGroup['judged_kg'], '驱动轴认定重量 11088kg');

$nonDrivePayload = loadExample('sample-2axle-drive-relax.json');
$nonDrivePayload['axles'][1]['is_drive'] = false;
$reportND = service()->check($nonDrivePayload);
assertSame('OVERLOAD', $reportND['verdict'], '同一轴重改为非驱动轴后按 10t 限值判超限');
$ndGroup = $reportND['axle_groups'][1];
assertSame(10000, $ndGroup['limit_kg'], '非驱动单轴限值 10000kg');
assertSame(1088, $ndGroup['excess_kg'], '非驱动轴超限 1088kg（11088-10000）');
assertSame(1088, $reportND['min_unload']['required_kg'], '最小卸载 1088kg');

// 驱动轴 11.8t：即使放宽到 11.5t 仍超限
$driveOver = loadExample('sample-2axle-drive-relax.json');
$driveOver['axles'][1]['load_kg'] = 11800;
$reportDO = service()->check($driveOver);
$doGroup = $reportDO['axle_groups'][1];
assertSame(11682, $doGroup['judged_kg'], '11800 扣 1% 后 11682');
assertSame(182, $doGroup['excess_kg'], '驱动轴超放宽限值 182kg');

echo "\n== 8. 误差扣除决定临界判定（原始读数超限、扣误差后合格）==\n";
$borderline = [
    'vehicle_type' => 'train',
    'error_rate' => 0.01,
    'axles' => [
        ['load_kg' => 7400, 'wheelbase_mm' => 4200],
        ['load_kg' => 9000, 'wheelbase_mm' => 1300, 'is_drive' => true],
        ['load_kg' => 9000, 'wheelbase_mm' => 6800, 'is_drive' => true],
        ['load_kg' => 8000, 'wheelbase_mm' => 1300],
        ['load_kg' => 8000, 'wheelbase_mm' => 1300],
        ['load_kg' => 8000, 'wheelbase_mm' => null],
    ],
];
// 实测合计 49400 > 49000；扣 1% 后认定 48906 < 49000
$reportBorder = service()->check($borderline);
assertSame(49400, $reportBorder['total_mass']['measured_kg'], '临界案例实测总重 49400kg（原始读数已超 49t）');
assertSame(48906, $reportBorder['total_mass']['judged_kg'], '扣误差后认定 48906kg');
assertSame('PASS', $reportBorder['verdict'], '先扣允许误差 → 判定合格');

$borderlineNoError = $borderline;
$borderlineNoError['error_rate'] = 0;
$reportNoErr = service()->check($borderlineNoError);
assertSame('OVERLOAD', $reportNoErr['verdict'], '不扣误差（误差率0）→ 实测 49400 判超限 400kg');
assertSame(400, $reportNoErr['total_mass']['excess_kg'], '误差率0时总重缺口 400kg');
assertSame(400, $reportNoErr['min_unload']['required_kg'], '卸载量 400kg');

echo "\n== 9. 多轴组同时超限且总重未超：卸载量为各轴组缺口之和 ==\n";
$multiGroup = [
    'vehicle_type' => 'train',
    'error_rate' => 0,
    'axles' => [
        ['load_kg' => 6000, 'wheelbase_mm' => 4200],
        ['load_kg' => 9050, 'wheelbase_mm' => 1300, 'is_drive' => true],
        ['load_kg' => 9050, 'wheelbase_mm' => 6800, 'is_drive' => true],
        ['load_kg' => 8033, 'wheelbase_mm' => 1300],
        ['load_kg' => 8033, 'wheelbase_mm' => 1300],
        ['load_kg' => 8034, 'wheelbase_mm' => null],
    ],
];
// G2=18100 超 18000 共100；G3=24100 超 24000 共100；总重 48200 < 49000
$reportMG = service()->check($multiGroup);
assertSame('OVERLOAD', $reportMG['verdict'], '两轴组超限 → 超限');
check($reportMG['total_mass']['violated'] === false, '总重 48200 未超 49t');
assertSame(200, $reportMG['min_unload']['required_kg'], '最小卸载 = 各轴组缺口之和 200kg');
assertSame(2, count($reportMG['min_unload']['group_needs']), '给出两个轴组的分位卸载需求');

echo "\n== 10. GB1589 轴距分档模式 ==\n";
$bandPayload = [
    'vehicle_type' => 'truck',
    'error_rate' => 0,
    'group_limit_mode' => 'gb1589_bands',
    'axles' => [
        ['load_kg' => 8200, 'wheelbase_mm' => 1200],
        ['load_kg' => 8300, 'wheelbase_mm' => null],
    ],
];
// 两轴间隙 1200mm → 二轴组 1000~1300 档限值 16000；组重 16500 超限 500；总重 16500 < 18000
$reportBand = service()->check($bandPayload);
$bandGroup = $reportBand['axle_groups'][0];
assertSame(16000, $bandGroup['limit_kg'], 'gb1589_bands 模式：间隙1200mm 双联轴限值 16t');
assertSame(500, $bandGroup['excess_kg'], '分档模式轴组超限 500kg');
assertSame(500, $reportBand['min_unload']['required_kg'], '卸载量 500kg');

$flatPayload = $bandPayload;
$flatPayload['group_limit_mode'] = 'flat';
$reportFlat = service()->check($flatPayload);
assertSame(18000, $reportFlat['axle_groups'][0]['limit_kg'], 'flat 简化模式：双联轴统一 18t');
assertSame('PASS', $reportFlat['verdict'], '简化模式下 16.5t < 18t 合格');

$bandWide = $bandPayload;
$bandWide['tandem_gap_max_mm'] = 1600; // 间隙 1500 需先在分组阈值内才成组
$bandWide['axles'][0]['wheelbase_mm'] = 1500;
$reportBandWide = service()->check($bandWide);
assertSame(1, count($reportBandWide['axle_groups']), '阈值 1600 时间隙 1500 的两轴归为一个双联轴');
assertSame(18000, $reportBandWide['axle_groups'][0]['limit_kg'], '间隙1500mm → 1300~1800 档限值 18t');
assertSame('PASS', $reportBandWide['verdict'], '16.5t < 18t 合格');

echo "\n== 11. 输入校验与不支持分档 ==\n";
expectException('VALIDATION_ERROR', function () {
    service()->check(['vehicle_type' => 'train', 'axles' => []]);
}, '空 axles 抛 VALIDATION_ERROR');

expectException('VALIDATION_ERROR', function () {
    service()->check(['vehicle_type' => 'helicopter', 'axles' => [['load_kg' => 1000]]]);
}, '非法 vehicle_type 抛 VALIDATION_ERROR');

expectException('VALIDATION_ERROR', function () {
    service()->check(['vehicle_type' => 'truck', 'axles' => [['load_kg' => -5]]]);
}, '负轴重抛 VALIDATION_ERROR');

expectException('VALIDATION_ERROR', function () {
    service()->check(['vehicle_type' => 'truck', 'error_rate' => 0.9, 'axles' => [['load_kg' => 1000]]]);
}, 'error_rate 越界抛 VALIDATION_ERROR');

expectException('UNSUPPORTED_VEHICLE_CLASS', function () {
    service()->check([
        'vehicle_type' => 'truck',
        'error_rate' => 0,
        'axles' => [
            ['load_kg' => 1000, 'wheelbase_mm' => 100],
            ['load_kg' => 1000, 'wheelbase_mm' => 100],
            ['load_kg' => 1000, 'wheelbase_mm' => 100],
            ['load_kg' => 1000, 'wheelbase_mm' => 100],
            ['load_kg' => 1000, 'wheelbase_mm' => null],
        ],
    ]);
}, '五轴刚性货车无标准分档 → UNSUPPORTED_VEHICLE_CLASS');

echo "\n== 12. 中文别名与位置数据推导轴距 ==\n";
$aliasReport = service()->check([
    'vehicle_type' => '汽车列车',
    'error_rate' => 0,
    'axles' => [
        ['load_kg' => 6000, 'position_mm' => 0, 'tire' => '双胎', 'is_drive' => '是'],
        ['load_kg' => 9000, 'position_mm' => 4200, 'tire' => '双胎', 'is_drive' => true],
        ['load_kg' => 9000, 'position_mm' => 5500, 'tire' => '双胎', 'is_drive' => true],
        ['load_kg' => 8000, 'position_mm' => 12300],
        ['load_kg' => 8000, 'position_mm' => 13600],
        ['load_kg' => 8000, 'position_mm' => 14900],
    ],
]);
// 位置差：4200, 1300, 6800, 1300, 1300 → 分组 single/dual/tri
assertSame('train', $aliasReport['vehicle']['vehicle_type'], '中文车型别名“汽车列车”识别为 train');
assertSame(3, count($aliasReport['axle_groups']), '按 position_mm 推导轴距并正确分组为 3 组');
assertSame('dual', $aliasReport['axle_groups'][1]['kind'], '位置差 1300 的驱动轴归为双联轴');
assertSame(2, $aliasReport['axle_groups'][1]['drive_axle_count'], '中文“是”与 bool 驱动标记均解析成功');
check($aliasReport['verdict'] === 'PASS', '别名+位置数据案例判定合格');

echo "\n== 13. per_drive_axle 放宽模式 ==\n";
$perDrive = [
    'vehicle_type' => 'truck',
    'error_rate' => 0,
    'drive_relax_mode' => 'per_drive_axle',
    'axles' => [
        ['load_kg' => 7000, 'wheelbase_mm' => 4500],
        ['load_kg' => 9800, 'wheelbase_mm' => 1300, 'is_drive' => true],
        ['load_kg' => 9800, 'wheelbase_mm' => null, 'is_drive' => true],
    ],
];
$reportPerDrive = service()->check($perDrive);
$pdGroup = $reportPerDrive['axle_groups'][1];
assertSame(21000, $pdGroup['limit_kg'], '双驱动联轴组：18000 + 2×1500 = 21000');
check($pdGroup['violated'] === false, '放宽后双联轴 19600 < 21000，轴荷校核通过');
check($reportPerDrive['total_mass']['violated'] === true, '但总重 26600 > 25000，总重仍超限 1600kg');
assertSame('OVERLOAD', $reportPerDrive['verdict'], '整车仍因总重超限判 OVERLOAD');
assertSame(1600, $reportPerDrive['min_unload']['required_kg'], '卸载量由总重缺口决定 1600kg');

echo "\n======================================================\n";
echo sprintf("测试结果：%d 通过，%d 失败\n", $passed, $failed);
if ($failed > 0) {
    echo "失败用例：\n  - " . implode("\n  - ", $failures) . "\n";
    exit(1);
}
echo "全部通过 ✅\n";
exit(0);
