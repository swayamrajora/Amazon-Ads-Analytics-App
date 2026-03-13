<?php
$dbConfig = [
    'host' => 'localhost',
    'user' => 'root',
    'pass' => '',
    'name' => 'amazon_ads_analytics',
];

$credentialsFile = __DIR__ . '/db.credentials.php';

if (is_file($credentialsFile)) {
    $loadedConfig = require $credentialsFile;

    if (is_array($loadedConfig)) {
        $dbConfig = array_merge($dbConfig, $loadedConfig);
    }
}

$conn = mysqli_connect(
    (string) $dbConfig['host'],
    (string) $dbConfig['user'],
    (string) $dbConfig['pass'],
    (string) $dbConfig['name']
);

if (!$conn) {
    die('DB Connection Failed');
}

function hasTableColumn(mysqli $conn, string $table, string $column): bool
{
    $table = mysqli_real_escape_string($conn, $table);
    $column = mysqli_real_escape_string($conn, $column);
    $result = mysqli_query($conn, "SHOW COLUMNS FROM `{$table}` LIKE '{$column}'");

    if (!$result instanceof mysqli_result) {
        return false;
    }

    $exists = mysqli_num_rows($result) > 0;
    mysqli_free_result($result);

    return $exists;
}

function ensureMonthlyAdsCategoryColumn(mysqli $conn): void
{
    static $hasRun = false;

    if ($hasRun) {
        return;
    }

    $hasRun = true;

    if (hasTableColumn($conn, 'monthly_ads', 'category')) {
        return;
    }

    @mysqli_query(
        $conn,
        "ALTER TABLE monthly_ads ADD COLUMN category VARCHAR(200) NULL DEFAULT NULL AFTER asin"
    );
}
?>
