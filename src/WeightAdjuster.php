<?php

declare(strict_types=1);

namespace ZhiChao;

/**
 * 称重设备允许误差扣除器。
 *
 * 治超认定采取“就低不就高”的保守口径：衡器读数可能因最大允许误差偏高，
 * 判定前先从实测轴重中扣除允许误差，得到认定轴重：
 *
 *   allowance(kg) = round(实测轴重 * rate) + fixed_kg
 *   judged(kg)    = max(0, 实测轴重 - allowance)
 *
 * rate/fixed 由站点按所用称重设备的检定证书配置（规则文件默认 1%）。
 */
class WeightAdjuster
{
    /**
     * 对单根轴施加误差扣除，结果直接写回 Axle 的 allowanceKg/judgedKg。
     */
    public function apply(Axle $axle, float $rate, int $fixedKg): void
    {
        $allowance = (int) round($axle->loadKg * $rate);
        $allowance += $fixedKg;

        // 配置异常时的兜底：扣除量不得超过实测重量本身
        if ($allowance < 0) {
            $allowance = 0;
        }
        if ($allowance > $axle->loadKg) {
            $allowance = $axle->loadKg;
        }

        $axle->allowanceKg = $allowance;
        $axle->judgedKg = $axle->loadKg - $allowance;
    }

    /**
     * 纯函数式计算，便于测试。
     *
     * @return array{measured_kg:int,allowance_kg:int,judged_kg:int}
     */
    public function calculate(int $measuredKg, float $rate, int $fixedKg): array
    {
        $allowance = (int) round($measuredKg * $rate) + $fixedKg;
        $allowance = max(0, min($allowance, $measuredKg));

        return [
            'measured_kg' => $measuredKg,
            'allowance_kg' => $allowance,
            'judged_kg' => $measuredKg - $allowance,
        ];
    }
}
