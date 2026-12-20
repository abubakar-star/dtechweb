<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/includes/maintenance_gate.php';

header('Content-Type: application/json; charset=utf-8');

// Check login
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);

    echo json_encode([
        'success' => false,
        'message' => 'Unauthorized'
    ]);

    exit();
}

$userId = (int) $_SESSION['user_id'];

try {

    /*
    ==========================================
    GET DASHBOARD OVERRIDE
    ==========================================
    */

    $stmt = $conn->prepare("
        SELECT dashboard_override
        FROM users
        WHERE id = ?
    ");

    $stmt->bind_param("i", $userId);
    $stmt->execute();

    $overrideData = $stmt->get_result()->fetch_assoc();

    $dashboardOverride = $overrideData['dashboard_override'] ?? 'off';

    $stmt->close();


    /*
    ==========================================
    CHECK COMPLETED PAYMENTS
    ==========================================
    */

    $stmt = $conn->prepare("
        SELECT COUNT(*) AS payment_count
        FROM payments
        WHERE user_id = ?
        AND status = 'completed'
    ");

    $stmt->bind_param("i", $userId);
    $stmt->execute();

    $paymentData = $stmt->get_result()->fetch_assoc();

    $paymentCount = (int) ($paymentData['payment_count'] ?? 0);

    $stmt->close();

    $hasPaid = $paymentCount > 0;

    $isInactive = (
        !$hasPaid &&
        $dashboardOverride === 'on'
    );


    /*
    ==========================================
    GET SUBSCRIPTION STATUS AND EXPIRY
    ==========================================
    */

    $stmt = $conn->prepare("
        SELECT
            status,
            created_at,
            Expiry
        FROM users
        WHERE id = ?
        LIMIT 1
    ");

    $stmt->bind_param("i", $userId);
    $stmt->execute();

    $user = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    if (!$user) {
        throw new Exception('User account not found.');
    }


    /*
    ==========================================
    RETURN DATA TO DASHBOARD
    ==========================================
    */

    echo json_encode([
        'success' => true,
        'userStatus' => $user['status'],
        'createdAt' => $user['created_at'],
        'expiryDate' => $user['Expiry'],
        'isInactive' => $isInactive
    ]);

    exit();

} catch (Throwable $e) {

    error_log(
        'Subscription status loading error: ' . $e->getMessage()
    );

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Unable to load subscription status.'
    ]);

    exit();
}