<?php
session_start();

include 'config/db.php';
include 'config/auth.php';

if (!isset($_SESSION['user'])) {
    header('Location:index.php');
    exit;
}

ensureUsersRoleColumn($conn);

function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

$currentUsername = (string) ($_SESSION['user'] ?? '');
$currentUserRole = getCurrentUserRole($conn, $currentUsername);
$_SESSION['user_role'] = $currentUserRole;

$errors = [];
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'change_password') {
        $currentPassword = trim((string) ($_POST['current_password'] ?? ''));
        $newPassword = trim((string) ($_POST['new_password'] ?? ''));
        $confirmPassword = trim((string) ($_POST['confirm_password'] ?? ''));
        $user = fetchUserByUsername($conn, $currentUsername);

        if (!$user || (string) ($user['password'] ?? '') !== $currentPassword) {
            $errors[] = 'Current password is incorrect.';
        } elseif ($newPassword === '') {
            $errors[] = 'New password is required.';
        } elseif ($newPassword !== $confirmPassword) {
            $errors[] = 'New password and confirm password do not match.';
        } else {
            $stmt = mysqli_prepare($conn, 'UPDATE users SET password = ? WHERE username = ?');

            if ($stmt) {
                mysqli_stmt_bind_param($stmt, 'ss', $newPassword, $currentUsername);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
                $success = 'Password updated successfully.';
            } else {
                $errors[] = 'Unable to update password right now.';
            }
        }
    }

    if ($action === 'add_user' && canManageUsers($currentUserRole)) {
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = trim((string) ($_POST['password'] ?? ''));
        $role = (string) ($_POST['role'] ?? 'user');
        $allowedRoles = ['user', 'co_admin'];

        if ($username === '' || $password === '') {
            $errors[] = 'Username and password are required.';
        } elseif (!in_array($role, $allowedRoles, true)) {
            $errors[] = 'Selected role is not allowed.';
        } elseif (fetchUserByUsername($conn, $username)) {
            $errors[] = 'That username already exists.';
        } else {
            $stmt = mysqli_prepare($conn, 'INSERT INTO users (username, password, role) VALUES (?, ?, ?)');

            if ($stmt) {
                mysqli_stmt_bind_param($stmt, 'sss', $username, $password, $role);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
                $success = $role === 'co_admin'
                    ? 'CO-Admin added successfully.'
                    : 'User added successfully.';
            } else {
                $errors[] = 'Unable to create the user right now.';
            }
        }
    }

    if ($action === 'add_co_admin' && canAddCoAdmin($currentUserRole)) {
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = trim((string) ($_POST['password'] ?? ''));

        if ($username === '' || $password === '') {
            $errors[] = 'Username and password are required.';
        } elseif (fetchUserByUsername($conn, $username)) {
            $errors[] = 'That username already exists.';
        } else {
            $role = 'co_admin';
            $stmt = mysqli_prepare($conn, 'INSERT INTO users (username, password, role) VALUES (?, ?, ?)');

            if ($stmt) {
                mysqli_stmt_bind_param($stmt, 'sss', $username, $password, $role);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
                $success = 'CO-Admin added successfully.';
            } else {
                $errors[] = 'Unable to create the CO-Admin right now.';
            }
        }
    }
}

$users = [];
$userResult = mysqli_query($conn, "SELECT username, role FROM users ORDER BY username ASC");

if ($userResult instanceof mysqli_result) {
    $users = mysqli_fetch_all($userResult, MYSQLI_ASSOC);
    mysqli_free_result($userResult);
}
?>
<!DOCTYPE html>
<html>
<head>
    <title>Settings</title>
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

        .hero-card,
        .settings-card {
            border: 0;
            border-radius: 24px;
            background: rgba(255, 255, 255, 0.96);
            box-shadow: 0 24px 56px rgba(15, 23, 42, 0.10);
        }

        .hero-card {
            padding: 30px;
        }

        .hero-tag {
            display: inline-block;
            padding: 8px 14px;
            border-radius: 999px;
            background: #0f172a;
            color: #fff;
            font-size: 12px;
            letter-spacing: 0.08em;
            text-transform: uppercase;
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
        .section-copy {
            color: #64748b;
        }

        .settings-card .card-body {
            padding: 28px;
        }

        .section-title {
            font-size: 1.2rem;
            font-weight: 700;
            color: #0f172a;
            margin-bottom: 8px;
        }

        .role-badge {
            display: inline-flex;
            align-items: center;
            border-radius: 999px;
            padding: 6px 10px;
            font-size: 0.8rem;
            font-weight: 700;
            text-transform: uppercase;
            background: #e2e8f0;
            color: #334155;
        }
    </style>
</head>
<body>
    <div class="container py-5">
        <div class="d-grid gap-4">
            <div class="hero-card">
                <div class="d-flex justify-content-between align-items-start gap-3 flex-wrap">
                    <div>
                        <span class="hero-tag">Settings</span>
                        <h1 class="hero-title">Manage account access and update your password.</h1>
                        <p class="hero-copy mb-0">
                            Hey "<?= h($currentUsername) ?>". Your current role is <strong><?= h(formatRoleLabel($currentUserRole)) ?></strong>.
                        </p>
                    </div>
                    <div class="d-flex gap-2">
                        <a href="#" onclick="if (window.history.length > 1) { window.history.back(); } else { window.location.href='home.php'; } return false;" class="btn btn-outline-dark">Back</a>
                        <a href="home.php" class="btn btn-outline-secondary">Home</a>
                        <a href="logout.php" class="btn btn-outline-danger">Logout</a>
                    </div>
                </div>
            </div>

            <?php if ($success !== ''): ?>
                <div class="alert alert-success mb-0"><?= h($success) ?></div>
            <?php endif; ?>

            <?php if ($errors !== []): ?>
                <div class="alert alert-danger mb-0">
                    <?php foreach ($errors as $error): ?>
                        <div><?= h($error) ?></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div class="row g-4">
                <div class="col-lg-4">
                    <div class="card settings-card h-100">
                        <div class="card-body">
                            <div class="section-title">Change Your Password</div>
                            <p class="section-copy">Update the password for your current account.</p>
                            <form method="POST" class="d-grid gap-3">
                                <input type="hidden" name="action" value="change_password">
                                <div>
                                    <label class="form-label">Current Password</label>
                                    <input type="password" name="current_password" class="form-control" required>
                                </div>
                                <div>
                                    <label class="form-label">New Password</label>
                                    <input type="password" name="new_password" class="form-control" required>
                                </div>
                                <div>
                                    <label class="form-label">Confirm New Password</label>
                                    <input type="password" name="confirm_password" class="form-control" required>
                                </div>
                                <button class="btn btn-dark" type="submit">Update Password</button>
                            </form>
                        </div>
                    </div>
                </div>

                <?php if (canManageUsers($currentUserRole)): ?>
                    <div class="col-lg-4">
                        <div class="card settings-card h-100">
                            <div class="card-body">
                                <div class="section-title">Add User</div>
                                <p class="section-copy">Create a standard user or a CO-Admin from this form.</p>
                                <form method="POST" class="d-grid gap-3">
                                    <input type="hidden" name="action" value="add_user">
                                    <div>
                                        <label class="form-label">Username</label>
                                        <input type="text" name="username" class="form-control" required>
                                    </div>
                                    <div>
                                        <label class="form-label">Password</label>
                                        <input type="password" name="password" class="form-control" required>
                                    </div>
                                    <div>
                                        <label class="form-label">Role</label>
                                        <select name="role" class="form-control">
                                            <option value="user">User</option>
                                            <option value="co_admin">CO-Admin</option>
                                        </select>
                                    </div>
                                    <button class="btn btn-primary" type="submit">Create User</button>
                                </form>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

            </div>

            <div class="card settings-card">
                <div class="card-body">
                    <div class="section-title">Current Users</div>
                    <p class="section-copy">Review existing usernames and assigned roles.</p>
                    <div class="table-responsive">
                        <table class="table table-bordered align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Username</th>
                                    <th>Role</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($users === []): ?>
                                    <tr><td colspan="2" class="text-center text-muted">No users found.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($users as $user): ?>
                                        <tr>
                                            <td><?= h($user['username'] ?? '') ?></td>
                                            <td><span class="role-badge"><?= h(formatRoleLabel((string) ($user['role'] ?? 'user'))) ?></span></td>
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
</body>
</html>
