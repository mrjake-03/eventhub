<?php
// Creates 4 test accounts so you can try the login page.
// Open it once in the browser, then DELETE this file.
declare(strict_types=1);
require __DIR__ . '/config/db.php';

$password = 'password123';
$accounts = [
    ['Test Student',   'student@eventhub.test',   'student'],
    ['Test Organizer', 'organizer@eventhub.test', 'organizer'],
    ['Test Approver',  'approver@eventhub.test',  'approver'],
    ['Test Admin',     'admin@gmail.com',     'admin'],
];

$stmt = $pdo->prepare(
    'INSERT IGNORE INTO users (full_name, email, password_hash, user_role) VALUES (?, ?, ?, ?)'
);
foreach ($accounts as [$name, $email, $role]) {
    $stmt->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), $role]);
}

echo 'Done. Log in with any of these emails and the password: ' . htmlspecialchars($password);
echo '<br>Now delete seed_users.php.';
