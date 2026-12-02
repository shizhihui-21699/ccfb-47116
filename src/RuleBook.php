<?php

declare(strict_types=1);

namespace ZhiChao;

/**
 * 规则簿：加载 config/rules.php，支持请求级覆盖与限值解析。
 *
 * 职责：
 *  - 总重限值按 车辆类型 + 轴数 分档查询（6 轴及以上归 6 档）；
 *  - 轴组限值按 组类型 + 轮胎配置 查询，并处理驱动轴放宽；
 *  - 可选 GB1589 轴距分档精确模式。
 */
class RuleBook
{
    /** @var array<string,mixed> */
    private $rules;

    /**
     * @param array<string,mixed> $rules
     */
    public function __construct(array $rules)
    {
        $this->rules = $rules;
    }

    /**
     * 从 config/rules.php 加载默认规则。
     */
    public static function defaultRules(): array
    {
        /** @var array<string,mixed> $rules */
        $rules = require ZHICHAO_CONFIG_FILE;
        return $rules;
    }

    public static function default(): self
    {
        return new self(self::defaultRules());
    }

    /**
     * 用覆盖配置递归合并出新规则簿（不修改当前实例）。
     *
     * @param array<string,mixed> $overrides
     */
    public function merged(array $overrides): self
    {
        if ($overrides === []) {
            return $this;
        }
        return new self(array_replace_recursive($this->rules, $overrides));
    }

    /**
     * @return array<string,mixed>
     */
    public function all(): array
    {
        return $this->rules;
    }

    public function version(): string
    {
        return (string) ($this->rules['rules_version'] ?? 'unknown');
    }

    public function tandemGapMaxMm(): int
    {
        return (int) ($this->rules['tandem_gap_max_mm'] ?? 1300);
    }

    /**
     * @return array{rate:float,fixed_kg:int}
     */
    public function scaleError(): array
    {
        $cfg = $this->rules['scale_error'] ?? [];
        return [
            'rate' => (float) ($cfg['rate'] ?? 0.0),
            'fixed_kg' => (int) ($cfg['fixed_kg'] ?? 0),
        ];
    }

    /**
     * 查询车货总质量限值。
     *
     * @return array{limit_kg:int,basis:string}|null 无对应分档（如五轴刚性货车）时返回 null
     */
    public function totalLimit(string $vehicleType, int $axleCount): ?array
    {
        $maps = $this->rules['total_limits'] ?? [];
        $map = $maps[$vehicleType] ?? null;
        if (!is_array($map)) {
            return null;
        }
        $key = $axleCount >= 6 ? 6 : $axleCount;
        if (!isset($map[$key])) {
            return null;
        }
        $basisMap = $this->rules['total_limit_basis'] ?? [];
        $basis = $basisMap[$vehicleType . ':' . $key] ?? '';

        return [
            'limit_kg' => (int) $map[$key],
            'basis' => (string) $basis,
            'tier_key' => $key,
        ];
    }

    /**
     * 解析一个轴组适用的轴荷限值。
     *
     * @return array{limit_kg:int|null,basis:string,mode:string,drive_relaxed:bool,warning?:string}
     */
    public function resolveGroupLimit(AxleGroup $group): array
    {
        $mode = (string) ($this->rules['group_limit_mode'] ?? 'flat');

        // 模式一：GB1589 表3 轴距分档（仅对双联轴/三联轴有定义）
        if ($mode === 'gb1589_bands' && ($group->kind === 'dual' || $group->kind === 'tri')) {
            $bands = $this->rules['gb1589_band_limits'][$group->kind] ?? [];
            $gaps = $group->gaps();
            $picked = null;
            foreach ($gaps as $gap) {
                $band = null;
                foreach ($bands as $row) {
                    if ($gap <= (int) $row['max_gap_mm']) {
                        $band = $row;
                        break;
                    }
                }
                if ($band === null) {
                    return [
                        'limit_kg' => null,
                        'basis' => '',
                        'mode' => $mode,
                        'drive_relaxed' => false,
                        'warning' => sprintf('轴组 %s 轴距 %dmm 超出 GB1589 表3 分档范围，无法按分档取限值。', $group->id, $gap),
                    ];
                }
                // 多间隙取最严（限值最小）档位
                if ($picked === null || (int) $band['limit_kg'] < (int) $picked['limit_kg']) {
                    $picked = $band;
                }
            }
            if ($picked !== null) {
                return [
                    'limit_kg' => (int) $picked['limit_kg'],
                    'basis' => (string) $picked['basis'] . '（组内多间隙按最严档位）',
                    'mode' => $mode,
                    'drive_relaxed' => false,
                ];
            }
        }

        // 模式二：简化分组表
        $table = $this->rules['group_limits'] ?? [];
        $kindTable = $table[$group->kind] ?? null;
        if (!is_array($kindTable)) {
            return [
                'limit_kg' => null,
                'basis' => '',
                'mode' => 'flat',
                'drive_relaxed' => false,
                'warning' => sprintf('轴组类型 %s 无简化限值表，已跳过轴荷校核。', $group->kind),
            ];
        }

        $cell = $kindTable[$group->tire] ?? null;
        if ($cell === null && $group->tire === 'mixed') {
            // 轮胎混装：取该组类型下两种轮胎配置中更严（更小）的限值
            $limits = [];
            foreach ($kindTable as $row) {
                $limits[] = (int) $row['limit_kg'];
            }
            $limit = min($limits);
            $basis = '组内轮胎配置混装，按更严轮胎档限值 ' . $limit . 'kg 校核';
        } elseif (is_array($cell)) {
            $limit = (int) $cell['limit_kg'];
            $basis = (string) $cell['basis'];
        } else {
            return [
                'limit_kg' => null,
                'basis' => '',
                'mode' => 'flat',
                'drive_relaxed' => false,
                'warning' => sprintf('轴组 %s（%s/%s）无对应轴荷限值。', $group->id, $group->kind, $group->tire),
            ];
        }

        $driveRelaxed = false;
        $driveMode = (string) ($this->rules['drive_relax_mode'] ?? 'single_only');

        if ($driveMode === 'single_only'
            && $group->kind === 'single'
            && $group->tire === 'dual'
            && $group->driveAxleCount > 0
        ) {
            // GB1589 表3：单轴每侧双轮胎，驱动轴 11500kg（非驱动 10000kg）
            $limit = (int) $this->rules['single_drive_dual_limit_kg'];
            $basis = '单驱动轴·每侧双轮胎 轴荷限值放宽至 11.5t（GB 1589—2016 表3：驱动轴 11500kg）';
            $driveRelaxed = true;
        } elseif ($driveMode === 'per_drive_axle' && $group->driveAxleCount > 0) {
            $bonusPerAxle = (int) ($this->rules['drive_bonus_per_axle_kg'] ?? 1500);
            $bonus = $group->driveAxleCount * $bonusPerAxle;
            $limit += $bonus;
            $basis .= sprintf('；驱动轴放宽：组内 %d 根驱动轴，每根 +%dkg，合计 +%dkg', $group->driveAxleCount, $bonusPerAxle, $bonus);
            $driveRelaxed = true;
        }

        return [
            'limit_kg' => $limit,
            'basis' => $basis,
            'mode' => 'flat',
            'drive_relaxed' => $driveRelaxed,
        ];
    }
}
