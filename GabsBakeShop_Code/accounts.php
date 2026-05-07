<?php
session_start();
include("gabsdb.php"); // Assumes $conn is available globally

// --- 1. Embedded Access Control ---
// Ensure $conn is available after include
if (!isset($conn) || !$conn instanceof mysqli) {
    die("Database connection failed or $conn is not a valid mysqli object.");
}

$user_role_session = $_SESSION['role'] ?? '';

if ($user_role_session !== 'Admin') {
    // Only Admin can access
    header("Location: welcome.php"); // Redirect non-admins
    exit();
}

$user_id = $_SESSION['user_ID']; // Needed for logging potentially

// --- 2. Embedded Session Message Handling ---
$msg = "";
$error = "";
if (isset($_SESSION['message'])) {
    if (strpos($_SESSION['message'], 'error') !== false || strpos($_SESSION['message'], '❌') !== false) {
         if (strpos($_SESSION['message'], '<div') === false) { $error = "<div class='message error'>" . htmlspecialchars($_SESSION['message']) . "</div>"; } else { $error = $_SESSION['message']; }
    } else {
         if (strpos($_SESSION['message'], '<div') === false) { $msg = "<div class='message success'>" . htmlspecialchars($_SESSION['message']) . "</div>"; } else { $msg = $_SESSION['message']; }
    }
    unset($_SESSION['message']);
}


// --- 3. Page Variables & Navbar Logic ---
$page_title = "Account Management - Gab's Bakeshop";
$current_page = basename($_SERVER['PHP_SELF']);

// Determine which links to show based on user role (Admin context)
$show_inventory_link = true; // Admin can see
$show_reports_link = true;   // Admin can see
$show_accounts_link = true;  // Admin can see (this page)
$show_orders_link = true;    // Admin can see
$show_settings_link = in_array($user_role_session, ['Admin', 'Moderator', 'Branch', 'Delivery']); // All roles can see their own settings


// --- Helper function to get Role ID ---
function get_role_id($conn, $role_name) {
    $stmt = $conn->prepare("SELECT role_ID FROM roles WHERE role = ?");
    if(!$stmt) return null; // Handle prepare error
    $stmt->bind_param("s", $role_name);
    $stmt->execute();
    $result = $stmt->get_result();
    $role_id = null;
    if ($row = $result->fetch_assoc()) {
        $role_id = $row['role_ID'];
    }
    $stmt->close();
    return $role_id;
}

// --- ACTION: Create account (WITH PASSWORD HASHING) ---
if (isset($_POST['add_account'])) {
    $username = trim($_POST['username']);
    $password = $_POST['password']; // Get plain password
    $account_role_name = $_POST['role'];
    $location = trim($_POST['location'] ?? '');
    $name = trim($_POST['name'] ?? $username); // Use name field, fallback to username
    $email = trim($_POST['email'] ?? ($username . "@gabs.com")); // Allow optional email, generate if missing

    // ** SECURE: Hash the password **
    if (empty($password)) {
        $_SESSION['message'] = "<div class='message error'>❌ Password cannot be empty.</div>";
    } else {
        $password_hash = password_hash($password, PASSWORD_DEFAULT); // Hash the password

        $conn->begin_transaction();
        try {
            $stmt_acc = $conn->prepare("INSERT INTO accounts (username, password, name, Location, email) VALUES (?, ?, ?, ?, ?)");
            if (!$stmt_acc) throw new Exception("Prepare failed (insert account): " . $conn->error);

            // ** SECURE: Bind the HASHED password **
            $stmt_acc->bind_param("sssss", $username, $password_hash, $name, $location, $email);
            if (!$stmt_acc->execute()) {
                  if ($conn->errno == 1062) {
                      throw new Exception("Username '{$username}' already exists.");
                  } else {
                      throw new Exception("Execute failed (insert account): " . $stmt_acc->error);
                  }
            }
            $new_user_id = $conn->insert_id;
            $stmt_acc->close();

            if (!$new_user_id) {
                throw new Exception("Failed to get new user ID after insert.");
            }

            $role_id = get_role_id($conn, $account_role_name);
            if (!$role_id) {
                throw new Exception("Invalid role selected: '{$account_role_name}'.");
            }

            $stmt_ur = $conn->prepare("INSERT INTO userroles (user_ID, role_ID) VALUES (?, ?)");
            if (!$stmt_ur) throw new Exception("Prepare failed (insert userroles): " . $conn->error);
            $stmt_ur->bind_param("ii", $new_user_id, $role_id);
            if (!$stmt_ur->execute()) {
                throw new Exception("Execute failed (insert userroles): " . $stmt_ur->error);
            }
            $stmt_ur->close();

            $conn->commit();
            $_SESSION['message'] = "<div class='message success'>✅ Account '{$username}' created successfully.</div>";
        } catch (Exception $e) {
            if ($conn->ping()) $conn->rollback();
            $_SESSION['message'] = "<div class='message error'>❌ Error creating account: " . htmlspecialchars($e->getMessage()) . "</div>";
        }
    }
    header("Location: accounts.php");
    exit();
}


// --- ACTION: Update account (WITH PASSWORD HASHING) ---
if (isset($_POST['update_account'])) {
    $id = intval($_POST['user_ID']); // Ensure integer
    $username = trim($_POST['username']);
    $account_role_name = $_POST['role'];
    $location = trim($_POST['location'] ?? '');
    $name = trim($_POST['name'] ?? $username);
    $new_password = $_POST['password'] ?? ''; // Get potential new password

    $conn->begin_transaction();
    try {
        $sql_update_acc = "";
        $types_acc = "";
        $params_acc = [];

        // Conditionally update password if provided
        if (!empty($new_password)) {
             // ** SECURE: Hash the new password **
            $new_password_hash = password_hash($new_password, PASSWORD_DEFAULT);
            $sql_update_acc = "UPDATE accounts SET username=?, password=?, name=?, Location=? WHERE user_ID=?";
            $types_acc = "ssssi";
            $params_acc = [$username, $new_password_hash, $name, $location, $id]; // Use hashed password
        } else {
            // Update without changing password
            $sql_update_acc = "UPDATE accounts SET username=?, name=?, Location=? WHERE user_ID=?";
            $types_acc = "sssi";
            $params_acc = [$username, $name, $location, $id];
        }

        $stmt_acc = $conn->prepare($sql_update_acc);
        if (!$stmt_acc) throw new Exception("Prepare failed (update account): " . $conn->error);
        $stmt_acc->bind_param($types_acc, ...$params_acc);
        if (!$stmt_acc->execute()) {
            if ($conn->errno == 1062) {
                throw new Exception("Username '{$username}' already exists.");
            } else {
                throw new Exception("Execute failed (update account): " . $stmt_acc->error);
            }
        }
        $stmt_acc->close();

        // Update Role (UPSERT logic)
        $new_role_id = get_role_id($conn, $account_role_name);
        if (!$new_role_id) {
            throw new Exception("Invalid role selected: '{$account_role_name}'.");
        }

        $check_ur = $conn->prepare("SELECT user_ID FROM userroles WHERE user_ID = ?");
        if (!$check_ur) throw new Exception("Prepare failed (check userroles): " . $conn->error);
        $check_ur->bind_param("i", $id);
        $check_ur->execute();
        $ur_result = $check_ur->get_result();
        $check_ur->close();

        if ($ur_result->num_rows > 0) {
            $stmt_ur = $conn->prepare("UPDATE userroles SET role_ID = ? WHERE user_ID = ?");
            if (!$stmt_ur) throw new Exception("Prepare failed (update userroles): " . $conn->error);
            $stmt_ur->bind_param("ii", $new_role_id, $id);
        } else {
            $stmt_ur = $conn->prepare("INSERT INTO userroles (user_ID, role_ID) VALUES (?, ?)");
            if (!$stmt_ur) throw new Exception("Prepare failed (insert userroles): " . $conn->error);
            $stmt_ur->bind_param("ii", $id, $new_role_id);
        }
        if (!$stmt_ur->execute()) {
            throw new Exception("Execute failed (update/insert userroles): " . $stmt_ur->error);
        }
        $stmt_ur->close();

        $conn->commit();
        $_SESSION['message'] = "<div class='message success'>✅ Account '{$username}' updated successfully.</div>";
    } catch (Exception $e) {
        if ($conn->ping()) $conn->rollback();
        $_SESSION['message'] = "<div class='message error'>❌ Error updating account: " . htmlspecialchars($e->getMessage()) . "</div>";
    }

    header("Location: accounts.php");
    exit();
}

// --- ACTION: Delete account ---
if (isset($_POST['delete_account'])) {
    $id = intval($_POST['user_ID']); // Ensure integer

    if ($id == 1) {
        $_SESSION['message'] = "<div class='message error'>❌ Cannot delete the main administrator account.</div>";
    } else {
        $conn->begin_transaction();
        try {
            // Delete from userroles first
            $stmt_ur = $conn->prepare("DELETE FROM userroles WHERE user_ID = ?");
            if (!$stmt_ur) throw new Exception("Prepare failed (delete userroles): " . $conn->error);
            $stmt_ur->bind_param("i", $id);
            $stmt_ur->execute();
            $stmt_ur->close();

            // Delete from accounts
            $stmt_acc = $conn->prepare("DELETE FROM accounts WHERE user_ID = ?");
            if (!$stmt_acc) throw new Exception("Prepare failed (delete account): " . $conn->error);
            $stmt_acc->bind_param("i", $id);
            $stmt_acc->execute();

            if ($stmt_acc->affected_rows === 0) {
                throw new Exception("Account not found or already deleted (ID: {$id}).");
            }
            $stmt_acc->close();

            $conn->commit();
            $_SESSION['message'] = "<div class='message success'>✅ Account deleted successfully.</div>";
        } catch (Exception $e) {
            if ($conn->ping()) $conn->rollback();
            $_SESSION['message'] = "<div class='message error'>❌ Error deleting account: " . htmlspecialchars($e->getMessage()) . "</div>";
        }
    }

    header("Location: accounts.php");
    exit();
}

// Fetch all roles for dropdowns
$roles_result = $conn->query("SELECT role FROM roles ORDER BY role_ID");
$roles_list = [];
if ($roles_result) { // Check query success
    while ($role_row = $roles_result->fetch_assoc()) {
        $roles_list[] = $role_row['role'];
    }
    $roles_result->close();
} else {
     $error .= " | ❌ Error fetching roles list: " . htmlspecialchars($conn->error);
}

// Fetch existing accounts for display
$sql_users = "SELECT a.user_ID, a.username, a.name, a.Location, a.email, r.role
            FROM accounts a
            LEFT JOIN userroles ur ON a.user_ID = ur.user_ID
            LEFT JOIN roles r ON ur.role_ID = r.role_ID
            ORDER BY a.name";
$users_result = $conn->query($sql_users);
// Check errors for user list query if needed

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($page_title) ?></title>
    <style>
        /* --- EMBEDDED Base & Responsive CSS --- */
        body { font-family: Arial, sans-serif; background: #f7f7f7; margin: 0; color: #333; line-height: 1.6; }
        * { box-sizing: border-box; }
        .page-content { max-width: 1400px; width: 95%; margin: 20px auto; background: #fff; padding: 20px; border-radius: 8px; box-shadow: 0 0 10px rgba(0, 0, 0, 0.05); }

        /* --- Navbar --- */
        .header-bar { background-color: #ffc72c; display: flex; align-items: stretch; box-shadow: 0 2px 4px rgba(0,0,0,0.1); min-height: 60px; position: relative; }
        .logo-container { background-color: #fff; display: flex; align-items: center; padding: 0 15px; min-width: 180px; flex-shrink: 0; }
        .logo-container h1 { color: #ffc72c; font-size: 24px; margin: 0; white-space: nowrap; }
        .logo-container h1 span { color: #c0392b; }
        .navbar { flex-grow: 1; display: flex; align-items: stretch; padding: 0 10px; }
        .main-nav { display: flex; align-items: stretch; width: 100%; }
        .hamburger { display: none; background: none; border: none; font-size: 24px; cursor: pointer; padding: 0 15px; color: #333; margin-left: auto; align-self: center; }
        .navbar a { color: #333; text-align: center; padding: 0 12px; text-decoration: none; font-size: 16px; display: flex; align-items: center; font-weight: bold; transition: background-color 0.3s; white-space: nowrap; border: none; background: none; }
        .navbar a:hover:not(.logout-link) { background-color: rgba(0, 0, 0, 0.05); }
        .navbar a.active { background-color: #fff; color: #333; }
        .logout-link { margin-left: auto; background-color: #c0392b; color: white !important; padding: 0 15px; border-radius: 4px; align-self: center; height: 38px; line-height: 38px; font-weight: bold; font-size: 16px; text-decoration: none; }
        .logout-link:hover { background-color: #e74c3c; }

        /* --- Headings & Messages --- */
        h1, h2, h3 { color: #333; border-bottom: 1px solid #eee; padding-bottom: 8px; margin-top: 25px; margin-bottom: 15px; }
        h1 { font-size: 1.8em; text-align: center; } h2 { font-size: 1.5em; } h3 { font-size: 1.2em; }
        .message { padding: 12px 15px; margin: 15px 0; border-radius: 5px; border: 1px solid transparent; }
        .message.success { background: #dff0d8; border-color: #d6e9c6; color: #3c763d; }
        .message.error { background: #f2dede; border-color: #ebccd1; color: #a94442; }
        .message.info { background: #d9edf7; border-color: #bce8f1; color: #31708f;}
        .message a { color: inherit; text-decoration: underline; }

        /* --- Table Styles --- */
        .table-container { overflow-x: auto; -webkit-overflow-scrolling: touch; margin-bottom: 30px;}
        table { width: 100%; border-collapse: collapse; font-size: 0.9em; margin-bottom: 20px;}
        table, th, td { border: 1px solid #ccc; }
        th, td { padding: 8px 10px; text-align: left; vertical-align: top; }
        th { background-color: #f2a154; color: white; text-transform: uppercase; white-space: nowrap; }
        tr:nth-child(even) { background: #f9f9f9; }
        .btn { padding: 5px 10px; color: white !important; text-decoration: none; border-radius: 4px; border: none; cursor: pointer; font-weight: bold; display: inline-block; text-align: center; margin: 2px; font-size: 0.9em; }
        .btn:hover { opacity: 0.9; }
        .btn-approve { background-color: #5F8B4C; color: white; border: none; }
        .btn-approve:hover { background-color: #4d7a3c; }
        .btn-deny { background-color: #800000; color: white; border: none; }
        .btn-deny:hover { background-color: #6b0000; }
        button[name='delete_account'] { background: #800000; color: white; border: none; }
        button[name='delete_account']:hover { background: #6b0000; }
        button[name='update_account'] { background: #007bff; color: white; border: none;}
        button[name='update_account']:hover { background: #0056b3; }

        /* --- Form Styles --- */
        input, select, button { padding: 8px; margin: 4px 2px; border: 1px solid #ccc; border-radius: 4px; box-sizing: border-box; font-size: 0.9em; }
        button { cursor: pointer; }
        .add-account-form { border: 1px solid #eee; padding: 20px; border-radius: 6px; background: #f9f9f9; margin-bottom: 30px; }
        .add-account-form label { display: block; margin: 10px 0 3px; font-weight: bold; }
        .add-account-form .input-wrapper { position: relative; width: 100%; }
        .add-account-form .input-wrapper .required-indicator { position: absolute; right: 10px; top: 50%; transform: translateY(-50%); color: #c0392b; font-weight: bold; pointer-events: none; }
        .add-account-form input, .add-account-form select { width: 100%; }
        .add-account-form input.required-field, .add-account-form select.required-field { padding-right: 25px; }
        .add-account-form button { background: #5F8B4C; color: white; border: none; margin-top: 15px; padding: 10px 15px; font-weight: bold; }
        .add-account-form button:hover { background: #4d7a3c; }

        /* Styles for update fields within the table */
        .update-form-fields { display: flex; flex-wrap: wrap; gap: 5px; align-items: center; }
        .update-form-fields input, .update-form-fields select { width: auto; flex-grow: 1; min-width: 100px; }
        .update-form-fields input[name='password'] { min-width: 120px; }
        .update-form-fields button { flex-shrink: 0; }
        .action-cell { min-width: 300px; }
        .action-buttons { display: flex; gap: 5px; justify-content: flex-end; margin-top: 5px; }

        /* --- Modal Styles --- */
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.5); }
        .modal-content { background-color: #fefefe; margin: 5% auto; padding: 30px; border: 1px solid #888; border-radius: 8px; width: 90%; max-width: 600px; position: relative; box-shadow: 0 4px 6px rgba(0,0,0,0.1); }
        .close-modal { color: #aaa; float: right; font-size: 28px; font-weight: bold; line-height: 20px; cursor: pointer; }
        .close-modal:hover, .close-modal:focus { color: #000; text-decoration: none; }
        .modal-content h3 { margin-top: 0; border-bottom: 2px solid #ffc72c; padding-bottom: 10px; }
        
        /* Confirmation Modal Styles */
        .confirm-modal .modal-content { max-width: 400px; text-align: center; }
        .confirm-modal .modal-content h3 { border-bottom: none; margin-bottom: 20px; }
        .confirm-modal .modal-buttons { display: flex; gap: 10px; justify-content: center; margin-top: 25px; }
        .confirm-modal .modal-buttons button { min-width: 100px; padding: 10px 20px; font-size: 1em; font-weight: bold; border-radius: 5px; cursor: pointer; border: none; }
        .confirm-modal .btn-yes { background-color: #5F8B4C; color: white; }
        .confirm-modal .btn-yes:hover { background-color: #4d7a3c; }
        .confirm-modal .btn-no { background-color: #6c757d; color: white; }
        .confirm-modal .btn-no:hover { background-color: #5a6268; }
        
        @media (max-width: 768px) {
            .modal-content { width: 95%; margin: 10% auto; padding: 20px; }
        }
        
        @media (max-width: 480px) {
            .modal-content { width: 98%; margin: 15% auto; padding: 15px; }
        }

        /* ****** RESPONSIVE ADJUSTMENTS ****** */
         @media (max-width: 1200px) {
             table { min-width: 900px; }
             .update-form-fields { flex-direction: column; align-items: stretch; }
             .update-form-fields input, .update-form-fields select, .update-form-fields button { width: 100%; margin-bottom: 5px; }
             .action-cell { min-width: 200px; white-space: normal; }
         }

         @media (max-width: 992px) {
            .page-content { width: 98%; padding: 15px; }
            .navbar a { font-size: 15px; padding: 0 8px; }
            h1 { font-size: 1.6em; } h2 { font-size: 1.4em; }
            th, td { padding: 6px 8px; font-size: 0.85em; }
            .logout-link { font-size: 15px; padding: 0 10px; }
            .add-account-form input, .add-account-form select { font-size: 0.9em; }
            table { min-width: 800px; }
         }

        @media (max-width: 768px) {
            .header-bar { flex-wrap: nowrap; }
             .navbar { position: relative; justify-content: space-between; }
             .hamburger { display: block; }
             .logout-link { display: none; }
             .main-nav { display: none; position: absolute; top: 100%; left: 0; right: 0; background-color: #ffda63; box-shadow: 0 4px 8px rgba(0,0,0,0.1); flex-direction: column; width: 100%; z-index: 100; border-top: 1px solid rgba(0,0,0,0.1); }
             .main-nav.show-menu { display: flex; }
             .main-nav a { width: 100%; text-align: left; padding: 12px 20px; border-bottom: 1px solid rgba(0, 0, 0, 0.05); height: auto; min-height: 44px; }
             .main-nav a:last-child { border-bottom: none; }
             .main-nav a.active { background-color: rgba(255, 255, 255, 0.8); }
             .main-nav a.logout-link { background-color: #c0392b !important; color: white !important; margin-left: 0; border-radius: 0; align-self: stretch; height: auto; min-height: 44px; line-height: initial; padding: 12px 20px; border-bottom: none; font-weight: bold; }
             .main-nav a.logout-link:hover { background-color: #e74c3c !important; }

             h1 { font-size: 1.4em; } h2 { font-size: 1.2em; }
             th, td { padding: 6px; font-size: 0.8em; }
             .add-account-form { padding: 15px; }
             table { min-width: 600px; }
         }

         @media (max-width: 480px) {
             body { padding: 0; }
             .page-content { width: 100%; margin: 10px 0 0 0; padding: 10px; border-radius: 0; box-shadow: none; }
             .logo-container { min-width: 140px; padding: 0 10px;}
             .logo-container h1 { font-size: 20px; }
             h1 { font-size: 1.3em; }
             .navbar a { padding: 0 8px;}
             .hamburger { padding: 0 10px;}
             th, td { padding: 5px; font-size: 0.75em; }
             .add-account-form { padding: 10px; }
             button, .btn { font-size: 0.85em; padding: 6px 10px;}
             table { min-width: 500px; }
             .action-cell { min-width: 150px; }
         }
    </style>
</head>
<body>
    <!-- Navbar -->
    <div class="header-bar">
        <div class="logo-container">
            <h1>Gab <span style="color: #c0392b;">Shawn</span></h1>
        </div>
        <nav class="navbar">
            <div class="main-nav" id="main-nav-links">
                <a href="welcome.php" class="<?= ($current_page == 'welcome.php') ? 'active' : '' ?>">Dashboard</a>

                <?php if ($show_inventory_link): ?>
                    <?php
                        $inv_link = ($user_role_session === 'Branch') ? "productinventory.php" : "inventory.php";
                        $inv_active = (in_array($current_page, ['inventory.php', 'productinventory.php'])) ? 'active' : '';
                    ?>
                    <a href="<?= $inv_link ?>" class="<?= $inv_active ?>">Inventory</a>
                <?php endif; ?>

                <?php if ($show_orders_link): ?>
                     <?php $orders_active_class = ($current_page == 'orders.php') ? 'active' : ''; ?>
                    <a href="orders.php" class="<?= $orders_active_class ?>">Orders</a>
                <?php endif; ?>

                <?php if ($show_reports_link): ?>
                     <?php
                        $is_report_section = in_array($current_page, ['reports.php', 'ingredienthistory.php', 'producthistory.php', 'receipt.php']);
                        $reports_active_class = $is_report_section ? 'active' : '';
                     ?>
                    <a href="reports.php" class="<?= $reports_active_class ?>">Reports</a>
                <?php endif; ?>

                <?php if ($show_accounts_link): ?>
                    <?php $accounts_active_class = ($current_page == 'accounts.php') ? 'active' : ''; ?>
                    <a href="accounts.php" class="<?= $accounts_active_class ?>">Accounts</a>
                <?php endif; ?>

                <?php
                    $settings_active_class = ($current_page == 'settings.php') ? 'active' : ''; ?>
                <a href="settings.php" class="<?= $settings_active_class ?>">Settings</a>

                <a href="logout.php" class="logout-link">Logout</a>
            </div>

            <button class="hamburger" id="hamburger-button" aria-label="Toggle navigation menu">
                &#9776;
            </button>

        </nav>
    </div>

<div class="page-content">
    <h1>Account Management</h1>

    <?php
        if (!empty($msg) && strpos($msg, '<div') === false) { echo "<div class='message success'>" . htmlspecialchars($msg) . "</div>"; } elseif (!empty($msg)) { echo $msg; }
         if (!empty($error) && strpos($error, '<div') === false) { echo "<div class='message error'>" . htmlspecialchars($error) . "</div>"; } elseif (!empty($error)) { echo $error; }
    ?>

    <h3>Existing Accounts</h3>
    
    <!-- Add Account Button -->
    <div style="margin-bottom: 20px;">
        <button id="openAddAccountModal" class="btn btn-approve" style="padding: 10px 20px; font-size: 1em;">
            ➕ Add New Account
        </button>
    </div>

    <!-- Add Account Modal -->
    <div id="addAccountModal" class="modal">
        <div class="modal-content">
            <span class="close-modal">&times;</span>
            <h3 style="margin-top: 0;">Add New Account</h3>
            <form method="POST" action="accounts.php" class="add-account-form" style="border: none; padding: 0; background: transparent;" onsubmit="return confirmAction('add account')">
                <label for="name">Display Name:</label>
                <div class="input-wrapper">
                    <input type="text" id="name" name="name" class="required-field" placeholder="Full Name or Branch Name" required>
                    <span class="required-indicator">*</span>
                </div>

                <label for="username">Username:</label>
                <div class="input-wrapper">
                    <input type="text" id="username" name="username" class="required-field" placeholder="Login Username" required>
                    <span class="required-indicator">*</span>
                </div>

                <label for="password">Password:</label>
                <div class="input-wrapper">
                    <input type="password" id="password" name="password" class="required-field" placeholder="Password" required>
                    <span class="required-indicator">*</span>
                </div>

                <label for="email">Email:</label>
                <input type="email" id="email" name="email" placeholder="user@example.com (Optional)">

                <label for="role">Role:</label>
                <div class="input-wrapper">
                    <select name="role" id="role" class="required-field" required>
                        <option value="">-- Select Role --</option>
                        <?php foreach ($roles_list as $role): ?>
                            <option value="<?= htmlspecialchars($role) ?>"><?= htmlspecialchars($role) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span class="required-indicator">*</span>
                </div>

                <label for="location">Location (for Branches):</label>
                <input type="text" id="location" name="location" placeholder="e.g., Main Office, Downtown Branch">

                <button type="submit" name="add_account">Add Account</button>
            </form>
        </div>
    </div>

    <!-- Responsive Table Container -->
    <div class="table-container">
        <table>
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Username</th>
                    <th>Email</th>
                    <th>Role</th>
                    <th>Location</th>
                    <th class="action-cell">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($users_result && $users_result->num_rows > 0): ?>
                    <?php while ($row = $users_result->fetch_assoc()): ?>
                    <tr>
                        <td><?= htmlspecialchars($row['name']) ?></td>
                        <td><?= htmlspecialchars($row['username']) ?></td>
                        <td><?= htmlspecialchars($row['email'] ?? '') ?></td>
                        <td><?= htmlspecialchars($row['role'] ?? 'N/A') ?></td>
                        <td><?= htmlspecialchars($row['Location'] ?? '') ?></td>
                        <td class="action-cell">
                            <form method='POST' action='accounts.php' onsubmit="return confirmAction(event.submitter.name === 'delete_account' ? 'delete this account' : 'update this account')">
                                <input type='hidden' name='user_ID' value='<?= $row['user_ID'] ?>'>
                                <div class='update-form-fields'>
                                    <input type='text' name='name' value='<?= htmlspecialchars($row['name']) ?>' required placeholder='Name' title="Display Name">
                                    <input type='text' name='username' value='<?= htmlspecialchars($row['username']) ?>' required placeholder='Username' title="Username">
                                    <input type='password' name='password' placeholder='New password (opt)' title="Leave blank to keep current password">
                                    <select name='role' required title="Role">
                                        <?php
                                        foreach ($roles_list as $role) {
                                            $selected = ($row['role'] == $role) ? 'selected' : '';
                                            echo "<option value='" . htmlspecialchars($role) . "' $selected>" . htmlspecialchars($role) . "</option>";
                                        }
                                        ?>
                                    </select>
                                    <input type='text' name='location' value='<?= htmlspecialchars($row['Location'] ?? '') ?>' placeholder='Location' title="Location (for Branches)">
                                </div>
                                <div class='action-buttons'>
                                    <?php if ($row['user_ID'] != 1): ?>
                                        <button type='submit' name='delete_account' class='btn btn-deny' title="Delete Account">Delete</button>
                                    <?php else: ?>
                                        <span style='color: #999; font-size: 0.85em;'>(Cannot Delete)</span>
                                    <?php endif; ?>
                                    <button type='submit' name='update_account' class='btn btn-update' title="Update Account">Update</button>
                                </div>
                            </form>
                        </td>
                    </tr>
                    <?php endwhile; ?>
                 <?php else: ?>
                    <tr><td colspan="6">No accounts found.</td></tr>
                <?php endif; ?>
                 <?php if ($users_result ?? null) $users_result->close(); ?>
            </tbody>
        </table>
    </div>

    <!-- Confirmation Modal -->
    <div id="confirmModal" class="modal confirm-modal">
        <div class="modal-content">
            <h3>Confirm Action</h3>
            <p id="confirmMessage">Are you sure you want to proceed?</p>
            <div class="modal-buttons">
                <button class="btn-yes" id="confirmYes">Yes</button>
                <button class="btn-no" id="confirmNo">No</button>
            </div>
        </div>
    </div>

</div>

<script>
    // Store form reference and submitter for confirmation
    let pendingForm = null;
    let pendingSubmitter = null;
    let isConfirmed = false;

    document.addEventListener('DOMContentLoaded', function() {
        // Hamburger menu functionality
        const hamburgerButton = document.getElementById('hamburger-button');
        const navLinks = document.getElementById('main-nav-links');

        if (hamburgerButton && navLinks) {
            hamburgerButton.addEventListener('click', function() {
                navLinks.classList.toggle('show-menu');
            });
        }

        // Add Account Modal functionality
        const modal = document.getElementById('addAccountModal');
        const openBtn = document.getElementById('openAddAccountModal');
        const closeBtn = document.querySelector('.close-modal');

        if (openBtn && modal) {
            openBtn.addEventListener('click', function() {
                modal.style.display = 'block';
            });
        }

        if (closeBtn && modal) {
            closeBtn.addEventListener('click', function() {
                modal.style.display = 'none';
            });
        }

        if (modal) {
            window.addEventListener('click', function(event) {
                if (event.target === modal) {
                    modal.style.display = 'none';
                }
            });
        }

        // Confirmation Modal functionality
        const confirmModal = document.getElementById('confirmModal');
        const confirmYes = document.getElementById('confirmYes');
        const confirmNo = document.getElementById('confirmNo');

        // Handle all form submissions with confirmation
        document.querySelectorAll('form').forEach(form => {
            form.addEventListener('submit', function(e) {
                // Skip if already confirmed
                if (isConfirmed) {
                    isConfirmed = false;
                    return true;
                }

                // Check if form has onsubmit attribute (our confirmation forms)
                if (this.hasAttribute('onsubmit')) {
                    e.preventDefault();
                    pendingForm = this;
                    pendingSubmitter = e.submitter;
                    
                    // Determine action based on which button was clicked
                    let action = 'proceed';
                    
                    if (e.submitter) {
                        if (e.submitter.name === 'add_account') {
                            action = 'add this account';
                        } else if (e.submitter.name === 'update_account') {
                            action = 'update this account';
                        } else if (e.submitter.name === 'delete_account') {
                            action = 'delete this account';
                        }
                    }
                    
                    const message = document.getElementById('confirmMessage');
                    message.textContent = `Are you sure you want to ${action}?`;
                    confirmModal.style.display = 'block';
                }
            });
        });

        // Yes button - submit the form
        if (confirmYes) {
            confirmYes.addEventListener('click', function() {
                if (pendingForm) {
                    isConfirmed = true;
                    
                    // Create a hidden input for the submitter button name if needed
                    if (pendingSubmitter && pendingSubmitter.name) {
                        const hiddenInput = document.createElement('input');
                        hiddenInput.type = 'hidden';
                        hiddenInput.name = pendingSubmitter.name;
                        hiddenInput.value = pendingSubmitter.value || '1';
                        pendingForm.appendChild(hiddenInput);
                    }
                    
                    pendingForm.submit();
                }
                confirmModal.style.display = 'none';
                pendingForm = null;
                pendingSubmitter = null;
            });
        }

        // No button - cancel
        if (confirmNo) {
            confirmNo.addEventListener('click', function() {
                pendingForm = null;
                pendingSubmitter = null;
                confirmModal.style.display = 'none';
            });
        }

        // Close confirmation modal when clicking outside
        window.addEventListener('click', function(event) {
            if (event.target === confirmModal) {
                pendingForm = null;
                pendingSubmitter = null;
                confirmModal.style.display = 'none';
            }
        });
    });
</script>

</body>
</html>