<?php
// D-LINK ADMINISTRATOR SECURITY
require_once __DIR__ . '/includes/admin_auth.php';

require_once __DIR__ . '/includes/logger.php';
// ================= DB CONNECTION =================

$host = $_ENV['MYSQLHOST'];
$port = $_ENV['MYSQLPORT'];
$dbname = $_ENV['MYSQLDATABASE'];
$username = $_ENV['MYSQLUSER'];
$password = $_ENV['MYSQLPASSWORD'];

/*
$servername = "localhost";
$db_username = "root";
$db_password = "";
$dbname     = "dlink_network";
*/
$conn = new mysqli($host, $username, $password, $dbname, $port);
if ($conn->connect_error) {
    die("DB Connection failed");
}

// ================= FETCH PACKAGES =================
$packages = [];

$result = $conn->query("
    SELECT id,
           package_name,
           speed,
           price,
           package_type
    FROM packages
    WHERE status='active'
");

while ($row = $result->fetch_assoc()) {
    $packages[] = $row;
}

// ================= FETCH ROUTERS =================
$routers = [];

$result = $conn->query("
    SELECT id, router_name, model, location, status
    FROM routers
    ORDER BY router_name
");

while ($row = $result->fetch_assoc()) {
    $routers[] = $row;
}

// ================= APPROVE USER =================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['approve_user'])) {

    $userId = (int) $_POST['user_id'];

    // ================= GET USER DETAILS =================
    $stmt = $conn->prepare("
        SELECT username, phone_number
        FROM users
        WHERE id = ?
        LIMIT 1
    ");

    $stmt->bind_param("i", $userId);
    $stmt->execute();

    $result = $stmt->get_result();
    $user = $result->fetch_assoc();

    $stmt->close();

    if (!$user) {

        $error = "User not found.";

    } else {

        // ================= APPROVE USER =================
        $stmt = $conn->prepare("
            UPDATE users
            SET verification_status = 'approved'
            WHERE id = ?
        ");

        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $stmt->close();


        // ================= FORMAT USER PHONE =================
        $userPhone = trim($user['phone_number']);

        if (substr($userPhone, 0, 1) === "0") {
            $userPhone = "254" . substr($userPhone, 1);
        }


        // ================= GET ADMIN PHONE =================
        $adminPhone = null;

        $adminQuery = $conn->query("
            SELECT phone_number
            FROM admin_contacts
            LIMIT 1
        ");

        if ($adminQuery && $adminQuery->num_rows > 0) {

            $adminRow = $adminQuery->fetch_assoc();

            $adminPhone = trim($adminRow['phone_number']);

            if (substr($adminPhone, 0, 1) === "0") {
                $adminPhone = "254" . substr($adminPhone, 1);
            }
        }


        // ================= TALKSASA SMS FUNCTION =================
        function sendVerificationSMS($recipient, $message) {

            $apiToken = "3126|cEo2LuIPqQCnEdZ9bma2IFDUBUt8YPqu6X8Gm2god1dcfd0b";

            $payload = json_encode([
                "recipient" => $recipient,
                "sender_id" => "TALKSASA",
                "type" => "plain",
                "message" => $message
            ]);

            $ch = curl_init(
                "https://bulksms.talksasa.com/api/v3/sms/send"
            );

            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);

            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                "Authorization: Bearer " . $apiToken,
                "Content-Type: application/json",
                "Accept: application/json"
            ]);

            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);

            $response = curl_exec($ch);
            $error = curl_error($ch);

            curl_close($ch);

            return [
                "response" => $response,
                "error" => $error
            ];
        }


        // ================= USER SMS =================
        $userMessage =
            "Hello " . $user['username'] . ",\n"
            . "Your D-LINK NETWORK account has been verified and approved.\n"
            . "You can now log in to your account and pay for your Wi-Fi \n"
            . "using the D-LINK APP or via the website at dtechweb.onrender.com \n"
            . "Username: " . $user['username'] . "";

        $userSMS = sendVerificationSMS(
            $userPhone,
            $userMessage
        );


        // ================= ADMIN SMS =================
        if ($adminPhone) {

            $adminMessage =
                "D-LINK NETWORK Verification Alert\n"
                . "User: " . $user['username'] . "\n"
                . "Phone: " . $userPhone . "\n"
                 . "Username: " . $user['username'] . "\n"
                . "Status: VERIFIED";

            $adminSMS = sendVerificationSMS(
                $adminPhone,
                $adminMessage
            );
        }


        // ================= LOG SMS RESULTS =================
        if ($userSMS['error']) {

            createLog(
                $conn,
                'sms',
                'verification_sms_failed',
                "Verification SMS failed for user ID {$userId}: {$userSMS['error']}",
                'error',
                $userId
            );

        } else {

            createLog(
                $conn,
                'sms',
                'verification_sms_sent',
                "Verification SMS sent to user ID {$userId}",
                'info',
                $userId
            );
        }


        if ($adminPhone) {

            if ($adminSMS['error']) {

                createLog(
                    $conn,
                    'sms',
                    'admin_verification_sms_failed',
                    "Admin verification SMS failed: {$adminSMS['error']}",
                    'error',
                    $userId
                );

            } else {

                createLog(
                    $conn,
                    'sms',
                    'admin_verification_sms_sent',
                    "Admin notified that user ID {$userId} was verified",
                    'info',
                    $userId
                );
            }
        }


        $success = "User approved successfully. Verification SMS sent.";
    }
}

// ================= ACTIVATE UPDATED PACKAGE =================

// ================= ACTIVATE UPDATED PACKAGE =================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['activate_package'])) {

    $userId = (int) $_POST['user_id'];

    $stmt = $conn->prepare("
        UPDATE users
        SET
            status = 'active',
            updating = 'no',
            created_at = NOW()
        WHERE id = ?
    ");

    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $stmt->close();

    // Save popup flag for this user
    $stmt = $conn->prepare("
        UPDATE users
        SET package_updated_popup = '1'
        WHERE id = ?
    ");
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $stmt->close();

    $success = "Package activated successfully.";
}

// ================= DELETE USER =================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_user'])) {
    $stmt = $conn->prepare("DELETE FROM users WHERE id = ?");
    $stmt->bind_param("i", $_POST['user_id']);
    $stmt->execute();
    $stmt->close();
    $success = "User deleted successfully";
}


// ================= CREATE USER =================
$success = $error = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_user'])) {

    $username = trim($_POST['username']);
    $password = trim($_POST['password']); // stored as-is (same as your DB)
    $first    = trim($_POST['first_name']);
    $last     = trim($_POST['last_name']);
    $email    = trim($_POST['email']);
    $phone    = trim($_POST['phone']);
    $connType = $_POST['connection_type'];
    $status   = $_POST['status'];
    $accountNumber    = trim($_POST['account_number']);
    $packageId        = !empty($_POST['package_id']) ? (int)$_POST['package_id'] : null;
    $routerId         = !empty($_POST['router_id']) ? (int)$_POST['router_id'] : 1;
    $dashboardOverride = $_POST['dashboard_override'];

    if ($username && $password && $email) {

       $stmt = $conn->prepare("
    INSERT INTO users (
        username,
        password,
        first_name,
        last_name,
        email,
        phone_number,
        account_number,
        connection_type,
        package_id,
        router_id,
        status,
        dashboard_override
    )
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
");

$stmt->bind_param(
    "ssssssssiiss",
    $username,
    $password,
    $first,
    $last,
    $email,
    $phone,
    $accountNumber,
    $connType,
    $packageId,
    $routerId,
    $status,
    $dashboardOverride
);

        if ($stmt->execute()) {
            $success = "User created successfully";
        } else {
            $error = "Username or Email already exists";
        }
        $stmt->close();
    } else {
        $error = "Username, password and email are required";
    }
}

// ================= TOTAL CLIENT COUNT =================
$totalClientsResult = $conn->query("SELECT COUNT(*) AS total FROM users");
$totalClients = 0;

if ($totalClientsResult) {
    $totalClients = (int)$totalClientsResult->fetch_assoc()['total'];
}

// ================= FETCH USERS =================
$users = $conn->query("
    SELECT
        users.id,
        users.username,
        users.password,
        users.phone_number,
        users.account_created_at,
        users.account_number,
        users.router_password,
        users.dashboard_override,
        users.status,
        users.updating,
        users.verification_status,
        users.discount_type,
        users.discount_value,
        users.discount_active,
        users.discount_duration,
        users.discount_used,
        packages.package_name,
        routers.router_name
    FROM users
    LEFT JOIN packages ON users.package_id = packages.id
    LEFT JOIN routers ON users.router_id = routers.id
    ORDER BY users.id DESC
");
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Admin Users</title>
<script src="https://cdn.tailwindcss.com"></script>
</head>

<body class="bg-gray-100 p-6">

<!-- HEADER -->
<div class="flex justify-between items-center mb-6">
    <h1 class="text-2xl font-bold text-blue-700">Admin – Users Management</h1>
    <button onclick="openModal()" class="bg-blue-600 text-white px-4 py-2 rounded hover:bg-blue-700">
        + Add New User
    </button>
</div>

<?php if ($success): ?>
<div class="bg-green-100 text-green-700 p-3 rounded mb-4"><?= $success ?></div>
<?php endif; ?>

<?php if ($error): ?>
<div class="bg-red-100 text-red-700 p-3 rounded mb-4"><?= $error ?></div>
<?php endif; ?>

<!-- USERS TABLE -->
<div class="bg-white shadow rounded overflow-x-auto">

    <div class="p-4 border-b bg-white">
        <span class="text-gray-600 font-semibold">Total Clients:</span>
        <span class="text-blue-700 font-bold text-xl ml-2">
            <?= number_format($totalClients) ?>
        </span>
    </div>
<table class="w-full text-sm">
<thead class="bg-gray-200 text-gray-700">

<tr>
    <th class="p-2">ID</th>
    <th class="p-2">Username</th>
    <th class="p-2">Password</th>
    <th class="p-2">Phone</th>
    <th class="p-2">Account Number</th>
    <th class="p-2">Account Created</th>
    <th class="p-2">Package</th>
    <th class="p-2">Discount</th>
    
    <th class="p-2">Router Password</th>
    <th class="p-2">Dashboard Override</th>
    <th class="p-2">Updating</th>
    <th class="p-2">Status</th>
    <th class="p-2">Verification</th>
    <th class="p-2">Actions</th>
</tr>

</thead>
<tbody>
<?php while ($u = $users->fetch_assoc()): ?>
<tr class="border-t hover:bg-gray-50">

<td class="p-2"><?= $u['id'] ?></td>

<td class="p-2 font-semibold">
    <?= htmlspecialchars($u['username']) ?>
</td>

<td class="p-2 font-mono text-xs">
    <?= htmlspecialchars($u['password']) ?>
</td>

<td class="p-2">
    <?= htmlspecialchars($u['phone_number']) ?>
</td>

<td class="p-2">
    <?= htmlspecialchars($u['account_number']) ?>
</td>

<td class="p-2">
    <?= $u['account_created_at'] ?>
</td>

<td class="p-2">
    <?= htmlspecialchars($u['package_name'] ?? '-') ?>
</td>

<td class="p-2">
    <?php if ((int)$u['discount_active'] === 1 && !empty($u['discount_type']) && (float)$u['discount_value'] > 0): ?>
        <span class="px-2 py-1 rounded text-xs bg-green-100 text-green-800">
            <?= $u['discount_type'] === 'percentage'
                ? rtrim(rtrim(number_format((float)$u['discount_value'], 2), '0'), '.') . '%'
                : 'KES ' . number_format((float)$u['discount_value'], 2) ?>
            · <?= $u['discount_duration'] === 'one_time' ? (!empty($u['discount_used']) ? 'Used' : 'One-time') : 'Permanent' ?>
        </span>
    <?php else: ?>
        <span class="text-gray-500 text-xs">No active discount</span>
    <?php endif; ?>
</td>



<td class="p-2 font-mono text-xs">
    <?= htmlspecialchars($u['router_password']) ?>
</td>

<td class="p-2">
    <span class="px-2 py-1 rounded text-xs
    <?= $u['dashboard_override'] === 'on'
        ? 'bg-blue-200 text-blue-800'
        : 'bg-gray-200 text-gray-800' ?>">
        <?= ucfirst($u['dashboard_override']) ?>
    </span>
</td>

<td class="p-2">

<?php if ($u['updating'] == 'yes'): ?>

    <span class="px-2 py-1 rounded text-xs bg-blue-200 text-blue-800">
        Updating
    </span>

<?php else: ?>

    <span class="px-2 py-1 rounded text-xs bg-gray-200 text-gray-800">
        Updated
    </span>

<?php endif; ?>

</td>

<td class="p-2">
    <span class="px-2 py-1 rounded text-xs
    <?= $u['status']=='active'
        ? 'bg-green-200 text-green-800'
        : 'bg-yellow-200 text-yellow-800' ?>">
        <?= $u['status'] ?>
    </span>
</td>

<td class="p-2">

<?php if($u['verification_status'] === 'approved'): ?>

    <span class="px-2 py-1 rounded text-xs bg-green-200 text-green-800">
        Approved
    </span>

<?php else: ?>

    <span class="px-2 py-1 rounded text-xs bg-yellow-200 text-yellow-800">
        Pending
    </span>

<?php endif; ?>

</td>

<td class="p-2 flex gap-2">

<?php if($u['verification_status'] !== 'approved'): ?>

<form method="POST">

    <input type="hidden" name="approve_user">
    <input type="hidden" name="user_id" value="<?= $u['id'] ?>">

    <button
        onclick="return confirm('Approve this user?')"
        class="bg-green-600 hover:bg-green-700 text-white px-3 py-1 rounded text-xs">

        Approve

    </button>

</form>

<?php endif; ?>

<?php if ($u['updating'] === 'yes'): ?>

<form method="POST">
    <input type="hidden" name="activate_package">
    <input type="hidden" name="user_id" value="<?= $u['id'] ?>">

    <button
        onclick="return confirm('Activate this package update?')"
        class="bg-blue-600 hover:bg-blue-700 text-white px-3 py-1 rounded text-xs">

        Activate Package

    </button>
</form>

<?php endif; ?>

    <!-- EDIT (redirects to edit page) -->
    <a href="edit_user.php?id=<?= $u['id'] ?>"
       class="bg-yellow-500 hover:bg-yellow-600 text-white px-3 py-1 rounded text-xs">
        Edit
    </a>

    <!-- DELETE -->
    <form method="POST" onsubmit="return confirm('Are you sure you want to delete this user?')">
        <input type="hidden" name="delete_user">
        <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
        <button class="bg-red-600 hover:bg-red-700 text-white px-3 py-1 rounded text-xs">
            Delete
        </button>
    </form>


</td>
</tr>
<?php endwhile; ?>
</tbody>
</table>
</div>

<!-- MODAL -->
<div id="modal" class="fixed inset-0 bg-black/50 hidden flex items-center justify-center">
<div class="bg-white w-full max-w-lg rounded p-6">
<h2 class="text-lg font-bold mb-4">Create New User</h2>

<form method="POST" id="createUserForm">
<input type="hidden" name="create_user">

<div class="grid grid-cols-2 gap-4">
<input name="username" placeholder="Username" class="border p-2 rounded" required>
<input name="password" placeholder="Password" class="border p-2 rounded" required>

<input name="first_name" placeholder="First Name" class="border p-2 rounded" required>
<input name="last_name" placeholder="Last Name" class="border p-2 rounded" required>

<input name="email" type="email" placeholder="Email" class="border p-2 rounded col-span-2" required>
<input name="phone" placeholder="Phone Number" class="border p-2 rounded col-span-2" required>

<input
    name="account_number"
    placeholder="Account Number"
    class="border p-2 rounded col-span-2" required
>

<select id="connectionType" name="connection_type" class="border p-2 rounded" required>
    <option value="" selected disabled>Select Connection Type</option>
    <option value="home">Home</option>
    <option value="business">Business</option>
    <option value="business plus">Business Plus</option>
</select>

<select id="packageSelect" name="package_id" class="border p-2 rounded" required>
    <option value="" selected disabled>Select Package</option>

    <?php foreach ($packages as $package): ?>
        <option
            value="<?= $package['id'] ?>"
            data-type="<?= $package['package_type'] ?>"
        >
            <?= htmlspecialchars($package['package_name']) ?>
            (<?= htmlspecialchars($package['speed']) ?> -
            KES <?= number_format($package['price']) ?>)
        </option>
    <?php endforeach; ?>
</select>

<select name="router_id" class="border p-2 rounded" required>
    <option value="" selected disabled>Select Router</option>

    <?php foreach ($routers as $router): ?>
        <option value="<?= $router['id'] ?>">
            <?= htmlspecialchars($router['router_name']) ?>
            - <?= htmlspecialchars($router['location']) ?>
            (<?= htmlspecialchars($router['status']) ?>)
        </option>
    <?php endforeach; ?>
</select>

<select name="dashboard_override" class="border p-2 rounded" required>
    <option value="" selected disabled>Select Dashboard Override</option>
    <option value="off">Dashboard Override Off</option>
    <option value="on">Dashboard Override On</option>
</select>

<select name="status" class="border p-2 rounded" required>
    <option value="" selected disabled>Select Status</option>
    <option value="inactive">Inactive</option>
    <option value="active">Active</option>
    <option value="queued">Queued</option>
</select>
</div>

<div class="flex justify-end gap-3 mt-6">
<button type="button" onclick="closeModal()" class="px-4 py-2 bg-gray-300 rounded">Cancel</button>
<button
    id="createUserBtn"
    disabled
    class="px-4 py-2 bg-gray-400 text-white rounded cursor-not-allowed disabled:opacity-70"
>
    Create User
</button>
</div>
</form>
</div>
</div>

<script>
function filterPackages() {

    const type = document.getElementById('connectionType').value;
    const packageSelect = document.getElementById('packageSelect');

    Array.from(packageSelect.options).forEach(option => {

        if (!option.dataset.type) return;

        option.hidden = option.dataset.type !== type;
    });

    packageSelect.value = '';
}

document.getElementById('connectionType')
    .addEventListener('change', filterPackages);

filterPackages();
</script>

<script>
function openModal() {
    document.getElementById('modal').classList.remove('hidden');
}
function closeModal() {
    document.getElementById('modal').classList.add('hidden');
}
</script>

<script>
const form = document.getElementById('createUserForm');
const submitBtn = document.getElementById('createUserBtn');

function validateForm() {

    const requiredFields = form.querySelectorAll('[required]');

    let allFilled = true;

    requiredFields.forEach(field => {

        if (!field.value || field.value.trim() === '') {
            allFilled = false;
        }

    });

    submitBtn.disabled = !allFilled;

    if (allFilled) {
        submitBtn.classList.remove(
            'bg-gray-400',
            'cursor-not-allowed'
        );

        submitBtn.classList.add(
            'bg-blue-600',
            'hover:bg-blue-700'
        );
    } else {
        submitBtn.classList.remove(
            'bg-blue-600',
            'hover:bg-blue-700'
        );

        submitBtn.classList.add(
            'bg-gray-400',
            'cursor-not-allowed'
        );
    }
}

form.addEventListener('input', validateForm);
form.addEventListener('change', validateForm);

validateForm();
</script>

</body>
</html>
