<?php
session_start();
if(!isset($_SESSION['user'])){
    header('Location:index.php');
    exit;
}

include 'config/db.php';

ensureMonthlyAdsCategoryColumn($conn);

require_once __DIR__ . '/vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

const WORST_PERFORMER_MIN_TOTAL_SPEND = 500.0;
const WORST_PERFORMER_MIN_MONTHLY_SPEND = 250.0;

function getPerformerBadgeClass(string $status): string
{
    return match ($status) {
        'Top Performer' => 'performer-badge performer-top',
        'Mid Performer' => 'performer-badge performer-mid',
        'Bottom Performer' => 'performer-badge performer-bottom',
        default => 'performer-badge performer-na',
    };
}

function getPerformerPdfStyle(string $status): string
{
    return match ($status) {
        'Top Performer' => 'background:#198754;color:#ffffff;',
        'Mid Performer' => 'background:#FA8128;color:#ffffff;',
        'Bottom Performer' => 'background:#D24040;color:#ffffff;',
        default => 'background:#e5e7eb;color:#374151;',
    };
}

function formatAcosDisplay(float $spend, float $sales, float $acos): string
{
    if ($spend <= 0.0 && $sales <= 0.0) {
        return 'N/A';
    }

    if ($spend > 0.0 && $sales <= 0.0) {
        return 'No Sales';
    }

    return number_format($acos, 2) . '%';
}

function normalizeRowLimit($value, int $default = 10): int
{
    if ((string) $value === 'all' || (string) $value === '0') {
        return 0;
    }

    $allowedLimits = [5, 10, 25, 50, 100];
    $limit = (int) $value;

    if (!in_array($limit, $allowedLimits, true)) {
        return $default;
    }

    return $limit;
}

function applyRowLimit(array $rows, int $limit): array
{
    if ($limit === 0) {
        return $rows;
    }

    return array_slice($rows, 0, $limit);
}

function formatVisibleCount(int $total, int $limit): int
{
    if ($limit === 0) {
        return $total;
    }

    return min($total, $limit);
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

function normalizeSearchTerm(string $value): string
{
    return strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '', $value));
}

function buildFlexibleSearchCondition(string $column): string
{
    $normalizedColumn = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(LOWER(COALESCE({$column}, '')), '-', ''), '_', ''), '(', ''), ')', ''), ' ', '')";

    return "(LOWER(COALESCE({$column}, '')) LIKE ? OR {$normalizedColumn} LIKE ?)";
}

function getDimensionDataFilter(string $dimension): string
{
    $filter = validDataFilter();

    if ($dimension === 'category') {
        $filter .= " AND COALESCE(category, '') <> ''";
    }

    return $filter;
}

function fetchDimensionOptions(mysqli $conn, string $dimension): array
{
    $dimensionColumn = getDimensionColumn($dimension);

    return fetchSingleColumn(
        $conn,
        "SELECT DISTINCT {$dimensionColumn}
         FROM monthly_ads
         WHERE " . getDimensionDataFilter($dimension) . "
         ORDER BY {$dimensionColumn}"
    );
}

function getOpportunityTrafficThresholds(string $salesBasis): array
{
    if ($salesBasis === 'ads') {
        return [
            'high_label' => 'High Impressions, Low CTR',
            'low_label' => 'Low Impressions, High CTR',
            'traffic_metric' => 'Impressions',
            'rate_metric' => 'CTR',
            'high_traffic_min' => 10000.0,
            'low_traffic_max' => 2000.0,
            'low_rate_max' => 0.5,
            'high_rate_min' => 1.5,
        ];
    }

    return [
        'high_label' => 'High Traffic, Low Conversion',
        'low_label' => 'Low Traffic, High Conversion',
        'traffic_metric' => 'Sessions',
        'rate_metric' => 'Conversion Rate',
        'high_traffic_min' => 1000.0,
        'low_traffic_max' => 200.0,
        'low_rate_max' => 3.0,
        'high_rate_min' => 10.0,
    ];
}

function growth($a, $b): float
{
    if ((float) $a == 0.0) {
        return 0.0;
    }

    return round((($b - $a) / $a) * 100, 2);
}

function getMonthSalesValue(array $monthData, string $salesBasis): float
{
    return (float) ($salesBasis === 'total'
        ? ($monthData['total_sales'] ?? 0)
        : ($monthData['ads_sales'] ?? 0));
}

function getEfficiencyRate(float $spend, float $salesValue): float
{
    if ($salesValue <= 0.0) {
        return 0.0;
    }

    return round(($spend / $salesValue) * 100, 2);
}

function getEfficiencyTerm(string $salesBasis): string
{
    return $salesBasis === 'total' ? 'TACOS' : 'ACOS';
}

function getSalesLabel(string $salesBasis): string
{
    return $salesBasis === 'total' ? 'Total Sales' : 'Ads Sales';
}

function getAverageEfficiency(array $monthSnapshots): float
{
    if (empty($monthSnapshots)) {
        return 0.0;
    }

    $total = 0.0;

    foreach ($monthSnapshots as $snapshot) {
        $total += (float) ($snapshot['efficiency'] ?? 0.0);
    }

    return round($total / count($monthSnapshots), 2);
}

function getAggregateMonthTotals(array $monthSnapshots): array
{
    $totals = [
        'spend' => 0.0,
        'sales' => 0.0,
    ];

    foreach ($monthSnapshots as $snapshot) {
        $totals['spend'] += (float) ($snapshot['spend'] ?? 0.0);
        $totals['sales'] += (float) ($snapshot['sales'] ?? 0.0);
    }

    return $totals;
}

function buildAnalysisTitle(string $type, int $monthCount): string
{
    $subject = getAnalysisSubject($type);

    if ($monthCount <= 2) {
        return $subject . ' MOM Analysis';
    }

    return $subject . ' Multi-Month Analysis';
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

function buildDisplayRows(
    array $rows,
    array $selectedMonths,
    string $salesBasis,
    array $performerFilters,
    array $performerThresholds
): array {
    $groupedRows = [];

    foreach ($rows as $row) {
        $label = (string) $row['label'];

        if (!isset($groupedRows[$label])) {
            $groupedRows[$label] = [
                'label' => $label,
                'months' => [],
            ];
        }

        $groupedRows[$label]['months'][$row['month_name']] = [
            'spend' => (float) $row['spend'],
            'ads_sales' => (float) $row['ads_sales'],
            'total_sales' => (float) $row['total_sales'],
        ];
    }

    $displayRows = [];

    foreach ($groupedRows as $groupedRow) {
        $monthSnapshots = [];

        foreach ($selectedMonths as $month) {
            $monthData = $groupedRow['months'][$month] ?? [
                'spend' => 0.0,
                'ads_sales' => 0.0,
                'total_sales' => 0.0,
            ];
            $salesValue = getMonthSalesValue($monthData, $salesBasis);

            $monthSnapshots[$month] = [
                'spend' => (float) $monthData['spend'],
                'sales' => $salesValue,
                'efficiency' => getEfficiencyRate((float) $monthData['spend'], $salesValue),
            ];
        }

        $averageEfficiency = getAverageEfficiency($monthSnapshots);
        $aggregateTotals = getAggregateMonthTotals($monthSnapshots);
        $status = getStatus(
            (float) $aggregateTotals['spend'],
            (float) $aggregateTotals['sales'],
            $averageEfficiency,
            $performerThresholds
        );

        if (!matchesPerformerFilter($status, $performerFilters)) {
            continue;
        }

        $displayRows[] = [
            'label' => $groupedRow['label'],
            'months' => $monthSnapshots,
            'average_efficiency' => $averageEfficiency,
            'status' => $status,
            'recommendation' => getRecommendation(
                (float) $aggregateTotals['spend'],
                (float) $aggregateTotals['sales'],
                $averageEfficiency
            ),
        ];
    }

    return $displayRows;
}

function buildExportUrl(array $params, string $format): string
{
    $params['export'] = $format;

    return '?' . http_build_query($params);
}

function buildAdvancedFeatureUrl(array $params): string
{
    return 'advanced_feature.php?' . http_build_query($params);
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

function exportExcel(
    array $displayRows,
    string $type,
    array $selectedMonths,
    string $salesBasis
): void {
    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle(getDimensionLabel($type) . ' Analysis');

    $headers = [getDimensionLabel($type)];
    $percentColumns = [];
    $columnIndex = 2;

    foreach ($selectedMonths as $month) {
        $headers[] = $month . ' Spend';
        $headers[] = $month . ' ' . getSalesLabel($salesBasis);
        $headers[] = $month . ' ' . getEfficiencyTerm($salesBasis);
        $percentColumns[] = Coordinate::stringFromColumnIndex($columnIndex + 2);
        $columnIndex += 3;
    }

    $headers[] = 'Average ' . getEfficiencyTerm($salesBasis);
    $headers[] = 'Performer';
    $headers[] = 'Recommendation';

    $percentColumns[] = Coordinate::stringFromColumnIndex($columnIndex);

    $sheet->fromArray($headers, null, 'A1');

    $rowNumber = 2;
    foreach ($displayRows as $displayRow) {
        $rowData = [$displayRow['label']];

        foreach ($selectedMonths as $month) {
            $monthData = $displayRow['months'][$month];
            $rowData[] = $monthData['spend'];
            $rowData[] = $monthData['sales'];
            $rowData[] = $monthData['efficiency'] / 100;
        }

        $rowData[] = $displayRow['average_efficiency'] / 100;
        $rowData[] = $displayRow['status'];
        $rowData[] = $displayRow['recommendation'];

        $sheet->fromArray($rowData, null, 'A' . $rowNumber);
        $rowNumber++;
    }

    $totalColumnCount = count($headers);
    foreach (range(1, $totalColumnCount) as $index) {
        $column = Coordinate::stringFromColumnIndex($index);
        $sheet->getColumnDimension($column)->setAutoSize(true);
    }

    foreach ($percentColumns as $percentColumn) {
        $sheet->getStyle($percentColumn . '2:' . $percentColumn . max($rowNumber - 1, 2))
            ->getNumberFormat()
            ->setFormatCode('0.00%');
    }

    $fileName = strtolower($type) . '_comparison_' . strtolower($salesBasis) . '_' . date('Ymd_His') . '.xlsx';

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $fileName . '"');
    header('Cache-Control: max-age=0');

    $writer = new Xlsx($spreadsheet);
    $writer->save('php://output');
    exit;
}

function exportPdfView(
    array $displayRows,
    string $type,
    array $selectedMonths,
    string $salesBasis
): void {
    $title = buildAnalysisTitle($type, count($selectedMonths));
    ?>
    <!DOCTYPE html>
    <html>
    <head>
        <title><?= h($title) ?></title>
        <style>
            body { font-family: Arial, sans-serif; margin: 24px; color: #111827; }
            h2 { margin-bottom: 16px; }
            table { width: 100%; border-collapse: collapse; font-size: 11px; }
            th, td { border: 1px solid #d1d5db; padding: 8px; vertical-align: top; text-align: left; }
            thead th { background: #f3f4f6; }
            .text-center { text-align: center; }
            @media print {
                body { margin: 0; }
            }
        </style>
    </head>
    <body>
        <h2><?= h($title) ?></h2>
        <table>
            <thead>
                <tr>
                    <th rowspan="2"><?= h(getDimensionLabel($type)) ?></th>
                    <?php foreach ($selectedMonths as $month): ?>
                        <th colspan="3" class="text-center"><?= h($month) ?></th>
                    <?php endforeach; ?>
                    <th rowspan="2">Average <?= h(getEfficiencyTerm($salesBasis)) ?></th>
                    <th rowspan="2">Performer</th>
                    <th rowspan="2">Recommendation</th>
                </tr>
                <tr>
                    <?php foreach ($selectedMonths as $month): ?>
                        <th>Spend</th>
                        <th>Sales</th>
                        <th><?= h(getEfficiencyTerm($salesBasis)) ?></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($displayRows)): ?>
                    <tr>
                        <td colspan="<?= 6 + (count($selectedMonths) * 3) ?>" class="text-center">No matching data found for the selected filters.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($displayRows as $displayRow): ?>
                        <tr>
                            <td><?= h($displayRow['label']) ?></td>
                            <?php foreach ($selectedMonths as $month): ?>
                                <?php $monthData = $displayRow['months'][$month]; ?>
                                <td><?= number_format($monthData['spend'], 2) ?></td>
                                <td><?= number_format($monthData['sales'], 2) ?></td>
                                <td><?= number_format($monthData['efficiency'], 2) ?>%</td>
                            <?php endforeach; ?>
                            <td><?= number_format($displayRow['average_efficiency'], 2) ?>%</td>
                            <td>
                                <span style="<?= h(getPerformerPdfStyle($displayRow['status'])) ?> display:inline-block;padding:6px 12px;border-radius:999px;font-weight:700;">
                                    <?= h($displayRow['status']) ?>
                                </span>
                            </td>
                            <td><?= h($displayRow['recommendation']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
        <script>
            window.print();
        </script>
    </body>
    </html>
    <?php
    exit;
}

function exportFullPdfView(
    string $type,
    array $selectedMonths,
    string $salesBasis,
    array $kpiSummary,
    string $kpiMonthLabel,
    array $chartData,
    array $criticalWatchlist,
    array $topPerformers,
    array $worstPerformers,
    string $worstFocusLabel,
    array $opportunityRows,
    int $opportunityRowLimit,
    array $analysisRows,
    int $analysisRowLimit,
    array $performerThresholds
): void {
    $title = 'Amazon Ads Dashboard Report';
    $entityLabel = getDimensionLabel($type);
    $entityLabelPlural = getDimensionPluralLabel($type);
    $salesLabel = getSalesLabel($salesBasis);
    $efficiencyLabel = getEfficiencyTerm($salesBasis);
    $visibleOpportunityRows = applyRowLimit($opportunityRows, $opportunityRowLimit);
    $visibleAnalysisRows = applyRowLimit($analysisRows, $analysisRowLimit);
    ?>
    <!DOCTYPE html>
    <html>
    <head>
        <title><?= h($title) ?></title>
        <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
        <style>
            body { font-family: Arial, sans-serif; margin: 24px; color: #111827; font-size: 12px; }
            h1, h2, h3 { margin: 0 0 10px; }
            h1 { font-size: 24px; }
            h2 { font-size: 18px; margin-top: 24px; }
            h3 { font-size: 14px; margin-top: 18px; }
            p { margin: 0 0 10px; }
            table { width: 100%; border-collapse: collapse; margin-top: 10px; }
            th, td { border: 1px solid #d1d5db; padding: 8px; vertical-align: top; text-align: left; }
            thead th { background: #f3f4f6; }
            .kpi-grid { width: 100%; border-collapse: separate; border-spacing: 10px; margin: 10px 0 20px; }
            .kpi-card { border: 1px solid #d1d5db; border-radius: 10px; padding: 12px; width: 25%; }
            .kpi-label { font-size: 10px; text-transform: uppercase; color: #6b7280; margin-bottom: 6px; }
            .kpi-value { font-size: 20px; font-weight: 700; color: #111827; }
            .muted { color: #6b7280; }
            .chip { display: inline-block; padding: 4px 10px; border-radius: 999px; font-weight: 700; font-size: 11px; }
            .chip-top { background: #198754; color: #fff; }
            .chip-mid { background: #FA8128; color: #fff; }
            .chip-bottom { background: #D24040; color: #fff; }
            .chip-na { background: #e5e7eb; color: #374151; }
            .section-note { margin-bottom: 12px; }
            .chart-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-top: 12px; }
            .chart-card { border: 1px solid #d1d5db; border-radius: 10px; padding: 12px; break-inside: avoid; }
            .chart-title { font-size: 13px; font-weight: 700; margin-bottom: 10px; }
            .chart-canvas { width: 100%; height: 260px !important; }
            @media print { body { margin: 0; } }
        </style>
    </head>
    <body>
        <h1><?= h($title) ?></h1>
        <p class="muted">
            <?= h(buildAnalysisTitle($type, count($selectedMonths))) ?>.
            Months: <?= h($kpiMonthLabel) ?>.
            Sales Basis: <?= h($salesLabel) ?>.
            Efficiency Metric: <?= h($efficiencyLabel) ?>.
        </p>
        <p class="muted">
            Performer thresholds:
            Top under <?= h(number_format((float) $performerThresholds['top'], 2)) ?>%,
            Mid <?= h(number_format((float) $performerThresholds['mid_min'], 2)) ?>% to <?= h(number_format((float) $performerThresholds['mid_max'], 2)) ?>%,
            Bottom above <?= h(number_format((float) $performerThresholds['bottom'], 2)) ?>%.
        </p>

        <h2>KPI Summary</h2>
        <table class="kpi-grid">
            <tr>
                <td class="kpi-card">
                    <div class="kpi-label">Total Spend</div>
                    <div class="kpi-value"><?= number_format((float) $kpiSummary['total_spend'], 2) ?></div>
                </td>
                <td class="kpi-card">
                    <div class="kpi-label"><?= h($salesLabel) ?></div>
                    <div class="kpi-value"><?= number_format((float) ($salesBasis === 'total' ? $kpiSummary['total_sales'] : $kpiSummary['total_ads_sales']), 2) ?></div>
                </td>
                <td class="kpi-card">
                    <div class="kpi-label"><?= h($efficiencyLabel) ?></div>
                    <div class="kpi-value"><?= number_format((float) ($salesBasis === 'total' ? $kpiSummary['total_tacos'] : $kpiSummary['average_acos']), 2) ?>%</div>
                </td>
                <td class="kpi-card">
                    <div class="kpi-label">Total Units</div>
                    <div class="kpi-value"><?= number_format((float) $kpiSummary['total_units']) ?></div>
                </td>
            </tr>
            <tr>
                <td class="kpi-card">
                    <div class="kpi-label">Total Sales</div>
                    <div class="kpi-value"><?= number_format((float) $kpiSummary['total_sales'], 2) ?></div>
                </td>
                <td class="kpi-card">
                    <div class="kpi-label">Total Ads Sales</div>
                    <div class="kpi-value"><?= number_format((float) $kpiSummary['total_ads_sales'], 2) ?></div>
                </td>
                <td class="kpi-card">
                    <div class="kpi-label">Conversion Rate</div>
                    <div class="kpi-value"><?= number_format((float) $kpiSummary['conversion_rate'], 2) ?>%</div>
                </td>
                <td class="kpi-card">
                    <div class="kpi-label">CTR</div>
                    <div class="kpi-value"><?= number_format((float) $kpiSummary['ctr'], 2) ?>%</div>
                </td>
            </tr>
        </table>

        <h2>Performance Charts Summary</h2>
        <div class="chart-grid">
            <div class="chart-card">
                <div class="chart-title">Spend vs <?= h($salesLabel) ?> by Month</div>
                <canvas id="pdfSpendSalesChart" class="chart-canvas"></canvas>
            </div>
            <div class="chart-card">
                <div class="chart-title"><?= h($efficiencyLabel) ?> Trend by Month</div>
                <canvas id="pdfEfficiencyChart" class="chart-canvas"></canvas>
            </div>
            <div class="chart-card" style="grid-column: 1 / -1;">
                <div class="chart-title">Top 10 <?= h($entityLabelPlural) ?> by <?= h($salesLabel) ?></div>
                <canvas id="pdfTopEntityChart" class="chart-canvas"></canvas>
            </div>
        </div>

        <h3>Spend vs <?= h($salesLabel) ?> by Month</h3>
        <table>
            <thead>
                <tr>
                    <th>Month</th>
                    <th>Spend</th>
                    <th><?= h($salesLabel) ?></th>
                    <th><?= h($efficiencyLabel) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($chartData['months'])): ?>
                    <tr><td colspan="4" class="text-center">No monthly chart data available.</td></tr>
                <?php else: ?>
                    <?php foreach ($chartData['months'] as $index => $month): ?>
                        <tr>
                            <td><?= h($month) ?></td>
                            <td><?= number_format((float) ($chartData['spend'][$index] ?? 0), 2) ?></td>
                            <td><?= number_format((float) ($chartData['sales'][$index] ?? 0), 2) ?></td>
                            <td><?= number_format((float) ($chartData['efficiency_rate'][$index] ?? 0), 2) ?>%</td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>

        <h3>Top 10 <?= h($entityLabelPlural) ?> by <?= h($salesLabel) ?></h3>
        <table>
            <thead>
                <tr>
                    <th><?= h($entityLabel) ?></th>
                    <th><?= h($salesLabel) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($chartData['top_entity_labels'])): ?>
                    <tr><td colspan="2" class="text-center">No top-entity chart data available.</td></tr>
                <?php else: ?>
                    <?php foreach ($chartData['top_entity_labels'] as $index => $label): ?>
                        <tr>
                            <td><?= h($label) ?></td>
                            <td><?= number_format((float) ($chartData['top_entity_sales'][$index] ?? 0), 2) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>

        <h2>Critical <?= h($entityLabel) ?> Watchlist</h2>
        <p class="section-note muted">Only the currently filtered months are included.</p>
        <table>
            <thead>
                <tr>
                    <th><?= h($entityLabel) ?></th>
                    <th>Current Performer</th>
                    <th>Weak Months</th>
                    <th>Zero Sales Months</th>
                    <th>Total Spend</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($criticalWatchlist)): ?>
                    <tr><td colspan="5" class="text-center">No repeated high-spend low-sales cases found.</td></tr>
                <?php else: ?>
                    <?php foreach ($criticalWatchlist as $row): ?>
                        <?php
                        $chipClass = match ((string) ($row['status'] ?? '')) {
                            'Top Performer' => 'chip chip-top',
                            'Mid Performer' => 'chip chip-mid',
                            'Bottom Performer' => 'chip chip-bottom',
                            default => 'chip chip-na',
                        };
                        ?>
                        <tr>
                            <td><?= h($row['entity']) ?></td>
                            <td><span class="<?= h($chipClass) ?>"><?= h((string) $row['status']) ?></span></td>
                            <td><?= number_format((float) $row['weak_months']) ?></td>
                            <td><?= number_format((float) $row['zero_sales_months']) ?></td>
                            <td><?= number_format((float) $row['total_spend'], 2) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>

        <h2>Top Performing <?= h($entityLabelPlural) ?></h2>
        <table>
            <thead>
                <tr>
                    <th><?= h($entityLabel) ?></th>
                    <th>Total Spend</th>
                    <th><?= h($salesLabel) ?></th>
                    <th><?= h($efficiencyLabel) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($topPerformers)): ?>
                    <tr><td colspan="4" class="text-center">No top performer data available.</td></tr>
                <?php else: ?>
                    <?php foreach ($topPerformers as $row): ?>
                        <tr>
                            <td><?= h($row['entity']) ?></td>
                            <td><?= number_format((float) $row['total_spend'], 2) ?></td>
                            <td><?= number_format((float) $row['total_sales'], 2) ?></td>
                            <td><?= h(formatAcosDisplay((float) $row['total_spend'], (float) $row['total_sales'], (float) $row['efficiency_rate'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>

        <h2>Worst Performing <?= h($entityLabelPlural) ?></h2>
        <p class="section-note muted">
            Months used: <?= h($worstFocusLabel !== '' ? $worstFocusLabel : $kpiMonthLabel) ?>.
        </p>
        <table>
            <thead>
                <tr>
                    <th><?= h($entityLabel) ?></th>
                    <th>Total Spend</th>
                    <th><?= h($salesLabel) ?></th>
                    <th><?= h($efficiencyLabel) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($worstPerformers)): ?>
                    <tr><td colspan="4" class="text-center">No worst performer data available.</td></tr>
                <?php else: ?>
                    <?php foreach ($worstPerformers as $row): ?>
                        <tr>
                            <td><?= h($row['entity']) ?></td>
                            <td><?= number_format((float) $row['total_spend'], 2) ?></td>
                            <td><?= number_format((float) $row['total_sales'], 2) ?></td>
                            <td><?= h(formatAcosDisplay((float) $row['total_spend'], (float) $row['total_sales'], (float) $row['efficiency_rate'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>

        <h2>Opportunity Finder</h2>
        <p class="section-note muted">
            Showing <?= h((string) formatVisibleCount(count($opportunityRows), $opportunityRowLimit)) ?> of <?= h((string) count($opportunityRows)) ?> rows based on the active filters.
        </p>
        <table>
            <thead>
                <tr>
                    <th><?= h($entityLabel) ?></th>
                    <th>Issue</th>
                    <th>Metric Basis</th>
                    <th>Recommendation</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($visibleOpportunityRows)): ?>
                    <tr><td colspan="4" class="text-center">No opportunities matched the current rules.</td></tr>
                <?php else: ?>
                    <?php foreach ($visibleOpportunityRows as $row): ?>
                        <tr>
                            <td><?= h($row['entity']) ?></td>
                            <td><?= h($row['issue']) ?></td>
                            <td><?= h($row['metric_basis']) ?></td>
                            <td><?= h($row['recommendation']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>

        <h2>Analysis Results</h2>
        <p class="section-note muted">
            Showing <?= h((string) formatVisibleCount(count($analysisRows), $analysisRowLimit)) ?> of <?= h((string) count($analysisRows)) ?> filtered rows.
        </p>
        <table>
            <thead>
                <tr>
                    <th rowspan="2"><?= h($entityLabel) ?></th>
                    <?php foreach ($selectedMonths as $month): ?>
                        <th colspan="3"><?= h($month) ?></th>
                    <?php endforeach; ?>
                    <th rowspan="2">Average <?= h($efficiencyLabel) ?></th>
                    <th rowspan="2">Performer</th>
                    <th rowspan="2">Recommendation</th>
                </tr>
                <tr>
                    <?php foreach ($selectedMonths as $month): ?>
                        <th>Spend</th>
                        <th><?= h($salesLabel) ?></th>
                        <th><?= h($efficiencyLabel) ?></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($visibleAnalysisRows)): ?>
                    <tr><td colspan="<?= 6 + (count($selectedMonths) * 3) ?>" class="text-center">No matching data found for the selected filters.</td></tr>
                <?php else: ?>
                    <?php foreach ($visibleAnalysisRows as $displayRow): ?>
                        <tr>
                            <td><?= h($displayRow['label']) ?></td>
                            <?php foreach ($selectedMonths as $month): ?>
                                <?php $monthData = $displayRow['months'][$month]; ?>
                                <td><?= number_format((float) $monthData['spend'], 2) ?></td>
                                <td><?= number_format((float) $monthData['sales'], 2) ?></td>
                                <td><?= number_format((float) $monthData['efficiency'], 2) ?>%</td>
                            <?php endforeach; ?>
                            <td><?= number_format((float) $displayRow['average_efficiency'], 2) ?>%</td>
                            <td><?= h($displayRow['status']) ?></td>
                            <td><?= h($displayRow['recommendation']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
        <script>
            const pdfMonthLabels = <?= json_encode($chartData['months'], JSON_UNESCAPED_SLASHES) ?>;
            const pdfSpendSeries = <?= json_encode($chartData['spend'], JSON_UNESCAPED_SLASHES | JSON_NUMERIC_CHECK) ?>;
            const pdfSalesSeries = <?= json_encode($chartData['sales'], JSON_UNESCAPED_SLASHES | JSON_NUMERIC_CHECK) ?>;
            const pdfEfficiencySeries = <?= json_encode($chartData['efficiency_rate'], JSON_UNESCAPED_SLASHES | JSON_NUMERIC_CHECK) ?>;
            const pdfTopEntityLabels = <?= json_encode($chartData['top_entity_labels'], JSON_UNESCAPED_SLASHES) ?>;
            const pdfTopEntitySales = <?= json_encode($chartData['top_entity_sales'], JSON_UNESCAPED_SLASHES | JSON_NUMERIC_CHECK) ?>;
            const pdfSalesLabel = <?= json_encode($salesLabel, JSON_UNESCAPED_SLASHES) ?>;
            const pdfEfficiencyLabel = <?= json_encode($efficiencyLabel, JSON_UNESCAPED_SLASHES) ?>;
            const pdfEntityLabel = <?= json_encode($entityLabel, JSON_UNESCAPED_SLASHES) ?>;

            function renderPdfCharts() {
                if (typeof Chart === 'undefined') {
                    window.print();
                    return;
                }

                new Chart(document.getElementById('pdfSpendSalesChart'), {
                    type: 'bar',
                    data: {
                        labels: pdfMonthLabels,
                        datasets: [
                            {
                                label: 'Spend',
                                data: pdfSpendSeries,
                                backgroundColor: 'rgba(37, 99, 235, 0.72)',
                                borderRadius: 8,
                            },
                            {
                                label: pdfSalesLabel,
                                data: pdfSalesSeries,
                                backgroundColor: 'rgba(34, 197, 94, 0.72)',
                                borderRadius: 8,
                            }
                        ]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        animation: false,
                        plugins: { legend: { position: 'top' } },
                        scales: { y: { beginAtZero: true } }
                    }
                });

                new Chart(document.getElementById('pdfEfficiencyChart'), {
                    type: 'line',
                    data: {
                        labels: pdfMonthLabels,
                        datasets: [{
                            label: pdfEfficiencyLabel + ' %',
                            data: pdfEfficiencySeries,
                            borderColor: '#f97316',
                            backgroundColor: 'rgba(249, 115, 22, 0.18)',
                            fill: true,
                            tension: 0.35,
                            pointRadius: 4,
                            pointBackgroundColor: '#f97316'
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        animation: false,
                        plugins: { legend: { position: 'top' } },
                        scales: { y: { beginAtZero: true } }
                    }
                });

                new Chart(document.getElementById('pdfTopEntityChart'), {
                    type: 'bar',
                    data: {
                        labels: pdfTopEntityLabels,
                        datasets: [{
                            label: pdfEntityLabel + ' ' + pdfSalesLabel,
                            data: pdfTopEntitySales,
                            backgroundColor: 'rgba(168, 85, 247, 0.7)',
                            borderRadius: 8
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        animation: false,
                        indexAxis: 'y',
                        plugins: { legend: { position: 'top' } },
                        scales: { x: { beginAtZero: true } }
                    }
                });

                window.setTimeout(() => window.print(), 400);
            }

            window.addEventListener('load', renderPdfCharts);
        </script>
    </body>
    </html>
    <?php
    exit;
}

function getDefaultPerformerThresholds(string $salesBasis): array
{
    if ($salesBasis === 'total') {
        return [
            'top' => 10.0,
            'mid_min' => 10.0,
            'mid_max' => 15.0,
            'bottom' => 15.0,
        ];
    }

    return [
        'top' => 25.0,
        'mid_min' => 25.0,
        'mid_max' => 40.0,
        'bottom' => 40.0,
    ];
}

function sanitizeThreshold($value, float $default): float
{
    if ($value === null || $value === '') {
        return $default;
    }

    return max(0.0, (float) $value);
}

function normalizePerformerThresholds(array $thresholds): array
{
    $thresholds['mid_min'] = max($thresholds['top'], $thresholds['mid_min']);
    $thresholds['mid_max'] = max($thresholds['mid_min'], $thresholds['mid_max']);
    $thresholds['bottom'] = max($thresholds['mid_max'], $thresholds['bottom']);

    return $thresholds;
}

function getStatus($spend, $sales, $efficiencyRate, array $performerThresholds): string
{
    if ((float) $spend <= 0.0 && (float) $sales <= 0.0) {
        return 'Not Applicable';
    }

    if ((float) $spend > 0.0 && (float) $sales <= 0.0) {
        return 'Bottom Performer';
    }

    if ((float) $efficiencyRate < (float) $performerThresholds['top']) {
        return 'Top Performer';
    }

    if ((float) $efficiencyRate >= (float) $performerThresholds['mid_min']
        && (float) $efficiencyRate <= (float) $performerThresholds['mid_max']) {
        return 'Mid Performer';
    }

    if ((float) $efficiencyRate > (float) $performerThresholds['bottom']) {
        return 'Bottom Performer';
    }

    if ((float) $efficiencyRate <= (float) $performerThresholds['mid_max']) {
        return 'Mid Performer';
    }

    return 'Bottom Performer';
}

function matchesPerformerFilter(string $status, array $performerFilters): bool
{
    if (empty($performerFilters) || in_array('all', $performerFilters, true)) {
        return true;
    }

    return
        (in_array('top', $performerFilters, true) && $status === 'Top Performer')
        || (in_array('mid', $performerFilters, true) && $status === 'Mid Performer')
        || (in_array('bottom', $performerFilters, true) && $status === 'Bottom Performer')
        || (in_array('na', $performerFilters, true) && $status === 'Not Applicable');
}

function getRecommendation($spend, $sales, $efficiencyRate): string
{
    if ((float) $sales <= 0.0) {
        return 'No sales generated. Review targeting.';
    }

    if ((float) $efficiencyRate < 25.0) {
        return 'Strong performance. Consider increasing budget.';
    }

    if ((float) $efficiencyRate <= 40.0) {
        return 'Average performance. Monitor and optimize keywords.';
    }

    return 'Inefficient spend. Reduce bids or pause low converting keywords.';
}

function fetchSingleRow(mysqli $conn, string $sql): array
{
    $result = mysqli_query($conn, $sql);

    if (!$result) {
        return [];
    }

    $row = mysqli_fetch_assoc($result) ?: [];
    mysqli_free_result($result);

    return $row;
}

function fetchAllRows(mysqli $conn, string $sql): array
{
    $result = mysqli_query($conn, $sql);

    if (!$result) {
        return [];
    }

    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_free_result($result);

    return $rows;
}

function fetchDashboardKpis(mysqli $conn, array $months = []): array
{
    $monthFilterSql = buildMonthFilterSql($conn, $months);

    $row = fetchSingleRow(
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

    $totalSpend = (float) ($row['total_spend'] ?? 0);
    $totalAdsSales = (float) ($row['total_ads_sales'] ?? 0);
    $totalSales = (float) ($row['total_sales'] ?? 0);
    $totalUnits = (float) ($row['total_units'] ?? 0);
    $totalSessions = (float) ($row['total_sessions'] ?? 0);
    $totalClicks = (float) ($row['total_clicks'] ?? 0);
    $totalImpressions = (float) ($row['total_impressions'] ?? 0);

    return [
        'total_spend' => $totalSpend,
        'total_ads_sales' => $totalAdsSales,
        'average_acos' => $totalAdsSales > 0 ? round(($totalSpend / $totalAdsSales) * 100, 2) : 0.0,
        'total_tacos' => $totalSales > 0 ? round(($totalSpend / $totalSales) * 100, 2) : 0.0,
        'total_units' => $totalUnits,
        'total_sales' => $totalSales,
        'conversion_rate' => $totalSessions > 0 ? round(($totalUnits / $totalSessions) * 100, 2) : 0.0,
        'ctr' => $totalImpressions > 0 ? round(($totalClicks / $totalImpressions) * 100, 2) : 0.0,
        'total_skus' => (int) ($row['total_skus'] ?? 0),
        'total_asins' => (int) ($row['total_asins'] ?? 0),
    ];
}

function fetchPerformanceChartData(
    mysqli $conn,
    string $dimension = 'sku',
    string $salesBasis = 'ads',
    array $months = []
): array
{
    $dimensionColumn = getDimensionColumn($dimension);
    $dimensionEntity = getDimensionEntityExpression($dimension);
    $dimensionFilter = getDimensionDataFilter($dimension);
    $salesColumn = $salesBasis === 'total' ? 'total_sales' : 'sales';
    $monthFilterSql = buildMonthFilterSql($conn, $months);

    $monthlyRows = fetchAllRows(
        $conn,
        "SELECT
            month_name,
            SUM(spend) AS total_spend,
            SUM({$salesColumn}) AS total_sales,
            CASE WHEN SUM({$salesColumn}) > 0 THEN (SUM(spend) / SUM({$salesColumn})) * 100 ELSE 0 END AS efficiency_rate
         FROM monthly_ads
         WHERE " . validDataFilter() . $monthFilterSql . "
         GROUP BY month_name
         ORDER BY STR_TO_DATE(CONCAT('01-', month_name), '%d-%b-%y')"
    );

    $topEntityRows = fetchAllRows(
        $conn,
        "SELECT
            {$dimensionEntity} AS entity,
            SUM({$salesColumn}) AS total_sales
         FROM monthly_ads
         WHERE " . $dimensionFilter . $monthFilterSql . "
         GROUP BY {$dimensionEntity}
         ORDER BY total_sales DESC
         LIMIT 10"
    );

    return [
        'months' => array_column($monthlyRows, 'month_name'),
        'spend' => array_map('floatval', array_column($monthlyRows, 'total_spend')),
        'sales' => array_map('floatval', array_column($monthlyRows, 'total_sales')),
        'efficiency_rate' => array_map('floatval', array_column($monthlyRows, 'efficiency_rate')),
        'top_entity_labels' => array_column($topEntityRows, 'entity'),
        'top_entity_sales' => array_map('floatval', array_column($topEntityRows, 'total_sales')),
    ];
}

function fetchPerformerTable(
    mysqli $conn,
    string $direction,
    string $dimension = 'sku',
    array $focusMonths = [],
    string $salesBasis = 'ads'
): array
{
    $orderDirection = strtoupper($direction) === 'DESC' ? 'DESC' : 'ASC';
    $dimensionColumn = getDimensionColumn($dimension);
    $dimensionEntity = getDimensionEntityExpression($dimension);
    $dimensionFilter = getDimensionDataFilter($dimension);
    $salesColumn = $salesBasis === 'total' ? 'total_sales' : 'sales';
    $monthFilterSql = buildMonthFilterSql($conn, $focusMonths);

    if ($orderDirection === 'ASC') {
        return fetchAllRows(
            $conn,
            "SELECT
                {$dimensionEntity} AS entity,
                SUM(spend) AS total_spend,
                SUM({$salesColumn}) AS total_sales,
                CASE
                    WHEN SUM({$salesColumn}) > 0 THEN (SUM(spend) / SUM({$salesColumn})) * 100
                    ELSE 0
                END AS efficiency_rate
             FROM monthly_ads
             WHERE " . $dimensionFilter . $monthFilterSql . "
             GROUP BY {$dimensionEntity}
             HAVING SUM({$salesColumn}) > 0
             ORDER BY efficiency_rate ASC, total_sales DESC
             LIMIT 5"
        );
    }

    if (count($focusMonths) < 2) {
        return [];
    }

    $safeMonths = array_map(
        static fn(string $month): string => "'" . mysqli_real_escape_string($conn, $month) . "'",
        array_values($focusMonths)
    );
    $monthListSql = implode(', ', $safeMonths);
    $requiredWeakMonths = count($focusMonths);

    $strictRows = fetchAllRows(
        $conn,
        "SELECT
            monthly_rollup.entity,
            SUM(monthly_rollup.month_spend) AS total_spend,
            SUM(monthly_rollup.month_sales) AS total_sales,
            SUM(
                CASE
                    WHEN monthly_rollup.month_name IN ({$monthListSql})
                        AND monthly_rollup.month_spend >= " . WORST_PERFORMER_MIN_MONTHLY_SPEND . "
                        AND monthly_rollup.month_sales <= monthly_rollup.month_spend
                    THEN 1 ELSE 0
                END
            ) AS focus_weak_months,
            SUM(
                CASE
                    WHEN monthly_rollup.month_name IN ({$monthListSql})
                        AND monthly_rollup.month_spend >= " . WORST_PERFORMER_MIN_MONTHLY_SPEND . "
                        AND monthly_rollup.month_sales = 0
                    THEN 1 ELSE 0
                END
            ) AS focus_zero_sales_months,
            SUM(
                CASE
                    WHEN monthly_rollup.month_name IN ({$monthListSql})
                    THEN monthly_rollup.month_spend ELSE 0
                END
            ) AS focus_spend,
            SUM(
                CASE
                    WHEN monthly_rollup.month_name IN ({$monthListSql})
                    THEN monthly_rollup.month_sales ELSE 0
                END
            ) AS focus_sales,
            CASE
                WHEN SUM(monthly_rollup.month_sales) > 0 THEN (SUM(monthly_rollup.month_spend) / SUM(monthly_rollup.month_sales)) * 100
                ELSE 0
            END AS efficiency_rate
         FROM (
            SELECT
                {$dimensionEntity} AS entity,
                month_name,
                SUM(spend) AS month_spend,
                SUM({$salesColumn}) AS month_sales
            FROM monthly_ads
            WHERE " . $dimensionFilter . "
                AND month_name IN ({$monthListSql})
            GROUP BY {$dimensionEntity}, month_name
         ) AS monthly_rollup
         GROUP BY monthly_rollup.entity
         HAVING SUM(monthly_rollup.month_spend) >= " . WORST_PERFORMER_MIN_TOTAL_SPEND . "
            AND focus_weak_months >= {$requiredWeakMonths}
        ORDER BY
            focus_zero_sales_months DESC,
            focus_spend DESC,
            focus_sales ASC,
            efficiency_rate DESC
         LIMIT 5"
    );

    if (count($strictRows) >= 5) {
        return $strictRows;
    }

    $strictEntities = array_map(
        static fn(array $row): string => "'" . mysqli_real_escape_string($conn, (string) ($row['entity'] ?? '')) . "'",
        $strictRows
    );
    $excludeStrictSql = $strictEntities !== []
        ? ' AND monthly_rollup.entity NOT IN (' . implode(', ', $strictEntities) . ')'
        : '';

    $supplementalRows = fetchAllRows(
        $conn,
        "SELECT
            monthly_rollup.entity,
            SUM(monthly_rollup.month_spend) AS total_spend,
            SUM(monthly_rollup.month_sales) AS total_sales,
            SUM(
                CASE
                    WHEN monthly_rollup.month_name IN ({$monthListSql})
                        AND monthly_rollup.month_spend >= " . WORST_PERFORMER_MIN_MONTHLY_SPEND . "
                        AND monthly_rollup.month_sales <= monthly_rollup.month_spend
                    THEN 1 ELSE 0
                END
            ) AS focus_weak_months,
            SUM(
                CASE
                    WHEN monthly_rollup.month_name IN ({$monthListSql})
                        AND monthly_rollup.month_spend >= " . WORST_PERFORMER_MIN_MONTHLY_SPEND . "
                        AND monthly_rollup.month_sales = 0
                    THEN 1 ELSE 0
                END
            ) AS focus_zero_sales_months,
            SUM(
                CASE
                    WHEN monthly_rollup.month_name IN ({$monthListSql})
                    THEN monthly_rollup.month_spend ELSE 0
                END
            ) AS focus_spend,
            SUM(
                CASE
                    WHEN monthly_rollup.month_name IN ({$monthListSql})
                    THEN monthly_rollup.month_sales ELSE 0
                END
            ) AS focus_sales,
            CASE
                WHEN SUM(monthly_rollup.month_sales) > 0 THEN (SUM(monthly_rollup.month_spend) / SUM(monthly_rollup.month_sales)) * 100
                ELSE 0
            END AS efficiency_rate
         FROM (
            SELECT
                {$dimensionEntity} AS entity,
                month_name,
                SUM(spend) AS month_spend,
                SUM({$salesColumn}) AS month_sales
            FROM monthly_ads
            WHERE " . $dimensionFilter . "
                AND month_name IN ({$monthListSql})
            GROUP BY {$dimensionEntity}, month_name
         ) AS monthly_rollup
         GROUP BY monthly_rollup.entity
         HAVING SUM(monthly_rollup.month_spend) >= " . WORST_PERFORMER_MIN_TOTAL_SPEND . "
            AND focus_weak_months >= 1
            AND focus_spend >= " . WORST_PERFORMER_MIN_TOTAL_SPEND . "
            AND focus_sales <= focus_spend" .
            $excludeStrictSql . "
        ORDER BY
            focus_zero_sales_months DESC,
            focus_weak_months DESC,
            focus_spend DESC,
            focus_sales ASC,
            efficiency_rate DESC
         LIMIT 5"
    );

    return array_slice(array_merge($strictRows, $supplementalRows), 0, 5);
}

function fetchCriticalWatchlist(
    mysqli $conn,
    string $dimension = 'sku',
    array $focusMonths = [],
    string $salesBasis = 'ads',
    array $performerThresholds = []
): array
{
    if ($focusMonths === []) {
        return [];
    }

    $dimensionColumn = getDimensionColumn($dimension);
    $dimensionEntity = getDimensionEntityExpression($dimension);
    $dimensionFilter = getDimensionDataFilter($dimension);
    $safeMonths = array_map(
        static fn(string $month): string => "'" . mysqli_real_escape_string($conn, $month) . "'",
        array_values($focusMonths)
    );
    $monthListSql = implode(', ', $safeMonths);

    $rows = fetchAllRows(
        $conn,
        "SELECT
            {$dimensionEntity} AS entity,
            month_name,
            SUM(spend) AS month_spend,
            SUM(sales) AS month_ads_sales,
            SUM(total_sales) AS month_total_sales
         FROM monthly_ads
         WHERE " . $dimensionFilter . "
            AND month_name IN ({$monthListSql})
         GROUP BY {$dimensionEntity}, month_name
         ORDER BY {$dimensionEntity} ASC"
    );

    $groupedRows = [];

    foreach ($rows as $row) {
        $entity = (string) ($row['entity'] ?? '');

        if ($entity === '') {
            continue;
        }

        if (!isset($groupedRows[$entity])) {
            $groupedRows[$entity] = [];
        }

        $groupedRows[$entity][(string) $row['month_name']] = [
            'spend' => (float) ($row['month_spend'] ?? 0),
            'ads_sales' => (float) ($row['month_ads_sales'] ?? 0),
            'total_sales' => (float) ($row['month_total_sales'] ?? 0),
        ];
    }

    $watchlist = [];

    foreach ($groupedRows as $entity => $monthRows) {
        $monthSnapshots = [];
        $totalSpend = 0.0;
        $totalSales = 0.0;
        $weakMonths = 0;
        $zeroSalesMonths = 0;

        foreach ($focusMonths as $month) {
            $monthData = $monthRows[$month] ?? [
                'spend' => 0.0,
                'ads_sales' => 0.0,
                'total_sales' => 0.0,
            ];
            $salesValue = getMonthSalesValue($monthData, $salesBasis);
            $spend = (float) $monthData['spend'];

            $monthSnapshots[$month] = [
                'spend' => $spend,
                'sales' => $salesValue,
                'efficiency' => getEfficiencyRate($spend, $salesValue),
            ];

            $totalSpend += $spend;
            $totalSales += $salesValue;

            if ($spend >= WORST_PERFORMER_MIN_MONTHLY_SPEND && $salesValue <= $spend) {
                $weakMonths++;
            }

            if ($spend >= WORST_PERFORMER_MIN_MONTHLY_SPEND && $salesValue <= 0.0) {
                $zeroSalesMonths++;
            }
        }

        if ($totalSpend < WORST_PERFORMER_MIN_TOTAL_SPEND || $weakMonths === 0) {
            continue;
        }

        $averageEfficiency = getAverageEfficiency($monthSnapshots);
        $status = getStatus($totalSpend, $totalSales, $averageEfficiency, $performerThresholds);

        if ($status === 'Top Performer') {
            continue;
        }

        $watchlist[] = [
            'entity' => $entity,
            'total_spend' => $totalSpend,
            'total_sales' => $totalSales,
            'zero_sales_months' => $zeroSalesMonths,
            'weak_months' => $weakMonths,
            'status' => $status,
        ];
    }

    usort(
        $watchlist,
        static function (array $left, array $right): int {
            return
                ($right['zero_sales_months'] <=> $left['zero_sales_months'])
                ?: ($right['weak_months'] <=> $left['weak_months'])
                ?: ($right['total_spend'] <=> $left['total_spend'])
                ?: ($left['total_sales'] <=> $right['total_sales']);
        }
    );

    return array_slice($watchlist, 0, 5);
}

function fetchOpportunityRows(
    mysqli $conn,
    string $dimension = 'sku',
    array $months = [],
    string $salesBasis = 'ads'
): array
{
    $dimensionColumn = getDimensionColumn($dimension);
    $dimensionEntity = getDimensionEntityExpression($dimension);
    $dimensionFilter = getDimensionDataFilter($dimension);
    $monthFilterSql = buildMonthFilterSql($conn, $months);
    $trafficThresholds = getOpportunityTrafficThresholds($salesBasis);
    $rows = fetchAllRows(
        $conn,
        "SELECT
            {$dimensionEntity} AS entity,
            SUM(sessions) AS sessions,
            AVG(conversion_rate) AS conversion_rate,
            SUM(clicks) AS clicks,
            SUM(impressions) AS impressions,
            SUM(spend) AS spend,
            SUM(sales) AS ads_sales,
            SUM(total_sales) AS total_sales
         FROM monthly_ads
         WHERE " . $dimensionFilter . $monthFilterSql . "
         GROUP BY {$dimensionEntity}
         ORDER BY {$dimensionEntity} ASC"
    );

    $opportunities = [];

    foreach ($rows as $row) {
        $entity = (string) ($row['entity'] ?? '');
        $sessions = (float) ($row['sessions'] ?? 0);
        $conversionRate = (float) ($row['conversion_rate'] ?? 0);
        $clicks = (float) ($row['clicks'] ?? 0);
        $impressions = (float) ($row['impressions'] ?? 0);
        $spend = (float) ($row['spend'] ?? 0);
        $sales = (float) ($salesBasis === 'total'
            ? ($row['total_sales'] ?? 0)
            : ($row['ads_sales'] ?? 0));
        $salesLabel = $salesBasis === 'total' ? 'Total Sales' : 'Ads Sales';
        $trafficValue = $salesBasis === 'ads' ? $impressions : $sessions;
        $rateValue = $salesBasis === 'ads'
            ? ($impressions > 0 ? ($clicks / $impressions) * 100 : 0.0)
            : $conversionRate;

        if ($trafficValue > (float) $trafficThresholds['high_traffic_min']
            && $rateValue < (float) $trafficThresholds['low_rate_max']) {
            $opportunities[] = [
                'entity' => $entity,
                'issue' => (string) $trafficThresholds['high_label'],
                'metric_basis' => (string) $trafficThresholds['traffic_metric'] . ': ' . number_format($trafficValue, 0)
                    . ' | ' . (string) $trafficThresholds['rate_metric'] . ': ' . number_format($rateValue, 2) . '%',
                'recommendation' => 'High traffic but low conversion. Improve product listing.',
            ];
        }

        if ($spend > 5000 && $sales < $spend) {
            $opportunities[] = [
                'entity' => $entity,
                'issue' => 'High Spend, Low Sales',
                'metric_basis' => 'Spend: ' . number_format($spend, 2) . ' | ' . $salesLabel . ': ' . number_format($sales, 2),
                'recommendation' => 'Ad spend inefficient. Review keyword targeting.',
            ];
        }

        if ($trafficValue < (float) $trafficThresholds['low_traffic_max']
            && $rateValue > (float) $trafficThresholds['high_rate_min']) {
            $opportunities[] = [
                'entity' => $entity,
                'issue' => (string) $trafficThresholds['low_label'],
                'metric_basis' => (string) $trafficThresholds['traffic_metric'] . ': ' . number_format($trafficValue, 0)
                    . ' | ' . (string) $trafficThresholds['rate_metric'] . ': ' . number_format($rateValue, 2) . '%',
                'recommendation' => 'Good conversion rate. Increase traffic via ads.',
            ];
        }
    }

    return $opportunities;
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

function validDataFilter(): string
{
    return "COALESCE(sku, '') <> 'sku'
        AND COALESCE(asin, '') <> 'asin'
        AND COALESCE(month_name, '') <> 'month_name'";
}

function buildMonthlyAggregateSubquery(string $keyColumn, bool $withSearch): string
{
    $filters = validDataFilter() . ' AND month_name = ?';

    if ($keyColumn === 'sku' && $withSearch) {
        $filters .= ' AND sku LIKE ?';
    }

    $filters .= " AND (? = 'all' OR asin = ?)";

    return "
        SELECT
            {$keyColumn},
            SUM(spend) AS spend,
            SUM(sales) AS ads_sales,
            SUM(total_sales) AS total_sales
        FROM monthly_ads
        WHERE {$filters}
        GROUP BY {$keyColumn}
    ";
}

function buildTypeString(bool $withSearch): string
{
    return $withSearch ? 'ssss' : 'sss';
}

function buildParams(string $month, string $asin, string $skuLike, bool $withSearch): array
{
    if ($withSearch) {
        return [$month, $skuLike, $asin, $asin];
    }

    return [$month, $asin, $asin];
}

function addQueryParams(array &$params, string &$types, array $segmentParams, bool $withSearch): void
{
    $types .= buildTypeString($withSearch);

    foreach ($segmentParams as $param) {
        $params[] = $param;
    }
}

function executePreparedQuery(mysqli $conn, string $sql, string $types, array $params): array
{
    $stmt = mysqli_prepare($conn, $sql);

    if (!$stmt) {
        return [];
    }

    mysqli_stmt_bind_param($stmt, $types, ...$params);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);

    if (!$result) {
        mysqli_stmt_close($stmt);
        return [];
    }

    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);

    mysqli_free_result($result);
    mysqli_stmt_close($stmt);

    return $rows;
}

function buildMonthInClause(array $selectedMonths): string
{
    return implode(', ', array_fill(0, count($selectedMonths), '?'));
}

function getSkuAnalysisRows(mysqli $conn, array $selectedMonths, string $asin, string $skuSearch): array
{
    if (empty($selectedMonths)) {
        return [];
    }

    $withSearch = $skuSearch !== '';
    $normalizedSearch = normalizeSearchTerm($skuSearch);
    $monthPlaceholders = buildMonthInClause($selectedMonths);
    $skuEntityExpression = getDimensionEntityExpression('sku');

    $sql = "
        SELECT
            {$skuEntityExpression} AS label,
            month_name,
            SUM(spend) AS spend,
            SUM(sales) AS ads_sales,
            SUM(total_sales) AS total_sales
        FROM monthly_ads
        WHERE " . validDataFilter() . "
          AND month_name IN ({$monthPlaceholders})
          AND (? = 'all' OR asin = ?)" .
          ($withSearch ? "
          AND (" . buildFlexibleSearchCondition('sku') . " OR " . buildFlexibleSearchCondition('asin') . ")" : '') . "
        GROUP BY {$skuEntityExpression}, month_name
        ORDER BY {$skuEntityExpression} ASC, STR_TO_DATE(CONCAT('01-', month_name), '%d-%b-%y') ASC
    ";

    $types = str_repeat('s', count($selectedMonths)) . 'ss' . ($withSearch ? 'ssss' : '');
    $params = array_merge(
        $selectedMonths,
        [$asin, $asin],
        $withSearch ? [
            '%' . strtolower($skuSearch) . '%',
            '%' . $normalizedSearch . '%',
            '%' . strtolower($skuSearch) . '%',
            '%' . $normalizedSearch . '%',
        ] : []
    );

    return executePreparedQuery($conn, $sql, $types, $params);
}

function getDimensionAnalysisRows(
    mysqli $conn,
    array $selectedMonths,
    string $dimension,
    string $searchTerm,
    string $selectedEntity = 'all'
): array
{
    if (empty($selectedMonths)) {
        return [];
    }

    $dimensionColumn = getDimensionColumn($dimension);
    $dimensionEntity = getDimensionEntityExpression($dimension);
    $dimensionFilter = getDimensionDataFilter($dimension);
    $withSearch = $searchTerm !== '';
    $normalizedSearch = normalizeSearchTerm($searchTerm);
    $withSelectedEntity = $selectedEntity !== 'all';
    $monthPlaceholders = buildMonthInClause($selectedMonths);

    $sql = "
        SELECT
            {$dimensionEntity} AS label,
            month_name,
            SUM(spend) AS spend,
            SUM(sales) AS ads_sales,
            SUM(total_sales) AS total_sales
        FROM monthly_ads
        WHERE " . $dimensionFilter . "
          AND month_name IN ({$monthPlaceholders})" .
          ($withSelectedEntity ? "
          AND {$dimensionColumn} = ?" : '') .
          ($withSearch ? "
          AND " . buildFlexibleSearchCondition($dimensionColumn) : '') . "
        GROUP BY {$dimensionEntity}, month_name
        ORDER BY {$dimensionEntity} ASC, STR_TO_DATE(CONCAT('01-', month_name), '%d-%b-%y') ASC
    ";

    $types = str_repeat('s', count($selectedMonths))
        . ($withSelectedEntity ? 's' : '')
        . ($withSearch ? 'ss' : '');
    $params = $selectedMonths;

    if ($withSelectedEntity) {
        $params[] = $selectedEntity;
    }

    if ($withSearch) {
        $params[] = '%' . strtolower($searchTerm) . '%';
        $params[] = '%' . $normalizedSearch . '%';
    }

    return executePreparedQuery($conn, $sql, $types, $params);
}

$type = $_GET['type'] ?? 'sku';
$allowedTypes = ['sku', 'asin', 'category'];

if (!in_array($type, $allowedTypes, true)) {
    $type = 'sku';
}

$statusFilter = $_GET['status_filter'] ?? ['all'];
$asin = $_GET['asin'] ?? 'all';
$entityFilter = $_GET['entity_filter'] ?? 'all';
$searchTerm = trim((string) ($_GET['search'] ?? ($_GET['sku_search'] ?? '')));
$salesBasis = $_GET['sales_basis'] ?? 'ads';

$months = fetchSingleColumn(
    $conn,
    "SELECT DISTINCT month_name
     FROM monthly_ads
     WHERE " . validDataFilter() . "
     ORDER BY STR_TO_DATE(CONCAT('01-', month_name), '%d-%b-%y')"
);

$availableMonthCount = count($months);
$defaultMonthCount = $availableMonthCount >= 2 ? 2 : $availableMonthCount;
$requestedMonthCount = (int) ($_GET['month_count'] ?? $defaultMonthCount);
$monthCount = $availableMonthCount >= 2
    ? max(2, min($availableMonthCount, $requestedMonthCount))
    : $defaultMonthCount;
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

$selectedMonths = resolveSelectedMonths($months, $requestedMonths, $monthCount);

$asins = fetchDimensionOptions($conn, 'asin');
$categories = fetchDimensionOptions($conn, 'category');

$allowedStatuses = ['all', 'top', 'mid', 'bottom', 'na'];

if (!is_array($statusFilter)) {
    $statusFilter = [$statusFilter];
}

$statusFilter = array_values(array_unique(array_intersect($allowedStatuses, $statusFilter)));

if ($statusFilter === []) {
    $statusFilter = ['all'];
}

if (count($statusFilter) > 1) {
    $statusFilter = array_values(array_filter($statusFilter, static fn(string $value): bool => $value !== 'all'));

    if ($statusFilter === []) {
        $statusFilter = ['all'];
    }
}

$allowedSalesBasis = ['ads', 'total'];
if (!in_array($salesBasis, $allowedSalesBasis, true)) {
    $salesBasis = 'ads';
}

$defaultThresholds = getDefaultPerformerThresholds($salesBasis);
$performerThresholds = normalizePerformerThresholds([
    'top' => sanitizeThreshold($_GET['top_threshold'] ?? null, $defaultThresholds['top']),
    'mid_min' => sanitizeThreshold($_GET['mid_min_threshold'] ?? null, $defaultThresholds['mid_min']),
    'mid_max' => sanitizeThreshold($_GET['mid_max_threshold'] ?? null, $defaultThresholds['mid_max']),
    'bottom' => sanitizeThreshold($_GET['bottom_threshold'] ?? null, $defaultThresholds['bottom']),
]);
$analysisRowLimit = normalizeRowLimit($_GET['analysis_row_limit'] ?? 10, 10);
$opportunityRowLimit = normalizeRowLimit($_GET['opportunity_row_limit'] ?? 10, 10);
$allowedScrollTargets = ['analysis-results', 'opportunity-finder'];
$scrollTo = (string) ($_GET['scroll_to'] ?? '');

if (!in_array($scrollTo, $allowedScrollTargets, true)) {
    $scrollTo = '';
}

$rows = [];
$showResults = isset($_GET['type']) && count($selectedMonths) >= 2;

if ($showResults) {
    if ($type === 'sku') {
        $rows = getSkuAnalysisRows($conn, $selectedMonths, $asin, $searchTerm);
    } else {
        $rows = getDimensionAnalysisRows($conn, $selectedMonths, $type, $searchTerm, $entityFilter);
    }
}

$displayRows = $showResults ? buildDisplayRows(
    $rows,
    $selectedMonths,
    $salesBasis,
    $statusFilter,
    $performerThresholds
) : [];
$analysisVisibleRows = applyRowLimit($displayRows, $analysisRowLimit);

if ($showResults && isset($_GET['export'])) {
    if ($_GET['export'] === 'excel') {
        exportExcel($displayRows, $type, $selectedMonths, $salesBasis);
    }

    if ($_GET['export'] === 'pdf') {
        exportPdfView($displayRows, $type, $selectedMonths, $salesBasis);
    }
}

$queryParams = [
    'type' => $type,
    'month_count' => $monthCount,
    'selected_months' => $selectedMonths,
    'asin' => $asin,
    'entity_filter' => $entityFilter,
    'search' => $searchTerm,
    'sales_basis' => $salesBasis,
    'status_filter' => $statusFilter,
    'top_threshold' => $performerThresholds['top'],
    'mid_min_threshold' => $performerThresholds['mid_min'],
    'mid_max_threshold' => $performerThresholds['mid_max'],
    'bottom_threshold' => $performerThresholds['bottom'],
    'analysis_row_limit' => $analysisRowLimit,
    'opportunity_row_limit' => $opportunityRowLimit,
    'scroll_to' => $scrollTo,
];

$entityLabel = getDimensionLabel($type);
$entityLabelPlural = getDimensionPluralLabel($type);
$filterLabel = $type === 'sku' ? 'ASIN' : $entityLabel;
$filterOptions = $type === 'category' ? $categories : $asins;
$currentFilterValue = $type === 'sku' ? $asin : $entityFilter;
$searchLabel = $type === 'sku' ? 'Search SKU' : 'Search ' . $entityLabel;
$searchPlaceholder = $type === 'sku' ? 'SKU Search' : $entityLabel . ' Search';
$advancedFeatureUrl = buildAdvancedFeatureUrl($queryParams);
$worstFocusMonths = count($selectedMonths) >= 2
    ? $selectedMonths
    : getDefaultSelectedMonths($months, min(2, count($months)));
$worstFocusLabel = implode(' & ', $worstFocusMonths);
$kpiMonths = $selectedMonths;
$kpiSummary = fetchDashboardKpis($conn, $kpiMonths);
$kpiMonthLabel = $kpiMonths !== [] ? implode(', ', $kpiMonths) : 'all months';
$chartData = fetchPerformanceChartData($conn, $type, $salesBasis, $selectedMonths);
$topPerformers = fetchPerformerTable($conn, 'ASC', $type, $selectedMonths, $salesBasis);
$worstPerformers = fetchPerformerTable($conn, 'DESC', $type, $worstFocusMonths, $salesBasis);
$criticalWatchlist = fetchCriticalWatchlist(
    $conn,
    $type,
    $selectedMonths,
    $salesBasis,
    $performerThresholds
);
$opportunityRows = fetchOpportunityRows($conn, $type, $selectedMonths, $salesBasis);
$visibleOpportunityRows = applyRowLimit($opportunityRows, $opportunityRowLimit);

if ($showResults && isset($_GET['export']) && $_GET['export'] === 'pdf_full') {
    exportFullPdfView(
        $type,
        $selectedMonths,
        $salesBasis,
        $kpiSummary,
        $kpiMonthLabel,
        $chartData,
        $criticalWatchlist,
        $topPerformers,
        $worstPerformers,
        $worstFocusLabel,
        $opportunityRows,
        $opportunityRowLimit,
        $displayRows,
        $analysisRowLimit,
        $performerThresholds
    );
}
?>

<!DOCTYPE html>
<html>
<head>
<title>Amazon Ads Analytics Dashboard</title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<style>
:root {
    --performer-top: #198754;
    --performer-mid: #FA8128;
    --performer-bottom: #D24040;
    --performer-na-bg: #e5e7eb;
    --performer-na-text: #374151;
}

body {
    background: #f6f8fb;
}

.card {
    border-radius: 10px;
}

.table th {
    background: #f2f4f7;
}

.dashboard-shell {
    display: grid;
    gap: 24px;
}

.toolbar-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 16px;
    flex-wrap: wrap;
}

.advanced-link {
    border-radius: 999px;
    padding: 10px 16px;
    font-weight: 600;
}

.kpi-card {
    border: 0;
    border-radius: 20px;
    background: linear-gradient(135deg, #ffffff 0%, #f8fbff 100%);
    box-shadow: 0 18px 38px rgba(15, 23, 42, 0.08);
    height: 100%;
}

.kpi-label {
    font-size: 0.8rem;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: #64748b;
    margin-bottom: 10px;
}

.kpi-value {
    font-size: 2rem;
    line-height: 1.1;
    font-weight: 700;
    color: #0f172a;
    margin-bottom: 6px;
}

.kpi-note {
    color: #64748b;
    margin: 0;
}

.section-card {
    border: 0;
    border-radius: 20px;
    box-shadow: 0 18px 38px rgba(15, 23, 42, 0.08);
}

.section-card .card-body {
    padding: 24px;
}

.section-title {
    font-size: 1.2rem;
    font-weight: 700;
    color: #0f172a;
    margin-bottom: 6px;
}

.section-copy {
    color: #64748b;
    margin-bottom: 18px;
}

.section-toolbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
}

.section-toolbar .section-copy {
    margin-bottom: 0;
    flex: 1 1 320px;
}

.section-limit-form {
    min-width: 160px;
}

.equal-height-panel {
    min-height: 450px;
}

.chart-card canvas {
    width: 100% !important;
    height: 320px !important;
}

.table-wrap {
    overflow-x: auto;
}

.watchlist-table td,
.watchlist-table th {
    white-space: nowrap;
}

.watchlist-chip {
    display: inline-flex;
    align-items: center;
    border-radius: 999px;
    padding: 4px 10px;
    font-size: 0.8rem;
    font-weight: 700;
}

.watchlist-chip-danger {
    background: rgba(210, 64, 64, 0.12);
    color: #b42318;
}

.watchlist-chip-warning {
    background: rgba(250, 129, 40, 0.14);
    color: #b45309;
}

.performer-badge {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 148px;
    padding: 8px 14px;
    border-radius: 999px;
    font-size: 0.85rem;
    font-weight: 700;
    letter-spacing: 0.01em;
    text-align: center;
    border: 1px solid transparent;
    position: relative;
}

.performer-top {
    background: linear-gradient(135deg, rgba(25, 135, 84, 0.16) 0%, rgba(25, 135, 84, 0.06) 100%);
    color: var(--performer-top);
    border-color: rgba(25, 135, 84, 0.26);
    box-shadow: 0 10px 22px rgba(25, 135, 84, 0.12);
    overflow: hidden;
    padding-left: 22px;
}

.performer-top::before {
    content: "";
    position: absolute;
    left: 0;
    top: 0;
    bottom: 0;
    width: 6px;
    background: var(--performer-top);
}

.performer-mid {
    background: linear-gradient(135deg, rgba(250, 129, 40, 0.16) 0%, rgba(250, 129, 40, 0.06) 100%);
    color: var(--performer-mid);
    border-color: rgba(250, 129, 40, 0.26);
    box-shadow: 0 10px 22px rgba(250, 129, 40, 0.12);
    overflow: hidden;
    padding-left: 22px;
}

.performer-mid::before {
    content: "";
    position: absolute;
    left: 0;
    top: 0;
    bottom: 0;
    width: 6px;
    background: var(--performer-mid);
}

.performer-bottom {
    background: linear-gradient(135deg, rgba(210, 64, 64, 0.16) 0%, rgba(210, 64, 64, 0.06) 100%);
    color: var(--performer-bottom);
    border-color: rgba(210, 64, 64, 0.26);
    box-shadow: 0 10px 22px rgba(210, 64, 64, 0.12);
    overflow: hidden;
    padding-left: 22px;
}

.performer-bottom::before {
    content: "";
    position: absolute;
    left: 0;
    top: 0;
    bottom: 0;
    width: 6px;
    background: var(--performer-bottom);
}

.performer-na {
    background: var(--performer-na-bg);
    color: var(--performer-na-text);
}

.performer-filter-group {
    display: flex;
    flex-wrap: wrap;
    gap: 10px 18px;
    padding: 12px 14px;
    border: 1px solid #dbe2ea;
    border-radius: 14px;
    background: #fbfdff;
}

.performer-filter-option {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    font-size: 0.92rem;
    color: #1f2937;
    background: #fff;
    border: 1px solid #e5e7eb;
    border-radius: 999px;
    padding: 8px 12px;
}

.performer-filter-option input {
    margin: 0;
}
</style>
</head>
<body>
<div class="container mt-4">
    <div class="dashboard-shell">
    <div class="card p-4 shadow">
        <div class="toolbar-row">
            <h3 class="mb-0">Amazon Ads Analytics Dashboard</h3>
            <div class="d-flex gap-2 flex-wrap">
                <a href="<?= h($advancedFeatureUrl) ?>" class="btn btn-outline-dark advanced-link">Use More Advanced Features</a>
                <a href="#" onclick="if (window.history.length > 1) { window.history.back(); } else { window.location.href='home.php'; } return false;" class="btn btn-outline-secondary advanced-link">Back</a>
                <a href="home.php" class="btn btn-outline-secondary advanced-link">Home</a>
            </div>
        </div>
        <hr>

        <form method="GET">
            <div class="row g-3">
                <div class="col-md-2">
                    <label class="form-label">Analysis Type</label>
                    <select name="type" class="form-control">
                        <option value="sku" <?= $type === 'sku' ? 'selected' : '' ?>>SKU Wise</option>
                        <option value="asin" <?= $type === 'asin' ? 'selected' : '' ?>>ASIN Wise</option>
                        <option value="category" <?= $type === 'category' ? 'selected' : '' ?>>Category Wise</option>
                    </select>
                </div>

                <div class="col-md-2">
                    <label class="form-label">Compare Months</label>
                    <select name="month_count" class="form-control" onchange="this.form.submit()" <?= $availableMonthCount < 2 ? 'disabled' : '' ?>>
                        <?php if ($availableMonthCount < 2): ?>
                            <option value="1">Need 2 months</option>
                        <?php else: ?>
                            <?php for ($count = 2; $count <= $availableMonthCount; $count++): ?>
                                <option value="<?= $count ?>" <?= $monthCount === $count ? 'selected' : '' ?>>
                                    <?= $count ?> Months
                                </option>
                            <?php endfor; ?>
                        <?php endif; ?>
                    </select>
                </div>

                <div class="col-md-2">
                    <label class="form-label"><?= h($filterLabel) ?></label>
                    <select name="<?= $type === 'sku' ? 'asin' : 'entity_filter' ?>" class="form-control">
                        <option value="all">All</option>
                        <?php foreach ($filterOptions as $filterOption): ?>
                            <option value="<?= h($filterOption) ?>" <?= $currentFilterValue === $filterOption ? 'selected' : '' ?>><?= h($filterOption) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-2">
                    <label class="form-label"><?= h($searchLabel) ?></label>
                    <input
                        type="text"
                        name="search"
                        value="<?= h($searchTerm) ?>"
                        class="form-control"
                        placeholder="<?= h($searchPlaceholder) ?>"
                    >
                </div>

                <div class="col-md-2">
                    <label class="form-label">Sales Basis</label>
                    <select name="sales_basis" class="form-control">
                        <option value="ads" <?= $salesBasis === 'ads' ? 'selected' : '' ?>>Ads Sales</option>
                        <option value="total" <?= $salesBasis === 'total' ? 'selected' : '' ?>>Total Sales</option>
                    </select>
                </div>

                <div class="col-md-2">
                    <label class="form-label">Top Performer</label>
                    <div class="input-group">
                        <span class="input-group-text"><?= h(getEfficiencyTerm($salesBasis)) ?> Under</span>
                        <input type="number" step="0.01" min="0" name="top_threshold" value="<?= h($performerThresholds['top']) ?>" class="form-control">
                    </div>
                </div>

                <div class="col-md-2">
                    <label class="form-label">Mid Performer Min</label>
                    <div class="input-group">
                        <span class="input-group-text"><?= h(getEfficiencyTerm($salesBasis)) ?></span>
                        <input type="number" step="0.01" min="0" name="mid_min_threshold" value="<?= h($performerThresholds['mid_min']) ?>" class="form-control">
                    </div>
                </div>

                <div class="col-md-2">
                    <label class="form-label">Mid Performer Max</label>
                    <div class="input-group">
                        <span class="input-group-text">Between</span>
                        <input type="number" step="0.01" min="0" name="mid_max_threshold" value="<?= h($performerThresholds['mid_max']) ?>" class="form-control">
                    </div>
                </div>

                <div class="col-md-2">
                    <label class="form-label">Bottom Performer</label>
                    <div class="input-group">
                        <span class="input-group-text"><?= h(getEfficiencyTerm($salesBasis)) ?> Above</span>
                        <input type="number" step="0.01" min="0" name="bottom_threshold" value="<?= h($performerThresholds['bottom']) ?>" class="form-control">
                    </div>
                </div>

                <?php foreach ($selectedMonths as $index => $selectedMonth): ?>
                    <div class="col-md-2">
                        <label class="form-label">Month <?= $index + 1 ?></label>
                        <select name="selected_months[]" class="form-control">
                            <?php foreach ($months as $month): ?>
                                <option value="<?= h($month) ?>" <?= $selectedMonth === $month ? 'selected' : '' ?>><?= h($month) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endforeach; ?>

                <div class="col-12">
                    <label class="form-label">Performer Filter</label>
                    <div class="performer-filter-group">
                        <label class="performer-filter-option">
                            <input type="checkbox" name="status_filter[]" value="all" <?= in_array('all', $statusFilter, true) ? 'checked' : '' ?>>
                            <span>All Performers</span>
                        </label>
                        <label class="performer-filter-option">
                            <input type="checkbox" name="status_filter[]" value="top" <?= in_array('top', $statusFilter, true) ? 'checked' : '' ?>>
                            <span>Top Performer</span>
                        </label>
                        <label class="performer-filter-option">
                            <input type="checkbox" name="status_filter[]" value="mid" <?= in_array('mid', $statusFilter, true) ? 'checked' : '' ?>>
                            <span>Mid Performer</span>
                        </label>
                        <label class="performer-filter-option">
                            <input type="checkbox" name="status_filter[]" value="bottom" <?= in_array('bottom', $statusFilter, true) ? 'checked' : '' ?>>
                            <span>Bottom Performer</span>
                        </label>
                        <label class="performer-filter-option">
                            <input type="checkbox" name="status_filter[]" value="na" <?= in_array('na', $statusFilter, true) ? 'checked' : '' ?>>
                            <span>Not Applicable</span>
                        </label>
                    </div>
                </div>
            </div>

            <br>
            <div class="d-flex gap-2 flex-wrap">
                <button class="btn btn-primary">Analyze</button>
                <?php if ($showResults): ?>
                    <a class="btn btn-dark" href="<?= h(buildExportUrl($queryParams, 'pdf_full')) ?>" target="_blank">Export Full PDF</a>
                <?php endif; ?>
            </div>
        </form>

        <?php if ($availableMonthCount < 2): ?>
            <div class="alert alert-warning mt-3 mb-0">
                Upload at least 2 months of data in <code>monthly_ads</code> to use comparison mode.
            </div>
        <?php endif; ?>
    </div>

    <div class="row g-4">
        <div class="col-md-3">
            <div class="card kpi-card">
                <div class="card-body">
                    <div class="kpi-label">Total Spend</div>
                    <div class="kpi-value"><?= number_format((float) $kpiSummary['total_spend'], 2) ?></div>

                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card kpi-card">
                <div class="card-body">
                    <div class="kpi-label">Total Ads Sales</div>
                    <div class="kpi-value"><?= number_format((float) $kpiSummary['total_ads_sales'], 2) ?></div>

                </div>
            </div>
        </div>
        <div class="col-md-3">
                <div class="card kpi-card">
                    <div class="card-body">
                        <div class="kpi-label">Average ACOS</div>
                        <div class="kpi-value"><?= number_format((float) $kpiSummary['average_acos'], 2) ?>%</div>

                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card kpi-card">
                <div class="card-body">
                    <div class="kpi-label">Average TACOS</div>
                    <div class="kpi-value"><?= number_format((float) $kpiSummary['total_tacos'], 2) ?>%</div>

                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card kpi-card">
                <div class="card-body">
                    <div class="kpi-label">Total Units</div>
                    <div class="kpi-value"><?= number_format((float) $kpiSummary['total_units']) ?></div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card kpi-card">
                <div class="card-body">
                    <div class="kpi-label">Total Sales</div>
                    <div class="kpi-value"><?= number_format((float) $kpiSummary['total_sales'], 2) ?></div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card kpi-card">
                <div class="card-body">
                    <div class="kpi-label">Conversion Rate</div>
                    <div class="kpi-value"><?= number_format((float) $kpiSummary['conversion_rate'], 2) ?>%</div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card kpi-card">
                <div class="card-body">
                    <div class="kpi-label">Click Through Rate (CTR)</div>
                    <div class="kpi-value"><?= number_format((float) $kpiSummary['ctr'], 2) ?>%</div>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-4" id="performance-charts">
        <div class="col-lg-6">
            <div class="card section-card chart-card h-100">
                <div class="card-body">
                    <div class="section-title">Spend vs <?= h(getSalesLabel($salesBasis)) ?> by Month</div>
                    <p class="section-copy">Track how media spend compares with <?= h(strtolower(getSalesLabel($salesBasis))) ?> across each uploaded month.</p>
                    <canvas id="spendSalesChart"></canvas>
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card section-card chart-card h-100">
                <div class="card-body">
                    <div class="section-title"><?= h(getEfficiencyTerm($salesBasis)) ?> Trend by Month</div>
                    <p class="section-copy">Monitor efficiency over time using the monthly <?= h(getEfficiencyTerm($salesBasis)) ?> trend.</p>
                    <canvas id="acosTrendChart"></canvas>
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card section-card chart-card h-100 equal-height-panel">
                <div class="card-body">
                    <div class="section-title">Top 10 <?= h($entityLabelPlural) ?> by <?= h(getSalesLabel($salesBasis)) ?></div>
                    <p class="section-copy">Quickly identify the strongest <?= h(strtolower(getSalesLabel($salesBasis))) ?> drivers in the account.</p>
                    <canvas id="topEntityChart"></canvas>
                </div>
            </div>
        </div>
        <div class="col-lg-6">
                <div class="card section-card h-100 equal-height-panel">
                <div class="card-body">
                    <div class="section-title">Critical <?= h($entityLabel) ?> Watchlist</div>
                    <p class="section-copy">Selected months me weak high-spend, low-<?= h(strtolower(getSalesLabel($salesBasis))) ?> behaviour wale cases only. Top performers ko yahan se exclude kar diya gaya hai.</p>
                    <div class="table-wrap">
                        <table class="table table-bordered align-middle mb-0 watchlist-table">
                            <thead>
                                <tr>
                                    <th><?= h($entityLabel) ?></th>
                                    <th>Current Performer</th>
                                    <th>Weak Months</th>
                                    <th>Zero Sales Months</th>
                                    <th>Total Spend</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($criticalWatchlist)): ?>
                                    <tr><td colspan="5" class="text-center text-muted">No repeated high-spend low-sales cases found.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($criticalWatchlist as $row): ?>
                                        <tr>
                                            <td><?= h($row['entity']) ?></td>
                                            <td>
                                                <span class="<?= h(getPerformerBadgeClass((string) $row['status'])) ?>">
                                                    <?= h((string) $row['status']) ?>
                                                </span>
                                            </td>
                                            <td><span class="watchlist-chip watchlist-chip-warning"><?= number_format((float) $row['weak_months']) ?></span></td>
                                            <td><span class="watchlist-chip watchlist-chip-danger"><?= number_format((float) $row['zero_sales_months']) ?></span></td>
                                            <td><?= number_format((float) $row['total_spend'], 2) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-4" id="performer-sections">
        <div class="col-lg-6">
                <div class="card section-card h-100">
                <div class="card-body">
                    <div class="section-title">Top Performing <?= h($entityLabelPlural) ?></div>
                    <p class="section-copy">Lowest <?= h(getEfficiencyTerm($salesBasis)) ?> with strong <?= h(strtolower(getSalesLabel($salesBasis))) ?> contribution.</p>
                    <div class="table-wrap">
                        <table class="table table-bordered align-middle mb-0">
                            <thead>
                                <tr>
                                    <th><?= h($entityLabel) ?></th>
                                    <th>Total Spend</th>
                                    <th><?= h(getSalesLabel($salesBasis)) ?></th>
                                    <th><?= h(getEfficiencyTerm($salesBasis)) ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($topPerformers)): ?>
                                    <tr><td colspan="4" class="text-center text-muted">No top performer data available.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($topPerformers as $row): ?>
                                        <tr>
                                            <td><?= h($row['entity']) ?></td>
                                            <td><?= number_format((float) $row['total_spend'], 2) ?></td>
                                            <td><?= number_format((float) $row['total_sales'], 2) ?></td>
                                            <td><?= h(formatAcosDisplay((float) $row['total_spend'], (float) $row['total_sales'], (float) $row['efficiency_rate'])) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-lg-6">
                <div class="card section-card h-100">
                <div class="card-body">
                    <div class="section-title">Worst Performing <?= h($entityLabelPlural) ?></div>
                    <p class="section-copy">Only shows <?= h($entityLabelPlural) ?> that stayed weak across the latest selected months<?= $worstFocusLabel !== '' ? ' (' . h($worstFocusLabel) . ')' : '' ?> with meaningful spend and poor <?= h(getEfficiencyTerm($salesBasis)) ?>.</p>
                    <div class="table-wrap">
                        <table class="table table-bordered align-middle mb-0">
                            <thead>
                                <tr>
                                    <th><?= h($entityLabel) ?></th>
                                    <th>Total Spend</th>
                                    <th><?= h(getSalesLabel($salesBasis)) ?></th>
                                    <th><?= h(getEfficiencyTerm($salesBasis)) ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($worstPerformers)): ?>
                                    <tr><td colspan="4" class="text-center text-muted">No worst performer data available.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($worstPerformers as $row): ?>
                                        <tr>
                                            <td><?= h($row['entity']) ?></td>
                                            <td><?= number_format((float) $row['total_spend'], 2) ?></td>
                                            <td><?= number_format((float) $row['total_sales'], 2) ?></td>
                                            <td><?= h(formatAcosDisplay((float) $row['total_spend'], (float) $row['total_sales'], (float) $row['efficiency_rate'])) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-4" id="opportunity-finder">
        <div class="col-lg-12">
            <div class="card section-card h-100">
                <div class="card-body">
                    <div class="section-title">Opportunity Finder - <?= h($entityLabel) ?> Wise</div>
                    <div class="section-toolbar mb-3">
                        <p class="section-copy">Detect <?= h($entityLabel) ?>-level traffic, conversion, and spend patterns that deserve deeper optimization.</p>
                        <form method="GET" class="section-limit-form">
                            <?= renderHiddenFields($queryParams, ['opportunity_row_limit', 'scroll_to']) ?>
                            <input type="hidden" name="scroll_to" value="opportunity-finder">
                            <label class="form-label small mb-1">Rows To Show</label>
                            <select name="opportunity_row_limit" class="form-control form-control-sm" onchange="this.form.submit()">
                                <?php foreach ([0, 5, 10, 25, 50, 100] as $limitOption): ?>
                                    <option value="<?= $limitOption ?>" <?= $opportunityRowLimit === $limitOption ? 'selected' : '' ?>>
                                        <?= $limitOption === 0 ? 'Show All' : 'Show ' . $limitOption ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </form>
                    </div>
                    <p class="text-muted small mb-3">Showing <?= h((string) formatVisibleCount(count($opportunityRows), $opportunityRowLimit)) ?> of <?= h((string) count($opportunityRows)) ?> rows.</p>
                    <div class="table-wrap">
                        <table class="table table-bordered align-middle mb-0">
                            <thead>
                                <tr>
                                    <th><?= h($entityLabel) ?></th>
                                    <th>Issue</th>
                                    <th>Metric Basis</th>
                                    <th>Recommendation</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($visibleOpportunityRows)): ?>
                                    <tr><td colspan="4" class="text-center text-muted">No opportunities matched the current rules.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($visibleOpportunityRows as $opportunity): ?>
                                        <tr>
                                            <td><?= h($opportunity['entity']) ?></td>
                                            <td><?= h($opportunity['issue']) ?></td>
                                            <td><?= h($opportunity['metric_basis']) ?></td>
                                            <td><?= h($opportunity['recommendation']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php if ($showResults): ?>
        <div class="card mt-4 p-4 shadow" id="analysis-results">
            <h4><?= h(buildAnalysisTitle($type, count($selectedMonths))) ?></h4>
            <div class="section-toolbar mb-2">
                <p class="text-muted mb-0">
                    Comparing <?= h(implode(', ', $selectedMonths)) ?>.
                    Average <?= h(getEfficiencyTerm($salesBasis)) ?> is calculated across all selected months, and performer banding also uses this average value.
                </p>
                <form method="GET" class="section-limit-form">
                    <?= renderHiddenFields($queryParams, ['analysis_row_limit', 'scroll_to']) ?>
                    <input type="hidden" name="scroll_to" value="analysis-results">
                    <label class="form-label small mb-1">Rows To Show</label>
                    <select name="analysis_row_limit" class="form-control form-control-sm" onchange="this.form.submit()">
                        <?php foreach ([0, 5, 10, 25, 50, 100] as $limitOption): ?>
                            <option value="<?= $limitOption ?>" <?= $analysisRowLimit === $limitOption ? 'selected' : '' ?>>
                                <?= $limitOption === 0 ? 'Show All' : 'Show ' . $limitOption ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>
            <p class="text-muted">
                Top: <?= h(getEfficiencyTerm($salesBasis)) ?> under <strong><?= h(number_format((float) $performerThresholds['top'], 2)) ?>%</strong>,
                Mid: between <strong><?= h(number_format((float) $performerThresholds['mid_min'], 2)) ?>%</strong> and
                <strong><?= h(number_format((float) $performerThresholds['mid_max'], 2)) ?>%</strong>,
                Bottom: above <strong><?= h(number_format((float) $performerThresholds['bottom'], 2)) ?>%</strong>.
            </p>
            <p class="text-muted small">Showing <?= h((string) formatVisibleCount(count($displayRows), $analysisRowLimit)) ?> of <?= h((string) count($displayRows)) ?> rows.</p>
            <div class="mb-3 d-flex gap-2">
                <a class="btn btn-success btn-sm" href="<?= h(buildExportUrl($queryParams, 'excel')) ?>">Export Excel</a>
                <a class="btn btn-outline-secondary btn-sm" href="<?= h(buildExportUrl($queryParams, 'pdf')) ?>" target="_blank">Export PDF</a>
            </div>

            <div class="table-responsive">
            <table class="table table-bordered mt-3">
                <thead>
                    <tr>
                        <th rowspan="2"><?= h($entityLabel) ?></th>
                        <?php foreach ($selectedMonths as $month): ?>
                            <th colspan="3" class="text-center"><?= h($month) ?></th>
                        <?php endforeach; ?>
                        <th rowspan="2">Average <?= h(getEfficiencyTerm($salesBasis)) ?></th>
                        <th rowspan="2">Performer</th>
                        <th rowspan="2">Recommendation</th>
                    </tr>
                    <tr>
                        <?php foreach ($selectedMonths as $month): ?>
                            <th>Spend</th>
                            <th>Sales</th>
                            <th><?= h(getEfficiencyTerm($salesBasis)) ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>

                <?php
                $renderedRows = count($analysisVisibleRows);

                foreach ($analysisVisibleRows as $displayRow):
                ?>
                    <tr>
                        <td><?= h($displayRow['label']) ?></td>
                        <?php foreach ($selectedMonths as $month): ?>
                            <?php $monthData = $displayRow['months'][$month]; ?>
                            <td><?= number_format($monthData['spend'], 2) ?></td>
                            <td><?= number_format($monthData['sales'], 2) ?></td>
                            <td><?= number_format($monthData['efficiency'], 2) ?>%</td>
                        <?php endforeach; ?>
                        <td><?= number_format($displayRow['average_efficiency'], 2) ?>%</td>
                        <td>
                            <span class="<?= h(getPerformerBadgeClass($displayRow['status'])) ?>">
                                <?= h($displayRow['status']) ?>
                            </span>
                        </td>
                        <td><?= h($displayRow['recommendation']) ?></td>
                    </tr>
                <?php endforeach; ?>

                <?php if ($renderedRows === 0): ?>
                    <tr>
                        <td colspan="<?= 6 + (count($selectedMonths) * 3) ?>" class="text-center text-muted">No matching data found for the selected filters.</td>
                    </tr>
                <?php endif; ?>
            </table>
            </div>
        </div>
    <?php endif; ?>
    </div>
</div>
<script>
const monthLabels = <?= json_encode($chartData['months'], JSON_UNESCAPED_SLASHES) ?>;
const spendSeries = <?= json_encode($chartData['spend'], JSON_UNESCAPED_SLASHES | JSON_NUMERIC_CHECK) ?>;
const salesSeries = <?= json_encode($chartData['sales'], JSON_UNESCAPED_SLASHES | JSON_NUMERIC_CHECK) ?>;
const efficiencySeries = <?= json_encode($chartData['efficiency_rate'], JSON_UNESCAPED_SLASHES | JSON_NUMERIC_CHECK) ?>;
const entityLabel = <?= json_encode($entityLabel, JSON_UNESCAPED_SLASHES) ?>;
const topEntityLabels = <?= json_encode($chartData['top_entity_labels'], JSON_UNESCAPED_SLASHES) ?>;
const topEntitySales = <?= json_encode($chartData['top_entity_sales'], JSON_UNESCAPED_SLASHES | JSON_NUMERIC_CHECK) ?>;
const salesLabel = <?= json_encode(getSalesLabel($salesBasis), JSON_UNESCAPED_SLASHES) ?>;
const efficiencyLabel = <?= json_encode(getEfficiencyTerm($salesBasis), JSON_UNESCAPED_SLASHES) ?>;

new Chart(document.getElementById('spendSalesChart'), {
    type: 'bar',
    data: {
        labels: monthLabels,
        datasets: [
            {
                label: 'Spend',
                data: spendSeries,
                backgroundColor: 'rgba(37, 99, 235, 0.72)',
                borderRadius: 8,
            },
            {
                label: salesLabel,
                data: salesSeries,
                backgroundColor: 'rgba(34, 197, 94, 0.72)',
                borderRadius: 8,
            }
        ]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        scales: {
            y: {
                beginAtZero: true
            }
        }
    }
});

new Chart(document.getElementById('acosTrendChart'), {
    type: 'line',
    data: {
        labels: monthLabels,
        datasets: [{
            label: efficiencyLabel + ' %',
            data: efficiencySeries,
            borderColor: '#f97316',
            backgroundColor: 'rgba(249, 115, 22, 0.18)',
            fill: true,
            tension: 0.35,
            pointRadius: 4,
            pointBackgroundColor: '#f97316'
        }]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        scales: {
            y: {
                beginAtZero: true
            }
        }
    }
});

new Chart(document.getElementById('topEntityChart'), {
    type: 'bar',
    data: {
        labels: topEntityLabels,
        datasets: [{
            label: entityLabel + ' ' + salesLabel,
            data: topEntitySales,
            backgroundColor: 'rgba(168, 85, 247, 0.7)',
            borderRadius: 8
        }]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        indexAxis: 'y',
        scales: {
            x: {
                beginAtZero: true
            }
        }
    }
});

const scrollTarget = <?= json_encode($scrollTo, JSON_UNESCAPED_SLASHES) ?>;

if (scrollTarget) {
    window.addEventListener('load', () => {
        const section = document.getElementById(scrollTarget);

        if (section) {
            section.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }

        const url = new URL(window.location.href);

        if (url.searchParams.has('scroll_to')) {
            url.searchParams.delete('scroll_to');
            window.history.replaceState({}, document.title, url.pathname + (url.search ? '?' + url.searchParams.toString() : '') + url.hash);
        }
    });
}
</script>
</body>
</html>
