# 公路治超站 · 货车超限判定服务（PHP）

货车过称台后得到**各轴轴重**与**相邻轴距**，本服务按国家超限认定标准的简化口径完成：

1. **称重误差先扣除**——按衡器允许误差从实测轴重中扣减，得到认定重量再判定；
2. **轴距联轴识别**——相邻两轴轴距小于等于阈值（默认 1300mm）链式归并为**单轴 / 双联轴 / 三联轴**；
3. **总重分档校核**——车货总质量限值按**车辆类型（货车 / 汽车列车）+ 轴数**分档（18/25/31t 与 27/36/43/49t）；
4. **轴荷分档校核**——单轴、双联轴、三联轴各有轴荷限值，**驱动轴放宽**（单驱动轴双胎 10t → 11.5t）；
5. **卸载量测算**——对超限车辆算出**至少卸载多少吨**（精确 kg + 现场 0.1t 建议值），并给出分轴位卸载需求。

纯 PHP 8 零依赖实现，提供 HTTP JSON 服务、命令行工具、可视化演示台和 95 项自动化测试。

---

## 一、判定规则口径（简化国家标准）

数值集中在 [`config/rules.php`](config/rules.php)，可按站点执法口径/衡器检定证书覆盖。

### 1. 车货总质量限值（交通运输部令 2016 年第 62 号附件认定标准）

| 车辆类型 | 轴数 | 总质量限值 |
|---|---|---|
| 载货汽车（刚性单车 `truck`） | 二轴 | **18 t** |
| 载货汽车 | 三轴 | **25 t** |
| 载货汽车 | 四轴 | **31 t** |
| 汽车列车（`train`，牵引车+挂车） | 三轴 | **27 t** |
| 汽车列车 | 四轴 | **36 t** |
| 汽车列车 | 五轴 | **43 t** |
| 汽车列车 | 六轴及以上 | **49 t** |

> 五轴刚性货车等未列分档会返回 `UNSUPPORTED_VEHICLE_CLASS`，由站点按实际车型补充规则，而不是静默猜测。

### 2. 轴组轴荷限值（GB 1589—2016 表 3 的简化执法口径，单位 kg，轴组合计）

| 轴组 | 每侧单轮胎 | 每侧双轮胎（非驱动） | 每侧双轮胎（驱动） |
|---|---:|---:|---:|
| 单轴 | 7 000 | 10 000 | **11 500（驱动轴放宽）** |
| 双联轴（并装双轴） | 10 000 | **18 000** | 按组限值（可配置全面放宽模式） |
| 三联轴（并装三轴） | 15 000 | **24 000** | 按组限值（可配置全面放宽模式） |

- **联轴判定**：相邻轴轴距 `≤ tandem_gap_max_mm`（默认 **1300mm**，含边界）即归并；连续满足则链式成组（两个 1300mm 间隙 → 三联轴）。阈值可按地方口径改为 1400mm。
- **驱动轴放宽**默认 `single_only`：单驱动轴·每侧双胎适用 GB 1589 的 **11500kg**；也可设 `per_drive_axle`，对轴组内每根驱动轴在组限值上 +1500kg（如双驱动联轴 18t + 2×1.5t = 21t）。
- 可选 `group_limit_mode = gb1589_bands`：直接按 GB 1589—2016 表 3 的**轴距分档**取限值——二轴组 `<1000`→11.5t、`1000~1300`→16t、`1300~1800`→18t；三轴组 `≤1300`→21t、`1300~1400`→24t（多间隙取最严档）。

### 3. 称重设备允许误差（先扣除）

```
允许误差(kg) = round(实测轴重 × error_rate) + error_fixed_kg
认定轴重(kg) = 实测轴重 − 允许误差
```

默认 `error_rate = 0.01`（1% 简化裕度）。**生产部署必须按本站称重设备检定规程/检定证书的最大允许误差配置**（如 JJG 539 数字指示秤、JJG 907 动态汽车衡），可在 `config/rules.php` 或单次请求中设置。

### 4. 最小卸载量模型

所有判定与缺口都基于**扣除误差后的认定重量**：

- 总重缺口 `eTotal = max(0, 认定总重 − 总限)`；
- 每个超限轴组缺口 `eG = max(0, 认定组轴重 − 组限)`；
- 简化假设卸载货物可从超限轴组对应货位移除、每卸 1kg 总重与该组轴重各降 1kg，则

```
至少卸载 U = max(eTotal, Σ eG)
```

- `required_*` 为精确值（kg / 吨，3 位小数）；`recommend_tons` 为现场可执行的**向上取整到 0.1t** 建议值；
- 响应同时给出每个超限轴组的分位卸载需求；实际轴荷随货物位置转移，需分轴位卸载后**重新过称复检**。

---

## 二、目录结构

```
workspace/
├── config/rules.php               # 规则表：总重分档/轴荷限值/误差/阈值（唯一事实来源）
├── src/
│   ├── bootstrap.php              # 常量 + ZhiChao\ PSR-4 自动加载（无需 composer install）
│   ├── Axle.php                   # 车轴值对象（轴重/轴距/轮胎/驱动）
│   ├── AxleGroup.php              # 轴组（单/双/三联）与汇总
│   ├── AxleGrouper.php            # 轴距阈值链式分组
│   ├── WeightAdjuster.php         # 称重允许误差扣除
│   ├── RuleBook.php               # 规则加载/覆盖 + 限值解析（含驱动放宽、GB 分档）
│   ├── OverloadDetector.php       # 判定流水线 + 报告组装 + 卸载量测算
│   ├── OverloadService.php        # 输入规范化/别名/校验门面
│   └── ValidationException.php    # 校验异常（错误码 + 明细）
├── public/
│   ├── index.php                  # HTTP JSON API 入口
│   └── index.html                 # 可视化判定演示台（原生 JS，零依赖）
├── bin/check.php                  # 命令行工具（中文报告 / --json）
├── tests/run_tests.php            # 95 项断言测试（零依赖）
├── examples/                      # 4 个可直接使用的载荷样例
│   ├── sample-6axle-total-overload.json   # 六轴列车总重超限 → 卸 0.995t（建议1.0t）
│   ├── sample-3axle-axle-overload.json    # 三轴货车总重+双联轴双超限 → 卸 1.404t（建议1.5t）
│   ├── sample-pass.json                   # 合规六轴列车 → PASS
│   └── sample-2axle-drive-relax.json      # 11.2t 驱动轴：放宽后合格
├── composer.json                  # 可选 PSR-4 自动加载（无第三方依赖）
└── README.md
```

## 三、运行方式

环境要求：**PHP ≥ 8.0**（开发机已验证 PHP 8.5），无需任何扩展和第三方包。

### 1. 跑测试

```bash
php tests/run_tests.php
# 测试结果：95 通过，0 失败
```

### 2. 命令行判定

```bash
# 不带参数：依次跑 examples/ 全部示例，打印中文报告
php bin/check.php

# 判定指定载荷
php bin/check.php examples/sample-6axle-total-overload.json

# 输出原始 JSON（可接 jq / 执法系统）
php bin/check.php examples/sample-3axle-axle-overload.json --json
```

### 3. 启动 HTTP 服务 + 演示台

```bash
php -S 127.0.0.1:8765 -t public
```

- 浏览器打开 <http://127.0.0.1:8765/index.html> 使用可视化判定台（载入示例、查看明细表与 JSON）；
- API：`POST http://127.0.0.1:8765/index.php`，`Content-Type: application/json`，body 为载荷 JSON。

> 注意：8765 等常用端口可能被本机其他服务占用，换端口即可，如 `php -S 127.0.0.1:38765 -t public`。

生产部署：将 `public/` 作为 DocumentRoot，用 Nginx + PHP-FPM 或 Apache + PHP 处理 `index.php`；`config/`、`src/`、`bin/` 置于 Web 根之外更安全（本仓库结构已支持）。

### 4. 调用示例

```bash
curl -s -X POST http://127.0.0.1:8765/index.php \
  -H 'Content-Type: application/json' \
  --data @examples/sample-6axle-total-overload.json | jq .verdict,.min_unload
```

## 四、API 契约

### 请求体

| 字段 | 类型 | 必填 | 说明 |
|---|---|---|---|
| `vehicle_type` | string | 是 | `truck` 货车/单车；`train` 汽车列车。兼容中文别名 `货车`/`汽车列车`/`半挂列车` 等 |
| `axles` | array | 是 | 轴数组，按车辆从前到后排列，至少 1 根 |
| `axles[].load_kg` | number | 是 | 该轴实测轴重（kg，台秤原始读数，非负）。兼容 `load`/`axle_load_kg` |
| `axles[].wheelbase_mm` | number\|null | 否 | **本轴到下一相邻轴**的轴距（mm）；末轴省略或 null。兼容 `gap_mm`/`wheelbase` |
| `axles[].position_mm` | number | 否 | 纵向位置；所有轴都给时按位置排序并自动重算轴距 |
| `axles[].tire` | string | 否 | `dual` 每侧双轮胎（默认）/ `single` 每侧单轮胎；兼容 `双胎`/`单胎` |
| `axles[].is_drive` | bool | 否 | 是否驱动轴，默认 false；兼容 `drive` 与中文 `是` |
| `plate` / `station` | string | 否 | 车牌/站点，仅回显 |
| `error_rate` | number | 否 | 覆盖误差率（0~0.2），默认取规则文件 0.01 |
| `error_fixed_kg` | number | 否 | 覆盖固定误差（kg） |
| `tandem_gap_max_mm` | int | 否 | 覆盖联轴轴距阈值（mm） |
| `drive_relax_mode` | string | 否 | `single_only`（默认）/ `per_drive_axle` / `none` |
| `group_limit_mode` | string | 否 | `flat`（默认简化表）/ `gb1589_bands`（GB 轴距分档） |
| `rules` | object | 否 | 对 `config/rules.php` 的递归覆盖（站点深度定制） |

### 成功响应（HTTP 200，节选）

```json
{
  "ok": true,
  "verdict": "OVERLOAD",
  "is_overload": true,
  "conclusion": "判定：超限。总重超限；至少卸载 0.995 吨（建议 1.0 吨）后复检放行。",
  "rules_version": "zhichao-simplified-2026.1",
  "vehicle": { "vehicle_type": "train", "axle_count": 6, "tandem_gap_max_mm": 1300 },
  "scale_error": { "rate": 0.01, "total_allowance_kg": 505 },
  "total_mass": {
    "measured_kg": 50500, "allowance_kg": 505, "judged_kg": 49995,
    "limit_kg": 49000, "violated": true, "excess_kg": 995,
    "basis": "六轴及以上汽车列车车货总质量限值 49t（……62号……）"
  },
  "axle_groups": [
    { "group_id": "G1", "kind": "single", "axle_range": "第1轴", "judged_kg": 8217,
      "limit_kg": 10000, "violated": false, "basis": "……" },
    { "group_id": "G2", "kind": "dual", "axle_range": "第2~3轴", "drive_relaxed": false,
      "judged_kg": 17820, "limit_kg": 18000, "violated": false },
    { "group_id": "G3", "kind": "tri", "axle_range": "第4~6轴", "judged_kg": 23958,
      "limit_kg": 24000, "violated": false }
  ],
  "violations": [
    { "code": "TOTAL_MASS_OVER_LIMIT", "scope": "total", "message": "……超限 0.995 吨。", "excess_kg": 995 }
  ],
  "min_unload": {
    "required_kg": 995, "required_tons": 0.995,
    "recommend_kg": 1000, "recommend_tons": 1.0,
    "total_limit_need_kg": 995,
    "group_needs": []
  },
  "warnings": [],
  "standard_references": [ "……62号令……", "GB 1589—2016 表3……" ]
}
```

合格时 `verdict = "PASS"`、`violations = []`、`min_unload.required_kg = 0`，总重/轴组项带 `margin_kg` 余量。

### 错误响应

| HTTP | `error.code` | 含义 |
|---|---|---|
| 400 | `BAD_REQUEST` | 请求体不是合法 JSON |
| 405 | `METHOD_NOT_ALLOWED` | 非 GET/POST |
| 422 | `VALIDATION_ERROR` | 字段缺失/非法（`errors` 数组含逐条原因） |
| 422 | `UNSUPPORTED_VEHICLE_CLASS` | 车型+轴数不在简化分档表（错误信息列出全部支持分档） |
| 500 | `INTERNAL_ERROR` | 服务端异常 |

## 五、接入治超站系统的建议

- 台秤/轴重仪数据经采集网关组装成上述 JSON 调用本服务；若设备只给整车总重而无分轴数据，可只传一根“虚拟轴”或扩展 `total_only` 模式（当前以分轴数据为输入前提）。
- `rules_version`、每项 `basis` 条文、原始实测值/扣除量/认定值均在报告中留痕，可直接写入执法文书或对接治超平台。
- 误差率、联轴阈值、各档限值应由站点法治/计量部门按现行标准与衡器检定结果核定后固化到 `config/rules.php`（或由配置中心下发 `rules` 覆盖），不要在代码里硬编码现场口径。
- 卸载建议是**辅助测算**：现场以卸载后复检过称结果为准；本服务不替代执法人员判定与法定程序。

## 六、标准依据与免责

- [《超限运输车辆行驶公路管理规定》（交通运输部令 2016 年第 62 号，2021 年第 12 号令修正）· 中国政府网](https://www.gov.cn/gongbao/content/2016/content_5120703.htm)
- [GB 1589—2016《汽车、挂车及汽车列车外廓尺寸、轴荷及质量限值》· 工业和信息化部 PDF](https://www.miit.gov.cn/n1146290/n1146402/n1146440/c5176849/part/5176853.pdf)（已核对表 3 轴荷限值与轴距分档、表 4 总质量限值）

本项目是按上述国家标准做的**简化实现**（如单胎轴档、地方联轴阈值差异、空气悬架/宽胎/大件运输等特殊条款未全部展开），适用于教学、演示与治超系统原型；正式执法请以现行有效标准、经检定合格的称重设备和法定执法程序为准。
