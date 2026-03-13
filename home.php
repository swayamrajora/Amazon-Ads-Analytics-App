<?php
session_start();
include 'config/db.php';
include 'config/auth.php';

if(!isset($_SESSION['user'])){
    header('Location:index.php');
    exit;
}

ensureUsersRoleColumn($conn);
$currentUsername = (string) ($_SESSION['user'] ?? '');
$currentUserRole = getCurrentUserRole($conn, $currentUsername);
$_SESSION['user_role'] = $currentUserRole;
?>
<!DOCTYPE html>
<html>
<head>
    <title>Amazon Ads App</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
    <style>
        body {
            min-height: 100vh;
            margin: 0;
            background:
                radial-gradient(circle at top left, rgba(14, 165, 233, 0.22), transparent 28%),
                radial-gradient(circle at bottom right, rgba(249, 115, 22, 0.22), transparent 30%),
                linear-gradient(135deg, #f8fafc 0%, #eef2ff 45%, #fff7ed 100%);
            font-family: "Segoe UI", Tahoma, Geneva, Verdana, sans-serif;
        }

        .brand-kicker {
            display: inline-block;
            background: #0f172a;
            color: #fff;
            border-radius: 999px;
            padding: 8px 14px;
            font-size: 12px;
            letter-spacing: 0.08em;
            text-transform: uppercase;
        }

        .hero-title {
            font-size: 46px;
            line-height: 1.05;
            font-weight: 700;
            color: #0f172a;
            margin-top: 18px;
            margin-bottom: 16px;
            max-width: 760px;
        }

        .hero-copy {
            color: #475569;
            font-size: 18px;
            max-width: 620px;
        }

        .summary-chip {
            border: 1px solid rgba(15, 23, 42, 0.08);
            background: rgba(255, 255, 255, 0.72);
            border-radius: 16px;
            padding: 16px 18px;
            color: #334155;
            height: 100%;
        }

        .summary-chip strong {
            display: block;
            color: #0f172a;
            margin-bottom: 6px;
        }

        .choice-card {
            border: 0;
            border-radius: 24px;
            box-shadow: 0 28px 60px rgba(15, 23, 42, 0.12);
            overflow: hidden;
            background: rgba(255, 255, 255, 0.96);
            backdrop-filter: blur(10px);
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }

        .choice-card:hover {
            transform: translateY(-6px);
            box-shadow: 0 34px 70px rgba(15, 23, 42, 0.16);
        }

        .choice-card .card-body {
            padding: 32px;
        }

        .choice-tag {
            display: inline-block;
            margin-bottom: 14px;
            padding: 6px 12px;
            border-radius: 999px;
            background: #e0f2fe;
            color: #075985;
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
        }

        .choice-title {
            font-size: 28px;
            font-weight: 700;
            color: #0f172a;
            margin-bottom: 12px;
        }

        .choice-copy {
            color: #475569;
            min-height: 72px;
            margin-bottom: 22px;
        }

        .choice-btn {
            border-radius: 14px;
            padding: 12px 16px;
            font-weight: 600;
            border: 0;
        }

        .btn-analysis {
            background: linear-gradient(135deg, #0f172a 0%, #0ea5e9 100%);
            color: #fff;
        }

        .btn-analysis:hover {
            color: #fff;
            background: linear-gradient(135deg, #111827 0%, #0284c7 100%);
        }

        .btn-upload {
            background: linear-gradient(135deg, #14532d 0%, #22c55e 100%);
            color: #fff;
        }

        .btn-upload:hover {
            color: #fff;
            background: linear-gradient(135deg, #166534 0%, #16a34a 100%);
        }

        .logout-btn {
            border-radius: 14px;
            padding: 10px 16px;
            font-weight: 600;
        }

        .settings-btn {
            border-radius: 14px;
            padding: 10px 16px;
            font-weight: 600;
        }

        @media (max-width: 991px) {
            .hero-title {
                font-size: 36px;
            }
        }
    </style>
</head>
<body>
    <div class="container py-5">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div>
                <span class="brand-kicker">Amazon Ads Analytics</span>
                <h1 class="hero-title">Choose whether you want to analyze previous reports or upload fresh data.</h1>
                <p class="hero-copy mb-0">
                    Hello "<?php echo htmlspecialchars($currentUsername, ENT_QUOTES, 'UTF-8'); ?>". Pick the next step and continue your workflow without hunting through separate pages.
                </p>
            </div>
            <div class="d-flex gap-2">
                <a href="settings.php" class="btn btn-outline-dark settings-btn">Settings</a>
                <a href="logout.php" class="btn btn-outline-danger logout-btn">Logout</a>
            </div>
        </div>

        <div class="row g-3 mb-4">
            <div class="col-md-4">
                <div class="summary-chip">
                    <strong>Previous Data Analysis</strong>
                    Review uploaded month data, compare spend and sales, and export the final analysis.
                </div>
            </div>
            <div class="col-md-4">
                <div class="summary-chip">
                    <strong>New Report Upload</strong>
                    Add a fresh Excel file first, then jump straight into MOM analysis with the latest numbers.
                </div>
            </div>
            <div class="col-md-4">
                <div class="summary-chip">
                    <strong>Single Workflow</strong>
                    The app now starts from this choice screen so the process feels clear from the first click.
                </div>
            </div>
        </div>

        <div class="row g-4">
            <div class="col-md-4">
                <div class="card choice-card h-100">
                    <div class="card-body">
                        <span class="choice-tag">Option 1</span>
                        <h4 class="choice-title">Analyze Previous Data</h4>
                        <p class="choice-copy">
                            Open the dashboard and run month-over-month analysis on previously uploaded Amazon Ads data.
                        </p>
                        <a href="dashboard.php" class="btn choice-btn btn-analysis">Go To Analysis</a>
                    </div>
                </div>
            </div>

            <div class="col-md-4">
                <div class="card choice-card h-100">
                    <div class="card-body">
                        <span class="choice-tag" style="background:#dcfce7;color:#166534;">Option 2</span>
                        <h4 class="choice-title">Upload New Data</h4>
                        <p class="choice-copy">
                            Upload the latest report file first, then continue with fresh analysis.
                        </p>
                        <a href="upload.php" class="btn choice-btn btn-upload">Upload New Report</a>
                    </div>
                </div>
            </div>

            <div class="col-md-4">
                <div class="card choice-card h-100">
                    <div class="card-body">
                        <span class="choice-tag" style="background:#ede9fe;color:#5b21b6;">Option 3</span>
                        <h4 class="choice-title">Settings</h4>
                        <p class="choice-copy">
                            Change your password and manage users or CO-Admin access from one dedicated page.
                        </p>
                        <a href="settings.php" class="btn choice-btn btn-analysis">Open Settings</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
