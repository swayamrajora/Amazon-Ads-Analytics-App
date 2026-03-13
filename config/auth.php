<?php

function ensureUsersRoleColumn(mysqli $conn): void
{
    static $hasRun = false;
    $columnWasAdded = false;

    if ($hasRun) {
        return;
    }

    $hasRun = true;
    $columnResult = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'role'");

    if ($columnResult instanceof mysqli_result) {
        $needsColumn = mysqli_num_rows($columnResult) === 0;
        mysqli_free_result($columnResult);

        if ($needsColumn) {
            $columnWasAdded = @mysqli_query(
                $conn,
                "ALTER TABLE users ADD COLUMN role VARCHAR(50) NOT NULL DEFAULT 'user' AFTER password"
            );
        }
    }

    if ($columnWasAdded) {
        @mysqli_query(
            $conn,
            "UPDATE users SET role = 'admin' WHERE role IS NULL OR TRIM(role) = '' OR role = 'user'"
        );
    }
}

function fetchUserByUsername(mysqli $conn, string $username): ?array
{
    ensureUsersRoleColumn($conn);
    $stmt = mysqli_prepare($conn, 'SELECT id, username, password, role FROM users WHERE username = ? LIMIT 1');

    if (!$stmt) {
        return null;
    }

    mysqli_stmt_bind_param($stmt, 's', $username);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $row = $result ? mysqli_fetch_assoc($result) : null;

    if ($result) {
        mysqli_free_result($result);
    }

    mysqli_stmt_close($stmt);

    return $row ?: null;
}

function getCurrentUserRole(mysqli $conn, ?string $username): string
{
    if ($username === null || $username === '') {
        return 'user';
    }

    $user = fetchUserByUsername($conn, $username);

    if (!$user) {
        return 'user';
    }

    return (string) ($user['role'] ?? 'user');
}

function canManageUsers(string $role): bool
{
    return in_array($role, ['admin', 'co_admin', 'cd_admin'], true);
}

function canAddCoAdmin(string $role): bool
{
    return $role === 'admin';
}

function formatRoleLabel(string $role): string
{
    return match ($role) {
        'co_admin', 'cd_admin' => 'CO-ADMIN',
        'admin' => 'ADMIN',
        default => 'USER',
    };
}
