<?php

session_start();

require_once __DIR__ . '/db.php';

// Apply the existing website maintenance protection.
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

// Use the logged-in customer's session ID.
// Never accept a customer ID from the browser.
$userId = (int) $_SESSION['user_id'];

// Retrieve payment history using the existing query.
$sql = "
    SELECT
        transaction_id,
        amount,
        original_amount,
        discount_amount,
        discount_description,
        payment_date,
        status
    FROM payments
    WHERE user_id = ?
    AND status = 'completed'
    ORDER BY payment_date DESC
";

$stmt = $conn->prepare($sql);

if (!$stmt) {

    error_log('Payment history: Query preparation failed.');

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Unable to retrieve payment history.'
    ]);

    exit();
}

$stmt->bind_param("i", $userId);

if (!$stmt->execute()) {

    error_log('Payment history: Query execution failed.');

    $stmt->close();

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Unable to retrieve payment history.'
    ]);

    exit();
}

$result = $stmt->get_result();

$payments = $result->fetch_all(MYSQLI_ASSOC);

$stmt->close();

// Return the payment records.
echo json_encode([
    'success' => true,
    'payments' => $payments
]);

exit();

?>