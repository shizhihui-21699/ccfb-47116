<?php

declare(strict_types=1);

namespace ZhiChao;

/**
 * 超限判定核心服务（纯规则计算，不依赖 HTTP/框架）。
 *
 * 判定流水线：
 *   1. 对每根轴的实测轴重扣除称重设备允许误差 → 认定轴重；
 *   2. 按轴距阈值把相邻轴链式归并为 单轴/双联轴/三联轴；
 *   3. 按 车辆类型 + 轴数 查车货总质量限值，校核认定总重；
 *   4. 按轴组类型 + 轮胎 + 驱动属性查轴荷限值，逐组校核认定组轴重；
 *   5. 汇总违规项，并按“卸载直接降低对应轴组轴重与总重”的简化模型
 *      测算至少卸载量（取 总重缺口 与 各超限轴组缺口之和 的最大值）。
 */
class OverloadDetector
{
    /** 车辆类型中文标签 */
    public const VEHICLE_LABELS = [
        'truck' => '载货汽车（刚性货车/单车）',
        'train' => '汽车列车（牵引车+挂车）',
    ];

    /**
     * 执行判定。
     *
     * @param RuleBook $rules        规则簿
     * @param string   $vehicleType  truck | train
     * @param Axle[]   $axles        已规范化的轴数据（顺序即前后顺序）
     * @param array    $meta         附加信息（plate/station 等，仅回显）
     * @return array<string,mixed> 判定报告
     */
    public function evaluate(RuleBook $rules, string $vehicleType, array $axles, array $meta = []): array
    {
        $warnings = [];
        $errorCfg = $rules->scaleError();
        $adjuster = new WeightAdjuster();

        // —— 步骤 1：先扣除称重设备允许误差 ——
        foreach ($axles as $axle) {
            $adjuster->apply($axle, $errorCfg['rate'], $errorCfg['fixed_kg']);
        }

        $measuredTotal = 0;
        $allowanceTotal = 0;
        $judgedTotal = 0;
        foreach ($axles as $axle) {
            $measuredTotal += $axle->loadKg;
            $allowanceTotal += $axle->allowanceKg;
            $judgedTotal += $axle->judgedKg;
        }

        // —— 步骤 2：轴距联轴分组 ——
        $grouper = new AxleGrouper();
        $groups = $grouper->group($axles, $rules->tandemGapMaxMm());
        foreach ($grouper->warnings as $warning) {
            $warnings[] = $warning;
        }

        // —— 步骤 3：总重分档限值校核 ——
        $totalRule = $rules->totalLimit($vehicleType, count($axles));
        if ($totalRule === null) {
            $supported = $this->supportedClassText();
            throw new ValidationException(
                'UNSUPPORTED_VEHICLE_CLASS',
                sprintf(
                    '车辆类型“%s”、轴数 %d 不在简化标准分档范围内。支持的分档：%s',
                    $vehicleType,
                    count($axles),
                    $supported
                ),
                [sprintf('vehicle_type=%s, axle_count=%d', $vehicleType, count($axles))]
            );
        }

        $totalLimit = $totalRule['limit_kg'];
        $totalViolated = $judgedTotal > $totalLimit; // 超过即超限（等于限值不超限）
        $totalExcess = $totalViolated ? $judgedTotal - $totalLimit : 0;

        $totalMass = [
            'measured_kg' => $measuredTotal,
            'allowance_kg' => $allowanceTotal,
            'judged_kg' => $judgedTotal,
            'limit_kg' => $totalLimit,
            'tier' => $totalRule['tier_key'] . '轴档',
            'basis' => $totalRule['basis'],
            'violated' => $totalViolated,
            'excess_kg' => $totalExcess,
            'margin_kg' => max(0, $totalLimit - $judgedTotal),
            'measured_tons' => $this->tons($measuredTotal),
            'allowance_tons' => $this->tons($allowanceTotal),
            'judged_tons' => $this->tons($judgedTotal),
            'limit_tons' => $this->tons($totalLimit),
            'excess_tons' => $this->tons($totalExcess),
        ];

        // —— 步骤 4：轴组轴荷校核 ——
        // multi（>3 根连续近距轴）超出简化分类，拆成单轴校核单元。
        $units = [];
        foreach ($groups as $group) {
            $group->recalcAdjusted();
            if ($group->kind === 'multi') {
                $warnings[] = sprintf(
                    '轴组 %s（%s）含 %d 根轴距均小于 %dmm 的相邻轴，超出单轴/双联轴/三联轴简化分类，已按单轴逐轴校核。',
                    $group->id,
                    $group->axleRangeLabel(),
                    count($group->axles),
                    $rules->tandemGapMaxMm()
                );
                foreach ($group->axles as $axle) {
                    $single = new AxleGroup($group->id . '-A' . $axle->index, 'single', [$axle]);
                    $single->note = '多联轴组拆分逐轴校核';
                    $single->recalcAdjusted();
                    $units[] = $single;
                }
            } else {
                $units[] = $group;
            }
        }

        $groupReports = [];
        $violations = [];
        $groupNeeds = [];
        $sumGroupNeed = 0;

        foreach ($units as $unit) {
            $limitInfo = $rules->resolveGroupLimit($unit);
            if ($limitInfo['limit_kg'] === null) {
                if (!empty($limitInfo['warning'])) {
                    $warnings[] = $limitInfo['warning'];
                }
                continue;
            }

            $limitKg = (int) $limitInfo['limit_kg'];
            $violated = $unit->judgedKg > $limitKg;
            $excess = $violated ? $unit->judgedKg - $limitKg : 0;

            $report = [
                'group_id' => $unit->id,
                'kind' => $unit->kind,
                'kind_label' => $unit->kindLabel(),
                'axle_range' => $unit->axleRangeLabel(),
                'axle_indexes' => array_map(static function (Axle $a): int {
                    return $a->index;
                }, $unit->axles),
                'tire' => $unit->tire,
                'tire_label' => $this->tireLabel($unit->tire),
                'drive_axle_count' => $unit->driveAxleCount,
                'drive_relaxed' => (bool) ($limitInfo['drive_relaxed'] ?? false),
                'limit_mode' => $limitInfo['mode'],
                'measured_kg' => $unit->measuredKg,
                'allowance_kg' => $unit->allowanceKg,
                'judged_kg' => $unit->judgedKg,
                'limit_kg' => $limitKg,
                'basis' => $limitInfo['basis'],
                'violated' => $violated,
                'excess_kg' => $excess,
                'excess_tons' => $this->tons($excess),
                'margin_kg' => max(0, $limitKg - $unit->judgedKg),
                'measured_tons' => $this->tons($unit->measuredKg),
                'judged_tons' => $this->tons($unit->judgedKg),
                'limit_tons' => $this->tons($limitKg),
                'note' => $unit->note,
            ];
            $groupReports[] = $report;

            if ($violated) {
                $sumGroupNeed += $excess;
                $groupNeeds[] = [
                    'group_id' => $unit->id,
                    'group_label' => $unit->kindLabel() . ' ' . $unit->axleRangeLabel(),
                    'need_kg' => $excess,
                    'need_tons' => $this->tons($excess),
                ];
                $violations[] = [
                    'code' => 'AXLE_GROUP_OVER_LIMIT',
                    'severity' => 'overload',
                    'scope' => 'axle_group:' . $unit->id,
                    'message' => sprintf(
                        '%s（%s，%s%s）认定轴荷 %s 吨，超过%s限值 %s 吨，超限 %s 吨。',
                        $unit->kindLabel(),
                        $unit->axleRangeLabel(),
                        $report['tire_label'],
                        $unit->driveAxleCount > 0 ? sprintf('，含 %d 根驱动轴', $unit->driveAxleCount) : '',
                        $this->tons($unit->judgedKg),
                        $unit->kindLabel(),
                        $this->tons($limitKg),
                        $this->tons($excess)
                    ),
                    'group_id' => $unit->id,
                    'excess_kg' => $excess,
                ];
            }
        }

        // 总重违规排在最前
        if ($totalViolated) {
            array_unshift($violations, [
                'code' => 'TOTAL_MASS_OVER_LIMIT',
                'severity' => 'overload',
                'scope' => 'total',
                'message' => sprintf(
                    '车货总重扣除称重允许误差后为 %s 吨，超过%s限值 %s 吨，超限 %s 吨。',
                    $this->tons($judgedTotal),
                    $totalRule['tier_key'] . '轴' . (
                        $vehicleType === 'train' ? '汽车列车' : '货车'
                    ),
                    $this->tons($totalLimit),
                    $this->tons($totalExcess)
                ),
                'excess_kg' => $totalExcess,
            ]);
        }

        // —— 步骤 5：最小卸载量测算 ——
        // 简化物理模型：卸载货物可从超限轴组对应货位移除，每卸载 1kg，
        // 总重与该轴组轴重各下降约 1kg（忽略轴荷转移）。
        //   总重约束需要卸载 eTotal；
        //   多个轴组各自超限需分别从对应货位卸载，组缺口之和为 sumGroupNeed；
        //   故最小总卸载量 U = max(eTotal, sumGroupNeed)。
        $requiredKg = max($totalExcess, $sumGroupNeed);
        $recommendKg = (int) ceil($requiredKg / 100) * 100; // 现场按 0.1 吨（100kg）向上取整
        if ($requiredKg === 0) {
            $recommendKg = 0;
        }

        $minUnload = [
            'required_kg' => $requiredKg,
            'required_tons' => $this->tons($requiredKg),
            'recommend_kg' => $recommendKg,
            'recommend_tons' => $this->tons($recommendKg),
            'rounding' => '建议卸载量向上取整至 0.1 吨',
            'total_limit_need_kg' => $totalExcess,
            'total_limit_need_tons' => $this->tons($totalExcess),
            'group_needs' => $groupNeeds,
            'sum_group_need_kg' => $sumGroupNeed,
            'sum_group_need_tons' => $this->tons($sumGroupNeed),
            'model_note' => '按“扣除称重允许误差后的认定重量”计算；假设卸载直接降低对应轴组轴重与总重，'
                . '实际轴荷随货物位置存在转移，应结合装载情况分轴位卸载，卸载后重新过称复检。',
        ];

        $isOverload = count($violations) > 0;
        $conclusion = $isOverload
            ? sprintf(
                '判定：超限。%s至少卸载 %s 吨（建议 %s 吨）后复检放行。',
                $this->violationSummary($violations),
                $this->tons($requiredKg),
                $this->tons($recommendKg)
            )
            : sprintf(
                '判定：合格。认定总重 %s 吨 / 限值 %s 吨，各轴组轴荷均在限值内，可放行。',
                $this->tons($judgedTotal),
                $this->tons($totalLimit)
            );

        return [
            'ok' => true,
            'verdict' => $isOverload ? 'OVERLOAD' : 'PASS',
            'is_overload' => $isOverload,
            'conclusion' => $conclusion,
            'rules_version' => $rules->version(),
            'checked_at' => date('c'),
            'vehicle' => [
                'plate' => $meta['plate'] ?? null,
                'station' => $meta['station'] ?? null,
                'vehicle_type' => $vehicleType,
                'vehicle_type_label' => self::VEHICLE_LABELS[$vehicleType] ?? $vehicleType,
                'axle_count' => count($axles),
                'tandem_gap_max_mm' => $rules->tandemGapMaxMm(),
            ],
            'scale_error' => [
                'rate' => $errorCfg['rate'],
                'fixed_kg' => $errorCfg['fixed_kg'],
                'total_allowance_kg' => $allowanceTotal,
                'total_allowance_tons' => $this->tons($allowanceTotal),
                'note' => '判定前已按配置从各轴实测轴重中扣除称重设备允许误差',
            ],
            'total_mass' => $totalMass,
            'axle_groups' => $groupReports,
            'violations' => $violations,
            'min_unload' => $minUnload,
            'warnings' => $warnings,
            'standard_references' => [
                '《超限运输车辆行驶公路管理规定》（交通运输部令2016年第62号，2021年第12号修正）车货总质量分档限值',
                'GB 1589—2016《汽车、挂车及汽车列车外廓尺寸、轴荷及质量限值》表3 轴荷限值（含驱动轴 11500kg、并装轴轴距分档）',
                '称重允许误差应按所用衡器检定规程/检定证书（如 JJG 539、JJG 907）配置',
            ],
            'disclaimer' => '本服务为按国家超限认定标准简化实现的判定辅助工具，执法以现行有效标准、经检定合格的称重设备及现场执法程序为准。',
        ];
    }

    /**
     * kg → 吨，保留 3 位小数（kg 精度）。
     */
    private function tons(int $kg): float
    {
        return round($kg / 1000, 3);
    }

    private function tireLabel(string $tire): string
    {
        switch ($tire) {
            case 'dual':
                return '每侧双轮胎';
            case 'single':
                return '每侧单轮胎';
            default:
                return '轮胎配置混装';
        }
    }

    private function violationSummary(array $violations): string
    {
        $codes = [];
        foreach ($violations as $v) {
            $codes[] = $v['code'] === 'TOTAL_MASS_OVER_LIMIT' ? '总重超限' : '轴荷超限';
        }
        return implode('、', array_unique($codes)) . '；';
    }

    private function supportedClassText(): string
    {
        $text = [];
        foreach (['truck' => '货车', 'train' => '汽车列车'] as $type => $label) {
            $map = RuleBook::defaultRules()['total_limits'][$type] ?? [];
            $tiers = [];
            foreach ($map as $axles => $limit) {
                $tiers[] = ($axles >= 6 ? '6轴及以上' : $axles . '轴') . ' ' . round(((int) $limit) / 1000) . 't';
            }
            $text[] = $label . '：' . implode('、', $tiers);
        }
        return implode('；', $text);
    }
}
