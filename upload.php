<?php
session_start();
if (!isset($_SESSION['user'])) {
    header('Location:index.php');
    exit;
}

error_reporting(E_ALL);
ini_set('display_errors', 1);

require 'vendor/autoload.php';
include 'config/db.php';

ensureMonthlyAdsCategoryColumn($conn);

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

function cleanNumber($value): float
{
    if ($value === null || $value === '') {
        return 0.0;
    }

    $value = preg_replace('/[^0-9.\-]+/', '', (string) $value);

    return is_numeric($value) ? (float) $value : 0.0;
}

function normalizeHeader($value): string
{
    $value = strtolower(trim((string) $value));
    $value = preg_replace('/[^a-z0-9]+/', ' ', $value);

    return trim((string) $value);
}

function normalizeMonthName($value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }

    $textValue = trim((string) $value);

    if ($textValue === '') {
        return null;
    }

    if (preg_match('/\b(jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|jun(?:e)?|jul(?:y)?|aug(?:ust)?|sep(?:t(?:ember)?)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?)\b[^0-9]*(\d{2,4})/i', $textValue, $matches)) {
        $month = ucfirst(strtolower(substr($matches[1], 0, 3)));
        $year = (int) $matches[2];
        $year = $year > 999 ? $year % 100 : $year;

        return sprintf('%s-%02d', $month, $year);
    }

    return null;
}

function getMonthLabel(Worksheet $sheet, string $column, int $row): ?string
{
    $cell = $sheet->getCell($column . $row);
    $value = $cell->getValue();

    if ($value === null || $value === '') {
        return null;
    }

    if (is_numeric($value)) {
        try {
            $numericValue = (float) $value;

            if ($numericValue >= 30000 && $numericValue <= 60000) {
                return ExcelDate::excelToDateTimeObject($numericValue)->format('M-y');
            }
        } catch (Throwable $e) {
            return null;
        }
    }

    return normalizeMonthName($value);
}

function mapMetricHeader(string $header): ?string
{
    return match ($header) {
        'impression', 'impressions' => 'impressions',
        'click', 'clicks' => 'clicks',
        'page view', 'page views' => 'page_views',
        'session', 'sessions' => 'sessions',
        'ctr' => 'ctr',
        'ads spend', 'spend' => 'spend',
        'ads sales', 'sales' => 'sales',
        'total unit', 'total units' => 'total_units',
        'total sale', 'total sales' => 'total_sales',
        'acos' => 'acos',
        'tacos' => 'tacos',
        'conversion', 'conversion rate' => 'conversion_rate',
        default => null,
    };
}

function getCellValue(Worksheet $sheet, string $column, int $row)
{
    $cell = $sheet->getCell($column . $row);

    if ($cell->isFormula()) {
        $cachedValue = $cell->getOldCalculatedValue();

        if ($cachedValue !== null) {
            return $cachedValue;
        }
    }

    return $cell->getValue();
}

function detectHeaderRow(Worksheet $sheet): ?int
{
    $highestColumnIndex = Coordinate::columnIndexFromString($sheet->getHighestColumn());

    for ($row = 1; $row <= 10; $row++) {
        $hasSku = false;
        $hasAsin = false;

        for ($columnIndex = 1; $columnIndex <= $highestColumnIndex; $columnIndex++) {
            $header = normalizeHeader(getCellValue($sheet, Coordinate::stringFromColumnIndex($columnIndex), $row));

            if (in_array($header, ['sku', 'skus'], true)) {
                $hasSku = true;
            }

            if (str_contains($header, 'asin')) {
                $hasAsin = true;
            }
        }

        if ($hasSku && $hasAsin) {
            return $row;
        }
    }

    return null;
}

function findSourceSheet($spreadsheet): Worksheet
{
    foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
        if (strcasecmp($sheet->getTitle(), 'MOM') === 0 && detectHeaderRow($sheet) !== null) {
            return $sheet;
        }
    }

    foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
        if (detectHeaderRow($sheet) !== null) {
            return $sheet;
        }
    }

    throw new RuntimeException('A valid upload sheet with SKU and ASIN headers could not be found.');
}

function getIdentifierColumns(Worksheet $sheet, int $headerRow): array
{
    $highestColumnIndex = Coordinate::columnIndexFromString($sheet->getHighestColumn());
    $columns = [];

    for ($columnIndex = 1; $columnIndex <= $highestColumnIndex; $columnIndex++) {
        $column = Coordinate::stringFromColumnIndex($columnIndex);
        $header = normalizeHeader(getCellValue($sheet, $column, $headerRow));

        if (!isset($columns['sku']) && in_array($header, ['sku', 'skus'], true)) {
            $columns['sku'] = $column;
            continue;
        }

        if (!isset($columns['asin']) && str_contains($header, 'asin')) {
            $columns['asin'] = $column;
            continue;
        }

        if (!isset($columns['category']) && in_array($header, ['category', 'categories'], true)) {
            $columns['category'] = $column;
        }
    }

    if (!isset($columns['sku'], $columns['asin'])) {
        throw new RuntimeException('The upload sheet must contain SKU and ASIN columns.');
    }

    return $columns;
}

function detectMonthRow(Worksheet $sheet, int $headerRow): int
{
    $highestColumnIndex = Coordinate::columnIndexFromString($sheet->getHighestColumn());
    $bestRow = max(1, $headerRow - 2);
    $bestCount = 0;

    for ($row = 1; $row < $headerRow; $row++) {
        $count = 0;

        for ($columnIndex = 1; $columnIndex <= $highestColumnIndex; $columnIndex++) {
            $column = Coordinate::stringFromColumnIndex($columnIndex);
            $metric = mapMetricHeader(normalizeHeader(getCellValue($sheet, $column, $headerRow)));

            if (in_array($metric, ['sessions', 'impressions'], true) && getMonthLabel($sheet, $column, $row) !== null) {
                $count++;
            }
        }

        if ($count > $bestCount) {
            $bestCount = $count;
            $bestRow = $row;
        }
    }

    if ($bestCount === 0) {
        throw new RuntimeException('Month headers could not be detected in the uploaded file.');
    }

    return $bestRow;
}

function buildMonthConfigs(Worksheet $sheet, int $monthRow, int $headerRow): array
{
    $highestColumnIndex = Coordinate::columnIndexFromString($sheet->getHighestColumn());
    $monthConfigs = [];
    $currentMonth = null;

    for ($columnIndex = 1; $columnIndex <= $highestColumnIndex; $columnIndex++) {
        $column = Coordinate::stringFromColumnIndex($columnIndex);
        $monthCandidate = getMonthLabel($sheet, $column, $monthRow);

        if ($monthCandidate !== null) {
            $currentMonth = $monthCandidate;

            if (!isset($monthConfigs[$currentMonth])) {
                $monthConfigs[$currentMonth] = [
                    'month' => $currentMonth,
                    'columns' => [],
                ];
            }
        }

        if ($currentMonth === null) {
            continue;
        }

        $metric = mapMetricHeader(normalizeHeader(getCellValue($sheet, $column, $headerRow)));

        if ($metric !== null && !isset($monthConfigs[$currentMonth]['columns'][$metric])) {
            $monthConfigs[$currentMonth]['columns'][$metric] = $column;
        }
    }

    $monthConfigs = array_values(array_filter(
        $monthConfigs,
        static fn(array $config): bool => isset($config['columns']['spend'], $config['columns']['sales'])
            && count($config['columns']) >= 5
    ));

    if (empty($monthConfigs)) {
        throw new RuntimeException('No month blocks were detected in the uploaded file.');
    }

    return $monthConfigs;
}

function percentage(float $numerator, float $denominator): float
{
    if ($denominator <= 0.0) {
        return 0.0;
    }

    return ($numerator / $denominator) * 100;
}

function getMetricNumber(Worksheet $sheet, array $columns, string $metric, int $row): float
{
    if (!isset($columns[$metric])) {
        return 0.0;
    }

    return cleanNumber(getCellValue($sheet, $columns[$metric], $row));
}

function summarizeMonths(array $monthConfigs): string
{
    $months = array_values(array_map(
        static fn(array $config): string => $config['month'],
        $monthConfigs
    ));

    if (empty($months)) {
        return '0 months';
    }

    if (count($months) === 1) {
        return '1 month (' . $months[0] . ')';
    }

    return count($months) . ' months (' . $months[0] . ' to ' . $months[count($months) - 1] . ')';
}

$message = '';
$messageType = 'success';

if (isset($_POST['upload'])) {
    if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        $message = 'Please choose a valid file and try again.';
        $messageType = 'danger';
    } else {
        $spreadsheet = null;
        $stmt = null;
        $transactionStarted = false;

        try {
            $file = $_FILES['file']['tmp_name'];
            $originalName = $_FILES['file']['name'] ?? 'report.xlsx';
            $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

            if (!in_array($extension, ['xlsx', 'xls'], true)) {
                throw new RuntimeException('Please upload an Excel file in .xlsx or .xls format.');
            }

            $reader = IOFactory::createReaderForFile($file);
            $reader->setReadDataOnly(true);

            $worksheetNames = $reader->listWorksheetNames($file);
            if (in_array('MOM', $worksheetNames, true)) {
                $reader->setLoadSheetsOnly(['MOM']);
            }

            $spreadsheet = $reader->load($file);
            $sheet = findSourceSheet($spreadsheet);
            $headerRow = detectHeaderRow($sheet);

            if ($headerRow === null) {
                throw new RuntimeException('The upload sheet headers could not be recognized.');
            }

            $monthRow = detectMonthRow($sheet, $headerRow);
            $highestRow = $sheet->getHighestDataRow();
            $identifierColumns = getIdentifierColumns($sheet, $headerRow);
            $monthConfigs = buildMonthConfigs($sheet, $monthRow, $headerRow);
            $rowsToInsert = [];
            $sourceRows = 0;

            for ($row = $headerRow + 1; $row <= $highestRow; $row++) {
                $sku = trim((string) getCellValue($sheet, $identifierColumns['sku'], $row));
                $asin = trim((string) getCellValue($sheet, $identifierColumns['asin'], $row));
                $category = isset($identifierColumns['category'])
                    ? trim((string) getCellValue($sheet, $identifierColumns['category'], $row))
                    : '';

                if ($sku === '' && $asin === '') {
                    continue;
                }

                $sourceRows++;

                foreach ($monthConfigs as $config) {
                    $columns = $config['columns'];
                    $impressions = (int) getMetricNumber($sheet, $columns, 'impressions', $row);
                    $clicks = (int) getMetricNumber($sheet, $columns, 'clicks', $row);
                    $pageViews = (int) getMetricNumber($sheet, $columns, 'page_views', $row);
                    $sessions = (int) getMetricNumber($sheet, $columns, 'sessions', $row);
                    $spend = getMetricNumber($sheet, $columns, 'spend', $row);
                    $sales = getMetricNumber($sheet, $columns, 'sales', $row);
                    $totalUnits = (int) getMetricNumber($sheet, $columns, 'total_units', $row);
                    $totalSales = getMetricNumber($sheet, $columns, 'total_sales', $row);
                    $ctr = isset($columns['ctr'])
                        ? getMetricNumber($sheet, $columns, 'ctr', $row) * 100
                        : percentage((float) $clicks, (float) $impressions);
                    $acos = isset($columns['acos'])
                        ? getMetricNumber($sheet, $columns, 'acos', $row) * 100
                        : percentage($spend, $sales);
                    $tacos = isset($columns['tacos'])
                        ? getMetricNumber($sheet, $columns, 'tacos', $row) * 100
                        : percentage($spend, $totalSales);
                    $conversionRate = isset($columns['conversion_rate'])
                        ? getMetricNumber($sheet, $columns, 'conversion_rate', $row) * 100
                        : percentage((float) $totalUnits, (float) $sessions);

                    $rowsToInsert[] = [
                        'sku' => $sku,
                        'asin' => $asin,
                        'category' => $category,
                        'month_name' => $config['month'],
                        'impressions' => $impressions,
                        'clicks' => $clicks,
                        'page_views' => $pageViews,
                        'sessions' => $sessions,
                        'ctr' => $ctr,
                        'spend' => $spend,
                        'sales' => $sales,
                        'total_units' => $totalUnits,
                        'total_sales' => $totalSales,
                        'acos' => $acos,
                        'tacos' => $tacos,
                        'conversion_rate' => $conversionRate,
                    ];
                }
            }

            if (empty($rowsToInsert)) {
                throw new RuntimeException('No valid data rows were found in the uploaded file.');
            }

            mysqli_begin_transaction($conn);
            $transactionStarted = true;

            if (!mysqli_query($conn, 'DELETE FROM monthly_ads')) {
                throw new RuntimeException('Existing data could not be cleared.');
            }

            $stmt = mysqli_prepare(
                $conn,
                'INSERT INTO monthly_ads
                (sku, asin, category, month_name, impressions, clicks, page_views, sessions, ctr, spend, sales, total_units, total_sales, acos, tacos, conversion_rate)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );

            if (!$stmt) {
                throw new RuntimeException('Upload statement could not be prepared.');
            }

            foreach ($rowsToInsert as $dataRow) {
                mysqli_stmt_bind_param(
                    $stmt,
                    'ssssiiiidddidddd',
                    $dataRow['sku'],
                    $dataRow['asin'],
                    $dataRow['category'],
                    $dataRow['month_name'],
                    $dataRow['impressions'],
                    $dataRow['clicks'],
                    $dataRow['page_views'],
                    $dataRow['sessions'],
                    $dataRow['ctr'],
                    $dataRow['spend'],
                    $dataRow['sales'],
                    $dataRow['total_units'],
                    $dataRow['total_sales'],
                    $dataRow['acos'],
                    $dataRow['tacos'],
                    $dataRow['conversion_rate']
                );

                if (!mysqli_stmt_execute($stmt)) {
                    throw new RuntimeException('New file data could not be inserted.');
                }
            }

            mysqli_stmt_close($stmt);
            $stmt = null;
            mysqli_commit($conn);
            $transactionStarted = false;

            $message = 'Upload completed successfully. ' . summarizeMonths($monthConfigs) . ' were loaded from '
                . $sourceRows . ' source rows (' . count($rowsToInsert) . ' records inserted).';
            $messageType = 'success';
        } catch (Throwable $e) {
            if ($stmt instanceof mysqli_stmt) {
                mysqli_stmt_close($stmt);
            }

            if ($transactionStarted) {
                mysqli_rollback($conn);
            }

            $message = $e->getMessage();
            $messageType = 'danger';
        } finally {
            if ($spreadsheet !== null) {
                $spreadsheet->disconnectWorksheets();
            }
        }
    }
}
?>
<!DOCTYPE html>
<html>
<head>
    <title>Upload Amazon Ads Report</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
    <style>
        body {
            min-height: 100vh;
            margin: 0;
            background:
                radial-gradient(circle at top left, rgba(34, 197, 94, 0.18), transparent 28%),
                radial-gradient(circle at bottom right, rgba(14, 165, 233, 0.18), transparent 30%),
                linear-gradient(135deg, #f8fafc 0%, #ecfeff 45%, #f0fdf4 100%);
            font-family: "Segoe UI", Tahoma, Geneva, Verdana, sans-serif;
        }

        .upload-card {
            border: 0;
            border-radius: 24px;
            box-shadow: 0 28px 60px rgba(15, 23, 42, 0.12);
            background: rgba(255, 255, 255, 0.96);
        }

        .upload-input {
            border-radius: 14px;
            padding: 12px 14px;
        }

        .upload-btn {
            border-radius: 14px;
            padding: 12px 16px;
            font-weight: 600;
            background: linear-gradient(135deg, #14532d 0%, #22c55e 100%);
            border: 0;
        }
    </style>
</head>
<body>
    <div class="container py-5">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div>
                <h2 class="mb-1">Upload Amazon Ads Report</h2>
                <p class="text-muted mb-0">Uploading a new file will replace all previous monthly analysis data.</p>
            </div>
            <div class="d-flex gap-2">
                <a href="#" onclick="if (window.history.length > 1) { window.history.back(); } else { window.location.href='home.php'; } return false;" class="btn btn-outline-dark">Back</a>
                <a href="home.php" class="btn btn-outline-secondary">Home</a>
            </div>
        </div>

        <div class="card upload-card">
            <div class="card-body p-4 p-md-5">
                <?php if ($message !== ''): ?>
                    <div class="alert alert-<?= htmlspecialchars($messageType, ENT_QUOTES, 'UTF-8'); ?>"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>

                <div class="alert alert-warning">
                    <strong>Replace mode is active:</strong> when you upload a new report, old data from <code>monthly_ads</code> will be removed and replaced with the latest file.
                </div>

                <form method="POST" enctype="multipart/form-data">
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Choose Excel File</label>
                        <input type="file" name="file" class="form-control upload-input" accept=".xlsx,.xls" required>
                    </div>

                    <button type="submit" name="upload" class="btn btn-success upload-btn">Upload And Replace Data</button>
                </form>
            </div>
        </div>
    </div>
</body>
</html>
