<?php

declare(strict_types=1);

namespace ZhiChao;

/**
 * 一根车轴的称重数据（过称台后得到的轴重与轴距信息）。
 *
 * 输入约定：轴按车辆从前到后顺序排列，index 从 1 开始；
 * wheelbaseMm 为“本轴与下一相邻轴”的轴距（毫米），最后一轴为 null。
 */
class Axle
{
    /** @var int 轴序号（1 起，前→后） */
    public $index;

    /** @var int 实测轴重（kg，称重设备原始读数） */
    public $loadKg;

    /** @var int|null 到下一相邻轴的轴距（mm）；末轴为 null */
    public $wheelbaseMm;

    /** @var string 轮胎配置：dual=每侧双轮胎，single=每侧单轮胎 */
    public $tire;

    /** @var bool 是否驱动轴 */
    public $isDrive;

    /** @var int|null 可选：纵向位置（mm），提供全部轴时可自动推导轴距 */
    public $positionMm;

    /** @var int 扣除设备允许误差后的认定轴重（kg） */
    public $judgedKg = 0;

    /** @var int 本轴扣除的允许误差量（kg） */
    public $allowanceKg = 0;

    public function __construct(
        int $index,
        int $loadKg,
        ?int $wheelbaseMm = null,
        string $tire = 'dual',
        bool $isDrive = false,
        ?int $positionMm = null
    ) {
        $this->index = $index;
        $this->loadKg = $loadKg;
        $this->wheelbaseMm = $wheelbaseMm;
        $this->tire = $tire === 'single' ? 'single' : 'dual';
        $this->isDrive = $isDrive;
        $this->positionMm = $positionMm;
        $this->judgedKg = $loadKg;
    }
}
