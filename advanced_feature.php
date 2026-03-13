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

function dashboardSectionUrl(string $anchor, array $params): string
{
    return 'dashboard.php?' . http_build_query($params) . '#' . $anchor;
}

function appPageUrl(string $page, array $params): string
{
    return $page . '?' . http_build_query($params);
}

function renderHiddenFields(array $params, array $excludeKeys = []): string
{
    $html = '';

    foreach ($params as $key => $value) {
        if (in_array((string) $key, $excludeKeys, true)) {
            continue;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                $html .= '<input type="hidden" name="' . h((string) $key) . '[]" value="' . h((string) $item) . '">';
            }

            continue;
        }

        $html .= '<input type="hidden" name="' . h((string) $key) . '" value="' . h((string) $value) . '">';
    }

    return $html;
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

function getDimensionLabel(string $dimension): string
{
    return match ($dimension) {
        'asin' => 'ASIN',
        'category' => 'Category',
        default => 'SKU',
    };
}

function getDimensionPluralLabel(string $dimension): string
{
    return match ($dimension) {
        'asin' => 'ASINs',
        'category' => 'Categories',
        default => 'SKUs',
    };
}

function getAnalysisSubject(string $dimension): string
{
    return getDimensionLabel($dimension) . ' Wise';
}

function validDataFilter(): string
{
    return "COALESCE(sku, '') <> 'sku'
        AND COALESCE(asin, '') <> 'asin'
        AND COALESCE(month_name, '') <> 'month_name'";
}

$type = $_GET['type'] ?? 'sku';
if (!in_array($type, ['sku', 'asin', 'category'], true)) {
    $type = 'sku';
}

$dashboardParams = $_GET;
$dashboardParams['type'] = $type;
unset($dashboardParams['export']);
$entityLabel = getDimensionLabel($type);
$entityLabelPlural = getDimensionPluralLabel($type);
$analysisTitle = getAnalysisSubject($type);
$requestedMonths = $_GET['selected_months'] ?? [];

if (!is_array($requestedMonths)) {
    $requestedMonths = [];
}

if ($requestedMonths === []) {
    $requestedMonths = array_values(array_filter([
        $_GET['m1'] ?? '',
        $_GET['m2'] ?? '',
    ]));
}

$monthFilterSql = buildMonthFilterSql($conn, $requestedMonths);
$kpiMonthLabel = $requestedMonths !== [] ? implode(', ', $requestedMonths) : 'all months';

$kpiResult = mysqli_query(
    $conn,
    "SELECT
        COALESCE(SUM(spend), 0) AS total_spend,
        COALESCE(SUM(sales), 0) AS total_ads_sales,
        COALESCE(SUM(total_sales), 0) AS total_sales,
        COALESCE(SUM(total_units), 0) AS total_units,
        COALESCE(SUM(sessions), 0) AS total_sessions,
        COALESCE(SUM(clicks), 0) AS total_clicks,
        COALESCE(SUM(impressions), 0) AS total_impressions,
        COUNT(DISTINCT sku) AS total_skus,
        COUNT(DISTINCT asin) AS total_asins
     FROM monthly_ads
     WHERE " . validDataFilter() . $monthFilterSql
);

$kpiRow = $kpiResult ? mysqli_fetch_assoc($kpiResult) : [];
if ($kpiResult) {
    mysqli_free_result($kpiResult);
}

$totalSpend = (float) ($kpiRow['total_spend'] ?? 0);
$totalAdsSales = (float) ($kpiRow['total_ads_sales'] ?? 0);
$totalSales = (float) ($kpiRow['total_sales'] ?? 0);
$totalUnits = (float) ($kpiRow['total_units'] ?? 0);
$totalSessions = (float) ($kpiRow['total_sessions'] ?? 0);
$totalClicks = (float) ($kpiRow['total_clicks'] ?? 0);
$totalImpressions = (float) ($kpiRow['total_impressions'] ?? 0);
$averageAcos = $totalAdsSales > 0 ? ($totalSpend / $totalAdsSales) * 100 : 0.0;
$totalTacos = $totalSales > 0 ? ($totalSpend / $totalSales) * 100 : 0.0;
$conversionRate = $totalSessions > 0 ? ($totalUnits / $totalSessions) * 100 : 0.0;
$ctr = $totalImpressions > 0 ? ($totalClicks / $totalImpressions) * 100 : 0.0;
$totalSkus = (int) ($kpiRow['total_skus'] ?? 0);
$totalAsins = (int) ($kpiRow['total_asins'] ?? 0);
?>
<!DOCTYPE html>
<html>
<head>
    <title>Advanced Features</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
    <style>
        body {
            min-height: 100vh;
            margin: 0;
            background:
                radial-gradient(circle at top left, rgba(14, 165, 233, 0.18), transparent 28%),
                radial-gradient(circle at bottom right, rgba(34, 197, 94, 0.18), transparent 30%),
                linear-gradient(135deg, #f8fafc 0%, #eef6ff 45%, #f0fdf4 100%);
            font-family: "Segoe UI", Tahoma, Geneva, Verdana, sans-serif;
        }

        .hero-card {
            border: 0;
            border-radius: 28px;
            background: rgba(255, 255, 255, 0.95);
            box-shadow: 0 26px 60px rgba(15, 23, 42, 0.12);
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
            font-size: 42px;
            line-height: 1.05;
            font-weight: 700;
            color: #0f172a;
            margin-top: 18px;
            margin-bottom: 12px;
        }

        .hero-copy {
            color: #475569;
            font-size: 17px;
            max-width: 760px;
            margin-bottom: 0;
        }

        .kpi-card {
            border: 0;
            border-radius: 22px;
            background: rgba(255, 255, 255, 0.96);
            box-shadow: 0 18px 38px rgba(15, 23, 42, 0.08);
            height: 100%;
        }

        .kpi-card .card-body {
            padding: 24px;
        }

        .kpi-label {
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0.08em;
            color: #64748b;
            margin-bottom: 10px;
        }

        .kpi-value {
            font-size: 34px;
            font-weight: 700;
            color: #0f172a;
            line-height: 1.1;
            margin-bottom: 6px;
        }

        .kpi-copy {
            color: #64748b;
            margin: 0;
        }

        .feature-card {
            border: 0;
            border-radius: 24px;
            background: rgba(255, 255, 255, 0.96);
            box-shadow: 0 22px 44px rgba(15, 23, 42, 0.09);
            height: 100%;
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }

        .feature-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 28px 52px rgba(15, 23, 42, 0.12);
        }

        .feature-card .card-body {
            padding: 28px;
        }

        .feature-tag {
            display: inline-block;
            margin-bottom: 14px;
            padding: 6px 12px;
            border-radius: 999px;
            background: #e0f2fe;
            color: #0c4a6e;
            font-size: 12px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }

        .feature-title {
            font-size: 28px;
            font-weight: 700;
            color: #0f172a;
            margin-bottom: 12px;
        }

        .feature-copy {
            color: #475569;
            min-height: 88px;
            margin-bottom: 18px;
        }

        .feature-list {
            color: #475569;
            padding-left: 18px;
            margin-bottom: 22px;
        }

        .feature-btn {
            border-radius: 14px;
            padding: 11px 16px;
            font-weight: 600;
            border: 0;
        }

        .btn-jump {
            background: linear-gradient(135deg, #0f172a 0%, #0ea5e9 100%);
            color: #fff;
        }

        .btn-jump:hover {
            color: #fff;
            background: linear-gradient(135deg, #111827 0%, #0284c7 100%);
        }

        .back-btn {
            border-radius: 14px;
            padding: 10px 16px;
            font-weight: 600;
        }
    </style>
</head>
<body>
    <div class="container py-5">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-4">
            <div class="hero-card flex-grow-1">
                <span class="hero-tag">Advanced Features</span>
                <h1 class="hero-title">Unlock deeper insights from the Amazon Ads dashboard.</h1>
                <p class="hero-copy">
                    Explore charts, performer sections, smarter recommendations, and opportunity mining for the currently selected <?= h($analysisTitle) ?> analysis without losing the core dashboard workflow.
                </p>
            </div>
            <div class="d-flex gap-2">
                <a href="#" onclick="if (window.history.length > 1) { window.history.back(); } else { window.location.href='dashboard.php'; } return false;" class="btn btn-outline-dark back-btn">Back</a>
                <a href="<?= h('dashboard.php?' . http_build_query($dashboardParams)) ?>" class="btn btn-outline-secondary back-btn">Dashboard</a>
                <a href="home.php" class="btn btn-outline-secondary back-btn">Home</a>
            </div>
        </div>

        <div class="card feature-card mb-4">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-end gap-3 flex-wrap">
                    <div>
                        <span class="feature-tag">Quick Switch</span>
                        <div class="feature-title mb-2">Change Analysis Type</div>
                        <p class="feature-copy mb-0">Switch between SKU, ASIN, and Category views without leaving the advanced features page.</p>
                    </div>
                    <form method="GET" class="d-flex gap-2 align-items-end flex-wrap">
                        <?= renderHiddenFields($dashboardParams, ['type']) ?>
                        <div>
                            <label class="form-label mb-1">Analysis Type</label>
                            <select name="type" class="form-control">
                                <option value="sku" <?= $type === 'sku' ? 'selected' : '' ?>>SKU Wise</option>
                                <option value="asin" <?= $type === 'asin' ? 'selected' : '' ?>>ASIN Wise</option>
                                <option value="category" <?= $type === 'category' ? 'selected' : '' ?>>Category Wise</option>
                            </select>
                        </div>
                        <div>
                            <button class="btn feature-btn btn-jump" type="submit">Apply</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="row g-4 mb-4">
            <div class="col-md-3">
                <div class="card kpi-card">
                    <div class="card-body">
                        <div class="kpi-label">Total Spend</div>
                        <div class="kpi-value"><?= number_format($totalSpend, 2) ?></div>
                        <p class="kpi-copy">Spend for selected months: <?= h($kpiMonthLabel) ?>.</p>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card kpi-card">
                    <div class="card-body">
                        <div class="kpi-label">Total Ads Sales</div>
                        <div class="kpi-value"><?= number_format($totalAdsSales, 2) ?></div>
                        <p class="kpi-copy">Ads-attributed sales for selected months only.</p>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card kpi-card">
                    <div class="card-body">
                        <div class="kpi-label">Average ACOS</div>
                        <div class="kpi-value"><?= number_format($averageAcos, 2) ?>%</div>
                        <p class="kpi-copy">Calculated from the selected comparison months.</p>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card kpi-card">
                    <div class="card-body">
                        <div class="kpi-label">Total TACOS</div>
                        <div class="kpi-value"><?= number_format($totalTacos, 2) ?>%</div>
                        <p class="kpi-copy">Calculated from the selected comparison months.</p>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card kpi-card">
                    <div class="card-body">
                        <div class="kpi-label">Total Units</div>
                        <div class="kpi-value"><?= number_format($totalUnits) ?></div>
                        <p class="kpi-copy">Units sold in the selected comparison months.</p>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card kpi-card">
                    <div class="card-body">
                        <div class="kpi-label">Total Sales</div>
                        <div class="kpi-value"><?= number_format($totalSales, 2) ?></div>
                        <p class="kpi-copy">Total sales for selected months only.</p>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card kpi-card">
                    <div class="card-body">
                        <div class="kpi-label">Conversion Rate</div>
                        <div class="kpi-value"><?= number_format($conversionRate, 2) ?>%</div>
                        <p class="kpi-copy">Calculated from selected months only.</p>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card kpi-card">
                    <div class="card-body">
                        <div class="kpi-label">Click Through Rate (CTR)</div>
                        <div class="kpi-value"><?= number_format($ctr, 2) ?>%</div>
                        <p class="kpi-copy">Calculated from selected months only.</p>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-4">
            <div class="col-md-6">
                <div class="card feature-card">
                    <div class="card-body">
                        <span class="feature-tag">Feature 1</span>
                        <div class="feature-title">Performance Charts</div>
                        <p class="feature-copy">Visualize spend, sales, ACOS trends, and the top-selling <?= h($entityLabelPlural) ?> for the current <?= h($analysisTitle) ?> analysis.</p>
                        <ul class="feature-list">
                            <li>Spend vs Sales by Month</li>
                            <li>ACOS Trend by Month</li>
                            <li>Top 10 <?= h($entityLabelPlural) ?> by Sales</li>
                        </ul>
                        <a href="<?= h(dashboardSectionUrl('performance-charts', $dashboardParams)) ?>" class="btn feature-btn btn-jump">Open Charts</a>
                    </div>
                </div>
            </div>

            <div class="col-md-6">
                <div class="card feature-card">
                    <div class="card-body">
                        <span class="feature-tag" style="background:#dcfce7;color:#166534;">Feature 2</span>
                        <div class="feature-title">Top & Worst Performers</div>
                        <p class="feature-copy">See the strongest and weakest <?= h($entityLabelPlural) ?> based on ACOS and sales contribution in dedicated <?= h($analysisTitle) ?> sections.</p>
                        <ul class="feature-list">
                            <li>Top Performing <?= h($entityLabelPlural) ?> table</li>
                            <li>Worst Performing <?= h($entityLabelPlural) ?> table</li>
                        </ul>
                        <a href="<?= h(dashboardSectionUrl('performer-sections', $dashboardParams)) ?>" class="btn feature-btn btn-jump">View Performer Tables</a>
                    </div>
                </div>
            </div>

            <div class="col-md-6">
                <div class="card feature-card">
                    <div class="card-body">
                        <span class="feature-tag" style="background:#fef3c7;color:#92400e;">Feature 3</span>
                        <div class="feature-title">Smart Recommendations</div>
                        <p class="feature-copy">Each row in the analysis table now includes an optimization recommendation for the selected <?= h($analysisTitle) ?> analysis.</p>
                        <ul class="feature-list">
                            <li>Strong performance alerts</li>
                            <li>Average performance watchlist</li>
                            <li>Inefficient spend warnings</li>
                        </ul>
                        <a href="<?= h(dashboardSectionUrl('analysis-results', $dashboardParams)) ?>" class="btn feature-btn btn-jump">Jump To Recommendations</a>
                    </div>
                </div>
            </div>

            <div class="col-md-6">
                <div class="card feature-card">
                    <div class="card-body">
                        <span class="feature-tag" style="background:#fee2e2;color:#991b1b;">Feature 4</span>
                        <div class="feature-title">Opportunity Finder</div>
                        <p class="feature-copy">Spot <?= h($analysisTitle) ?> opportunities for high traffic low conversion, inefficient spend, or hidden scale potential from a dedicated insights table.</p>
                        <ul class="feature-list">
                            <li>High Traffic, Low Conversion</li>
                            <li>High Spend, Low Sales</li>
                            <li>Low Traffic, High Conversion</li>
                            <li><?= h($entityLabel) ?>-wise opportunity view</li>
                        </ul>
                        <a href="<?= h(dashboardSectionUrl('opportunity-finder', $dashboardParams)) ?>" class="btn feature-btn btn-jump">Open Opportunity Finder</a>
                    </div>
                </div>
            </div>

            <div class="col-md-6">
                <div class="card feature-card">
                    <div class="card-body">
                        <span class="feature-tag" style="background:#ede9fe;color:#5b21b6;">Feature 5</span>
                        <div class="feature-title">Heatmap Analysis</div>
                        <p class="feature-copy">Open a dedicated heatmap workspace for the selected <?= h($analysisTitle) ?> analysis, separate from the main dashboard and focused only on color-based pattern spotting.</p>
                        <ul class="feature-list">
                            <li><?= h($entityLabel) ?> vs Month heatmap workspace</li>
                            <li>ACOS or TACOS visual pattern reading</li>
                            <li>Separate page reserved for heatmap-only analysis</li>
                        </ul>
                        <a href="<?= h(appPageUrl('heatmap.php', $dashboardParams)) ?>" class="btn feature-btn btn-jump">Open Heatmap Page</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
