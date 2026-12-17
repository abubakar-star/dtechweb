<?php

header('Content-Type: application/json');

// ================= DB CONNECTION =================

$host = $_ENV['MYSQLHOST'];
$port = $_ENV['MYSQLPORT'];
$dbname = $_ENV['MYSQLDATABASE'];
$username = $_ENV['MYSQLUSER'];
$password = $_ENV['MYSQLPASSWORD'];

$conn = new mysqli(
    $host,
    $username,
    $password,
    $dbname,
    $port
);

if ($conn->connect_error) {
    echo json_encode([
        "success" => false,
        "message" => "Database connection failed"
    ]);
    exit;
}

// ================= RECEIVE DATA =================

$userId = (int)($_POST['user_id'] ?? 0);
$method = trim($_POST['payment_method'] ?? '');
$paymentDateInput = trim($_POST['payment_date'] ?? '');

$dateObject = DateTime::createFromFormat('!Y-m-d H:i:s', $paymentDateInput);
$dateErrors = DateTime::getLastErrors();
$validPaymentDate = $dateObject !== false
    && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0))
    && $dateObject->format('Y-m-d H:i:s') === $paymentDateInput;

if (
    $userId <= 0 ||
    empty($method) ||
    !$validPaymentDate
) {
    echo json_encode([
        "success" => false,
        "message" => "Missing or invalid required fields. Check the payment date and time."
    ]);
    exit;
}

// ================= GET USER PACKAGE =================

$stmt = $conn->prepare("
    SELECT u.package_id, p.price AS package_price
    FROM users u
    LEFT JOIN packages p ON p.id = u.package_id
    WHERE u.id = ?
");

$stmt->bind_param("i", $userId);

$stmt->execute();

$result = $stmt->get_result();

$user = $result->fetch_assoc();

if (!$user) {

    echo json_encode([
        "success" => false,
        "message" => "Customer not found."
    ]);

    exit;
}

$packageId = $user['package_id'];

if ($packageId === null || $user['package_price'] === null || (float)$user['package_price'] <= 0) {
    echo json_encode([
        "success" => false,
        "message" => "This customer has no valid package price. Assign a package before recording payment."
    ]);
    exit;
}

// Always use the price configured for the customer's selected package.
// Do not trust a client-submitted amount.
$amount = (float)$user['package_price'];

// ================= AUTO GENERATE IDS =================

$transactionId =
    'MAN' .
    date('YmdHis') .
    rand(1000,9999);

$reference =
    'REF' .
    date('YmdHis') .
    rand(1000,9999);

$invoiceNumber =
    'INV' .
    date('YmdHis') .
    rand(100,999);
// ================= INSERT PAYMENT =================

// Start a transaction so the payment and queued subscription time
// are saved together.
$conn->begin_transaction();

try {

    // Lock the customer record to prevent a simultaneous pause/resume
    // completion from interfering with this payment.
 $lockStmt = $conn->prepare("
    SELECT
        id,
        CASE
            WHEN Expiry IS NOT NULL AND Expiry >= NOW() THEN 1
            ELSE 0
        END AS has_active_subscription
    FROM users
    WHERE id = ?
    FOR UPDATE
");

    if (!$lockStmt) {
        throw new Exception("Failed to prepare customer lock");
    }

    $lockStmt->bind_param("i", $userId);
    $lockStmt->execute();

   $lockResult = $lockStmt->get_result();

$lockedUser = $lockResult->fetch_assoc();

if (!$lockedUser) {
    throw new Exception("Customer not found");
}

$hasActiveSubscription = (
    (int)$lockedUser['has_active_subscription'] === 1
);

$lockStmt->close();

    // Check whether the customer currently has an active subscription pause.
    $pauseStmt = $conn->prepare("
        SELECT id
        FROM subscription_pause_history
        WHERE user_id = ?
        AND resumed_at IS NULL
        LIMIT 1
    ");

    if (!$pauseStmt) {
        throw new Exception("Failed to prepare subscription pause check");
    }

    $pauseStmt->bind_param("i", $userId);
    $pauseStmt->execute();

    $pauseResult = $pauseStmt->get_result();
    $isSubscriptionPaused = ($pauseResult->num_rows > 0);

    $pauseStmt->close();

    // Record the manual subscription payment.
    $stmt = $conn->prepare("
        INSERT INTO payments
        (
            user_id,
            package_id,
            reference,
            invoice_number,
            amount,
            payment_type,
            payment_method,
            transaction_id,
            status,
            payment_date
        )
        VALUES
        (
            ?, ?, ?, ?, ?, 'subscription', ?, ?, 'completed', ?
        )
    ");

    if (!$stmt) {
        throw new Exception("Failed to prepare manual payment");
    }

    $stmt->bind_param(
        "iissdsss",
        $userId,
        $packageId,
        $reference,
        $invoiceNumber,
        $amount,
        $method,
        $transactionId,
        $paymentDateInput
    );

    if (!$stmt->execute()) {
        throw new Exception("Failed to save manual payment");
    }

    $stmt->close();

    // If the customer is paused, queue 30 days without changing
    // their frozen subscription expiry.
   if ($isSubscriptionPaused) {

    // SCENARIO 1: Customer is currently paused.
    // Queue 30 days without changing the frozen subscription expiry.

    $queuedSeconds = 30 * 24 * 60 * 60;

    $subscriptionStmt = $conn->prepare("
        UPDATE users
        SET
           subscription_queued_extension_seconds =
    COALESCE(subscription_queued_extension_seconds, 0) + ?,
            subscription_activated_at = ?
        WHERE id = ?
    ");

    if (!$subscriptionStmt) {
        throw new Exception("Failed to prepare paused subscription update");
    }

    $subscriptionStmt->bind_param(
        "isi",
        $queuedSeconds,
        $paymentDateInput,
        $userId
    );

    if (!$subscriptionStmt->execute()) {
        throw new Exception("Failed to queue subscription extension");
    }

    $subscriptionStmt->close();


} elseif ($hasActiveSubscription) {

    // SCENARIO 2: Customer has an active subscription.
    // Extend the existing subscription by exactly 30 days.
    // Preserve existing expiry extension seconds.

   
$subscriptionStmt = $conn->prepare("
    UPDATE users
    SET
        status = 'active',
        created_at = DATE_ADD(created_at, INTERVAL 30 DAY),
        subscription_activated_at = ?
    WHERE id = ?
");

    if (!$subscriptionStmt) {
        throw new Exception("Failed to prepare active subscription update");
    }

    $subscriptionStmt->bind_param(
        "si",
        $paymentDateInput,
        $userId
    );

    if (!$subscriptionStmt->execute()) {
        throw new Exception("Failed to extend active subscription");
    }

    $subscriptionStmt->close();


} else {

    // SCENARIO 3: Customer's subscription has expired.
    // Start a fresh 30-day subscription.
    // Reset previous expiry extensions.


$subscriptionStmt = $conn->prepare("
    UPDATE users
    SET
        status = 'active',
        created_at = NOW(),
        subscription_expiry_extension_seconds = 0,
        subscription_activated_at = ?,
        pause_allowance_cycle_started_at = ?
    WHERE id = ?
");


    if (!$subscriptionStmt) {
        throw new Exception("Failed to prepare expired subscription update");
    }

  $subscriptionStmt->bind_param(
    "ssi",
    $paymentDateInput,
    $paymentDateInput,
    $userId
);

    if (!$subscriptionStmt->execute()) {
        throw new Exception("Failed to restart expired subscription");
    }

    $subscriptionStmt->close();
}
    // Save the payment and queued time together.
    $conn->commit();

    echo json_encode([
        "success" => true,
        "message" => $isSubscriptionPaused
            ? "Payment saved successfully. 30 subscription days queued until resumption."
            : "Payment saved successfully."
    ]);

} catch (Exception $e) {

    $conn->rollback();

    echo json_encode([
        "success" => false,
        "message" => $e->getMessage()
    ]);
}

$conn->close();