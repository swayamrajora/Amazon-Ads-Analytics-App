<?php
session_start();
include 'config/db.php';
include 'config/auth.php';

$error = '';

ensureUsersRoleColumn($conn);

if (isset($_SESSION['user'])) {
    header('Location: home.php');
    exit;
}

if (isset($_POST['login'])) {
    $u = trim($_POST['username'] ?? '');
    $p = trim($_POST['password'] ?? '');

    $user = fetchUserByUsername($conn, $u);

    if ($user && (string) ($user['password'] ?? '') === $p) {
        $_SESSION['user'] = (string) ($user['username'] ?? $u);
        $_SESSION['user_role'] = (string) ($user['role'] ?? 'user');
        header('Location: home.php');
        exit;
    }

    $error = 'Invalid username or password.';
}
?>
<!DOCTYPE html>
<html>
<head>
    <title>Amazon Ads App Login</title>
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

        .login-shell {
            min-height: 100vh;
        }

        .brand-panel {
            color: #0f172a;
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

        .brand-title {
            font-size: 48px;
            line-height: 1.05;
            font-weight: 700;
            margin-top: 18px;
            margin-bottom: 16px;
        }

        .brand-copy {
            max-width: 520px;
            color: #475569;
            font-size: 18px;
        }

        .feature-chip {
            border: 1px solid rgba(15, 23, 42, 0.08);
            background: rgba(255, 255, 255, 0.75);
            border-radius: 14px;
            padding: 14px 16px;
            color: #334155;
        }

        .login-card {
            border: 0;
            border-radius: 24px;
            box-shadow: 0 28px 60px rgba(15, 23, 42, 0.14);
            overflow: hidden;
            background: rgba(255, 255, 255, 0.96);
            backdrop-filter: blur(10px);
        }

        .login-card .card-body {
            padding: 36px;
        }

        .login-label {
            color: #334155;
            font-weight: 600;
            margin-bottom: 8px;
        }

        .login-input {
            border-radius: 14px;
            padding: 14px 16px;
            border: 1px solid #cbd5e1;
        }

        .login-input:focus {
            border-color: #0ea5e9;
            box-shadow: 0 0 0 0.2rem rgba(14, 165, 233, 0.16);
        }

        .login-btn {
            border-radius: 14px;
            padding: 13px 16px;
            font-weight: 600;
            background: linear-gradient(135deg, #0f172a 0%, #0ea5e9 100%);
            border: 0;
        }

        .login-btn:hover {
            background: linear-gradient(135deg, #111827 0%, #0284c7 100%);
        }

        .subtle-note {
            color: #64748b;
            font-size: 14px;
        }

        @media (max-width: 991px) {
            .brand-title {
                font-size: 36px;
            }
        }
    </style>
</head>
<body>
    <div class="container login-shell d-flex align-items-center py-5">
        <div class="row align-items-center g-5 w-100">
            <div class="col-lg-7">
                <div class="brand-panel">
                    <span class="brand-kicker">Amazon Ads Analytics</span>
                    <h1 class="brand-title">Login and continue with analysis or fresh uploads.</h1>
                    <p class="brand-copy">
                        Track previous ad performance, compare month-over-month changes, and upload new reports from one place.
                    </p>

                    <div class="row g-3 mt-3">
                        <div class="col-md-6">
                            <div class="feature-chip">Compare spend, sales, ACOS, and TACOS across months.</div>
                        </div>
                        <div class="col-md-6">
                            <div class="feature-chip">Upload fresh Excel reports and keep analysis ready for the next review.</div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-lg-5">
                <div class="card login-card">
                    <div class="card-body">
                        <h3 class="mb-2">Welcome Back</h3>
                        <p class="subtle-note mb-4">Use your account to access the Amazon Ads dashboard.</p>

                        <?php if ($error !== ''): ?>
                            <div class="alert alert-danger py-2"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
                        <?php endif; ?>

                        <form method="POST">
                            <div class="mb-3">
                                <label class="login-label">Username</label>
                                <input class="form-control login-input" name="username" placeholder="Enter username" required>
                            </div>

                            <div class="mb-4">
                                <label class="login-label">Password</label>
                                <input class="form-control login-input" name="password" type="password" placeholder="Enter password" required>
                            </div>

                            <button class="btn btn-primary login-btn w-100" name="login" type="submit">Login</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
