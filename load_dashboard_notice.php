<?php

// Start the session only if it has not already started.
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/db.php';

// Apply existing website maintenance protection.
require_once __DIR__ . '/includes/maintenance_gate.php';

// Return JSON responses.
header('Content-Type: application/json; charset=utf-8');

// Require an authenticated customer.
if (!isset($_SESSION['user_id'])) {

    http_response_code(401);

    echo json_encode([
        'success' => false,
        'message' => 'Authentication required.'
    ]);

    exit();
}

// Retrieve the latest dashboard notice.
$sql = "
    SELECT message, link
    FROM notices
    ORDER BY created_at DESC
    LIMIT 1
";

$result = $conn->query($sql);

if (!$result) {

    error_log('Dashboard notice: Query failed.');

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Unable to retrieve dashboard notice.'
    ]);

    exit();
}

$notice = $result->fetch_assoc();

echo json_encode([
    'success' => true,
    'notice' => $notice ?: null
]);

exit();
