<?php

declare(strict_types=1);

namespace ZhiChao;

/**
 * 轴组划分器：相邻两轴轴距 <= 阈值时归并为联轴组。
 *
 * 采用“链式归并”：从当前轴出发，只要它与后一轴的轴距不超过阈值就并入，
 * 继续向后判断；遇到大于阈值或缺少轴距数据即断开。
 * 因此连续 2 根近距轴 → 双联轴，连续 3 根 → 三联轴。
 */
class AxleGrouper
{
    /** @var string[] 划分过程中的告警（如缺少轴距） */
    public $warnings = [];

    /**
     * @param Axle[] $axles 已按从前到后排序、index 连续的轴
     * @param int    $gapMaxMm 联轴判定轴距上限（mm，含边界）
     * @return AxleGroup[]
     */
    public function group(array $axles, int $gapMaxMm): array
    {
        $groups = [];
        $n = count($axles);
        $i = 0;
        $groupNo = 0;

        while ($i < $n) {
            $j = $i;
            while ($j < $n - 1) {
                $gap = $axles[$j]->wheelbaseMm;
                if ($gap === null) {
                    $this->warnings[] = sprintf(
                        '第 %d 轴缺少到下一轴的轴距数据，无法确认联轴关系，按独立轴断开处理。',
                        $axles[$j]->index
                    );
                    break;
                }
                if ($gap <= $gapMaxMm) {
                    $j++;
                    continue;
                }
                break;
            }

            $members = array_slice($axles, $i, $j - $i + 1);
            $size = count($members);
            $kind = $size === 1 ? 'single' : ($size === 2 ? 'dual' : ($size === 3 ? 'tri' : 'multi'));

            $groupNo++;
            $groups[] = new AxleGroup('G' . $groupNo, $kind, $members);

            $i = $j + 1;
        }

        return $groups;
    }
}
