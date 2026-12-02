<?php

declare(strict_types=1);

namespace ZhiChao;

/**
 * 超限判定服务门面：负责外部输入（JSON 数组）的规范化、校验与规则覆盖，
 * 然后委托 OverloadDetector 执行判定。HTTP 入口、CLI、测试都调用它。
 *
 * 典型输入：
 * {
 *   "plate": "京A12345",
 *   "vehicle_type": "train",          // truck=货车单车 | train=汽车列车（也接受中文别名）
 *   "axles": [
 *     {"load_kg": 8300, "wheelbase_mm": 4200, "tire": "dual", "is_drive": false},
 *     {"load_kg": 9000, "wheelbase_mm": 1300, "tire": "dual", "is_drive": true}
 *   ],
 *   "error_rate": 0.01,               // 可选，覆盖称重误差率
 *   "tandem_gap_max_mm": 1300,        // 可选，覆盖联轴轴距阈值
 *   "group_limit_mode": "flat"        // 可选 flat | gb1589_bands
 * }
 */
class OverloadService
{
    /** 车辆类型别名 → 标准代码 */
    private const VEHICLE_TYPE_ALIASES = [
        'truck' => 'truck',
        'goods_truck' => 'truck',
        'cargo_truck' => 'truck',
        'lorry' => 'truck',
        '货车' => 'truck',
        '载货汽车' => 'truck',
        '载货车辆' => 'truck',
        '单车' => 'truck',
        '刚性货车' => 'truck',
        'train' => 'train',
        'road_train' => 'train',
        'tractor_trailer' => 'train',
        'semi_trailer' => 'train',
        'semi' => 'train',
        '汽车列车' => 'train',
        '列车' => 'train',
        '半挂列车' => 'train',
        '半挂汽车列车' => 'train',
        '牵引车挂车' => 'train',
    ];

    /** 轮胎配置别名 → 标准代码 */
    private const TIRE_ALIASES = [
        'dual' => 'dual',
        'dual_tire' => 'dual',
        'double' => 'dual',
        'double_tire' => 'dual',
        '双胎' => 'dual',
        '双轮胎' => 'dual',
        '每侧双轮胎' => 'dual',
        '并装双轮' => 'dual',
        'single' => 'single',
        'single_tire' => 'single',
        '单胎' => 'single',
        '单轮胎' => 'single',
        '每侧单轮胎' => 'single',
    ];

    /**
     * 执行判定。
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     * @throws ValidationException
     */
    public function check(array $input): array
    {
        $errors = [];

        // —— 车辆类型 ——
        $rawType = $input['vehicle_type'] ?? 'truck';
        if (!is_string($rawType) && !is_int($rawType)) {
            $errors[] = 'vehicle_type 必须是字符串：truck（货车）或 train（汽车列车）。';
            $vehicleType = null;
        } else {
            $key = strtolower(trim((string) $rawType));
            $vehicleType = self::VEHICLE_TYPE_ALIASES[$key] ?? null;
            if ($vehicleType === null) {
                $errors[] = sprintf(
                    'vehicle_type 无法识别：%s；支持 truck（货车/单车）或 train（汽车列车/半挂列车）。',
                    (string) $rawType
                );
            }
        }

        // —— 规则覆盖 ——
        $overrides = $this->buildRuleOverrides($input, $errors);
        $rules = RuleBook::default()->merged($overrides);

        // —— 轴数据 ——
        $rawAxles = $input['axles'] ?? null;
        $axles = [];
        if (!is_array($rawAxles) || count($rawAxles) === 0) {
            $errors[] = 'axles 必须是非空数组，每个元素包含一根轴的 load_kg（轴重，kg）与 wheelbase_mm（到下一轴轴距，mm）。';
        } else {
            $axles = $this->parseAxles($rawAxles, $errors);
        }

        if ($errors !== []) {
            throw new ValidationException(
                'VALIDATION_ERROR',
                '输入数据校验失败，共 ' . count($errors) . ' 个问题。',
                $errors
            );
        }

        /** @var string $vehicleType */
        $meta = [
            'plate' => isset($input['plate']) ? trim((string) $input['plate']) : null,
            'station' => isset($input['station']) ? trim((string) $input['station']) : null,
        ];

        return (new OverloadDetector())->evaluate($rules, $vehicleType, $axles, $meta);
    }

    /**
     * 把请求中的规则类字段转换为规则覆盖数组。
     *
     * @param array<string,mixed> $input
     * @param string[]            $errors 引用收集校验错误
     * @return array<string,mixed>
     */
    private function buildRuleOverrides(array $input, array &$errors): array
    {
        $overrides = [];

        if (isset($input['rules']) && is_array($input['rules'])) {
            $overrides = array_replace_recursive($overrides, $input['rules']);
        }

        if (isset($input['tandem_gap_max_mm'])) {
            $gap = $input['tandem_gap_max_mm'];
            if (!is_numeric($gap) || (int) $gap <= 0) {
                $errors[] = 'tandem_gap_max_mm 必须是正整数（毫米）。';
            } else {
                $overrides['tandem_gap_max_mm'] = (int) $gap;
            }
        }

        $scaleError = [];
        if (isset($input['error_rate'])) {
            $rate = $input['error_rate'];
            if (!is_numeric($rate) || (float) $rate < 0 || (float) $rate > 0.2) {
                $errors[] = 'error_rate 必须是 0~0.2 之间的小数（如 0.01 表示 1%）。';
            } else {
                $scaleError['rate'] = (float) $rate;
            }
        }
        if (isset($input['error_fixed_kg'])) {
            $fixed = $input['error_fixed_kg'];
            if (!is_numeric($fixed) || (float) $fixed < 0) {
                $errors[] = 'error_fixed_kg 必须是非负数（kg）。';
            } else {
                $scaleError['fixed_kg'] = (int) round((float) $fixed);
            }
        }
        if ($scaleError !== []) {
            $overrides['scale_error'] = $scaleError;
        }

        if (isset($input['drive_relax_mode'])) {
            $mode = (string) $input['drive_relax_mode'];
            if (!in_array($mode, ['single_only', 'per_drive_axle', 'none'], true)) {
                $errors[] = 'drive_relax_mode 必须是 single_only / per_drive_axle / none。';
            } else {
                $overrides['drive_relax_mode'] = $mode;
            }
        }

        if (isset($input['group_limit_mode'])) {
            $mode = (string) $input['group_limit_mode'];
            if (!in_array($mode, ['flat', 'gb1589_bands'], true)) {
                $errors[] = 'group_limit_mode 必须是 flat 或 gb1589_bands。';
            } else {
                $overrides['group_limit_mode'] = $mode;
            }
        }

        return $overrides;
    }

    /**
     * 解析并校验轴数组。
     *
     * @param mixed   $rawAxles
     * @param string[] $errors
     * @return Axle[]
     */
    private function parseAxles($rawAxles, array &$errors): array
    {
        $axles = [];
        $allHavePosition = true;

        foreach ($rawAxles as $i => $row) {
            $idx = $i + 1;
            if (!is_array($row)) {
                $errors[] = sprintf('第 %d 根轴数据必须是对象。', $idx);
                $allHavePosition = false;
                continue;
            }

            // 轴重：兼容 load_kg / load / axle_load_kg
            $loadRaw = $row['load_kg'] ?? ($row['load'] ?? ($row['axle_load_kg'] ?? null));
            if ($loadRaw === null || !is_numeric($loadRaw) || (float) $loadRaw < 0) {
                $errors[] = sprintf('第 %d 轴 load_kg（实测轴重，kg）缺失或不是非负数字。', $idx);
                $loadKg = 0;
            } else {
                $loadKg = (int) round((float) $loadRaw);
            }

            // 轴距：兼容 wheelbase_mm / gap_mm / wheelbase（本轴到下一轴）
            $wbRaw = $row['wheelbase_mm'] ?? ($row['gap_mm'] ?? ($row['wheelbase'] ?? null));
            $wheelbaseMm = null;
            if ($wbRaw !== null) {
                if (!is_numeric($wbRaw) || (float) $wbRaw < 0) {
                    $errors[] = sprintf('第 %d 轴 wheelbase_mm（到下一轴轴距，mm）必须是非负数字。', $idx);
                } else {
                    $wheelbaseMm = (int) round((float) $wbRaw);
                }
            }

            // 轮胎配置
            $tireRaw = $row['tire'] ?? ($row['tire_type'] ?? 'dual');
            $tireKey = strtolower(trim((string) $tireRaw));
            $tire = self::TIRE_ALIASES[$tireKey] ?? null;
            if ($tire === null) {
                // 中文别名未做小写转换的兜底
                $tire = self::TIRE_ALIASES[trim((string) $tireRaw)] ?? 'dual';
                if (!isset(self::TIRE_ALIASES[trim((string) $tireRaw)])) {
                    $errors[] = sprintf('第 %d 轴 tire 无法识别：%s（支持 dual 每侧双轮胎 / single 每侧单轮胎）。', $idx, (string) $tireRaw);
                }
            }

            $isDrive = $this->parseBool($row['is_drive'] ?? ($row['drive'] ?? false));

            $positionMm = null;
            if (isset($row['position_mm']) && is_numeric($row['position_mm'])) {
                $positionMm = (int) round((float) $row['position_mm']);
            } else {
                $allHavePosition = false;
            }

            $axles[] = new Axle($idx, $loadKg, $wheelbaseMm, $tire, $isDrive, $positionMm);
        }

        // 若所有轴都给了纵向位置，则按位置排序并以位置差重算相邻轴距（位置数据更权威）
        if ($allHavePosition && count($axles) > 0) {
            usort($axles, static function (Axle $a, Axle $b): int {
                return $a->positionMm <=> $b->positionMm;
            });
            foreach ($axles as $i => $axle) {
                $axle->index = $i + 1;
                if ($i < count($axles) - 1) {
                    $axle->wheelbaseMm = $axles[$i + 1]->positionMm - $axle->positionMm;
                } else {
                    $axle->wheelbaseMm = null;
                }
            }
        }

        return $axles;
    }

    /**
     * 宽松解析布尔值（true/false、1/0、"true"/"是" 等）。
     *
     * @param mixed $value
     */
    private function parseBool($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value === 1;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['true', '1', 'yes', 'y', 'on', '是', '驱动', '驱动轴'], true);
        }
        return false;
    }
}
