<?php
require_once __DIR__ . '/includes/admin_auth.php';
require_once __DIR__ . '/db.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn->set_charset('utf8mb4');

if (empty($_SESSION['admin_billing_csrf'])) {
    $_SESSION['admin_billing_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['admin_billing_csrf'];
$success = '';
$error = '';

function h($value) { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!isset($_POST['csrf_token']) || !hash_equals($csrf, (string)$_POST['csrf_token'])) {
            throw new Exception('Security check failed. Refresh the page and try again.');
        }

        $action = $_POST['action'] ?? '';

        if ($action === 'inline_edit_package') {
            $id = (int)($_POST['package_id'] ?? 0);
            $name = trim((string)($_POST['package_name'] ?? ''));
            $speed = trim((string)($_POST['speed'] ?? ''));
            $priceRaw = trim((string)($_POST['price'] ?? ''));
            $type = strtolower(trim((string)($_POST['package_type'] ?? '')));
            $status = (string)($_POST['status'] ?? 'active');
            if ($id < 1) throw new Exception('Invalid package.');
            if ($name === '' || strlen($name) > 100) throw new Exception('Enter a package name (maximum 100 characters).');
            if ($speed === '' || strlen($speed) > 50) throw new Exception('Enter the package speed.');
            if (!is_numeric($priceRaw) || (float)$priceRaw < 0) throw new Exception('Enter a valid package price.');
            if (!preg_match('/^[a-z0-9_+ -]{1,30}$/', $type)) {
    throw new Exception('Choose a valid connection type.');
}
            if (!in_array($status, ['active', 'inactive'], true)) throw new Exception('Invalid package status.');
            $price = (float)$priceRaw;
            $stmt = $conn->prepare('UPDATE packages SET package_name = ?, speed = ?, price = ?, package_type = ?, status = ? WHERE id = ?');
            $stmt->bind_param('ssdssi', $name, $speed, $price, $type, $status, $id);
            $stmt->execute(); $stmt->close();
            $success = 'Package row updated successfully.';
        } elseif ($action === 'save_package') {
            $id = (int)($_POST['package_id'] ?? 0);
            $name = trim((string)($_POST['package_name'] ?? ''));
            $speed = trim((string)($_POST['speed'] ?? ''));
            $priceRaw = trim((string)($_POST['price'] ?? ''));
            $type = strtolower(trim((string)($_POST['package_type'] ?? '')));
            $status = (string)($_POST['status'] ?? 'active');

            if ($name === '' || strlen($name) > 100) throw new Exception('Enter a package name (maximum 100 characters).');
            if ($speed === '' || strlen($speed) > 50) throw new Exception('Enter the package speed.');
            if (!is_numeric($priceRaw) || (float)$priceRaw < 0) throw new Exception('Enter a valid package price.');
            if (!preg_match('/^[a-z0-9_+ -]{1,30}$/', $type)) {
    throw new Exception('Choose a valid connection type.');
}
            if (!in_array($status, ['active', 'inactive'], true)) throw new Exception('Invalid package status.');
            $price = (float)$priceRaw;

            if ($id > 0) {
                $stmt = $conn->prepare('UPDATE packages SET package_name = ?, speed = ?, price = ?, package_type = ?, status = ? WHERE id = ?');
                $stmt->bind_param('ssdssi', $name, $speed, $price, $type, $status, $id);
                $stmt->execute();
                $stmt->close();
                $success = 'Package updated successfully.';
            } else {
                $stmt = $conn->prepare('INSERT INTO packages (package_name, speed, price, package_type, status) VALUES (?, ?, ?, ?, ?)');
                $stmt->bind_param('ssdss', $name, $speed, $price, $type, $status);
                $stmt->execute();
                $stmt->close();
                $success = 'New package added successfully.';
            }
        } elseif ($action === 'edit_charge') {
            $chargeId = (int)($_POST['charge_id'] ?? 0);
            $userId = (int)($_POST['user_id'] ?? 0);
            $chargeName = trim((string)($_POST['charge_name'] ?? ''));
            $amountRaw = trim((string)($_POST['amount'] ?? ''));
            if ($chargeId < 1 || $userId < 1) throw new Exception('Select a valid charge and customer.');
            if ($chargeName === '' || strlen($chargeName) > 255) throw new Exception('Enter a charge description (maximum 255 characters).');
            if (!is_numeric($amountRaw) || (float)$amountRaw <= 0) throw new Exception('Enter an amount greater than zero.');
            $check = $conn->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
            $check->bind_param('i', $userId);
            $check->execute();
            $exists = $check->get_result()->num_rows > 0;
            $check->close();
            if (!$exists) throw new Exception('The selected customer could not be found.');
            $amount = (float)$amountRaw;
            $stmt = $conn->prepare("UPDATE extra_charges SET user_id = ?, charge_name = ?, amount = ? WHERE id = ? AND status = 'pending'");
            $stmt->bind_param('isdi', $userId, $chargeName, $amount, $chargeId);
            $stmt->execute();
            $affected = $stmt->affected_rows;
            $stmt->close();
            if ($affected === 0) {
                $verify = $conn->prepare("SELECT id FROM extra_charges WHERE id = ? AND status = 'pending' LIMIT 1");
                $verify->bind_param('i', $chargeId); $verify->execute();
                $stillPending = $verify->get_result()->num_rows > 0; $verify->close();
                if (!$stillPending) throw new Exception('This charge is no longer pending and cannot be edited.');
            }
            $success = 'Extra charge updated successfully.';
        } elseif ($action === 'cancel_charge') {
            $chargeId = (int)($_POST['charge_id'] ?? 0);
            if ($chargeId < 1) throw new Exception('Select a valid charge.');
            // Keep the record for history, but stop it from being collected.
            $stmt = $conn->prepare("UPDATE extra_charges SET status = 'cancelled' WHERE id = ? AND status = 'pending'");
            $stmt->bind_param('i', $chargeId);
            $stmt->execute();
            $affected = $stmt->affected_rows;
            $stmt->close();
            if ($affected !== 1) throw new Exception('This charge is no longer pending and cannot be cancelled.');
            $success = 'Extra charge cancelled successfully.';
        } elseif ($action === 'delete_charge') {
            $chargeId = (int)($_POST['charge_id'] ?? 0);
            if ($chargeId < 1) throw new Exception('Select a valid charge.');
            // Permanently remove pending charges only.
            $stmt = $conn->prepare("DELETE FROM extra_charges WHERE id = ? AND status = 'pending'");
            $stmt->bind_param('i', $chargeId);
            $stmt->execute();
            $affected = $stmt->affected_rows;
            $stmt->close();
            if ($affected !== 1) throw new Exception('This charge is no longer pending and cannot be deleted.');
            $success = 'Pending extra charge deleted successfully.';
        } elseif ($action === 'add_charge') {
            $userId = (int)($_POST['user_id'] ?? 0);
            $chargeName = trim((string)($_POST['charge_name'] ?? ''));
            $amountRaw = trim((string)($_POST['amount'] ?? ''));
            if ($userId < 1) throw new Exception('Select a customer.');
            if ($chargeName === '' || strlen($chargeName) > 150) throw new Exception('Enter a charge description (maximum 150 characters).');
            if (!is_numeric($amountRaw) || (float)$amountRaw <= 0) throw new Exception('Enter an amount greater than zero.');
            $check = $conn->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
            $check->bind_param('i', $userId);
            $check->execute();
            $exists = $check->get_result()->num_rows > 0;
            $check->close();
            if (!$exists) throw new Exception('The selected customer could not be found.');
            $amount = (float)$amountRaw;
            $stmt = $conn->prepare("INSERT INTO extra_charges (user_id, charge_name, amount, status) VALUES (?, ?, ?, 'pending')");
            $stmt->bind_param('isd', $userId, $chargeName, $amount);
            $stmt->execute();
            $stmt->close();
            $success = 'Extra charge added. It will appear as pending on the customer subscription page.';
        } else {
            throw new Exception('Unknown action.');
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$packages = [];
$result = $conn->query("SELECT id, package_name, speed, price, package_type, status FROM packages ORDER BY package_type, price, package_name");
while ($row = $result->fetch_assoc()) $packages[] = $row;

$users = [];
$result = $conn->query("SELECT id, first_name, last_name, phone_number, connection_type FROM users ORDER BY first_name, last_name");
while ($row = $result->fetch_assoc()) $users[] = $row;

$connectionTypes = ['home', 'business'];
$result = $conn->query("SELECT DISTINCT LOWER(connection_type) AS connection_type FROM users WHERE connection_type IS NOT NULL AND connection_type <> ''");
while ($row = $result->fetch_assoc()) {
    $value = strtolower(trim($row['connection_type']));
    if (preg_match('/^[a-z0-9_-]{1,30}$/', $value) && !in_array($value, $connectionTypes, true)) $connectionTypes[] = $value;
}

$extraCharges = [];
$result = $conn->query("SELECT ec.id, ec.user_id, ec.charge_name, ec.amount, ec.status, ec.created_at, u.first_name, u.last_name, u.phone_number FROM extra_charges ec INNER JOIN users u ON u.id = ec.user_id ORDER BY ec.created_at DESC, ec.id DESC");
while ($row = $result->fetch_assoc()) $extraCharges[] = $row;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Packages & Extra Charges | D-LINK Admin</title>
<script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-slate-100 min-h-screen text-slate-800">
<header class="bg-slate-900 text-white px-4 py-4 shadow"><div class="max-w-6xl mx-auto flex flex-wrap items-center justify-between gap-3"><div><h1 class="text-xl font-bold">Packages & Extra Charges</h1><p class="text-sm text-slate-300">Manage customer billing items</p></div><a href="tosha.php" class="rounded-lg bg-slate-700 hover:bg-slate-600 px-4 py-2 text-sm">← Admin Panel</a></div></header>
<main class="max-w-6xl mx-auto p-4 md:p-6 space-y-6">
<?php if ($success): ?><div class="rounded-lg bg-green-100 border border-green-300 text-green-800 p-3"><?= h($success) ?></div><?php endif; ?>
<?php if ($error): ?><div class="rounded-lg bg-red-100 border border-red-300 text-red-800 p-3"><?= h($error) ?></div><?php endif; ?>
<div class="flex flex-wrap gap-3"><button type="button" onclick="openModal('packagesModal')" class="rounded-lg bg-indigo-600 hover:bg-indigo-700 text-white px-5 py-3 font-semibold">View Packages Table</button><button type="button" onclick="openModal('chargesModal')" class="rounded-lg bg-amber-600 hover:bg-amber-700 text-white px-5 py-3 font-semibold">View Extra Charges Table</button></div>
<div class="grid lg:grid-cols-2 gap-6">
<section class="bg-white rounded-xl shadow p-5">
<h2 class="text-lg font-bold mb-1">Add extra charge to a customer</h2><p class="text-sm text-slate-500 mb-4">The charge is created with <b>pending</b> status and is collected through the existing customer payment flow.</p>
<form method="post" class="space-y-4">
<input type="hidden" name="csrf_token" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="add_charge">
<div><label class="block text-sm font-medium mb-1">Customer</label><select name="user_id" required class="w-full border rounded-lg p-3 bg-white"><option value="">Select customer</option><?php foreach ($users as $u): ?><option value="<?= (int)$u['id'] ?>"><?= h(trim($u['first_name'].' '.$u['last_name'])) ?> — <?= h($u['phone_number']) ?> (ID: <?= (int)$u['id'] ?>)</option><?php endforeach; ?></select></div>
<div><label class="block text-sm font-medium mb-1">Charge description</label><input name="charge_name" maxlength="150" required placeholder="e.g. Installation fee, Router replacement" class="w-full border rounded-lg p-3"></div>
<div><label class="block text-sm font-medium mb-1">Amount (KES)</label><input name="amount" type="number" min="0.01" step="0.01" required placeholder="500" class="w-full border rounded-lg p-3"></div>
<button class="w-full rounded-lg bg-indigo-600 hover:bg-indigo-700 text-white font-semibold p-3">Add Extra Charge</button>
</form>
</section>
<section class="bg-white rounded-xl shadow p-5" id="package-form">
<h2 class="text-lg font-bold mb-1">Add or edit package</h2><p class="text-sm text-slate-500 mb-4">Package type must match the customer's connection type.</p>
<form method="post" class="space-y-3" id="packageForm">
<input type="hidden" name="csrf_token" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="save_package"><input type="hidden" name="package_id" id="package_id" value="0">
<div><label class="block text-sm font-medium mb-1">Package name</label><input name="package_name" id="package_name" maxlength="100" required class="w-full border rounded-lg p-3" placeholder="e.g. Home 10 Mbps"></div>
<div class="grid grid-cols-2 gap-3"><div><label class="block text-sm font-medium mb-1">Speed</label><input name="speed" id="speed" maxlength="50" required class="w-full border rounded-lg p-3" placeholder="10 Mbps"></div><div><label class="block text-sm font-medium mb-1">Price (KES)</label><input name="price" id="price" type="number" min="0" step="0.01" required class="w-full border rounded-lg p-3" placeholder="1500"></div></div>
<div class="grid grid-cols-2 gap-3"><div><label class="block text-sm font-medium mb-1">Connection type</label><select name="package_type" id="package_type" required class="w-full border rounded-lg p-3"><?php foreach ($connectionTypes as $type): ?><option value="<?= h($type) ?>"><?= h(ucfirst($type)) ?></option><?php endforeach; ?></select></div><div><label class="block text-sm font-medium mb-1">Status</label><select name="status" id="package_status" class="w-full border rounded-lg p-3"><option value="active">Active</option><option value="inactive">Inactive</option></select></div></div>
<div class="flex gap-2"><button id="savePackageBtn" class="flex-1 rounded-lg bg-green-600 hover:bg-green-700 text-white font-semibold p-3">Save Package</button><button type="button" onclick="resetPackageForm()" class="rounded-lg bg-slate-200 hover:bg-slate-300 px-4">Clear</button></div>
</form>
</section>
</div>


<!-- Packages table modal -->
<div id="packagesModal" class="fixed inset-0 z-40 hidden bg-black/50 p-4 overflow-y-auto" role="dialog" aria-modal="true">
 <div class="max-w-5xl mx-auto mt-8 bg-white rounded-xl shadow-xl overflow-hidden"><div class="p-4 flex items-center justify-between border-b"><h2 class="font-bold text-lg">Existing Packages</h2><button type="button" onclick="closeModal('packagesModal')" class="px-3 py-2 rounded bg-slate-200">Close</button></div>
 <div class="overflow-x-auto"><table class="w-full text-sm text-left"><thead class="bg-slate-50"><tr><th class="p-3">Package</th><th class="p-3">Speed</th><th class="p-3">Price</th><th class="p-3">Type</th><th class="p-3">Status</th><th class="p-3">Action</th></tr></thead><tbody>
 <?php if (!$packages): ?><tr><td colspan="6" class="p-5 text-center text-slate-500">No packages found.</td></tr><?php endif; ?>
 <?php foreach ($packages as $p): ?><tr class="border-t package-row" data-package='<?= h(json_encode($p, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)) ?>'><td class="p-3 font-medium"><?= h($p['package_name']) ?></td><td class="p-3"><?= h($p['speed']) ?></td><td class="p-3">KES <?= number_format((float)$p['price'],2) ?></td><td class="p-3"><?= h($p['package_type']) ?></td><td class="p-3"><?= h($p['status']) ?></td><td class="p-3"><button type="button" class="text-indigo-600 font-semibold" onclick="inlineEditPackage(this)">Edit</button></td></tr><?php endforeach; ?>
 </tbody></table></div></div></div>
<!-- Extra charges table modal -->
<div id="chargesModal" class="fixed inset-0 z-40 hidden bg-black/50 p-4 overflow-y-auto" role="dialog" aria-modal="true">
 <div class="max-w-6xl mx-auto mt-8 bg-white rounded-xl shadow-xl overflow-hidden"><div class="p-4 flex items-center justify-between border-b"><h2 class="font-bold text-lg">Existing Extra Charges</h2><button type="button" onclick="closeModal('chargesModal')" class="px-3 py-2 rounded bg-slate-200">Close</button></div>
 <div class="overflow-x-auto"><table class="w-full text-sm text-left"><thead class="bg-slate-50"><tr><th class="p-3">Customer</th><th class="p-3">Phone</th><th class="p-3">Description</th><th class="p-3">Amount</th><th class="p-3">Status</th><th class="p-3">Date</th><th class="p-3">Action</th></tr></thead><tbody>
 <?php if (!$extraCharges): ?><tr><td colspan="7" class="p-5 text-center text-slate-500">No extra charges found.</td></tr><?php endif; ?>
 <?php foreach ($extraCharges as $c): ?><tr class="border-t"><td class="p-3"><?= h(trim($c['first_name'].' '.$c['last_name'])) ?> (ID <?= (int)$c['user_id'] ?>)</td><td class="p-3"><?= h($c['phone_number']) ?></td><td class="p-3"><?= h($c['charge_name']) ?></td><td class="p-3">KES <?= number_format((float)$c['amount'],2) ?></td><td class="p-3"><?= h($c['status']) ?></td><td class="p-3"><?= h($c['created_at']) ?></td><td class="p-3"><?php if ($c['status']==='pending'): ?><div class="flex flex-wrap gap-3"><button type="button" class="text-indigo-600 font-semibold" onclick='editCharge(<?= json_encode($c, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>)'>Edit</button><form method="post" onsubmit="return confirm('Cancel this pending extra charge? It will remain in the table as cancelled.');"><input type="hidden" name="csrf_token" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="cancel_charge"><input type="hidden" name="charge_id" value="<?= (int)$c['id'] ?>"><button class="text-amber-600 font-semibold">Cancel</button></form><form method="post" onsubmit="return confirm('Permanently delete this pending extra charge? This cannot be undone.');"><input type="hidden" name="csrf_token" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="delete_charge"><input type="hidden" name="charge_id" value="<?= (int)$c['id'] ?>"><button class="text-red-600 font-semibold">Delete</button></form></div><?php else: ?><span class="text-slate-400">No actions</span><?php endif; ?></td></tr><?php endforeach; ?>
 </tbody></table></div><p class="p-4 text-xs text-slate-500">Only pending charges can be edited, cancelled, or deleted. Cancel keeps the record as cancelled; Delete permanently removes it.</p></div></div>
<!-- Charge edit modal -->
<div id="chargeEditModal" class="fixed inset-0 z-50 hidden bg-black/60 p-4 overflow-y-auto" role="dialog" aria-modal="true">
 <div class="max-w-lg mx-auto mt-8 bg-white rounded-xl shadow-xl p-5"><div class="flex justify-between items-center mb-4"><h2 class="font-bold text-lg">Edit Extra Charge</h2><button type="button" onclick="closeModal('chargeEditModal')" class="px-3 py-2 rounded bg-slate-200">Close</button></div>
 <form method="post" class="space-y-4"><input type="hidden" name="csrf_token" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="edit_charge"><input type="hidden" name="charge_id" id="edit_charge_id">
 <div><label class="block text-sm font-medium mb-1">Customer</label><select name="user_id" id="edit_charge_user" required class="w-full border rounded-lg p-3"><option value="">Select customer</option><?php foreach ($users as $u): ?><option value="<?= (int)$u['id'] ?>"><?= h(trim($u['first_name'].' '.$u['last_name'])) ?> — <?= h($u['phone_number']) ?> (ID: <?= (int)$u['id'] ?>)</option><?php endforeach; ?></select></div>
 <div><label class="block text-sm font-medium mb-1">Charge description</label><input name="charge_name" id="edit_charge_name" maxlength="255" required class="w-full border rounded-lg p-3"></div><div><label class="block text-sm font-medium mb-1">Amount (KES)</label><input name="amount" id="edit_charge_amount" type="number" min="0.01" step="0.01" required class="w-full border rounded-lg p-3"></div><button class="w-full bg-indigo-600 hover:bg-indigo-700 text-white font-semibold p-3 rounded-lg">Save Changes</button></form></div></div>

</main>
<script>
function openModal(id){document.getElementById(id).classList.remove("hidden");}
function closeModal(id){document.getElementById(id).classList.add("hidden");}
function editCharge(c){document.getElementById("edit_charge_id").value=c.id;document.getElementById("edit_charge_user").value=c.user_id;document.getElementById("edit_charge_name").value=c.charge_name;document.getElementById("edit_charge_amount").value=c.amount;openModal("chargeEditModal");}
function inlineEditPackage(button) {
 const row = button.closest('tr');
 const p = JSON.parse(row.dataset.package);
 row.dataset.original = row.innerHTML;
 row.cells[0].innerHTML = `<input class="border rounded p-2 w-full" maxlength="100" value="${escapeHtml(p.package_name)}">`;
 row.cells[1].innerHTML = `<input class="border rounded p-2 w-full" maxlength="50" value="${escapeHtml(p.speed)}">`;
 row.cells[2].innerHTML = `<input class="border rounded p-2 w-full" type="number" min="0" step="0.01" value="${p.price}">`;
 row.cells[3].innerHTML = `<input class="border rounded p-2 w-full" maxlength="30" value="${escapeHtml(p.package_type)}">`;
 row.cells[4].innerHTML = `<select class="border rounded p-2 w-full"><option value="active">active</option><option value="inactive">inactive</option></select>`;
 row.cells[4].querySelector('select').value = p.status;
 row.cells[5].innerHTML = `<button type="button" class="text-green-700 font-semibold mr-2" onclick="saveInlinePackage(this, ${p.id})">Save</button><button type="button" class="text-slate-600" onclick="cancelInlinePackage(this)">Cancel</button>`;
}
function escapeHtml(value) { return String(value).replace(/[&<>\"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','\"':'&quot;',"'":'&#39;'}[c])); }
function saveInlinePackage(button, id) {
 const row = button.closest('tr'); const cells = row.cells;
 const form = document.createElement('form'); form.method='post';
 const values = {csrf_token: <?= json_encode($csrf) ?>, action:'inline_edit_package', package_id:id, package_name:cells[0].querySelector('input').value, speed:cells[1].querySelector('input').value, price:cells[2].querySelector('input').value, package_type:cells[3].querySelector('input').value, status:cells[4].querySelector('select').value};
 for (const [key,value] of Object.entries(values)) { const input=document.createElement('input'); input.type='hidden'; input.name=key; input.value=value; form.appendChild(input); }
 document.body.appendChild(form); form.submit();
}
function cancelInlinePackage(button) { const row=button.closest('tr'); row.innerHTML=row.dataset.original; }
function resetPackageForm() {
 document.getElementById('packageForm').reset();
 document.getElementById('package_id').value = '0';
 document.getElementById('savePackageBtn').textContent = 'Save Package';
}
</script>
</body></html>
