<?php

session_start();

require 'db.php';

include 'includes/logger.php';

// D-LINK WEBSITE MAINTENANCE PROTECTION
require_once __DIR__ . '/includes/maintenance_gate.php';

if (!isset($_SESSION['user_id'])) {

createLog(
    $conn,
    'security',
    'unauthorized_dashboard_access',
    'Unauthorized attempt to access dashboard',
    'warning'
);

    header("Location: login.php");
    exit();
}

// ================================================
// SUBSCRIPTION PAUSE / RESUME REQUEST PROCESSING
// ================================================

if (empty($_SESSION['pause_csrf_token'])) {
    $_SESSION['pause_csrf_token'] = bin2hex(random_bytes(32));
}

$pauseRequestMessage = '';
$pauseRequestMessageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['subscription_request_action'])) {

    $submittedToken = $_POST['pause_csrf_token'] ?? '';

    if (!hash_equals($_SESSION['pause_csrf_token'], $submittedToken)) {

        $pauseRequestMessage = 'Invalid request. Please refresh the page.';
        $pauseRequestMessageType = 'error';

    } else {

        $requestType = $_POST['subscription_request_action'];

        if (!in_array($requestType, ['pause', 'resume'], true)) {

            $pauseRequestMessage = 'Invalid request type.';
            $pauseRequestMessageType = 'error';

        } else {

            $userId = (int) $_SESSION['user_id'];

            try {

                $conn->begin_transaction();

                // Lock the customer record while checking eligibility.
              $stmt = $conn->prepare("
    SELECT
        status,
        Expiry,
        subscription_activated_at,
        pause_allowance_cycle_started_at
    FROM users
    WHERE id = ?
    FOR UPDATE
");

                $stmt->bind_param("i", $userId);
                $stmt->execute();

                $customer = $stmt->get_result()->fetch_assoc();
                $stmt->close();

// ======================================
// RECEIVE DEVICE MODEL FROM JAVASCRIPT
// ======================================
if (!isset($_SESSION['user_id'])) {

    createLog(
        $conn,
        'security',
        'unauthorized_dashboard_access',
        'Unauthorized attempt to access dashboard',
        'warning'
    );

    header("Location: login.php");
    exit();
}
// ======================================
// RECEIVE DEVICE NAME FROM JAVASCRIPT
// ======================================

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'save_device_model'
) {

    header('Content-Type: application/json');

    $user_id = (int) $_SESSION['user_id'];

    $model = trim($_POST['device_model'] ?? '');

    if ($model === '' || strtolower($model) === 'unknown') {
        echo json_encode([
            'success' => false,
            'message' => 'Device model unavailable'
        ]);
        exit;
    }

    $model = getCommercialDeviceName($model);
    $model = substr($model, 0, 255);

    $stmt = $conn->prepare("
        INSERT INTO user_device_models
        (user_id, device_model)
        VALUES (?, ?)
        ON DUPLICATE KEY UPDATE
        device_model = VALUES(device_model)
    ");

    $stmt->bind_param("is", $user_id, $model);

    $success = $stmt->execute();

    $stmt->close();

    echo json_encode([
        'success' => $success,
        'device_model' => $model
    ]);

    exit;
}


                if (!$customer) {
                    throw new Exception('Customer account not found.');
                }

                // Check for an existing pending or approved request.
                $stmt = $conn->prepare("
                    SELECT id
                    FROM subscription_pause_requests
                    WHERE user_id = ?
                    AND status IN ('pending', 'approved')
                    LIMIT 1
                ");

                $stmt->bind_param("i", $userId);
                $stmt->execute();

                $existingRequest = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if ($existingRequest) {

                    throw new Exception(
                        'You already have a pending or approved request.'
                    );

                }

                // Check whether the customer currently has an active pause.
                $stmt = $conn->prepare("
                    SELECT id
                    FROM subscription_pause_history
                    WHERE user_id = ?
                    AND resumed_at IS NULL
                    LIMIT 1
                ");

                $stmt->bind_param("i", $userId);
                $stmt->execute();

                $activePause = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if ($requestType === 'pause') {

                    if ($activePause) {
                        throw new Exception('Your subscription is already paused.');
                    }

                        // ==========================================
    // CHECK ONE PAUSE PER SUBSCRIPTION CYCLE
    // ==========================================

    $cycleStart = $customer['pause_allowance_cycle_started_at'] ?? null;

    if (empty($cycleStart)) {
        throw new Exception(
            'Your pause allowance could not be verified. Please contact support.'
        );
    }

    $stmt = $conn->prepare("
        SELECT id
        FROM subscription_pause_history
        WHERE user_id = ?
        AND paused_at >= ?
        LIMIT 1
    ");

    $stmt->bind_param("is", $userId, $cycleStart);
    $stmt->execute();

    $pauseAlreadyUsed = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    if ($pauseAlreadyUsed) {
        throw new Exception(
            'You have already used your pause allowance for this subscription period. Renew after expiry to receive a new allowance.'
        );
    }

                    if ($customer['status'] !== 'active') {
                        throw new Exception(
                            'Only active subscriptions can request a pause.'
                        );
                    }

                    if (
                        empty($customer['Expiry']) ||
                        strtotime($customer['Expiry']) <= time()
                    ) {
                        throw new Exception(
                            'Your subscription has expired.'
                        );
                    }

                    // Find the latest successful subscription payment.
                    $stmt = $conn->prepare("
                        SELECT MAX(payment_date) AS latest_payment
                        FROM payments
                        WHERE user_id = ?
                        AND status = 'completed'
                        AND payment_type = 'subscription'
                    ");

                    $stmt->bind_param("i", $userId);
                    $stmt->execute();

                    $paymentData = $stmt->get_result()->fetch_assoc();
                    $stmt->close();

                    $activationDate = $customer['subscription_activated_at'];
                    $paymentDate = $paymentData['latest_payment'] ?? null;

                    // Use the latest activation or successful subscription payment.
                    $eligibilityDate = $activationDate;

                    if (
                        $paymentDate &&
                        (!$eligibilityDate ||
                        strtotime($paymentDate) > strtotime($eligibilityDate))
                    ) {
                        $eligibilityDate = $paymentDate;
                    }

                    if (!$eligibilityDate) {
                        throw new Exception(
                            'Your activation date could not be verified. Please contact support.'
                        );
                    }

                    $daysSinceActivation = (int) floor(
                        (strtotime(date('Y-m-d')) -
                        strtotime(date('Y-m-d', strtotime($eligibilityDate))))
                        / 86400
                    );

                    if ($daysSinceActivation < 0 || $daysSinceActivation > 9) {
                        throw new Exception(
                            'Pause requests are only available during the first 10 days after activation or successful renewal.'
                        );
                    }

                } else {

                    if (!$activePause) {
                        throw new Exception(
                            'Your subscription is not currently paused.'
                        );
                    }

                }

                // Create the request. Admin approval is still required.
                $stmt = $conn->prepare("
                    INSERT INTO subscription_pause_requests
                    (user_id, request_type, status)
                    VALUES (?, ?, 'pending')
                ");

                $stmt->bind_param("is", $userId, $requestType);
                $stmt->execute();
                $stmt->close();

                $conn->commit();

                $pauseRequestMessage = $requestType === 'pause'
                    ? 'Your pause request has been submitted successfully.'
                    : 'Your resume request has been submitted successfully.';

                $pauseRequestMessageType = 'success';

            } catch (Throwable $e) {

                $conn->rollback();

                $pauseRequestMessage = $e->getMessage();
                $pauseRequestMessageType = 'error';

            }

        }

    }

}

// ================================================
// LOAD CUSTOMER PAUSE / RESUME STATUS
// ================================================

$customerPauseActive = false;
$customerPauseRequest = null;

$currentUserId = (int) $_SESSION['user_id'];

// Check whether the customer has an active pause.
$stmt = $conn->prepare("
    SELECT id, paused_at, original_expiry,
           remaining_seconds_at_pause
    FROM subscription_pause_history
    WHERE user_id = ?
    AND resumed_at IS NULL
    ORDER BY paused_at DESC
    LIMIT 1
");

$stmt->bind_param("i", $currentUserId);
$stmt->execute();

$activePauseData = $stmt->get_result()->fetch_assoc();
$stmt->close();

if ($activePauseData) {
    $customerPauseActive = true;
}

// Get the customer's latest pause/resume request.
$stmt = $conn->prepare("
    SELECT id, request_type, status, requested_at,
           admin_note, reviewed_at, completed_at
    FROM subscription_pause_requests
    WHERE user_id = ?
    ORDER BY requested_at DESC, id DESC
    LIMIT 1
");

$stmt->bind_param("i", $currentUserId);
$stmt->execute();

$customerPauseRequest = $stmt->get_result()->fetch_assoc();
$stmt->close();

// ================================================
// CHECK CUSTOMER PAUSE ALLOWANCE STATUS
// ================================================

$pauseAllowanceStatus = 'unknown';

// Get the current subscription pause cycle.
$stmt = $conn->prepare("
    SELECT pause_allowance_cycle_started_at
    FROM users
    WHERE id = ?
");

$stmt->bind_param("i", $currentUserId);
$stmt->execute();

$pauseCycleData = $stmt->get_result()->fetch_assoc();
$stmt->close();

$pauseCycleStart = $pauseCycleData['pause_allowance_cycle_started_at'] ?? null;

if (!empty($pauseCycleStart)) {

    // Check whether a pause has already been completed in this cycle.
    $stmt = $conn->prepare("
        SELECT id
        FROM subscription_pause_history
        WHERE user_id = ?
        AND paused_at >= ?
        LIMIT 1
    ");

    $stmt->bind_param("is", $currentUserId, $pauseCycleStart);
    $stmt->execute();

    $pauseAllowanceUsed = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    $pauseAllowanceStatus = $pauseAllowanceUsed ? 'used' : 'available';
}


// ================================================
// SHOW PAUSE / RESUME ONLY WHEN ELIGIBLE
// ================================================

$showPauseResumePanel = false;

// Get customer's subscription information.
$stmt = $conn->prepare("
    SELECT status, Expiry, subscription_activated_at
    FROM users
    WHERE id = ?
    LIMIT 1
");

$stmt->bind_param("i", $currentUserId);
$stmt->execute();

$pauseEligibilityUser = $stmt->get_result()->fetch_assoc();
$stmt->close();

if ($pauseEligibilityUser) {

    // Check whether subscription is active and not expired.
    $subscriptionIsActive =
        ($pauseEligibilityUser['status'] === 'active') &&
        !empty($pauseEligibilityUser['Expiry']) &&
        strtotime($pauseEligibilityUser['Expiry']) > time();

    // Get latest successful subscription payment.
    $stmt = $conn->prepare("
        SELECT MAX(payment_date) AS latest_payment
        FROM payments
        WHERE user_id = ?
          AND status = 'completed'
          AND payment_type = 'subscription'
    ");

    $stmt->bind_param("i", $currentUserId);
    $stmt->execute();

    $latestPaymentData = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // Compare activation date with latest successful payment.
    $eligibilityDate =
        $pauseEligibilityUser['subscription_activated_at'] ?? null;

    $latestSubscriptionPayment =
        $latestPaymentData['latest_payment'] ?? null;

    if (
        $latestSubscriptionPayment &&
        (
            empty($eligibilityDate) ||
            strtotime($latestSubscriptionPayment) > strtotime($eligibilityDate)
        )
    ) {
        $eligibilityDate = $latestSubscriptionPayment;
    }

    // Check whether customer is within the first 10 days.
    $withinFirstTenDays = false;

    if (!empty($eligibilityDate)) {

        $daysSinceActivation = (int) floor(
            (
                strtotime(date('Y-m-d')) -
                strtotime(date('Y-m-d', strtotime($eligibilityDate)))
            ) / 86400
        );

        $withinFirstTenDays =
            ($daysSinceActivation >= 0 && $daysSinceActivation <= 9);
    }

    // Keep panel visible when a pause is active.
    $hasOutstandingPauseRequest =
        $customerPauseRequest &&
        in_array(
            $customerPauseRequest['status'],
            ['pending', 'approved'],
            true
        );

    // Final visibility decision.
    $showPauseResumePanel =
        $customerPauseActive ||
        $hasOutstandingPauseRequest ||
        ($subscriptionIsActive && $withinFirstTenDays);
}


$dashboardOverride = 'off';

$stmt = $conn->prepare("
    SELECT dashboard_override
    FROM users
    WHERE id = ?
");

$stmt->bind_param("i", $_SESSION['user_id']);
$stmt->execute();

$result = $stmt->get_result();
$overrideData = $result->fetch_assoc();

$dashboardOverride = $overrideData['dashboard_override'] ?? 'off';

$stmt->close();

// Check if user has an active subscription
$stmt = $conn->prepare("
    SELECT COUNT(*) 
    FROM payments 
    WHERE user_id = ? AND status = 'completed'
");
$stmt->bind_param("i", $_SESSION['user_id']);
$stmt->execute();
$stmt->bind_result($paymentCount);
$stmt->fetch();
$stmt->close();

$hasPaid = $paymentCount > 0;
$isInactive = (!$hasPaid && $dashboardOverride === 'on');

// Redirect unpaid users
if (!$hasPaid && $dashboardOverride !== 'on') {
    header("Location: subscription.php");
    exit();
}


$sql = "SELECT first_name, last_name, phone_number, status, created_at, email FROM users WHERE id = ?";
$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $_SESSION['user_id']);
$stmt->execute();
$result = $stmt->get_result();
$user = $result->fetch_assoc();

$fullName = trim($user['first_name'] . ' ' . $user['last_name']);
$phone = $user['phone_number'];
$first_name = $user['first_name'];
$email = $user['email'];
$userStatus = $user['status'];

if (!$hasPaid && $dashboardOverride === 'on') {
    $userStatus = 'inactive';
}
$payd = $user['created_at'];

// Fetch user + router + package info
$sql = "SELECT 
           u.first_name, 
            u.last_name, 
            u.status,
            u.created_at,
                        u.discount_type,
            u.discount_value,
            u.discount_active,
            u.discount_duration,
            u.discount_used,
            u.package_updated_popup,
            u.package_queue_popup,
            r.mac_address, 
            r.ip_address, 
            p.package_name, 
            p.speed, 
            p.price,
            u.Expiry
        FROM users u
        LEFT JOIN routers r ON u.router_id = r.id
        LEFT JOIN packages p ON u.package_id = p.id
        WHERE u.id = ?";
$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $_SESSION['user_id']);
$stmt->execute();
$result = $stmt->get_result();
$user = $result->fetch_assoc();

// Assign variables
$fullName   = trim($user['first_name'] . ' ' . $user['last_name']);
$ipAddress  = $user['ip_address'] ?? 'N/A';
$macAddress = $user['mac_address'] ?? 'N/A';
$planName   = $user['package_name'] ?? 'Unknown Plan';
$planSpeed  = $user['speed'] ?? 'N/A';
$expiryDate = $user['Expiry'] ?? null;
$planPrice  = isset($user['price']) ? 'KES ' . number_format($user['price'], 2) . ' / month' : 'N/A';
$planPriceuser  = isset($user['price']) ? 'KES ' . number_format($user['price'], 2) : 'N/A';
$createdAt = $user['created_at'];
$userStatus = $user['status'];
$packageUpdatedPopup = (int)($user['package_updated_popup'] ?? 0);

// ensure $user exists and extract numeric package price
$packagePriceNumber = 0.00;
if (!empty($user) && isset($user['price']) && is_numeric($user['price'])) {
    $packagePriceNumber = (float) $user['price'];
}

/*
================================================
CLIENT DASHBOARD DISCOUNT CALCULATION
================================================
*/

$dashboardDiscountAmount = 0;
$dashboardPayableAmount = $packagePriceNumber;

$dashboardDiscountActive =
    (int)($user['discount_active'] ?? 0) === 1;

$dashboardDiscountType =
    $user['discount_type'] ?? '';

$dashboardDiscountValue =
    (float)($user['discount_value'] ?? 0);

$dashboardDiscountDuration =
    $user['discount_duration'] ?? '';

$dashboardDiscountUsed =
    (int)($user['discount_used'] ?? 0) === 1;

$dashboardCanApplyDiscount = (
    $dashboardDiscountActive &&
    $dashboardDiscountValue > 0 &&
    in_array($dashboardDiscountType, ['percentage', 'fixed'], true) &&
    in_array($dashboardDiscountDuration, ['permanent', 'one_time'], true)
);

if (
    $dashboardDiscountType === 'percentage' &&
    $dashboardDiscountValue > 100
) {
    $dashboardCanApplyDiscount = false;
}

if (
    $dashboardDiscountDuration === 'one_time' &&
    $dashboardDiscountUsed
) {
    $dashboardCanApplyDiscount = false;
}

if ($dashboardCanApplyDiscount) {

    if ($dashboardDiscountType === 'percentage') {

        $dashboardDiscountAmount =
            $packagePriceNumber * ($dashboardDiscountValue / 100);

    } else {

        $dashboardDiscountAmount = $dashboardDiscountValue;

    }

    $dashboardDiscountAmount = min(
        $dashboardDiscountAmount,
        $packagePriceNumber
    );

    $dashboardPayableAmount = (int)round(
        $packagePriceNumber - $dashboardDiscountAmount
    );

    // Reflect the exact amount deducted after payment rounding.
    $dashboardDiscountAmount = max(
        0,
        $packagePriceNumber - $dashboardPayableAmount
    );
}

$dashboardOriginalPriceFormatted =
    'KES ' . number_format($packagePriceNumber, 2);

$dashboardDiscountFormatted =
    'KES ' . number_format($dashboardDiscountAmount, 2);

$dashboardPayableFormatted =
    'KES ' . number_format($dashboardPayableAmount, 2);

$planPrice = $dashboardDiscountAmount > 0
    ? $dashboardPayableFormatted . ' / month'
    : $dashboardOriginalPriceFormatted . ' / month';

// ================================================
// INVOICE DISCOUNT CALCULATION
// ================================================

$dashboardDiscountDescription = 'Customer Discount';

if ($dashboardDiscountAmount > 0) {

    if ($dashboardDiscountType === 'percentage') {

        $dashboardDiscountDescription = rtrim(
            rtrim(number_format($dashboardDiscountValue, 2, '.', ''), '0'),
            '.'
        ) . '% discount';

    } else {

        $dashboardDiscountDescription =
            'KES ' . number_format($dashboardDiscountAmount, 2) . ' discount';
    }
}

$priceFormatted = 'KES ' . number_format($packagePriceNumber, 2);

$quantity = 1;

$subtotal = $packagePriceNumber * $quantity;

$subtotalFormatted = 'KES ' . number_format($subtotal, 2);

$discountFormatted =
    'KES ' . number_format($dashboardDiscountAmount, 2);

$totalDueFormatted =
    'KES ' . number_format($dashboardPayableAmount, 2);



/*
// Fetch payment history (include invoice_number)
$sql = "SELECT invoice_number, amount, payment_date, status 
        FROM payments 
        WHERE user_id = ? 
        ORDER BY payment_date DESC";
$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $_SESSION['user_id']);
$stmt->execute();
$paymentHistoryResult = $stmt->get_result();
$payments = $paymentHistoryResult->fetch_all(MYSQLI_ASSOC);

// Get latest invoice number or default to N/A
$invoice_number = 'N/A';
if (!empty($payments) && !empty($payments[0]['invoice_number'])) {
    $invoice_number = $payments[0]['invoice_number'];
    
}
*/

// Fetch total paid from payments table
$sql = "SELECT COALESCE(SUM(amount), 0) AS total_paid 
        FROM payments 
        WHERE user_id = ? AND status = 'completed'";
$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $_SESSION['user_id']);
$stmt->execute();
$result = $stmt->get_result();
$paymentData = $result->fetch_assoc();

$displayTotalPaid = $planPriceuser;

if (!$hasPaid && $dashboardOverride === 'on') {

    $displayTotalPaid = 'NIL';

} elseif ($expiryDate && strtotime($expiryDate) <= time()) {

    $displayTotalPaid = 'KES 0.00';

} else {

   $displayTotalPaid = $planPriceuser;

}

$paidAmountNumber = floatval(
    str_replace(['KES ', ',', 'NIL'], '', $displayTotalPaid)
);





date_default_timezone_set('Africa/Nairobi'); // set your timezone

$hour = date('H'); // get current hour (0-23)
if ($hour >= 5 && $hour < 12) {
    $greeting = "Good morning";
    $icon = '<svg xmlns="http://www.w3.org/2000/svg" class="inline w-6 h-6 text-yellow-500" fill="none" viewBox="0 0 24 24" stroke="currentColor">
               <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v2m0 14v2m8.485-8.485l-1.414 1.414M4.929 5.515L3.515 6.929M21 12h-2M5 12H3m16.485 4.485l-1.414-1.414M4.929 18.485l-1.414-1.414M12 7a5 5 0 100 10 5 5 0 000-10z"/>
             </svg>';
} elseif ($hour >= 12 && $hour < 17) {
    $greeting = "Good afternoon";
       $icon = '<svg xmlns="http://www.w3.org/2000/svg" class="inline w-6 h-6 text-yellow-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
               <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v2m0 14v2m8.485-8.485l-1.414 1.414M4.929 5.515L3.515 6.929M21 12h-2M5 12H3m16.485 4.485l-1.414-1.414M4.929 18.485l-1.414-1.414M12 7a5 5 0 100 10 5 5 0 000-10z"/>
             </svg>';
} else {
    $greeting = "Good evening";
      $icon = '<svg xmlns="http://www.w3.org/2000/svg" class="inline w-6 h-6 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
               <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12.79A9 9 0 1111.21 3a7 7 0 109.79 9.79z"/>
             </svg>';
}

if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
    $ip = $_SERVER['HTTP_CF_CONNECTING_IP'];
} elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
    $ip = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
} else {
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
}

$user_id = $_SESSION['user_id']; 

// ======================================
// COMMERCIAL DEVICE NAME MAPPING
// ======================================

function getCommercialDeviceName($model) {

    $model = trim($model);

    if ($model === '') {
        return 'Unknown';
    }

    // Convert model to uppercase for matching
    $code = strtoupper($model);

    // Add more device codes here as you verify them
    $deviceMap = [

// TECNO
'K'   => 'TECNO Spark 20',
'KJ5' => 'TECNO Spark 20',

        // SAMSUNG
        'SM-A145F' => 'Samsung Galaxy A14',
        'SM-A546E' => 'Samsung Galaxy A54',

    ];

    // Exact model-code matching
    foreach ($deviceMap as $deviceCode => $commercialName) {

        if ($code === strtoupper($deviceCode)) {
            return $commercialName;
        }

    }

    // If no commercial name is available,
    // return the detected model instead.
    return $model;
}

// ======================================
// DEVICE MODEL DETECTION
// ======================================

// ======================================
// DEVICE MODEL DETECTION
// ======================================

// ======================================
// DEVICE MODEL DETECTION
// ======================================

$user_id = (int) $_SESSION['user_id'];

$userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';

$deviceModel = 'Unknown';

// Android device detection
if (preg_match('/Android[^;]*;\s*([^;)]+)/i', $userAgent, $matches)) {

    $deviceModel = trim($matches[1]);

    // Remove Android build information
    $deviceModel = preg_replace('/\s+Build\/.*/i', '', $deviceModel);

// iPhone
} elseif (preg_match('/iPhone/i', $userAgent)) {

    $deviceModel = 'iPhone';

// iPad
} elseif (preg_match('/iPad/i', $userAgent)) {

    $deviceModel = 'iPad';

// Windows
} elseif (preg_match('/Windows NT/i', $userAgent)) {

    $deviceModel = 'Windows PC';

// Mac
} elseif (preg_match('/Macintosh/i', $userAgent)) {

    $deviceModel = 'Mac';

// Linux
} elseif (preg_match('/Linux/i', $userAgent)) {

    $deviceModel = 'Linux PC';
}

// Convert technical code to commercial name
$deviceModel = getCommercialDeviceName($deviceModel);

// Limit database value
$deviceModel = substr($deviceModel, 0, 255);

// ======================================
// SAVE DEVICE NAME TO DATABASE
// ======================================

if ($deviceModel !== 'Unknown') {

    $stmt = $conn->prepare("
        INSERT INTO user_device_models
        (user_id, device_model)
        VALUES (?, ?)

        ON DUPLICATE KEY UPDATE
        device_model = VALUES(device_model)
    ");

    $stmt->bind_param("is", $user_id, $deviceModel);

    $stmt->execute();

    $stmt->close();
}


$incDte = date('M d, Y');
$invDteExp = date('M d, Y',strtotime('+30 days'));



function generateInvoiceNumber($conn, $length = 12) {

      $chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
    // Removed confusing characters like O, 0, I, 1

    do {

        $invoice = '';

        // Generate random invoice
        for ($i = 0; $i < $length; $i++) {
            $invoice .= $chars[random_int(0, strlen($chars) - 1)];
        }

        // Check if invoice exists within last 1 day
        $stmt = $conn->prepare("
            SELECT id 
            FROM payments 
            WHERE invoice_number = ?
            AND payment_date >= NOW() - INTERVAL 1 DAY
            LIMIT 1
        ");

        $stmt->bind_param("s", $invoice);
        $stmt->execute();
        $stmt->store_result();

        $exists = $stmt->num_rows > 0;

        $stmt->close();

    } while ($exists);

    return $invoice;
}

/* GENERATE NEW INVOICE NUMBER HERE */
$invDteInv = generateInvoiceNumber($conn);





?>



<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
  <title>D-LINK NETWORK</title>
  <link rel="icon" href="tt.png" type="x-icon" />
  <link rel="manifest" href="/manifest.json">
<meta name="theme-color" content="#2563eb">
  <script src="https://cdn.tailwindcss.com"></script>
  <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
  <style>
    @media print {
      body * {
        visibility: hidden;
      }
      #invoiceModal, #invoiceModal * {
        visibility: visible;
      }
      #invoiceModal {
        position: absolute;
        left: 0;
        top: 0;
        width: 100%;
      }
    }
    body.modal-open {
      overflow: hidden;
    }

    /* Prevent content shift when sidebar shows on mobile */
    .no-scrollbar::-webkit-scrollbar { display: none; }
    .no-scrollbar { -ms-overflow-style: none; scrollbar-width: none; }

    @keyframes bounceHover {
  0%, 100% {
    transform: translateY(0);
    animation-timing-function: cubic-bezier(0.8, 0, 1, 1);
  }
  50% {
    transform: translateY(-8px);
    animation-timing-function: cubic-bezier(0, 0, 0.2, 1);
  }
}
.swal2-html-container {
    white-space: pre-line !important;
}
.bounce-hover:hover {
  animation: bounceHover 0.5s;
}
      
      #topLoader {

    position: fixed;

    top: 0;

    left: 0;

    width: 0%;

    height: 3px;

    background: #1a73e8; /* Change color */

    z-index: 99999;

    transition: width 0.4s ease;

}


/* Blue pulsing dot for reconnecting */
.pulse-blue {
  width: 8px;
  height: 8px;
  background-color: #2563eb; /* Tailwind blue-600 */
  border-radius: 9999px;
  display: inline-block;
  position: relative;
}

.pulse-blue::after {
  content: "";
  position: absolute;
  inset: 0;
  border-radius: 9999px;
  background-color: #2563eb;
  animation: pulseBlue 1.5s infinite;
}

@keyframes pulseBlue {
  0% {
    transform: scale(1);
    opacity: 0.9;
  }
  70% {
    transform: scale(2.2);
    opacity: 0;
  }
  100% {
    opacity: 0;
  }
}

#net-toast {
  position: fixed; top: 20px; left: 50%;
  transform: translateX(-50%) translateY(-80px);
  display: flex; align-items: center; gap: 10px;
  padding: 12px 20px; border-radius: 12px;
  border: 1px solid #ddd; background: #fff;
  font-size: 14px; font-weight: 500;
  transition: transform .4s ease, opacity .3s ease;
  opacity: 0; z-index: 9999; white-space: nowrap;
}
#net-toast.show { transform: translateX(-50%) translateY(0); opacity: 1; }
#net-toast .dot { width:10px; height:10px; border-radius:50%; }

#installBanner{
  position:fixed;
  top:20px;
  right:20px;
  width:340px;
  background:#fff;
  border-radius:16px;
  box-shadow:0 10px 25px rgba(0,0,0,.15);
  padding:16px;
  display:none;
  align-items:center;
  gap:12px;
  z-index:99999;
}

#installBanner img{
  width:48px;
  height:48px;
  border-radius:10px;
}

.banner-text{
  flex:1;
}

.banner-text h4{
  margin:0;
}

.banner-text p{
  margin:3px 0 0;
  font-size:13px;
  color:#666;
}

#installBtn{
  border:none;
  background:#2563eb;
  color:#fff;
  padding:10px 14px;
  border-radius:8px;
  cursor:pointer;
}

.paused-pulse-dot {
    position: relative;
    display: inline-block;
    width: 9px;
    height: 9px;
    min-width: 9px;
    border-radius: 50%;
    background: #f97316;
}

.paused-pulse-dot::before {
    content: "";
    position: absolute;
    inset: -4px;
    border: 2px solid #f97316;
    border-radius: 50%;
    animation: pausedDotPulse 1.5s ease-out infinite;
}

@keyframes pausedDotPulse {
    0% {
        transform: scale(0.7);
        opacity: 0.9;
    }

    100% {
        transform: scale(2.2);
        opacity: 0;
    }
}

@media (prefers-reduced-motion: reduce) {
    .paused-pulse-dot::before {
        animation: none;
    }
}

.install-popup{
    position:fixed;
    left:0;
    right:0;
    top:0;
    bottom:0;
    z-index:9999;

    display:flex;
    align-items:flex-end;
    justify-content:center;
padding-bottom: 30px; /* 👈 THIS lifts it off the bottom */


    opacity:0;
    pointer-events:none;

    transition:opacity 0.3s ease;
}

/* when active */
.install-popup.show{
    opacity:1;
    pointer-events:auto;
}

.install-card{
    width:90%;
    max-width:320px;
    padding-bottom:calc(14px + env(safe-area-inset-bottom));
  touch-action:none;
    cursor:grab;

    background:#111827;
    color:#fff;
   position:relative;
    border-radius:16px;
    border:1px solid rgba(255,255,255,.1);

    padding:14px;

    display:flex;
    align-items:center;
    gap:10px;

    box-shadow:0 10px 30px rgba(0,0,0,.5);

    transform:translateY(120px) scale(.9);
    opacity:0;

    transition:
        transform .45s cubic-bezier(0.22,1,0.36,1),
        opacity .45s ease;
}


.install-card:active{
    cursor:grabbing;
}

.drag-handle{
    position: absolute;
    top: 8px;
    left: 50%;
    transform: translateX(-50%);

    width: 32px;
    height: 2px;

    background: rgba(255,255,255,0.3);
    border-radius: 999px;
}

/* SHOW */
.install-popup.show .install-card{
    transform:translateY(0) scale(1);
    opacity:1;
}

/* HIDE ANIMATION */
.install-popup.hiding .install-card{
    transform:translateY(20px) scale(.65);
    opacity:0;
}

.install-popup.hiding{
    opacity:0;
}

.install-icon{
    width:40px;
    height:40px;
    border-radius:10px;
}

.install-content{
    flex:1;
}

.install-content h3{
    margin:0;
    font-size:14px;
    font-weight:600;
    color:#fff;
}

.install-content p{
    margin:2px 0 0;
    color:#9ca3af; /* light gray */
    font-size:11px;
}

.install-btn{
    background:#2563eb;
    color:white;
    padding:8px 14px;
    border-radius:8px;
    text-decoration:none;
    font-size:13px;
    font-weight:600;
    white-space:nowrap;
}

.close-btn{
    background:none;
    border:none;
     color:#d1d5db;
    font-size:16px;
    cursor:pointer;
    padding:0 4px;
}

/* =========================================
   DASHBOARD SKELETON LOADING
========================================= */

#dashboardSkeleton {
    position: fixed;
    inset: 0;
    z-index: 99998;
    background: #f3f4f6;
    display: flex;
    min-height: 100vh;
    overflow: hidden;
    opacity: 1;
    visibility: visible;
    transition: opacity .35s ease, visibility .35s ease;
}

#dashboardSkeleton.skeleton-hidden {
    opacity: 0;
    visibility: hidden;
    pointer-events: none;
}

/* Shimmer animation */

.skeleton-shimmer {
    position: relative;
    overflow: hidden;
    background: #e5e7eb;
    border-radius: 8px;
}

.skeleton-shimmer::after {
    content: "";
    position: absolute;
    inset: 0;
    transform: translateX(-100%);
    background: linear-gradient(
        90deg,
        transparent,
        rgba(255,255,255,.65),
        transparent
    );
    animation: skeletonLoading 1.4s infinite;
}

@keyframes skeletonLoading {
    100% {
        transform: translateX(100%);
    }
}

/* Sidebar */

.skeleton-sidebar {
    width: 256px;
    min-width: 256px;
    background: #fff;
    padding: 24px;
    display: flex;
    flex-direction: column;
    gap: 30px;
}

.skeleton-logo {
    height: 25px;
    width: 170px;
}

.skeleton-subtitle {
    height: 12px;
    width: 110px;
    margin-top: 10px;
}

.skeleton-menu {
    display: flex;
    flex-direction: column;
    gap: 22px;
}

.skeleton-menu-item {
    height: 38px;
    width: 100%;
}

/* Main dashboard */

.skeleton-main {
    flex: 1;
    padding: 24px;
    min-width: 0;
}

.skeleton-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 20px;
    margin-bottom: 35px;
}

.skeleton-title {
    width: 230px;
    height: 28px;
}

.skeleton-small {
    width: 150px;
    height: 13px;
    margin-top: 12px;
}

.skeleton-button {
    width: 130px;
    height: 38px;
}

.skeleton-card-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 20px;
    margin-bottom: 25px;
}

.skeleton-card {
    height: 105px;
    background: #fff;
    border-radius: 14px;
    padding: 12px 16px;
    box-shadow: 0 1px 3px rgba(0,0,0,.05);
}

.skeleton-card-line {
    height: 13px;
    width: 55%;
    margin-bottom: 10px;
}

.skeleton-card-value {
    height: 27px;
    width: 75%;
}

.skeleton-panel {
    background: #fff;
    border-radius: 14px;
    padding: 22px;
    margin-bottom: 0;
    box-shadow: 0 1px 3px rgba(0,0,0,.05);
}

.skeleton-panel-title {
    height: 20px;
    width: 190px;
    margin-bottom: 25px;
}

.skeleton-row {
    height: 15px;
    width: 100%;
    margin-bottom: 18px;
}

/* Mobile */

@media (max-width: 767px) {

#dashboardSkeleton {
    flex-direction: column;
}

.skeleton-layout {
    flex: 1;
    min-height: 0;
    width: 100%;
}

    .skeleton-sidebar {
        display: none;
    }

    .skeleton-main {
        padding: 18px;
        padding-top: 25px;
    }

    .skeleton-header {
        align-items: flex-start;
        flex-direction: column;
    }

    .skeleton-card-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 12px;
    }

    .skeleton-card {
        height: 125px;
        padding: 15px;
    }

    .skeleton-title {
        width: 190px;
    }

    .skeleton-button {
        width: 110px;
    }

    #dashboardSkeleton .skeleton-layout {
    display: flex;
    flex-direction: column;
    width: 100%;
}

#dashboardSkeleton .skeleton-sidebar {
    display: none !important;
}

#dashboardSkeleton .skeleton-main {
    width: 100%;
    min-width: 0;
    flex: 1;
}
}

/* Accessibility */

@media (prefers-reduced-motion: reduce) {
    .skeleton-shimmer::after {
        animation: none;
    }

    #dashboardSkeleton {
        transition: none;
    }
}
      
  </style>
</head>
<body class="bg-gray-100 font-sans text-gray-800">

<!-- =====================================
     DASHBOARD SKELETON SCREEN
===================================== -->
<div id="dashboardSkeleton">

    <!-- MOBILE HEADER -->
    <div class="skeleton-mobile-header md:hidden bg-white shadow-sm p-4 flex items-center justify-between">
        <div class="skeleton-shimmer h-6 w-8 rounded"></div>
        <div class="skeleton-shimmer h-5 w-36 rounded"></div>
        <div class="w-6"></div>
    </div>

    <div class="skeleton-layout flex min-h-screen w-full">

        <!-- SIDEBAR -->
        <aside class="skeleton-sidebar w-64 shrink-0 bg-white shadow-lg p-6 flex flex-col">

            <!-- Logo -->
            <div class="border-b pb-6 mb-6">
                <div class="skeleton-shimmer h-6 w-40 rounded mb-3"></div>
                <div class="skeleton-shimmer h-4 w-28 rounded"></div>
            </div>

            <!-- Navigation -->
            <div class="space-y-5 flex-1">

                <div class="skeleton-shimmer h-10 w-full rounded"></div>

                <div class="skeleton-shimmer h-10 w-full rounded"></div>

                <div class="skeleton-shimmer h-10 w-full rounded"></div>

                <div class="skeleton-shimmer h-10 w-full rounded"></div>

                <div class="skeleton-shimmer h-10 w-full rounded"></div>

            </div>

            <!-- Logout -->
            <div class="border-t pt-5">
                <div class="skeleton-shimmer h-10 w-full rounded"></div>
            </div>

        </aside>


        <!-- MAIN DASHBOARD -->
        <main class="skeleton-main flex-1 min-w-0 w-full p-6 space-y-6 overflow-hidden">

            <!-- WELCOME SECTION -->
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">

                <div class="space-y-3">

                    <div class="skeleton-shimmer h-8 w-64 rounded"></div>

                    <div class="skeleton-shimmer h-4 w-48 rounded"></div>

                </div>


              <!-- EXPIRY AND STATUS -->
<div class="flex flex-col sm:flex-row sm:items-center gap-3">

    <!-- EXPIRY PLACEHOLDER -->
   <div class="skeleton-shimmer h-9 w-full sm:w-44 rounded"></div>

    <!-- STATUS PLACEHOLDER -->
   <div class="skeleton-shimmer h-8 w-full sm:w-28 rounded-full"></div>

</div>

            </div>


            <!-- SUBSCRIPTION PAUSE / RESUME PANEL -->
          <div class="skeleton-panel bg-white rounded-xl shadow space-y-4">

    <!-- Heading -->
    <div class="skeleton-shimmer h-6 w-64 rounded"></div>

    <!-- Description -->
    <div class="space-y-2">
    <div class="skeleton-shimmer h-4 w-full max-w-xl rounded"></div>
    <div class="skeleton-shimmer h-4 w-4/5 rounded sm:hidden"></div>
</div>

    <!-- Warning / Allowance message -->
    <div class="skeleton-shimmer h-14 sm:h-11 w-full rounded-lg"></div>

    <!-- Request button -->
    <div class="skeleton-shimmer h-10 w-44 rounded-lg"></div>

    <!-- Administrator approval note -->
    <div class="skeleton-shimmer h-3 w-56 rounded"></div>

</div>


            <!-- DASHBOARD SUMMARY CARDS -->
            <div class="grid grid-cols-1 md:grid-cols-3 gap-6">

                <!-- CURRENT PLAN -->
                <div class="skeleton-card bg-white rounded-xl shadow space-y-2">

                    <div class="skeleton-shimmer h-4 w-28 rounded"></div>

                    <div class="skeleton-shimmer h-7 w-36 rounded"></div>

                    <div class="skeleton-shimmer h-4 w-32 rounded"></div>

                </div>


                <!-- TOTAL PAID -->
                <div class="skeleton-card bg-white rounded-xl shadow space-y-2">

                    <div class="skeleton-shimmer h-4 w-24 rounded"></div>

                    <div class="skeleton-shimmer h-7 w-36 rounded"></div>

                </div>


                <!-- NEXT PAYMENT DUE -->
                <div class="skeleton-card bg-white rounded-xl shadow space-y-2">

                    <div class="skeleton-shimmer h-4 w-36 rounded"></div>

                    <div class="skeleton-shimmer h-7 w-36 rounded"></div>

                </div>

            </div>


            <!-- PAYMENT HISTORY -->
            <div class="skeleton-panel bg-white p-6 rounded-xl shadow">

                <div class="skeleton-shimmer h-6 w-40 rounded mb-6"></div>

                <!-- TABLE HEADER -->
                <div class="grid grid-cols-3 sm:grid-cols-5 gap-4 border-b pb-3 mb-4">

                    <div class="skeleton-shimmer h-4 w-16 rounded hidden sm:block"></div>

                    <div class="skeleton-shimmer h-4 w-20 rounded"></div>

                    <div class="skeleton-shimmer h-4 w-16 rounded"></div>

                    <div class="skeleton-shimmer h-4 w-16 rounded hidden sm:block"></div>

                    <div class="skeleton-shimmer h-4 w-16 rounded"></div>

                </div>


                <!-- TABLE ROWS -->
                <div class="space-y-5">

                    <div class="grid grid-cols-3 sm:grid-cols-5 gap-4 items-center">
                        <div class="skeleton-shimmer h-4 w-16 rounded hidden sm:block"></div>
                        <div class="skeleton-shimmer h-4 w-20 rounded"></div>
                        <div class="skeleton-shimmer h-4 w-16 rounded"></div>
                        <div class="skeleton-shimmer h-4 w-16 rounded hidden sm:block"></div>
                        <div class="skeleton-shimmer h-4 w-16 rounded"></div>
                    </div>

                    <div class="grid grid-cols-3 sm:grid-cols-5 gap-4 items-center">
                        <div class="skeleton-shimmer h-4 w-16 rounded hidden sm:block"></div>
                        <div class="skeleton-shimmer h-4 w-20 rounded"></div>
                        <div class="skeleton-shimmer h-4 w-16 rounded"></div>
                        <div class="skeleton-shimmer h-4 w-16 rounded hidden sm:block"></div>
                        <div class="skeleton-shimmer h-4 w-16 rounded"></div>
                    </div>

                    <div class="grid grid-cols-3 sm:grid-cols-5 gap-4 items-center">
                        <div class="skeleton-shimmer h-4 w-16 rounded hidden sm:block"></div>
                        <div class="skeleton-shimmer h-4 w-20 rounded"></div>
                        <div class="skeleton-shimmer h-4 w-16 rounded"></div>
                        <div class="skeleton-shimmer h-4 w-16 rounded hidden sm:block"></div>
                        <div class="skeleton-shimmer h-4 w-16 rounded"></div>
                    </div>

                    <div class="grid grid-cols-3 sm:grid-cols-5 gap-4 items-center">
                        <div class="skeleton-shimmer h-4 w-16 rounded hidden sm:block"></div>
                        <div class="skeleton-shimmer h-4 w-20 rounded"></div>
                        <div class="skeleton-shimmer h-4 w-16 rounded"></div>
                        <div class="skeleton-shimmer h-4 w-16 rounded hidden sm:block"></div>
                        <div class="skeleton-shimmer h-4 w-16 rounded"></div>
                    </div>

                </div>


                <!-- TABLE PAGINATION -->
                <div class="flex justify-center mt-8">
                    <div class="skeleton-shimmer h-8 w-40 rounded"></div>
                </div>

            </div>


            <!-- NOTIFICATION PLACEHOLDER -->
            <div class="skeleton-panel bg-white p-4 rounded-xl shadow">

                <div class="skeleton-shimmer h-4 w-full max-w-lg rounded"></div>

            </div>

        </main>

    </div>

</div>

<!-- END DASHBOARD SKELETON -->
       
    <div id="topLoader"></div>

<!-- MOBILE TOP BAR (Hamburger / three lines) -->
<header class="md:hidden sticky top-0 z-50 bg-white shadow-sm">
  <div class="flex items-center justify-between px-4 py-3">
    <button id="mobileMenuBtn" aria-label="Open menu" class="p-2 rounded hover:bg-gray-100 focus:outline-none focus:ring">
      <!-- three lines icon -->
      <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
              d="M4 6h16M4 12h16M4 18h16" />
      </svg>
    </button>
    <div class="flex items-center gap-2">
      <span class="text-base font-bold text-blue-700"><?php echo $greeting . ', ' . htmlspecialchars($first_name) . '  ' . $icon; ?></span>
 
    </div>
    <div class="w-6"></div>
  </div>
</header>

<!-- MOBILE OVERLAY FOR SIDEBAR -->
<div id="mobileOverlay" class="fixed inset-0 bg-black/40 z-40 hidden md:hidden"></div>

<div class="flex min-h-screen">
  <!-- Sidebar (responsive) -->
  <aside id="sidebar"
         class="fixed md:static inset-y-0 left-0 w-64 bg-white shadow-lg flex flex-col transform -translate-x-full md:translate-x-0 transition-transform duration-300 z-50 md:z-auto">
    <div class="p-6 border-b flex items-center justify-between">
      <div>
        <h1 class="text-xl font-bold text-blue-700">D-LINK NETWORK</h1>
        <p class="text-sm text-gray-500">Client Dashboard</p>
      </div>
      <!-- Close on mobile -->
      <button id="closeSidebarBtn" class="md:hidden p-2 rounded hover:bg-gray-100" aria-label="Close menu">
        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5 text-gray-600" fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
        </svg>
      </button>
    </div>
    <nav class="flex-1 p-4 space-y-4 overflow-y-auto no-scrollbar">
      <a href="#" class="block px-4 py-2 rounded bg-blue-100 text-blue-700 font-semibold">Dashboard</a>
      <a href="subscription.php" class="block px-4 py-2 hover:bg-gray-100 rounded">My Subscription</a>
      <a href="router.php" class="block px-4 py-2 hover:bg-gray-100 rounded">Router</a>
      <a href="support.php" class="block px-4 py-2 hover:bg-gray-100 rounded">Support</a>
      <a href="settings.php" class="block px-4 py-2 hover:bg-gray-100 rounded">Settings</a>
    </nav>
    <div class="p-4 border-t mb-4">
      <a href="logout.php" class="w-full block text-center bg-red-100 text-red-600 py-2 rounded hover:bg-red-600 hover:text-white transition-colors duration-300">
        Logout
      </a>
    </div>
  </aside>

  <!-- Main Dashboard (no gap to sidebar on desktop: uses md:ml-64) -->
  <main class="flex-1 p-6 space-y-6 overflow-auto">

<?php if ($userStatus === 'terminated'): ?>
  <div class="bg-red-100 border border-red-300 text-red-800 px-6 py-4 rounded-xl shadow flex items-start gap-3">
    <svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6 mt-0.5 text-red-600" fill="none" viewBox="0 0 24 24" stroke="currentColor">
      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
        d="M12 9v2m0 4h.01M5.07 19h13.86a2 2 0 001.73-3L13.73 4a2 2 0 00-3.46 0L3.34 16a2 2 0 001.73 3z"/>
    </svg>

    <div>
      <p class="font-bold text-lg">Account Terminated</p>
      <p class="text-sm mt-1">
        Contact your ISP for account reactivation. {+254758788020}
      </p>
    </div>
  </div>
<?php endif; ?>


 <!-- Top Bar -->
<div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">

    <!-- Left Section: Welcome + IP + Device Model -->
   <!-- Left Section: Welcome + IP + Device -->
<div class="flex flex-col">

    <h2 class="text-2xl font-bold">
        Welcome, <?php echo htmlspecialchars($fullName); ?>!
    </h2>

<div class="flex flex-col sm:flex-row sm:items-center sm:gap-2">

    <p class="text-sm text-gray-600">
        I.P ADDRESS:
        <?php echo htmlspecialchars($ip); ?>
    </p>

    <span class="hidden sm:inline text-gray-500">||</span>

    <p
        id="deviceModelDisplay"
        class="text-sm text-gray-600"
    >
        <?php
        $isPhone = preg_match('/Android|iPhone|iPad/i', $userAgent);
        echo $isPhone ? 'YOUR PHONE' : 'DEVICE NAME: ' . htmlspecialchars($deviceModel);
        ?>
    </p>

</div>

</div>


  <!-- Right Section: Buttons + Status -->
 
<!-- Right Section: Subscription Status -->
<div id="subscriptionStatusContainer"
     class="relative w-full sm:w-auto">

    <!-- Subscription-only loading skeleton -->
  <div id="subscriptionStatusSkeleton"
     class="absolute inset-0 z-10 flex items-center justify-center w-full rounded-xl">

       <div class="flex flex-col sm:flex-row items-center gap-4 w-full">

    <div class="h-9 w-full sm:w-36 rounded-lg bg-gray-200 animate-pulse"></div>

    <div class="h-8 w-full sm:w-28 rounded-full bg-gray-200 animate-pulse"></div>

</div>

    </div>

    <!-- Actual subscription information -->
    <div id="subscriptionStatusContent"
         class="invisible flex flex-col sm:flex-row sm:items-center gap-4">

        <button id="expiryBtn"
            class="flex sm:justify-start justify-center items-center gap-2 bg-gray-200 text-gray-700 text-sm px-4 py-2 rounded transition cursor-default w-full sm:w-auto">

            <svg xmlns="http://www.w3.org/2000/svg"
                 class="w-4 h-4 text-gray-600"
                 fill="none"
                 viewBox="0 0 24 24"
                 stroke="currentColor">

                <path stroke-linecap="round"
                      stroke-linejoin="round"
                      stroke-width="2"
                      d="M8 7V3m8 4V3m-9 8h10m2 9a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v11a2 2 0 002 2h14z" />

            </svg>

            <span id="expiryText">
                <?php echo $expiryDate ? 'Expiry: ' . date("d M Y", strtotime($expiryDate)) : 'Expiry: N/A'; ?>
            </span>

        </button>

        <div id="invoiceBtnWrapper" class="hidden">

            <button id="invoiceBtn"
                class="bg-blue-600 text-white text-sm px-4 py-2 rounded hover:bg-blue-700 transition w-full sm:w-auto bounce-hover">

                View Invoice & Payment Details

            </button>

        </div>

        <span id="statusBadge"
              class="block text-center px-3 py-1 rounded-full text-sm font-medium bg-green-100 text-green-700">

            Status: Active

        </span>

    </div>

</div>

</div> <!-- Close the main Top Bar -->

<!-- SUBSCRIPTION PAUSE / RESUME PANEL -->
<!-- SUBSCRIPTION PAUSE / RESUME PANEL -->

<?php if ($showPauseResumePanel): ?>

<div class="bg-white p-5 rounded-xl shadow mt-6">

    <h3 class="text-lg font-bold text-gray-800">
        Subscription Pause & Resume
    </h3>

    <p class="text-sm text-gray-500 mt-1">
        You can request a temporary subscription pause during the first
        10 days after activation or successful renewal.
    </p>
    <div class="mt-3 p-3 rounded-lg
    <?php
        echo $pauseAllowanceStatus === 'used'
            ? 'bg-orange-50 text-orange-800'
            : ($pauseAllowanceStatus === 'available'
                ? 'bg-green-50 text-green-800'
                : 'bg-gray-100 text-gray-700');
    ?>">

    <p class="text-sm font-semibold">
        Pause Allowance:

        <?php if ($pauseAllowanceStatus === 'used'): ?>

            Already used for this subscription period.

        <?php elseif ($pauseAllowanceStatus === 'available'): ?>

            Available — you have not used your pause allowance this period.

        <?php else: ?>

            Could not verify your pause allowance. Please contact support.

        <?php endif; ?>
    </p>
</div>

    <?php if (!empty($pauseRequestMessage)): ?>
        <div class="mt-4 p-3 rounded text-sm
            <?php echo $pauseRequestMessageType === 'success'
                ? 'bg-green-100 text-green-700'
                : 'bg-red-100 text-red-700'; ?>">
            <?php echo htmlspecialchars($pauseRequestMessage); ?>
        </div>
    <?php endif; ?>

    <?php if ($customerPauseActive): ?>

        <div class="mt-4 p-4 bg-orange-50 rounded-lg">
            <p class="font-semibold text-orange-800">
                Your subscription is currently paused.
            </p>

            <p class="text-sm text-orange-700 mt-1">
                Your remaining subscription time is being preserved.
            </p>
        </div>

        <?php if (
            $customerPauseRequest &&
            $customerPauseRequest['request_type'] === 'resume' &&
            in_array($customerPauseRequest['status'], ['pending', 'approved'], true)
        ): ?>

            <p class="mt-4 text-sm text-blue-700">
                Your resume request is
                <?php echo htmlspecialchars($customerPauseRequest['status']); ?>.
            </p>

        <?php else: ?>

            <form method="POST" class="mt-4">
                <input type="hidden"
                       name="pause_csrf_token"
                       value="<?php echo htmlspecialchars($_SESSION['pause_csrf_token']); ?>">

                <button type="submit"
                        name="subscription_request_action"
                        value="resume"
                        class="bg-green-600 hover:bg-green-700 text-white px-5 py-2 rounded-lg">
                    Request Resume
                </button>
            </form>

        <?php endif; ?>

    <?php else: ?>

        <?php if (
            $customerPauseRequest &&
            in_array($customerPauseRequest['status'], ['pending', 'approved'], true)
        ): ?>

            <div class="mt-4 p-4 bg-blue-50 rounded-lg">
                <p class="font-semibold text-blue-800">
                    Your <?php echo htmlspecialchars($customerPauseRequest['request_type']); ?>
                    request is
                    <?php echo htmlspecialchars($customerPauseRequest['status']); ?>.
                </p>

                <p class="text-sm text-blue-700 mt-1">
                    Please wait for the administrator to process your request.
                </p>
            </div>

        <?php else: ?>

            <?php if ($userStatus === 'active' && $expiryDate && strtotime($expiryDate) > time()): ?>

                <form method="POST" class="mt-4">
                    <input type="hidden"
                           name="pause_csrf_token"
                           value="<?php echo htmlspecialchars($_SESSION['pause_csrf_token']); ?>">

                    <button type="submit"
                            name="subscription_request_action"
                            value="pause"
                            class="bg-orange-600 hover:bg-orange-700 text-white px-5 py-2 rounded-lg">
                        Request Subscription Pause
                    </button>
                </form>

            <?php else: ?>

                <p class="mt-4 text-sm text-gray-500">
                    Subscription pause requests are unavailable for your current account status.
                </p>

            <?php endif; ?>

        <?php endif; ?>

    <?php endif; ?>

    <p class="text-xs text-gray-400 mt-4">
        Requests require administrator approval.
    </p>

</div>

<?php endif; ?>

<!-- END SUBSCRIPTION PAUSE / RESUME PANEL -->

    <!-- Stats -->
    <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
    <div class="bg-white p-4 rounded-xl shadow">
    <h3 class="text-sm text-gray-500">Current Plan</h3>

    <p class="text-xl font-bold">
        <?php echo htmlspecialchars($planSpeed); ?>
    </p>

    <?php if ($dashboardDiscountAmount > 0): ?>

        <p class="text-xs text-gray-400 mt-2">
            Original Price:
            <span class="line-through">
                <?php echo $dashboardOriginalPriceFormatted; ?>
            </span>
        </p>

        <p class="text-sm text-green-600 font-semibold mt-1">
            Discount:
            -<?php echo $dashboardDiscountFormatted; ?>
        </p>

        <p class="text-sm font-bold text-blue-700 mt-1">
            Your Price:
            <?php echo $dashboardPayableFormatted; ?> / month
        </p>

        <span class="inline-block mt-2 text-xs bg-green-100 text-green-700 px-2 py-1 rounded">
            DISCOUNT ACTIVE
        </span>

    <?php else: ?>

        <p class="text-xs text-gray-400 mt-1">
            <?php echo htmlspecialchars($planPrice); ?>
        </p>

    <?php endif; ?>
</div>
      <div class="bg-white p-4 rounded-xl shadow">
        <h3 class="text-sm text-gray-500">Total Paid</h3>
        <p class="text-xl font-bold text-blue-700"><?php echo $displayTotalPaid; ?></p>
      </div>
      <div class="p-4 rounded-xl shadow <?php echo ($paidAmountNumber == 0) ? 'bg-red-600 text-white' : 'bg-white'; ?>">
        <h3 class="text-sm <?php echo ($paidAmountNumber == 0) ? 'text-white' : 'text-gray-500'; ?>">Next Payment Due</h3>
        <p class="text-xl font-bold <?php echo ($paidAmountNumber == 0) ? 'text-white' : 'text-red-600'; ?>">
          <?php
if (!$hasPaid && $dashboardOverride === 'on') {

    echo 'NIL';

} else {

    echo $expiryDate
        ? date("M j, Y", strtotime($expiryDate))
        : 'N/A';

}
?>
        </p>
      </div>
    </div>

    <!-- Payment History -->
    <div class="bg-white p-6 rounded-xl shadow">
      <h3 class="text-lg font-bold mb-4">Payment History</h3>
      <div class="overflow-x-auto">
       <table class="w-full text-sm text-left">
  <thead>
    <tr class="text-gray-600 border-b">
      <!-- Month column hidden on mobile -->
      <th class="py-2 hidden sm:table-cell">Month</th>

      <!-- Date Paid column appears first on mobile -->
      <th class="py-2 order-first sm:order-none">Date Paid</th>

      <th class="py-2">Amount</th>
      <th class="py-2 hidden sm:table-cell">Status</th>
      <th class="py-2">Receipt</th> <!-- ✅ New column -->
    </tr>
  </thead>
<tbody id="paymentTableBody">

    <?php for ($i = 0; $i < 3; $i++): ?>

    <tr class="border-b animate-pulse">

        <td class="py-3 hidden sm:table-cell">
            <div class="h-3 bg-gray-200 rounded w-24"></div>
        </td>

        <td class="py-3">
            <div class="h-3 bg-gray-200 rounded w-20"></div>
        </td>

        <td class="py-3">
            <div class="h-3 bg-gray-200 rounded w-24"></div>
        </td>

        <td class="py-3 hidden sm:table-cell">
            <div class="h-5 bg-gray-200 rounded-full w-20"></div>
        </td>

        <td class="py-3">
            <div class="h-3 bg-gray-200 rounded w-24"></div>
        </td>

    </tr>

    <?php endfor; ?>

</tbody>
</table>

      </div>

      <div class="mt-4 flex justify-center items-center space-x-2">
        <label for="showEntries" class="text-sm text-gray-700">Show</label>
        <select id="showEntries" class="border rounded px-2 py-1 text-sm">
          <option value="5">5</option>
          <option value="10">10</option>
          <option value="20">20</option>
          <option value="all">All</option>
        </select>
        <span class="text-sm text-gray-700">entries</span>
      </div>
    </div>

  <!-- Independently Loaded Dashboard Notification -->
<div
    id="dashboardNotice"
    class="bg-yellow-100 p-4 rounded-xl shadow text-yellow-800 text-sm"
>
    <div id="dashboardNoticeSkeleton" class="animate-pulse space-y-3">

        <div class="h-4 bg-yellow-300 rounded w-24"></div>

        <div class="h-3 bg-yellow-200 rounded w-full"></div>

        <div class="h-3 bg-yellow-200 rounded w-3/4"></div>

    </div>
</div>
  </main>
</div>

<!-- INVOICE MODAL -->
<div id="invoiceModal" class="fixed inset-0 z-50 bg-black bg-opacity-50 flex items-center justify-center hidden p-4">
  <div class="bg-white max-w-4xl w-full rounded shadow-lg relative mt-6 overflow-hidden">
    <button onclick="closeModal()" class="absolute top-4 right-4 text-gray-600 hover:text-black text-xl" aria-label="Close invoice">&times;</button>

<div id="paidStamp" class="hidden absolute inset-0 flex items-center justify-center pointer-events-none">
    <div class="rotate-[-20deg] border-4 border-green-600 text-green-600 text-5xl font-bold px-8 py-4 rounded-xl opacity-20">
        PAID
    </div>
</div>

    <div id="invoiceContent" class="p-8">
      <h2 id="head2" class="text-xl font-semibold mb-4">View Invoice & Payment Details</h2>
      <div class="flex justify-between items-start border-b pb-4">
        <div>
          <h1 class="text-orange-600 text-2xl font-bold">D-Link Network Inc.</h1>
          <p class="text-sm text-gray-600 mt-1">dlinkwifi254@gmail.com<br>+254 758 788 020<br>Jua Kali,Lungalunga-Mtandikeni Road <br>Horo Horo Border, Kwale County, Kenya</p>
        </div>
        <div class="text-right text-sm hidden md:block">
          <h3 class="text-gray-700 font-semibold text-lg"><span id="chrct">INVOICE</span></h3>
          <p><strong><span id="changeRec">Invoice :</span></strong><span id="changeRecWord"> INV</span><span id="changeDLWord">-dlink-</span> <span id="invoiceNumber" class="text-green-600"><?php echo $invDteInv ?></span></p>
          <p><strong>Date: </strong><span id="invoiceReceipt"><?php echo $incDte ?></span></p>
          <p id="invoiceDue"><strong>Package Expiry:</strong> <?php echo $invDteExp ?></p>
          <p id="paymentSuccessMsg"
   class="hidden text-green-600 font-semibold mt-1">
  Payment received successfully.
</p>          
        </div>
      </div>

      <div class="flex justify-between mt-6 text-sm">
        <div>
          <p class="text-gray-500 font-semibold">BILL TO</p>
          <p class="text-black font-bold uppercase"><?php echo htmlspecialchars($fullName); ?></p>
          <p><?php echo htmlspecialchars($email); ?></p>
          <p><?php echo htmlspecialchars($phone); ?></p>
        </div>
        <div class="text-right">
          <p class="text-gray-500 font-semibold mb-1">STATUS</p>
          <span id="invoiceStatus" class="bg-yellow-200 text-yellow-800 px-3 py-1 rounded-full text-xs font-bold">PENDING</span>
        </div>
      </div>

     <div class="mt-6">

    <table class="w-full border-collapse text-sm text-left">

    <!-- INVOICE TABLE HEADINGS -->
    <thead>
        <tr class="bg-gray-100 text-gray-600 uppercase text-xs">

            <th class="px-4 py-2 font-semibold">
                Description
            </th>

            <th class="px-4 py-2 font-semibold">
                Price
            </th>

            <th class="hidden md:table-cell px-4 py-2 font-semibold">
                Quantity
            </th>

            <th class="px-4 py-2 font-semibold">
                Total
            </th>

        </tr>
    </thead>

    <tbody>

        <!-- PACKAGE SUBSCRIPTION -->
        <tr class="border-t">

            <td class="px-4 py-2">
                Package Subscription
                (<?php echo htmlspecialchars($planSpeed); ?>)
            </td>

            <td id="invoicePrice" class="px-4 py-2">
                <?php echo $priceFormatted; ?>
            </td>

            <td class="hidden md:table-cell px-4 py-2">
                <?php echo $quantity; ?>
            </td>

            <td id="invoiceLineTotal"
                class="px-4 py-2 whitespace-nowrap text-right">
                <?php echo $priceFormatted; ?>
            </td>

        </tr>

      <!-- DISCOUNT ROW -->
<tr
    id="invoiceDiscountRow"
    class="border-t <?php echo $dashboardDiscountAmount > 0 ? '' : 'hidden'; ?>"
>
    <!-- Description column -->
    <td class="px-4 py-3 text-green-700 font-semibold text-sm"
        id="invoiceDiscountDescription">
        <?php echo htmlspecialchars($dashboardDiscountDescription); ?>
    </td>

    <!-- Price column -->
    <td class="px-4 py-3"></td>

    <!-- Quantity column (hidden on mobile) -->
    <td class="hidden md:table-cell px-4 py-3"></td>

    <!-- Total column -->
    <td class="px-4 py-3 text-right whitespace-nowrap text-green-700 font-bold text-sm"
        id="invoiceDiscountValue">
        -<?php echo $discountFormatted; ?>
    </td>
</tr>

    </tbody>

</table>

</div>

      <div class="flex justify-between items-center mt-6 flex-wrap gap-4">

      <button id="payNowBtn" class="w-full md:w-auto bg-green-600 hover:bg-green-700 text-white px-6 py-2 rounded shadow bounce-hover">Pay Now</button>
         
      <div class="hidden md:block bg-gray-100 p-4 rounded w-64 text-sm">

    <div class="flex justify-between">
        <span>Subtotal:</span>

        <span id="subtotalLBLVl" class="font-semibold">
            <?php echo $subtotalFormatted; ?>
        </span>
    </div>

    <div
        id="invoiceDiscountSummary"
        class="<?php echo $dashboardDiscountAmount > 0 ? 'flex' : 'hidden'; ?> justify-between mt-2 text-green-700"
    >

        <span>Discount:</span>

        <span id="invoiceDiscountSummaryValue">
            -<?php echo $discountFormatted; ?>
        </span>

    </div>

    <div class="flex justify-between mt-2 text-base font-bold text-orange-600">

        <span id="totalLBL">Total Due:</span>

        <span id="totalLBLVl">
            <?php echo $totalDueFormatted; ?>
        </span>

    </div>

</div>
      </div>

      <div class="mt-6 text-center text-sm text-gray-600">
        <p class="text-orange-600 font-bold text-lg mb-2 animate-bounce">Thank you for your business!</p>
        <div class="flex justify-center space-x-4">
          <p class="text-blue-600 cursor-pointer hover:underline" onclick="window.print()">Print Invoice</p>
          <p class="text-blue-600 cursor-pointer hover:underline" onclick="downloadInvoice()">Download Invoice</p>
        </div>
      </div>
    </div>
  </div>
</div>

<div id="net-toast"></div>

<div id="installBanner" style="display:none;">
    <img src="tt.png" alt="D-LINK" width="48">

    <div class="banner-text">
        <h4>Install D-LINK</h4>
        <p>Add D-LINK to your desktop for faster access.</p>
    </div>

    <button id="installBtn">
        Install
    </button>
</div>

<!-- LOADING SPINNER OVERLAY -->
<div id="loadingOverlay" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 hidden">
  <div class="flex flex-col items-center">
    <svg class="animate-spin h-10 w-10 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
      <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
      <path class="opacity-75" fill="currentColor"
        d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z">
      </path>
    </svg>
    <p class="text-white mt-3 text-sm">Loading invoice...</p>
  </div>
</div>

<div id="install-popup" class="install-popup">
    <div class="install-card">
<div class="drag-handle"></div>
        <img src="images/icon-192.png" class="install-icon">

        <div class="install-content">
            <h3>Install DTECH App</h3>
            <p>Install the DTECH app</p>
        </div>

        <a href="https://dtechweb.onrender.com/download/v1.0/D-LINK.apk"
           class="install-btn">
            Install
        </a>

        <button id="close-popup" class="close-btn">
            ✕
        </button>

    </div>
</div>

<script>
const installPopup = document.getElementById('install-popup');
const closeBtn = document.getElementById('close-popup');

const HIDE_DURATION = 1 * 60 * 60 * 1000; // 1 hours

window.addEventListener('load', () => {


    if (window.DTECH_APP) {
        hideInstallPopup();
        return;
    }
    
    const isAndroid = /Android/i.test(navigator.userAgent);

    if (!isAndroid) {
        hideInstallPopup();
        return;
    }

    // Check when popup was last closed
    const hiddenUntil = localStorage.getItem('install_popup_hidden_until');

    if (hiddenUntil && Date.now() < parseInt(hiddenUntil)) {
        return; // Still within 12 hours
    }

    setTimeout(() => {

        installPopup.classList.add('show');

        // Auto-hide after 10 seconds
        setTimeout(() => {
            hideInstallPopup();
        }, 10000);

    }, 1000);

});

// Close button
closeBtn.addEventListener('click', () => {

    // Hide for 12 hours
    localStorage.setItem(
        'install_popup_hidden_until',
        Date.now() + HIDE_DURATION
    );

    hideInstallPopup();

});

installPopup.addEventListener('click', (e) => {
    if (e.target === installPopup) {

        localStorage.setItem(
            'install_popup_hidden_until',
            Date.now() + HIDE_DURATION
        );

        hideInstallPopup();
    }
});

function hideInstallPopup() {

    installPopup.classList.add('hiding');

    setTimeout(() => {

        installPopup.classList.remove('show');
        installPopup.classList.remove('hiding');

    }, 450);

}

function confirmDownloadReceipt(invoiceNumber, paymentDate) {

    Swal.fire({
        title: 'Download Receipt?',
        text: 'Your receipt will be downloaded as a PDF.',
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: 'Download',
        cancelButtonText: 'Cancel',
        confirmButtonColor: '#16a34a'
    }).then((result) => {

        if (result.isConfirmed) {

            downloadInvoiceByNumber(invoiceNumber, paymentDate);

        }

    });

}

const installCard = document.querySelector(".install-card");

let startY = 0;
let currentY = 0;
let dragging = false;

installCard.addEventListener("touchstart", (e) => {
    dragging = true;
    startY = e.touches[0].clientY;
    installCard.style.transition = "none";
});

installCard.addEventListener("touchmove", (e) => {

    if (!dragging) return;

    currentY = e.touches[0].clientY - startY;

    if (currentY > 0) {
        installCard.style.transform = `translateY(${currentY}px)`;
    }

});

installCard.addEventListener("touchend", () => {

    dragging = false;

    installCard.style.transition = "transform .3s ease";
    installCard.style.transform = "translateY(100vh)";

    // Hide for 12 hours
    localStorage.setItem(
        'install_popup_hidden_until',
        Date.now() + HIDE_DURATION
    );

    setTimeout(() => {
        hideInstallPopup();
        installCard.style.transform = "";
    }, 300);

});
</script>

    <script>

document.onreadystatechange = function () {

    var loader = document.getElementById("topLoader");

    if (document.readyState === "loading") {

        loader.style.width = "30%";

    }

    if (document.readyState === "interactive") {

        loader.style.width = "70%";

    }

    if (document.readyState === "complete") {

        loader.style.width = "100%";

        setTimeout(() => loader.style.display = "none", 400);

    }

};

document.addEventListener('DOMContentLoaded', function () {

    const links = document.querySelectorAll('a[href]');

    links.forEach(link => {

        link.addEventListener('click', function () {

            const href = this.getAttribute('href');

            // Ignore anchors, javascript links and external actions
            if (
                href &&
                !href.startsWith('#') &&
                !href.startsWith('javascript:') &&
                !this.hasAttribute('target')
            ) {

                const loader = document.getElementById('topLoader');

                loader.style.display = 'block';
                loader.style.width = '30%';

                setTimeout(() => {
                    loader.style.width = '70%';
                }, 100);

            }

        });

    });

});

</script>
    
    

<script src="https://js.paystack.co/v1/inline.js"></script>
<script>
document.getElementById("payNowBtn").addEventListener("click", function () {
    const payBtn = this;

   // Show spinner + disable button + grey it out
    payBtn.disabled = true;
    payBtn.classList.remove("bg-blue-600", "hover:bg-blue-700");
    payBtn.classList.add("opacity-50", "cursor-not-allowed");
    payBtn.innerHTML = `
        <svg class="animate-spin h-5 w-5 text-white inline-block mr-2" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
          <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
          <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path>
        </svg>
        Processing...
    `;
      fetch("initialize_onasis.php", {
    method: "POST",

    headers: {
        "Content-Type": "application/x-www-form-urlencoded"
    },

    body: new URLSearchParams({
        invoice_number:
            document.getElementById("invoiceNumber").innerText
    })
})
    .then(res => res.json())
    .then(data => {

        console.log(data);

        if (data.success) {
const phoneNumber = "<?php echo htmlspecialchars($phone); ?>";
     Swal.fire({
    title: 'Waiting for Payment',
    html: `
        <div style="font-size:16px;">
            STK Push sent to <b>${phoneNumber}</b><br>
            <span style="color:#6b7280;">Complete the payment on your phone...</span>
        </div>
    `,
    allowOutsideClick: false,
    didOpen: () => {
        Swal.showLoading();
    }
});

const reference = data.reference;
const paymentKey = data.payment_key;

const interval = setInterval(() => {

    fetch(
        "initialize_onasis.php?mode=status&reference=" +
        encodeURIComponent(reference) +
        "&payment_key=" +
        encodeURIComponent(paymentKey || "")
    )
        .then(res => res.json())
        .then(payment => {

            console.log(payment);

            if (payment.status === 'completed') {
              

                clearInterval(interval);

                Swal.fire({
                    icon: 'success',
                    title: 'Payment Successful',
                    text: 'Your account has been activated.',
                    confirmButtonColor: '#22c55e'
                });

payBtn.classList.remove(
    "opacity-50",
    "cursor-not-allowed"
);

const statusBadge1 = document.getElementById("invoiceStatus");
if (statusBadge1) {
  statusBadge1.textContent = "PAID";
  statusBadge1.classList.remove("bg-yellow-200", "text-yellow-800");
  statusBadge1.classList.add("bg-green-200", "text-green-800");
}

payBtn.innerHTML = `
    Invoice Paid
    <svg class="animate-spin h-4 w-4 text-white inline-block ml-2"
         xmlns="http://www.w3.org/2000/svg"
         fill="none"
         viewBox="0 0 24 24">
        <circle class="opacity-25"
                cx="12"
                cy="12"
                r="10"
                stroke="currentColor"
                stroke-width="4">
        </circle>
        <path class="opacity-75"
              fill="currentColor"
              d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z">
        </path>
    </svg>
`;


 document.getElementById("paidStamp").classList.remove("hidden");

 
setTimeout(() => {
    window.location.href = "index.php";
}, 7500);

            } // CANCELLED
else if (payment.status === 'cancelled') {

    clearInterval(interval);

       Swal.fire({
        icon: 'warning',
        title: 'Transaction Cancelled',
        text: payment.failure_reason || 'You cancelled the payment request.',
        confirmButtonColor: '#f59e0b'
    });
payBtn.disabled = false;
    payBtn.innerHTML = "Retry Payment";

    payBtn.classList.remove(
    "opacity-50",
);
}
// FAILED
else if (payment.status === 'failed') {

    clearInterval(interval);

    let reason = payment.failure_reason || "Transaction was not completed.";

/* Friendly error messages */
if (
    reason.includes("The initiator information is invalid.")
) {
    reason = "Wrong M-PESA PIN entered.";
}

else if (
    reason.includes("DS timeout user cannot be reached.")
) {
    reason = "Phone cannot be reached.";
}

else if (
    reason.includes("Request Cancelled by user.")
) {
    reason = "You cancelled the payment request.";
}

else if (
    reason.includes("The balance is insufficient for the transaction.")
) {
    reason = "Insufficient M-PESA balance.";
}

    Swal.fire({
        icon: 'error',
        title: 'Payment Failed',
        text: reason,
        confirmButtonColor: '#ef4444'
    });

    payBtn.disabled = false;

    payBtn.innerHTML = "Retry Payment";

    payBtn.classList.remove(
        "opacity-50",
        "cursor-not-allowed"
    );
}

// TIMEOUT
else if (payment.status === 'timeout') {

    clearInterval(interval);

    Swal.fire({
        icon: 'info',
        title: 'Payment Timeout',
        text: 'You did not respond to the STK prompt.',
        confirmButtonColor: '#3b82f6'
    });

   payBtn.disabled = false;
    payBtn.innerHTML = "Retry Payment";

    payBtn.classList.remove(
    "opacity-50",
);
}

                })
        .catch(error => {
            console.error('Payment status check failed:', error);

            // A temporary network/API error is not proof of payment failure.
            // Keep checking, but give the customer feedback.
            Swal.update({
                title: 'Checking Payment',
                html: 'We are still checking your M-Pesa transaction. Please keep this window open.'
            });
        });

}, 3000);

            // OPTIONAL:
            // start polling payment status here
            payBtn.innerHTML = "Waiting for Payment...";

        } else {

            let errorMessage = data.message || "Payment could not be initiated. Please try again.";

if (errorMessage.includes("Insufficient Service Tokens")) {
    errorMessage = "Payment server can't be reached.\nContact D-LINK support for assistance.";
}

Swal.fire({
    title: 'Payment Unavailable',
    text: errorMessage,
    icon: 'warning',
    confirmButtonText: 'Okay',
    background: '#1e293b',
    color: '#fff',
    confirmButtonColor: '#2563eb'
});

            payBtn.disabled = false;
            payBtn.classList.remove("opacity-50", "cursor-not-allowed");
            payBtn.innerHTML = "Retry Payment";
        }

    })
    .catch(err => {

        console.error("Error:", err);

        alert("Something went wrong while initializing payment.");

        payBtn.disabled = false;
        payBtn.classList.remove("opacity-50", "cursor-not-allowed");
        payBtn.innerHTML = "Retry Payment";
    });


    function restoreButton() {
            // Restore button (enabled + blue)
            payBtn.disabled = false;
            payBtn.classList.remove("bg-gray-400", "cursor-not-allowed");
            payBtn.classList.add("bg-blue-600", "hover:bg-blue-700");
        payBtn.innerHTML = "Retry Payment";

       
    }
});


  // ====== Expiry / Status logic ======
// ==========================================
// AJAX SUBSCRIPTION STATUS / EXPIRY
// ==========================================

let dueDate = new Date('');
let userStatus = '';
let createdAt = null;
let isInactive = false;

const expiryBtn = document.getElementById('expiryBtn');
const expiryText = document.getElementById('expiryText');
const invoiceBtnWrapper = document.getElementById('invoiceBtnWrapper');
const invoiceBtn = document.getElementById('invoiceBtn');
const invoiceModal = document.getElementById('invoiceModal');
const statusBadge = document.getElementById('statusBadge');


// ==========================================
// UPDATE STATUS AND EXPIRY DISPLAY
// ==========================================

function updateDashboard() {

    const suspendedThreshold = 30;

    const now = new Date();
    const timeDiff = dueDate - now;

    const daysDiff = Math.ceil(
        timeDiff / (1000 * 60 * 60 * 24)
    );


    // ---------- Inactive ----------

    if (isInactive) {

        statusBadge.innerText = "Status: Inactive";

        statusBadge.className =
            "block text-center px-3 py-1 rounded-full text-sm font-medium bg-red-100 text-red-700";

        expiryBtn.classList.add('hidden');

        invoiceBtnWrapper.classList.remove('hidden');

        return;
    }


    // ---------- Terminated ----------

    if (userStatus === 'terminated') {

        invoiceBtnWrapper.classList.add('hidden');
        expiryBtn.classList.add('hidden');

        statusBadge.innerText = "Status: Terminated";

        statusBadge.className =
            "block text-center px-3 py-1 rounded-full text-sm font-medium bg-black text-white";

        return;
    }


    // ---------- Queued ----------

    if (userStatus === 'queued') {

        // PACKAGE CHANGE

        if (createdAt === null) {

            statusBadge.innerHTML = `
                Status: Updating
                <span class="ml-2 pulse-blue"></span>
            `;

            statusBadge.className =
                "block text-center px-3 py-1 rounded-full text-sm font-medium bg-blue-100 text-blue-700";

            expiryBtn.classList.add('hidden');

            invoiceBtnWrapper.classList.add('hidden');

            return;
        }


        // RECONNECTING

        if (daysDiff > 0) {

            statusBadge.innerHTML = `
                Status: Reconnecting
                <span class="ml-2 pulse-blue"></span>
            `;

            statusBadge.className =
                "block text-center px-3 py-1 rounded-full text-sm font-medium bg-yellow-100 text-yellow-700";

            expiryBtn.classList.remove('hidden');

            invoiceBtnWrapper.classList.add('hidden');

            return;
        }
    }


    // ---------- Suspended ----------

    if (
        userStatus === 'suspended' ||
        daysDiff <= -suspendedThreshold
    ) {

        statusBadge.innerText = "Status: Suspended";

        statusBadge.className =
            "block text-center px-3 py-1 rounded-full text-sm font-medium bg-gray-300 text-gray-800";

        expiryBtn.classList.add('hidden');


        if (daysDiff <= 0) {

            invoiceBtnWrapper.classList.remove('hidden');

        } else {

            invoiceBtnWrapper.classList.add('hidden');

        }

        return;
    }


    // ---------- Paused ----------

    if (userStatus === 'paused') {

        statusBadge.innerHTML = `
            <span class="inline-flex items-center justify-center gap-2">
                <span>Status: Paused</span>
                <span class="paused-pulse-dot"></span>
            </span>
        `;

        statusBadge.className =
            "block text-center px-3 py-1 rounded-full text-sm font-medium bg-orange-100 text-orange-700";

        expiryBtn.classList.add('hidden');

        invoiceBtnWrapper.classList.add('hidden');

        if (expiryText) {

            expiryText.innerText =
                "Subscription paused — remaining time preserved";

        }

        return;
    }


    // ---------- Unknown Expiry ----------

    if (isNaN(dueDate.getTime())) {

        expiryBtn.classList.add('hidden');

        statusBadge.innerText = "Status: Unknown";

        statusBadge.classList.remove(
            "bg-green-100",
            "text-green-700",
            "bg-red-100",
            "text-red-700"
        );

        statusBadge.classList.add(
            "bg-yellow-100",
            "text-yellow-700"
        );

        invoiceBtnWrapper.classList.add('hidden');

        return;
    }


    // ---------- Expired / Inactive ----------

    if (daysDiff <= 0) {

        expiryBtn.classList.add('hidden');

        invoiceBtnWrapper.classList.remove('hidden');

        statusBadge.innerText = "Status: Inactive";

        statusBadge.classList.remove(
            "bg-green-100",
            "text-green-700"
        );

        statusBadge.classList.add(
            "bg-red-100",
            "text-red-700"
        );

    } else {

        // ---------- Active ----------

        expiryBtn.classList.remove('hidden');

        statusBadge.innerText = "Status: Active";

        statusBadge.classList.remove(
            "bg-red-100",
            "text-red-700"
        );

        statusBadge.classList.add(
            "bg-green-100",
            "text-green-700"
        );


        // ---------- Expiring Within 5 Days ----------

        if (daysDiff <= 5) {

            expiryBtn.classList.remove(
                "bg-gray-200",
                "text-gray-700"
            );

            expiryBtn.classList.add(
                "bg-red-500",
                "text-white",
                "animate-pulse"
            );

            const totalSeconds = Math.floor(timeDiff / 1000);

            const days = Math.floor(totalSeconds / 86400);

            const hours = Math.floor(
                (totalSeconds % 86400) / 3600
            );

            const minutes = Math.floor(
                (totalSeconds % 3600) / 60
            );

            const seconds = totalSeconds % 60;


            if (days > 0) {

                expiryText.innerText =
                    `Expiry: ${days}day${days !== 1 ? 's' : ''}` +
                    `${hours > 0 ? ` ${hours}h` : ''}` +
                    `${minutes > 0 ? ` ${minutes}m` : ''}` +
                    `${seconds > 0 ? ` ${seconds}s` : ''}` +
                    ` remaining`;

            } else if (hours > 0) {

                expiryText.innerText =
                    `Expiry: ${hours}hour${hours !== 1 ? 's' : ''}` +
                    `${minutes > 0 ? ` ${minutes}m` : ''}` +
                    `${seconds > 0 ? ` ${seconds}s` : ''}` +
                    ` remaining`;

            } else if (minutes > 0) {

                expiryText.innerText =
                    `Expiry: ${minutes}minute${minutes !== 1 ? 's' : ''}` +
                    `${seconds > 0 ? ` ${seconds}s` : ''}` +
                    ` remaining`;

            } else {

                expiryText.innerText =
                    `Expiry: ${seconds}second${seconds !== 1 ? 's' : ''} remaining`;

            }

            invoiceBtnWrapper.classList.remove('hidden');

        } else {

            expiryBtn.classList.remove(
                "bg-red-500",
                "text-white",
                "animate-pulse"
            );

            expiryBtn.classList.add(
                "bg-gray-200",
                "text-gray-700"
            );

            const opts = {
                day: '2-digit',
                month: 'short',
                year: 'numeric'
            };

            expiryText.innerText =
                `Expiry: ${dueDate.toLocaleDateString('en-US', opts)}`;

            invoiceBtnWrapper.classList.add('hidden');

        }
    }
}


// ==========================================
// FETCH SUBSCRIPTION STATUS FROM PHP
// ==========================================

fetch('load_subscription_status.php', {
    method: 'GET',
    credentials: 'same-origin',
    cache: 'no-store'
})

.then(response => {

    if (!response.ok) {
        throw new Error('Unable to load subscription status.');
    }

    return response.json();

})

.then(data => {

    if (!data.success) {
        throw new Error(data.message || 'Subscription status unavailable.');
    }

    userStatus = data.userStatus;

    createdAt = data.createdAt;

    isInactive = data.isInactive;

    dueDate = new Date(data.expiryDate || '');

   // Display the correct subscription status and expiry.
updateDashboard();

// Update the expiry countdown every second.
setInterval(updateDashboard, 1000);

// Reveal subscription information only after AJAX data is ready.
const subscriptionSkeleton = document.getElementById(
    'subscriptionStatusSkeleton'
);

const subscriptionContent = document.getElementById(
    'subscriptionStatusContent'
);

if (subscriptionContent) {
    subscriptionContent.classList.remove('invisible');
}

if (subscriptionSkeleton) {

    subscriptionSkeleton.classList.add('opacity-0');

    setTimeout(function () {
        subscriptionSkeleton.remove();
    }, 300);

}

})

.catch(error => {

    console.error('Subscription status loading error:', error);

});

  // ====== Invoice modal open/close ======
  function openModal() {
    invoiceModal.classList.remove('hidden');
    document.body.classList.add('modal-open');
  }

  function closeModal() {
    invoiceModal.classList.add('hidden');
    document.body.classList.remove('modal-open');
    location.reload();
  }

  function downloadInvoice() {
    const element = document.getElementById('invoiceContent');
    const opt = {
      margin: 0.5,
      filename: 'invoice-dlink.pdf',
      image: { type: 'jpeg', quality: 0.98 },
      html2canvas: { scale: 2 },
      jsPDF: { unit: 'in', format: 'letter', orientation: 'portrait' }
    };
    window.location.href =
    "download_invoice.php?id=" + document.getElementById("invoiceNumber").innerText;
  }

// =============================================
// CHECK UNPAID EXTRA CHARGES BEFORE OPENING INVOICE
// =============================================

invoiceBtn?.addEventListener('click', function () {

    const loader = document.getElementById('loadingOverlay');

    // Show loading indicator
    loader.classList.remove('hidden');

    // Check for unpaid extra charges
    fetch('check_pending_extra_charges.php')

        .then(response => {
            if (!response.ok) {
                throw new Error('Unable to check outstanding charges.');
            }

            return response.json();
        })

        .then(result => {

            if (!result.success) {
                throw new Error(
                    result.message || 'Unable to verify outstanding charges.'
                );
            }

            const unpaidCharges = parseFloat(
                result.total_extra_charges
            ) || 0;

            // If unpaid extra charges exist, redirect to subscription.php
            if (unpaidCharges > 0) {

                window.location.href = 'subscription.php?show_invoice=1';
                return;
            }

            // No unpaid charges: open the normal invoice modal
            updateInvoiceNumber();

            setTimeout(() => {

                loader.classList.add('hidden');

                openModal();

            }, 500);

        })

        .catch(error => {

            console.error('Extra charge verification error:', error);

            loader.classList.add('hidden');

            Swal.fire({
                icon: 'error',
                title: 'Unable to Verify Payment',
                text: 'We could not check your outstanding charges. Please try again.',
                confirmButtonColor: '#2563eb'
            });

        });

});

 // ====== Independent Payment History Loading ======

document.addEventListener("DOMContentLoaded", function () {

    const tbody = document.getElementById("paymentTableBody");
    const select = document.getElementById("showEntries");

    if (!tbody || !select) return;

    function updateVisibleRows() {

        const rows = tbody.querySelectorAll("tr[data-payment-row]");

        const limit = select.value === "all"
            ? rows.length
            : parseInt(select.value, 10);

        rows.forEach((row, index) => {
            row.style.display = index < limit ? "" : "none";
        });
    }

    function showMessage(message) {

        tbody.innerHTML = "";

        const row = document.createElement("tr");
        const cell = document.createElement("td");

        cell.colSpan = 5;
        cell.className = "py-4 text-center text-gray-500";
        cell.textContent = message;

        row.appendChild(cell);
        tbody.appendChild(row);
    }

    function formatPaymentDate(dateString) {

        const parts = dateString.split(" ")[0].split("-");

        const year = Number(parts[0]);
        const month = Number(parts[1]);
        const day = Number(parts[2]);

        const date = new Date(year, month - 1, day);

        return {
            month: date.toLocaleDateString("en-US", {
                month: "long",
                year: "numeric"
            }),

            date: date.toLocaleDateString("en-US", {
                month: "short",
                day: "numeric",
                year: "numeric"
            })
        };
    }

    function renderPayments(payments) {

        tbody.innerHTML = "";

        if (!payments.length) {
            showMessage("No payment history found");
            return;
        }

        payments.forEach(function (payment) {

            const row = document.createElement("tr");

            row.dataset.paymentRow = "true";
            row.className = "border-b";

            const dates = formatPaymentDate(payment.payment_date);

            // Month
            const monthCell = document.createElement("td");
            monthCell.className = "py-2 hidden sm:table-cell";
            monthCell.textContent = dates.month;

            // Date Paid
            const dateCell = document.createElement("td");
            dateCell.className = "py-2 pr-6 sm:pr-2 order-first sm:order-none";
            dateCell.textContent = dates.date;

            // Amount
            const amountCell = document.createElement("td");
            amountCell.className = "py-2 pr-6 sm:pr-2";
            amountCell.textContent =
                "KES " + Number(payment.amount).toLocaleString("en-US", {
                    minimumFractionDigits: 2,
                    maximumFractionDigits: 2
                });

            // Status
            const statusCell = document.createElement("td");
            statusCell.className = "hidden sm:table-cell py-2 font-semibold text-green-600";
            statusCell.textContent =
                payment.status.charAt(0).toUpperCase() +
                payment.status.slice(1);

            // Receipt
            const receiptCell = document.createElement("td");
            receiptCell.className = "py-2";

            if (payment.transaction_id) {

                const viewButton = document.createElement("button");

                viewButton.className = "text-blue-600 hover:underline";
                viewButton.textContent = "View";

                viewButton.addEventListener("click", function () {

                    viewInvoice(
                        String(payment.transaction_id),
                        String(payment.payment_date),
                        Number(payment.amount),
                        Number(payment.original_amount),
                        Number(payment.discount_amount),
                        String(payment.discount_description || "")
                    );

                });

                const separator = document.createTextNode(" | ");

                const downloadButton = document.createElement("button");

                downloadButton.className = "text-green-600 hover:underline";
                downloadButton.textContent = "Download";

                downloadButton.addEventListener("click", function () {

                    confirmDownloadReceipt(
                        String(payment.transaction_id),
                        String(payment.payment_date)
                    );

                });

                receiptCell.appendChild(viewButton);
                receiptCell.appendChild(separator);
                receiptCell.appendChild(downloadButton);

            } else {

                const unavailable = document.createElement("span");

                unavailable.className = "text-gray-400";
                unavailable.textContent = "N/A";

                receiptCell.appendChild(unavailable);
            }

            row.appendChild(monthCell);
            row.appendChild(dateCell);
            row.appendChild(amountCell);
            row.appendChild(statusCell);
            row.appendChild(receiptCell);

            tbody.appendChild(row);

        });

        updateVisibleRows();
    }

    function loadPaymentHistory() {

        fetch("load_payment_history.php", {
            method: "GET",
            credentials: "same-origin",
            headers: {
                "Accept": "application/json"
            }
        })

        .then(function (response) {

            if (!response.ok) {
                throw new Error("Payment history request failed.");
            }

            return response.json();

        })

        .then(function (data) {

            if (!data.success || !Array.isArray(data.payments)) {
                throw new Error("Invalid payment history response.");
            }

            renderPayments(data.payments);

        })

        .catch(function (error) {

            console.error("Payment history error:", error);

            showMessage("Unable to load payment history. Please refresh the page.");

        });
    }

    select.addEventListener("change", updateVisibleRows);

    loadPaymentHistory();

});

// ====== Independent Dashboard Notification Loading ======

document.addEventListener("DOMContentLoaded", function () {

    const noticeBox = document.getElementById("dashboardNotice");

    if (!noticeBox) return;

    fetch("load_dashboard_notice.php", {
        method: "GET",
        credentials: "same-origin",
        headers: {
            "Accept": "application/json"
        }
    })

    .then(function (response) {

        if (!response.ok) {
            throw new Error("Dashboard notice request failed.");
        }

        return response.json();

    })

   .then(function (data) {

    const skeleton = document.getElementById(
        "dashboardNoticeSkeleton"
    );

    if (!data.success || !data.notice) {

        noticeBox.classList.add("hidden");
        return;
    }

    // Remove only the notice skeleton.
    if (skeleton) {
        skeleton.remove();
    }

    const notice = data.notice;

        // Create the notice heading.
        const heading = document.createElement("strong");
        heading.textContent = "Notice:";

        noticeBox.appendChild(heading);

        // Add the notice message.
        noticeBox.appendChild(
            document.createTextNode(" " + (notice.message || ""))
        );

        // Add Read more link only when a link exists.
        if (notice.link) {

            const link = document.createElement("a");

            link.href = notice.link;
            link.textContent = "Read more";
            link.className = "text-blue-600 underline";
            link.target = "_blank";
            link.rel = "noopener noreferrer";

            noticeBox.appendChild(
                document.createTextNode(" ")
            );

            noticeBox.appendChild(link);
        }

        // Display the notification.
        noticeBox.classList.remove("hidden");

    })

.catch(function (error) {

    console.error("Dashboard notice error:", error);

    // Hide the notice area if loading fails.
    noticeBox.classList.add("hidden");

});

});

  // ====== Invoice number/date ======
  function updateInvoiceNumber() {
      const today = new Date();
      const y = today.getFullYear();
      const mont = today.toLocaleString('en-US', { month: 'short' });
      const m = String(today.getMonth() + 1).padStart(2, '0');
      const d = String(today.getDate()).padStart(2, '0');
      const dte = `${mont} ${d}, ${y}`;
      
       // ✅ Guard against missing element
  const invoiceDateEl = document.getElementById('invoiceDate');
  if (invoiceDateEl) {
    invoiceDateEl.textContent = dte;
  }
  }

  // Guarded listener (avoid null errors if element isn't in DOM)
  document.getElementById('invoiceBtn')?.addEventListener('click', updateInvoiceNumber);

  // ====== Mobile sidebar (three-lines hamburger) ======
  const mobileMenuBtn = document.getElementById('mobileMenuBtn');
  const mobileOverlay = document.getElementById('mobileOverlay');
  const sidebar = document.getElementById('sidebar');
  const closeSidebarBtn = document.getElementById('closeSidebarBtn');

  function openSidebar() {
    sidebar.classList.remove('-translate-x-full');
    mobileOverlay.classList.remove('hidden');
    document.body.classList.add('modal-open');
  }
  function closeSidebar() {
    sidebar.classList.add('-translate-x-full');
    mobileOverlay.classList.add('hidden');
    document.body.classList.remove('modal-open');
  }

  mobileMenuBtn?.addEventListener('click', openSidebar);
  closeSidebarBtn?.addEventListener('click', closeSidebar);
  mobileOverlay?.addEventListener('click', closeSidebar);

  // Close sidebar on ESC (mobile)
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && !sidebar.classList.contains('md:translate-x-0')) {
      closeSidebar();
    }
  });

function viewInvoice(
    invoiceNumber,
    paymentDate,
    amount,
    originalAmount,
    discountAmount,
    discountDescription
) {
  // Set invoice number
  document.getElementById("invoiceNumber").innerText = invoiceNumber; 
  // ================================================
// LOAD HISTORICAL PAYMENT DISCOUNT DETAILS
// ================================================

const money = value =>
    'KES ' + Number(value).toLocaleString('en-KE', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
    });

const paidAmount = Number(amount) || 0;

let original = Number(originalAmount) || 0;
let discount = Number(discountAmount) || 0;

// Older payments may not have discount snapshots.
if (original <= 0) {
    original = paidAmount;
    discount = 0;
}

discount = Math.max(0, Math.min(discount, original));

// Original package price
document.getElementById("invoicePrice").innerText =
    money(original);

document.getElementById("invoiceLineTotal").innerText =
    money(original);

// Subtotal
document.getElementById("subtotalLBLVl").innerText =
    money(original);

// Discount
document.getElementById("invoiceDiscountValue").innerText =
    '-' + money(discount);

document.getElementById("invoiceDiscountSummaryValue").innerText =
    '-' + money(discount);

document.getElementById("invoiceDiscountDescription").innerText =
    discountDescription || 'Customer Discount';

// Show or hide discount rows
document.getElementById("invoiceDiscountRow")
    .classList.toggle("hidden", discount <= 0);

document.getElementById("invoiceDiscountSummary")
    .classList.toggle("hidden", discount <= 0);

document.getElementById("invoiceDiscountSummary")
    .classList.toggle("flex", discount > 0);

// Actual amount received
document.getElementById("totalLBLVl").innerText =
    money(paidAmount);
document.getElementById("changeRec").innerText = "M-pesa REF:";
document.getElementById("changeRecWord").innerText = "";
document.getElementById("paidStamp").classList.remove("hidden");
document.getElementById("changeDLWord").innerText = "";
document.getElementById("chrct").innerText = "VERIFIED";
const paidDate = new Date(paymentDate);
  document.getElementById("invoiceReceipt").innerText =
    paidDate.toLocaleDateString('en-US', {
      year: 'numeric',
      month: 'short',
      day: '2-digit'
    });
// ✅ Hide Due Date
  const due = document.getElementById("invoiceDue");
  if (due) due.classList.add("hidden");

  // ✅ Show success message
  const successMsg = document.getElementById("paymentSuccessMsg");
  if (successMsg) successMsg.classList.remove("hidden");


  // Hide "Pay Now" but keep space
  const payNowBtn = document.getElementById("payNowBtn");
  if (payNowBtn) {
    payNowBtn.style.visibility = "hidden"; // hidden keeps layout spacing
  }

  // Change status badge from PENDING → PAID
  const statusBadge = document.getElementById("invoiceStatus");
  if (statusBadge) {
    statusBadge.textContent = "PAID";
    statusBadge.classList.remove("bg-yellow-200", "text-yellow-800");
    statusBadge.classList.add("bg-green-200", "text-green-800");
  }

 const head2 = document.getElementById("head2");
if (head2) {
  head2.textContent = "RECEIPT";
  head2.classList.remove("text-xl"); // remove smaller size
  head2.classList.add("text-2xl", "text-green-600", "font-bold"); // bigger & green
}

  // ✅ Replace "Total Due" → "Total Paid"
  const totalNumLabel = document.getElementById("totalLBLVl");
  const totalLabel = document.getElementById("totalLBL");
  if (totalLabel) {
    totalLabel.textContent = "Total Paid: ";
    totalLabel.classList.remove("text-orange-600");
    totalLabel.classList.add("text-green-800");
    totalNumLabel.classList.add("text-green-800");
  }
  

  // Remove Print & Download Invoice buttons
  document.querySelectorAll("#invoiceModal .text-blue-600").forEach(btn => btn.remove());

  // Open modal
  document.getElementById("invoiceModal").classList.remove("hidden");
  document.body.classList.add("modal-open");
}


function downloadInvoiceByNumber(invoiceNumber, paymentDate) {
    // Set invoice number
 
  document.getElementById("invoiceNumber").innerText = invoiceNumber; 
document.getElementById("changeRec").innerText = "Receipt:";
document.getElementById("changeRecWord").innerText = " RCT";
document.getElementById("chrct").innerText = "VERIFIED";
const paidDate = new Date(paymentDate);
  document.getElementById("invoiceReceipt").innerText =
    paidDate.toLocaleDateString('en-US', {
      year: 'numeric',
      month: 'short',
      day: '2-digit'
    });
// ✅ Hide Due Date
  const due = document.getElementById("invoiceDue");
  if (due) due.classList.add("hidden");

  // ✅ Show success message
  const successMsg = document.getElementById("paymentSuccessMsg");
  if (successMsg) successMsg.classList.remove("hidden");


  // Hide "Pay Now" but keep space
  const payNowBtn = document.getElementById("payNowBtn");
  if (payNowBtn) {
    payNowBtn.style.visibility = "hidden"; // hidden keeps layout spacing
  }

  // Change status badge from PENDING → PAID
  const statusBadge = document.getElementById("invoiceStatus");
  if (statusBadge) {
    statusBadge.textContent = "PAID";
    statusBadge.classList.remove("bg-yellow-200", "text-yellow-800");
    statusBadge.classList.add("bg-green-200", "text-green-800");
  }

  const head2 = document.getElementById("head2");
if (head2) {
  head2.textContent = "RECEIPT";
  head2.classList.remove("text-xl"); // remove smaller size
  head2.classList.add("text-2xl", "text-green-600", "font-bold", "text-right", "ml-auto"); // bigger, green & right-aligned
}

  // ✅ Replace "Total Due" → "Total Paid"
  const totalNumLabel = document.getElementById("totalLBLVl");
  const totalLabel = document.getElementById("totalLBL");
  if (totalLabel) {
    totalLabel.textContent = "Total Paid: ";
    totalLabel.classList.remove("text-orange-600");
    totalLabel.classList.add("text-green-800", "font-bold");
  }
  if (totalNumLabel) {
    totalNumLabel.classList.remove("text-orange-600");
    totalNumLabel.classList.add("text-green-800", "font-bold");
  }

  // Remove Print & Download Invoice buttons
  document.querySelectorAll("#invoiceModal .text-blue-600").forEach(btn => btn.remove());

  // Export invoice modal content as PDF
  const element = document.getElementById('invoiceContent');
  const opt = {
    margin: 0.5,
    filename: 'invoice-' + invoiceNumber + '.pdf',
    image: { type: 'jpeg', quality: 0.98 },
    html2canvas: { scale: 2 },
    jsPDF: { unit: 'in', format: 'letter', orientation: 'landscape' }
  };
Swal.fire({
    title: 'Preparing Receipt...',
    html: 'Please wait',
    allowOutsideClick: false,
    didOpen: () => {
        Swal.showLoading();
    }
});

setTimeout(() => {

    window.location.href =
        "download_invoice.php?id=" + document.getElementById("invoiceNumber").innerText;

    Swal.fire({
        icon: 'success',
        title: 'Download Started',
        text: 'Your receipt is being downloaded.',
        timer: 2000,
        showConfirmButton: false
    });

}, 1000);
}
</script>
<script>
let hideTimer;
function showNetToast(status) {
  const toast = document.getElementById('net-toast');
  const isOnline = status === 'online';
  toast.innerHTML = `
    <span class="dot" style="background:${isOnline?'#639922':'#E24B4A'}"></span>
    ${isOnline ? 'Back online' : 'You are offline'}`;
  toast.style.borderColor = isOnline ? '#c0dd97' : '#f7c1c1';
  clearTimeout(hideTimer);
  toast.classList.add('show');
  if (isOnline) hideTimer = setTimeout(() => toast.classList.remove('show'), 3000);
}
window.addEventListener('online',  () => showNetToast('online'));
window.addEventListener('offline', () => showNetToast('offline'));
</script>
<script>

let deferredPrompt;

window.addEventListener('beforeinstallprompt', (e) => {

    // Don't show on phones
    if (/Android|iPhone|iPad|iPod/i.test(navigator.userAgent)) {
        return;
    }

    e.preventDefault();

    deferredPrompt = e;

    const hiddenTime =
        localStorage.getItem(
            'dlink_install_hidden'
        );

    if (hiddenTime) {

        const daysPassed =
            (Date.now() - hiddenTime) /
            (1000 * 60 * 60 * 24);

        if (daysPassed < 30) {
            return;
        }
    }

    const banner =
        document.getElementById(
            'installBanner'
        );

    banner.style.display = 'flex';

    setTimeout(() => {

        banner.style.display = 'none';

        localStorage.setItem(
            'dlink_install_hidden',
            Date.now()
        );

    }, 10000);

});

document
.getElementById('installBtn')
.addEventListener(
    'click',
    async () => {

        if (!deferredPrompt) return;

        localStorage.setItem(
            'dlink_install_hidden',
            Date.now()
        );

        deferredPrompt.prompt();

        await deferredPrompt.userChoice;

        document
            .getElementById('installBanner')
            .style.display = 'none';

        deferredPrompt = null;

    }
);

</script>

<?php

$showQueuePopup =
    ($userStatus === 'queued')
   && empty($createdAt)
    && isset($user['package_queue_popup'])
    && (int)$user['package_queue_popup'] === 0;

if ($showQueuePopup):

   $markQueuePopupSeen = $conn->prepare("
        UPDATE users
        SET package_queue_popup = 1
        WHERE id = ?
    ");
    $markQueuePopupSeen->bind_param("i", $user_id);
    $markQueuePopupSeen->execute();
    $markQueuePopupSeen->close();
?>
<script>
document.addEventListener("DOMContentLoaded", function () {
    Swal.fire({
        icon: "info",
        title: "Package Update in Progress",
        html: `
            <div style="font-size:15px;line-height:1.7">
                <b>Your payment has been received successfully.</b><br><br>
                Our administrator is currently updating and verifying your new package.<br><br>
                Your new subscription will begin immediately after verification.
            </div>
        `,
        confirmButtonText: "OK",
        allowOutsideClick: false
    });
});
</script>
<?php endif; ?>

<?php if ($userStatus === 'active' && !empty($createdAt) && $packageUpdatedPopup === 1): ?>
<script>
document.addEventListener("DOMContentLoaded", function () {
    Swal.fire({
        icon: "success",
        title: "Package Updated",
        html: `
            <div style="font-size:15px;line-height:1.7">
                <b>Your package has been updated successfully.</b><br><br>
                Your account is now active and ready to use.
            </div>
        `,
        confirmButtonText: "OK",
        confirmButtonColor: "#16a34a"
    }).then(() => {
        fetch("clear_package_popup.php", {
            method: "POST"
        });
    });
});
</script>
<?php endif; ?>

<?php
$conn->close();
?>
<script>
window.loggedInUserId = "<?php echo $_SESSION['user_id']; ?>";
</script>
    <script>

if (
    window.DTECH_APP &&
    window.loggedInUserId
) {

    DTECH_APP.saveBiometricUser(
        window.loggedInUserId
    );

}

</script>

<script>
(function () {

    const skeleton = document.getElementById('dashboardSkeleton');

    if (!skeleton) return;

    let skeletonRemoved = false;

    function removeSkeleton() {

        if (skeletonRemoved) return;

        skeletonRemoved = true;

        skeleton.classList.add('skeleton-hidden');

        // Completely remove it after the fade animation.
        setTimeout(function () {

            skeleton.remove();

        }, 400);

    }

    // Reveal the server-rendered dashboard as soon as its HTML is parsed.
    // Do not wait for images, fonts, or other external resources to finish.
    function revealDashboard() {

        // Keep a brief display so the loading transition remains perceptible.
        setTimeout(removeSkeleton, 500);

    }

    if (document.readyState === 'loading') {

        document.addEventListener('DOMContentLoaded', revealDashboard, {
            once: true
        });

    } else {

        revealDashboard();

    }

    // Safety fallback.
    setTimeout(removeSkeleton, 5000);

})();
</script>

<script>
(async function detectDeviceModel() {

    let deviceModel = '';

    // ==================================
    // GET DEVICE MODEL USING CLIENT HINTS
    // ==================================

    if (
        navigator.userAgentData &&
        navigator.userAgentData.getHighEntropyValues
    ) {

        try {

            const hints = await navigator.userAgentData
                .getHighEntropyValues(['model']);

            if (hints.model && hints.model.trim() !== '') {

                deviceModel = hints.model.trim();

            }

        } catch (error) {

            console.log('Device model unavailable');

        }

    }

    // ==================================
    // FALLBACK DEVICE DETECTION
    // ==================================

    if (!deviceModel) {

        const ua = navigator.userAgent;

        if (/Android/i.test(ua)) {

            const match = ua.match(
                /Android[^;]*;\s*([^;)]+)/i
            );

            if (match) {

                deviceModel = match[1]
                    .replace(/\s+Build\/.*/i, '')
                    .trim();

            }

        } else if (/iPhone/i.test(ua)) {

            deviceModel = 'iPhone';

        } else if (/iPad/i.test(ua)) {

            deviceModel = 'iPad';

        } else if (/Windows NT/i.test(ua)) {

            deviceModel = 'Windows PC';

        } else if (/Macintosh/i.test(ua)) {

            deviceModel = 'Mac';

        } else if (/Linux/i.test(ua)) {

            deviceModel = 'Linux PC';

        }

    }

  // Detect whether the visitor is using a phone
const isPhone =
    /Android|iPhone|iPad|iPod/i.test(navigator.userAgent) ||
    (navigator.userAgentData?.mobile === true);

// Display the correct label immediately
const display = document.getElementById('deviceModelDisplay');

if (display && isPhone) {
    display.textContent = 'YOUR PHONE';
    display.style.display = 'block';
}
// Detect phone immediately
const isPhone =
    /Android|iPhone|iPad|iPod/i.test(navigator.userAgent) ||
    navigator.userAgentData?.mobile === true;

const display = document.getElementById('deviceModelDisplay');

// Display phone label immediately
if (display && isPhone) {
    display.textContent = 'YOUR PHONE';
    display.style.display = 'block';
}

// Do not save an unknown device
if (!deviceModel || deviceModel === 'Unknown') {
    return;
}

    // ==================================
    // SEND DEVICE MODEL TO PHP
    // ==================================

    try {
console.log('Detected device model:', deviceModel);
        const body = new URLSearchParams();

        body.set('action', 'save_device_model');
        body.set('device_model', deviceModel);

        const response = await fetch(window.location.pathname, {

            method: 'POST',

            credentials: 'same-origin',

            headers: {
                'Content-Type':
                    'application/x-www-form-urlencoded;charset=UTF-8'
            },

            body: body.toString()

        });

        const responseText = await response.text();

console.log('Server HTTP status:', response.status);
console.log('Server response:', responseText);

let result;

try {
    result = JSON.parse(responseText);
} catch (error) {
    console.error('PHP did not return JSON:', responseText);
    return;
}

    if (result.success && display) {
    display.textContent = isPhone
        ? 'YOUR PHONE'
        : 'DEVICE NAME: ' + result.device_model;

    display.style.display = 'block';
}

        }

    } catch (error) {

        console.error(
            'Unable to save device name:',
            error
        );

    }

})();
</script>

</body>
</html>
