<?php

declare(strict_types=1);

namespace ZhiChao;

/**
 * 轴组：按轴距阈值把相邻轴归并后的校核单元。
 * kind：single 单轴 / dual 双联轴 / tri 三联轴 / multi 超过三联的罕见连锁轴组
 * （multi 在判定时会降级为逐单轴校核并给出警告）。
 */
class AxleGroup
{
    /** @var string 组编号，如 G1、G2；multi 拆分出的单轴单元为 G1-A2 */
    public $id;

    /** @var string */
    public $kind;

    /** @var Axle[] */
    public $axles;

    /** @var string 组内轮胎配置：dual / single / mixed（混装时取更严限值） */
    public $tire;

    /** @var int 组内驱动轴数量 */
    public $driveAxleCount;

    /** @var int 实测组轴重合计（kg） */
    public $measuredKg;

    /** @var int 扣除误差后认定组轴重合计（kg） */
    public $judgedKg = 0;

    /** @var int 组内扣除误差合计（kg） */
    public $allowanceKg = 0;

    /** @var string|null 备注（如 multi 拆分说明） */
    public $note = null;

    /**
     * @param string  $id
     * @param string  $kind
     * @param Axle[]  $axles
     */
    public function __construct(string $id, string $kind, array $axles)
    {
        $this->id = $id;
        $this->kind = $kind;
        $this->axles = $axles;

        $tires = [];
        $driveCount = 0;
        $measured = 0;
        foreach ($axles as $axle) {
            $tires[$axle->tire] = true;
            if ($axle->isDrive) {
                $driveCount++;
            }
            $measured += $axle->loadKg;
        }
        $this->tire = count($tires) === 1 ? (string) array_key_first($tires) : 'mixed';
        $this->driveAxleCount = $driveCount;
        $this->measuredKg = $measured;
    }

    /**
     * 误差扣除完成后汇总认定重量。
     */
    public function recalcAdjusted(): void
    {
        $judged = 0;
        $allowance = 0;
        foreach ($this->axles as $axle) {
            $judged += $axle->judgedKg;
            $allowance += $axle->allowanceKg;
        }
        $this->judgedKg = $judged;
        $this->allowanceKg = $allowance;
    }

    /**
     * 组内各相邻轴间隙（mm），顺序与轴一致；末轴无后续间隙。
     *
     * @return int[]
     */
    public function gaps(): array
    {
        $gaps = [];
        $count = count($this->axles);
        for ($i = 0; $i < $count - 1; $i++) {
            $gap = $this->axles[$i]->wheelbaseMm;
            if ($gap !== null) {
                $gaps[] = $gap;
            }
        }
        return $gaps;
    }

    /**
     * 轴序号区间文本，如 “1” 或 “2~3”。
     */
    public function axleRangeLabel(): string
    {
        $indexes = array_map(static function (Axle $a): int {
            return $a->index;
        }, $this->axles);
        if (count($indexes) === 1) {
            return '第' . $indexes[0] . '轴';
        }
        return '第' . $indexes[0] . '~' . $indexes[count($indexes) - 1] . '轴';
    }

    public function kindLabel(): string
    {
        switch ($this->kind) {
            case 'single':
                return '单轴';
            case 'dual':
                return '双联轴';
            case 'tri':
                return '三联轴';
            default:
                return '多轴组';
        }
    }
}
