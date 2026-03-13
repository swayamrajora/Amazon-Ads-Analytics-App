<?php
session_start();

if (!isset($_SESSION['user'])) {
    header('Location:index.php');
    exit;
}

include 'config/db.php';

ensureMonthlyAdsCategoryColumn($conn);

function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function validDataFilter(): string
{
    return "COALESCE(sku, '') <> 'sku'
        AND COALESCE(asin, '') <> 'asin'
        AND COALESCE(month_name, '') <> 'month_name'";
}

function fetchSingleColumn(mysqli $conn, string $sql): array
{
    $values = [];
    $result = mysqli_query($conn, $sql);

    if (!$result) {
        return $values;
    }

    while ($row = mysqli_fetch_row($result)) {
        $values[] = $row[0];
    }

    mysqli_free_result($result);

    return $values;
}

function buildMonthFilterSql(mysqli $conn, array $months): string
{
    if ($months === []) {
        return '';
    }

    $safeMonths = array_map(
        static fn(string $month): string => "'" . mysqli_real_escape_string($conn, $month) . "'",
        array_values($months)
    );

    return ' AND month_name IN (' . implode(', ', $safeMonths) . ')';
}

function getDimensionColumn(string $dimension): string
{
    return match ($dimension) {
        'asin' => 'asin',
        'category' => 'category',
        default => 'sku',
    };
}

function getDimensionEntityExpression(string $dimension): string
{
    if ($dimension === 'sku') {
        return "COALESCE(NULLIF(TRIM(sku), ''), asin)";
    }

    return getDimensionColumn($dimension);
}

function getDimensionLabel(string $dimension): string
{
    return match ($dimension) {
        'asin' => 'ASIN',
        'category' => 'Category',
        default => 'SKU',
    };
}

function getAnalysisSubject(string $dimension): string
{
    return getDimensionLabel($dimension) . ' Wise';
}

function getDimensionDataFilter(string $dimension): string
{
    $filter = validDataFilter();

    if ($dimension === 'category') {
        $filter .= " AND COALESCE(category, '') <> ''";
    }

    return $filter;
}

function getDefaultSelectedMonths(array $months, int $monthCount): array
{
    if ($monthCount <= 0) {
        return [];
    }

    return array_values(array_slice($months, -$monthCount));
}

function resolveSelectedMonths(array $availableMonths, array $requestedMonths, int $monthCount): array
{
    if ($monthCount <= 0) {
        return [];
    }

    $selectedMonths = [];

    foreach ($availableMonths as $month) {
        if (in_array($month, $requestedMonths, true) && !in_array($month, $selectedMonths, true)) {
            $selectedMonths[] = $month;
        }
    }

    foreach (getDefaultSelectedMonths($availableMonths, $monthCount) as $month) {
        if (count($selectedMonths) >= $monthCount) {
            break;
        }

        if (!in_array($month, $selectedMonths, true)) {
            $selectedMonths[] = $month;
        }
    }

    foreach ($availableMonths as $month) {
        if (count($selectedMonths) >= $monthCount) {
            break;
        }

        if (!in_array($month, $selectedMonths, true)) {
            $selectedMonths[] = $month;
        }
    }

    return array_slice($selectedMonths, 0, $monthCount);
}

function getHeatmapMetricConfig(string $metric): array
{
    return match ($metric) {
        'tacos' => [
            'title' => 'TACOS Heatmap',
            'lower_is_better' => true,
            'good_max' => 10.0,
            'watch_max' => 20.0,
        ],
        'ctr' => [
            'title' => 'CTR Heatmap',
            'lower_is_better' => false,
            'good_min' => 1.5,
            'watch_min' => 0.5,
        ],
        'conversion_rate' => [
            'title' => 'Conversion Rate Heatmap',
            'lower_is_better' => false,
            'good_min' => 10.0,
            'watch_min' => 3.0,
        ],
        default => [
            'title' => 'ACOS Heatmap',
            'lower_is_better' => true,
            'good_max' => 25.0,
            'watch_max' => 40.0,
        ],
    };
}

function getHeatmapToneClass(string $metric, $value): string
{
    if ($value === null) {
        return 'tone-na';
    }

    $value = (float) $value;
    $config = getHeatmapMetricConfig($metric);

    if ($config['lower_is_better']) {
        if ($value <= (float) $config['good_max']) {
            return 'tone-low';
        }

        if ($value <= (float) $config['watch_max']) {
            return 'tone-mid';
        }

        return 'tone-high';
    }

    if ($value >= (float) $config['good_min']) {
        return 'tone-low';
    }

    if ($value >= (float) $config['watch_min']) {
        return 'tone-mid';
    }

    return 'tone-high';
}

function formatHeatmapValue($value): string
{
    if ($value === null) {
        return 'N/A';
    }

    return number_format((float) $value, 2) . '%';
}

function normalizeRowLimit($value, int $default = 12): int
{
    if ((string) $value === 'all' || (string) $value === '0') {
        return 0;
    }

    $allowedLimits = [12, 25, 50, 100];
    $limit = (int) $value;

    if (!in_array($limit, $allowedLimits, true)) {
        return $default;
    }

    return $limit;
}

function fetchHeatmapSummary(
    mysqli $conn,
    string $dimension,
    string $metric,
    array $months,
    int $rowLimit = 12,
    bool $hideAllZeroRows = false
): array
{
    $dimensionEntity = getDimensionEntityExpression($dimension);
    $dimensionFilter = getDimensionDataFilter($dimension);
    $monthFilterSql = buildMonthFilterSql($conn, $months);

    $rows = [];
    $result = mysqli_query(
        $conn,
        "SELECT
            {$dimensionEntity} AS entity,
            month_name,
            SUM(spend) AS spend,
            SUM(sales) AS ads_sales,
            SUM(total_sales) AS total_sales,
            SUM(clicks) AS clicks,
            SUM(impressions) AS impressions,
            SUM(sessions) AS sessions,
            AVG(conversion_rate) AS conversion_rate
         FROM monthly_ads
         WHERE " . $dimensionFilter . $monthFilterSql . "
         GROUP BY {$dimensionEntity}, month_name
         ORDER BY {$dimensionEntity} ASC, STR_TO_DATE(CONCAT('01-', month_name), '%d-%b-%y')"
    );

    if ($result) {
        $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
        mysqli_free_result($result);
    }

    $entities = [];

    foreach ($rows as $row) {
        $entity = (string) ($row['entity'] ?? '');
        $month = (string) ($row['month_name'] ?? '');

        if ($entity === '' || $month === '') {
            continue;
        }

        $value = 0.0;

        switch ($metric) {
            case 'tacos':
                $totalSales = (float) ($row['total_sales'] ?? 0);
                $spend = (float) ($row['spend'] ?? 0);
                $value = $totalSales > 0 ? ($spend / $totalSales) * 100 : 0.0;
                break;
            case 'ctr':
                $impressions = (float) ($row['impressions'] ?? 0);
                $clicks = (float) ($row['clicks'] ?? 0);
                $value = $impressions > 0 ? ($clicks / $impressions) * 100 : 0.0;
                break;
            case 'conversion_rate':
                $value = (float) ($row['conversion_rate'] ?? 0);
                break;
            default:
                $adsSales = (float) ($row['ads_sales'] ?? 0);
                $spend = (float) ($row['spend'] ?? 0);
                $value = $adsSales > 0 ? ($spend / $adsSales) * 100 : 0.0;
                break;
        }

        if (!isset($entities[$entity])) {
            $entities[$entity] = [
                'entity' => $entity,
                'avg_value' => 0.0,
                'months' => [],
            ];

            foreach ($months as $selectedMonth) {
                $entities[$entity]['months'][$selectedMonth] = null;
            }
        }

        $entities[$entity]['months'][$month] = round($value, 2);
    }

    foreach ($entities as &$entityRow) {
        $values = array_values(array_filter(
            $entityRow['months'],
            static fn($item): bool => $item !== null
        ));
        $entityRow['has_non_zero_value'] = count(array_filter(
            $values,
            static fn($item): bool => (float) $item > 0.0
        )) > 0;
        $entityRow['avg_value'] = $values === [] ? null : round(array_sum($values) / count($values), 2);
    }
    unset($entityRow);

    if ($hideAllZeroRows) {
        $entities = array_values(array_filter(
            $entities,
            static fn(array $row): bool => (bool) ($row['has_non_zero_value'] ?? false)
        ));
    }

    $metricConfig = getHeatmapMetricConfig($metric);
    usort(
        $entities,
        static function (array $left, array $right) use ($metricConfig): int {
            $leftValue = $left['avg_value'] ?? null;
            $rightValue = $right['avg_value'] ?? null;

            if ($leftValue === null && $rightValue === null) {
                return 0;
            }

            if ($leftValue === null) {
                return 1;
            }

            if ($rightValue === null) {
                return -1;
            }

            if ($metricConfig['lower_is_better']) {
                return $leftValue <=> $rightValue;
            }

            return $rightValue <=> $leftValue;
        }
    );

    return [
        'rows' => $rowLimit === 0 ? $entities : array_slice($entities, 0, $rowLimit),
        'total_rows' => count($entities),
        'months' => $months,
    ];
}

$type = $_GET['type'] ?? 'sku';
if (!in_array($type, ['sku', 'asin', 'category'], true)) {
    $type = 'sku';
}

$metric = $_GET['metric'] ?? 'acos';
if (!in_array($metric, ['acos', 'tacos', 'ctr', 'conversion_rate'], true)) {
    $metric = 'acos';
}

$allMonths = fetchSingleColumn(
    $conn,
    "SELECT DISTINCT month_name
     FROM monthly_ads
     WHERE " . validDataFilter() . "
     ORDER BY STR_TO_DATE(CONCAT('01-', month_name), '%d-%b-%y')"
);

$availableMonthCount = count($allMonths);
$defaultMonthCount = $availableMonthCount >= 3 ? 3 : $availableMonthCount;
$requestedMonthCount = (int) ($_GET['month_count'] ?? $defaultMonthCount);
$monthCount = $availableMonthCount >= 2
    ? max(2, min($availableMonthCount, $requestedMonthCount))
    : $defaultMonthCount;

$requestedMonths = $_GET['selected_months'] ?? [];
if (!is_array($requestedMonths)) {
    $requestedMonths = [];
}

$rowLimit = normalizeRowLimit($_GET['row_limit'] ?? 12, 12);
$hideAllZeroRows = (string) ($_GET['hide_all_zero'] ?? '0') === '1';

$selectedMonths = resolveSelectedMonths($allMonths, $requestedMonths, $monthCount);

$heatmapSummary = fetchHeatmapSummary($conn, $type, $metric, $selectedMonths, $rowLimit, $hideAllZeroRows);
$entityLabel = getDimensionLabel($type);
$analysisTitle = getAnalysisSubject($type);
$metricConfig = getHeatmapMetricConfig($metric);
$metricTitle = $metricConfig['title'] ?? 'Heatmap';
?>
<!DOCTYPE html>
<html>
<head>
    <title>Heatmap Analysis</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
    <style>
        body {
            min-height: 100vh;
            margin: 0;
            background:
                radial-gradient(circle at top left, rgba(249, 115, 22, 0.14), transparent 28%),
                radial-gradient(circle at bottom right, rgba(14, 165, 233, 0.16), transparent 32%),
                linear-gradient(135deg, #fffaf5 0%, #f8fbff 46%, #f8fafc 100%);
            font-family: "Segoe UI", Tahoma, Geneva, Verdana, sans-serif;
        }

        .page-shell {
            display: grid;
            gap: 24px;
        }

        .hero-card,
        .panel-card {
            border: 0;
            border-radius: 28px;
            background: rgba(255, 255, 255, 0.95);
            box-shadow: 0 24px 56px rgba(15, 23, 42, 0.10);
        }

        .hero-card {
            padding: 34px;
        }

        .hero-tag {
            display: inline-block;
            padding: 8px 14px;
            border-radius: 999px;
            background: #0f172a;
            color: #fff;
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0.08em;
        }

        .hero-title {
            margin-top: 18px;
            margin-bottom: 12px;
            font-size: 40px;
            line-height: 1.08;
            font-weight: 700;
            color: #0f172a;
        }

        .hero-copy,
        .panel-copy {
            color: #64748b;
        }

        .panel-card .card-body {
            padding: 28px;
        }

        .panel-title {
            font-size: 1.2rem;
            font-weight: 700;
            color: #0f172a;
            margin-bottom: 8px;
        }

        .heatmap-table {
            border-collapse: separate;
            border-spacing: 10px;
            width: 100%;
        }

        .heatmap-table th {
            font-size: 0.82rem;
            color: #475569;
            padding: 6px 8px;
        }

        .heatmap-table td {
            min-width: 92px;
            text-align: center;
            padding: 12px 10px;
            border-radius: 16px;
            font-weight: 700;
            color: #0f172a;
        }

        .heatmap-label {
            background: #f8fafc;
            text-align: left !important;
            min-width: 190px !important;
        }

        .tone-na { background: #e5e7eb; }
        .tone-low { background: rgba(34, 197, 94, 0.24); }
        .tone-mid { background: rgba(250, 129, 40, 0.24); }
        .tone-high { background: rgba(210, 64, 64, 0.24); }

        .legend {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
        }

        .legend-item {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            color: #475569;
            font-size: 0.92rem;
        }

        .legend-swatch {
            width: 18px;
            height: 18px;
            border-radius: 6px;
        }
    </style>
</head>
<body>
    <div class="container py-5">
        <div class="page-shell">
            <div class="hero-card">
                <div class="d-flex justify-content-between align-items-start gap-3 flex-wrap">
                    <div>
                        <span class="hero-tag">Heatmap Workspace</span>
                        <h1 class="hero-title"><?= h($metricTitle) ?> for <?= h($analysisTitle) ?></h1>
                        <p class="hero-copy mb-0">
                            This dedicated heatmap workspace uses only the selected comparison months so pattern reading stays clear and focused.
                        </p>
                    </div>
                    <div class="d-flex gap-2">
                        <a href="#" onclick="if (window.history.length > 1) { window.history.back(); } else { window.location.href='dashboard.php'; } return false;" class="btn btn-outline-dark">Back</a>
                        <a href="<?= h('dashboard.php?' . http_build_query($_GET)) ?>" class="btn btn-outline-secondary">Dashboard</a>
                        <a href="home.php" class="btn btn-outline-secondary">Home</a>
                    </div>
                </div>
            </div>

            <div class="card panel-card">
                <div class="card-body">
                    <div class="panel-title">Heatmap Controls</div>
                    <p class="panel-copy">This page has its own comparison controls so heatmap analysis can run independently from the main dashboard.</p>
                    <form method="GET" class="row g-3 align-items-end">
                        <div class="col-md-3">
                            <label class="form-label">Analysis Type</label>
                            <select name="type" class="form-control">
                                <option value="sku" <?= $type === 'sku' ? 'selected' : '' ?>>SKU Wise</option>
                                <option value="asin" <?= $type === 'asin' ? 'selected' : '' ?>>ASIN Wise</option>
                                <option value="category" <?= $type === 'category' ? 'selected' : '' ?>>Category Wise</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Heatmap Metric</label>
                            <select name="metric" class="form-control">
                                <option value="acos" <?= $metric === 'acos' ? 'selected' : '' ?>>ACOS</option>
                                <option value="tacos" <?= $metric === 'tacos' ? 'selected' : '' ?>>TACOS</option>
                                <option value="ctr" <?= $metric === 'ctr' ? 'selected' : '' ?>>CTR</option>
                                <option value="conversion_rate" <?= $metric === 'conversion_rate' ? 'selected' : '' ?>>Conversion Rate</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Compare Months</label>
                            <select name="month_count" class="form-control" onchange="this.form.submit()" <?= $availableMonthCount < 2 ? 'disabled' : '' ?>>
                                <?php if ($availableMonthCount < 2): ?>
                                    <option value="1">Need 2 months</option>
                                <?php else: ?>
                                    <?php for ($count = 2; $count <= $availableMonthCount; $count++): ?>
                                        <option value="<?= $count ?>" <?= $monthCount === $count ? 'selected' : '' ?>><?= $count ?> Months</option>
                                    <?php endfor; ?>
                                <?php endif; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Rows To Show</label>
                            <select name="row_limit" class="form-control">
                                <?php foreach ([12, 25, 50, 100, 0] as $limitOption): ?>
                                    <option value="<?= $limitOption ?>" <?= $rowLimit === $limitOption ? 'selected' : '' ?>>
                                        <?= $limitOption === 0 ? 'Show All' : 'Show ' . $limitOption ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Zero-Only Rows</label>
                            <select name="hide_all_zero" class="form-control">
                                <option value="0" <?= !$hideAllZeroRows ? 'selected' : '' ?>>Show</option>
                                <option value="1" <?= $hideAllZeroRows ? 'selected' : '' ?>>Hide</option>
                            </select>
                        </div>
                        <?php foreach ($selectedMonths as $index => $selectedMonth): ?>
                            <div class="col-md-3">
                                <label class="form-label">Month <?= $index + 1 ?></label>
                                <select name="selected_months[]" class="form-control">
                                    <?php foreach ($allMonths as $month): ?>
                                        <option value="<?= h($month) ?>" <?= $selectedMonth === $month ? 'selected' : '' ?>><?= h($month) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        <?php endforeach; ?>
                        <div class="col-md-3">
                            <button class="btn btn-dark w-100">Apply Heatmap</button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="row g-4">
                <div class="col-lg-8">
                    <div class="card panel-card h-100">
                        <div class="card-body">
                            <div class="panel-title">Heatmap Matrix</div>
                            <p class="panel-copy">Selected months: <?= h(implode(', ', $selectedMonths)) ?>. This matrix is rendered only from the heatmap page controls.</p>
                            <p class="text-muted small">
                                Showing <?= h((string) count($heatmapSummary['rows'])) ?> of <?= h((string) ($heatmapSummary['total_rows'] ?? count($heatmapSummary['rows']))) ?> <?= h($entityLabel) ?> rows.
                                <?= $hideAllZeroRows ? 'Rows with 0 across all selected months are hidden.' : '' ?>
                            </p>
                            <div class="table-responsive">
                                <table class="heatmap-table">
                                    <thead>
                                        <tr>
                                            <th><?= h($entityLabel) ?></th>
                                            <?php foreach ($heatmapSummary['months'] as $month): ?>
                                                <th><?= h($month) ?></th>
                                            <?php endforeach; ?>
                                            <th>Average</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (empty($heatmapSummary['rows'])): ?>
                                            <tr>
                                                <td colspan="<?= 2 + count($heatmapSummary['months']) ?>" class="tone-na">No heatmap-ready data found.</td>
                                            </tr>
                                        <?php else: ?>
                                            <?php foreach ($heatmapSummary['rows'] as $row): ?>
                                                <tr>
                                                    <td class="heatmap-label"><?= h($row['entity']) ?></td>
                                                    <?php foreach ($heatmapSummary['months'] as $month): ?>
                                                        <?php
                                                        $value = $row['months'][$month] ?? null;
                                                        $toneClass = getHeatmapToneClass($metric, $value);
                                                        ?>
                                                        <td class="<?= h($toneClass) ?>"><?= h(formatHeatmapValue($value)) ?></td>
                                                    <?php endforeach; ?>
                                                    <?php
                                                    $avgValue = $row['avg_value'] ?? null;
                                                    $avgToneClass = getHeatmapToneClass($metric, $avgValue);
                                                    ?>
                                                    <td class="<?= h($avgToneClass) ?>"><?= h(formatHeatmapValue($avgValue)) ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-4">
                    <div class="card panel-card h-100">
                        <div class="card-body">
                            <div class="panel-title">Reading Guide</div>
                            <p class="panel-copy">The main purpose of a heatmap is to reveal strong and weak patterns at a glance, with colors driven by the selected metric logic.</p>
                            <div class="legend mb-4">
                                <span class="legend-item"><span class="legend-swatch tone-low"></span>Better zone</span>
                                <span class="legend-item"><span class="legend-swatch tone-mid"></span>Watch closely</span>
                                <span class="legend-item"><span class="legend-swatch tone-high"></span>Needs action</span>
                                <span class="legend-item"><span class="legend-swatch tone-na"></span>No usable value</span>
                            </div>
                            <div class="panel-title">Planned Scope</div>
                            <ul class="panel-copy mb-0">
                                <li>Selected months only</li>
                                <li><?= h($entityLabel) ?> vs month matrix</li>
                                <li>Independent compare-month controls</li>
                                <li>Separate actions without dashboard clutter</li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
