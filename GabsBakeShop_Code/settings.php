<?php
session_start();
include("gabsdb.php"); // Assumes $conn is available globally

// --- 1. Embedded Access Control ---
// Ensure $conn is available after include
if (!isset($conn) || !$conn instanceof mysqli) {
    die("Database connection failed or $conn is not a valid mysqli object.");
}

// Access Control: Must be logged in
if (!isset($_SESSION['user_ID'])) {
    header("Location: index.php"); // Redirect to login if not logged in
    exit();
}

$user_id = $_SESSION['user_ID'];
$user_role = $_SESSION['role'] ?? ''; // Use null coalescing

// --- 2. Embedded Session Message Handling ---
$msg = "";
$error = "";
if (isset($_SESSION['message'])) {
    // Basic check, assumes messages are already wrapped in divs or simple strings
    if (strpos($_SESSION['message'], 'error') !== false || strpos($_SESSION['message'], '❌') !== false) {
         if (strpos($_SESSION['message'], '<div') === false) { $error = "<div class='message error'>" . htmlspecialchars($_SESSION['message']) . "</div>"; } else { $error = $_SESSION['message']; }
    } else {
         if (strpos($_SESSION['message'], '<div') === false) { $msg = "<div class='message success'>" . htmlspecialchars($_SESSION['message']) . "</div>"; } else { $msg = $_SESSION['message']; }
    }
    unset($_SESSION['message']);
}

// --- 3. Page Variables & Navbar Logic ---
$page_title = "User Settings - Gab's Bakeshop";
$current_page = basename($_SERVER['PHP_SELF']);

// Determine which links to show based on user role
$show_inventory_link = in_array($user_role, ['Admin', 'Moderator', 'Branch']);
$show_reports_link = in_array($user_role, ['Admin', 'Moderator', 'Branch']);
$show_accounts_link = $user_role === 'Admin';
$show_orders_link = in_array($user_role, ['Admin', 'Moderator', 'Branch', 'Delivery']);
$show_settings_link = true; // This page is always visible if logged in


// --- 4. Fetch current user data ---
// Use prepared statement for security
$fetch_user_sql = "SELECT username, email, name, Location FROM accounts WHERE user_ID = ?";
$stmt_fetch = $conn->prepare($fetch_user_sql);
$user_data = null; // Initialize
if ($stmt_fetch) {
    $stmt_fetch->bind_param("i", $user_id);
    $stmt_fetch->execute();
    $user_result = $stmt_fetch->get_result();
    $user_data = $user_result->fetch_assoc();
    $stmt_fetch->close();
    if (!$user_data) {
        // Handle case where user data couldn't be fetched
        session_unset();
        session_destroy();
        header("Location: index.php");
        exit("User data not found. Please log in again.");
    }
} else {
    $error .= " | ❌ Error preparing user data query: " . htmlspecialchars($conn->error);
}


// --- 5. Handle Profile Update ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_profile'])) {
    $new_name = trim($_POST['new_name']);
    $new_username = trim($_POST['new_username']);
    // Location update depends on role
    $new_location = (in_array($user_role, ['Branch', 'Admin'])) ? trim($_POST['new_location'] ?? '') : ($user_data['Location'] ?? null);

    if (empty($new_name) || empty($new_username)) {
         $error = "<div class='message error'>❌ Display Name and Username cannot be empty.</div>";
    } else {
        $update_sql = "UPDATE accounts SET name = ?, username = ?";
        $params = [$new_name, $new_username];
        $types = "ss";

        if (in_array($user_role, ['Branch', 'Admin'])) {
            $update_sql .= ", Location = ?";
            $params[] = $new_location; // Add location param
            $types .= "s";
        }

        $update_sql .= " WHERE user_ID = ?";
        $params[] = $user_id; // Add user_id param
        $types .= "i";

        $stmt_update = $conn->prepare($update_sql);
        if ($stmt_update) {
            $stmt_update->bind_param($types, ...$params);

            if ($stmt_update->execute()) {
                $msg = "<div class='message success'>✅ Profile details updated successfully! Some changes might require re-login.</div>";
                // Update session variables immediately
                $_SESSION['name'] = $new_name;
                // Re-assign user_data array to reflect changes
                $user_data['name'] = $new_name;
                $user_data['username'] = $new_username;
                if (in_array($user_role, ['Branch', 'Admin'])) {
                    $user_data['Location'] = $new_location;
                }
            } else {
                if ($conn->errno == 1062) {
                     $error = "<div class='message error'>❌ Error updating profile: The username '{$new_username}' is already taken.</div>";
                } else {
                     $error = "<div class='message error'>❌ Error updating profile: " . htmlspecialchars($stmt_update->error) . "</div>";
                }
            }
            $stmt_update->close();
        } else {
            $error = "<div class='message error'>❌ Error preparing profile update: " . htmlspecialchars($conn->error) . "</div>";
        }
    }
}

// --- 6. Handle Password Change (INSECURE: Plain Text) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
    $current_password = $_POST['current_password'] ?? '';
    $new_password = $_POST['new_password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    if (empty($current_password) || empty($new_password) || empty($confirm_password)) {
        $error = "<div class='message error'>❌ All password fields are required.</div>";
    } elseif ($new_password !== $confirm_password) {
        $error = "<div class='message error'>❌ New password and confirmation do not match.</div>";
    } else {
        // 1. Verify current password (Plain Text Check)
        $verify_sql = "SELECT password FROM accounts WHERE user_ID = ?";
        $stmt_v = $conn->prepare($verify_sql);
        $db_password = null; // Changed from $db_hash
        if($stmt_v) {
            $stmt_v->bind_param("i", $user_id);
            $stmt_v->execute();
            $stmt_v->bind_result($db_password);
            $stmt_v->fetch();
            $stmt_v->close();
        } else {
             $error = "<div class='message error'>❌ Error preparing password verification: " . htmlspecialchars($conn->error) . "</div>";
        }

        // ** REVERTED: Use plain text comparison **
        if ($db_password && $current_password === $db_password) {
            // 2. Do NOT hash the new password
            // $new_password_hash = password_hash($new_password, PASSWORD_DEFAULT); // <-- REMOVED

            // 3. Update password in DB
            $update_pass_sql = "UPDATE accounts SET password = ? WHERE user_ID = ?";
            $stmt_p = $conn->prepare($update_pass_sql);
            if ($stmt_p) {
                // ** REVERTED: Bind the PLAIN $new_password **
                $stmt_p->bind_param("si", $new_password, $user_id);
                if ($stmt_p->execute()) {
                    $msg = "<div class='message success'>✅ Password changed successfully!</div>";
                } else {
                    $error = "<div class='message error'>❌ Database error: Could not change password. " . htmlspecialchars($stmt_p->error)."</div>";
                }
                $stmt_p->close();
            } else {
                $error = "<div class='message error'>❌ Error preparing password update: " . htmlspecialchars($conn->error) . "</div>";
            }
        } elseif ($db_password) {
            // Verification failed
             $error = "<div class='message error'>❌ Current password entered is incorrect.</div>";
        }
        // If $db_password is null, error was already set
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <!-- ****** RESPONSIVE: Added Viewport Meta Tag ****** -->
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($page_title) ?></title>
    <style>
        /* --- EMBEDDED Base & Responsive CSS (Copied from orders.php) --- */
        body { font-family: Arial, sans-serif; background: #f7f7f7; margin: 0; color: #333; line-height: 1.6; }
        * { box-sizing: border-box; }
        .page-content { max-width: 1000px; /* Adjusted width for settings page */ width: 95%; margin: 20px auto; background: #fff; padding: 20px; border-radius: 8px; box-shadow: 0 0 10px rgba(0, 0, 0, 0.05); }

        /* --- Navbar --- */
        .header-bar { background-color: #ffc72c; /* Theme Yellow */ display: flex; align-items: stretch; box-shadow: 0 2px 4px rgba(0,0,0,0.1); min-height: 60px; position: relative; }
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

        /* --- Settings Form Styles --- */
        .form-section { border: 1px solid #ddd; padding: 20px; margin-bottom: 25px; border-radius: 6px; background-color: #fcfcfc; }
        .form-section h2 { margin-top: 0; }
        .form-section label { display: block; margin: 10px 0 3px; font-weight: bold; color: #555; }
        .form-section input[type="text"],
        .form-section input[type="password"],
        .form-section input[type="email"],
        .form-section input[type="number"] {
            width: 100%; padding: 10px; margin-top: 3px; border: 1px solid #ccc; border-radius: 4px; box-sizing: border-box; font-size: 1em;
        }
        /* Make email field look disabled */
        .form-section input[readonly] { background-color: #eee; cursor: not-allowed; }
         /* Style specifically for buttons within forms */
        .form-section button { background-color: #f2a154; color: white; padding: 10px 18px; border: none; border-radius: 4px; cursor: pointer; margin-top: 15px; font-weight: bold; font-size: 1em; }
        .form-section button:hover { background-color: #e09245; }


        /* ****** RESPONSIVE ADJUSTMENTS ****** */
         @media (max-width: 992px) { /* Medium screens / Tablets */
            .page-content { width: 98%; padding: 15px; }
            .navbar a { font-size: 15px; padding: 0 8px; }
            h1 { font-size: 1.6em; } h2 { font-size: 1.4em; }
            .logout-link { font-size: 15px; padding: 0 10px; }
            .form-section input[type="text"],
            .form-section input[type="password"],
            .form-section input[type="email"],
            .form-section input[type="number"] { padding: 9px; font-size: 0.95em;}
            .form-section button { padding: 9px 16px; font-size: 0.95em;}
         }

        @media (max-width: 768px) { /* Small screens / Mobile */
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
         }

         @media (max-width: 480px) { /* Extra small screens */
             body { padding: 0; }
             .page-content { width: 100%; margin: 10px 0 0 0; padding: 10px; border-radius: 0; box-shadow: none; }
             .logo-container { min-width: 140px; padding: 0 10px;}
             .logo-container h1 { font-size: 20px; }
             h1 { font-size: 1.3em; }
             .navbar a { padding: 0 8px;}
             .hamburger { padding: 0 10px;}
             .form-section { padding: 15px; }
             .form-section button { width: 100%; } /* Full width buttons */
         }
    </style>
</head>
<body>
    <!-- ****** EMBEDDED Navbar HTML ****** -->
    <div class="header-bar">
        <div class="logo-container">
            <h1>Gab <span style="color: #c0392b;">Shawn</span></h1>
        </div>
        <nav class="navbar">
            <!-- Navigation Links Container -->
            <div class="main-nav" id="main-nav-links">
                <a href="welcome.php" class="<?= ($current_page == 'welcome.php') ? 'active' : '' ?>">Dashboard</a>

                <?php if ($show_inventory_link): ?>
                    <?php
                        $inv_link = ($user_role === 'Branch') ? "productinventory.php" : "inventory.php";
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

                <?php if ($show_settings_link): ?>
                     <?php $settings_active_class = ($current_page == 'settings.php') ? 'active' : ''; ?>
                    <a href="settings.php" class="<?= $settings_active_class ?>">Settings</a>
                <?php endif; ?>

                <!-- Moved Logout Link INSIDE main-nav -->
                <a href="logout.php" class="logout-link">Logout</a>
            </div>

            <!-- Hamburger Button (Visually last on mobile) -->
            <button class="hamburger" id="hamburger-button" aria-label="Toggle navigation menu">
                &#9776; <!-- Hamburger Icon -->
            </button>

        </nav>
    </div>
    <!-- ****** END EMBEDDED Navbar HTML ****** -->

    <div class="page-content">
        <h1>User Settings</h1>

        <?php
            // Display messages (ensure they are wrapped)
             if (!empty($msg) && strpos($msg, '<div') === false) { echo "<div class='message success'>" . htmlspecialchars($msg) . "</div>"; } elseif (!empty($msg)) { echo $msg; }
             if (!empty($error) && strpos($error, '<div') === false) { echo "<div class='message error'>" . htmlspecialchars($error) . "</div>"; } elseif (!empty($error)) { echo $error; }
        ?>

        <div class="form-section">
            <h2>Personal Profile Details</h2>
            <form method="POST" action="settings.php">
                <label for="new_name">Display Name:</label>
                <input type="text" id="new_name" name="new_name" value="<?= htmlspecialchars($user_data['name'] ?? '') ?>" required>

                <label for="new_username">Username:</label>
                <input type="text" id="new_username" name="new_username" value="<?= htmlspecialchars($user_data['username'] ?? '') ?>" required>

                <?php // Email is usually shown but not editable
                if (!empty($user_data['email'])): ?>
                <label for="email">Email:</label>
                <input type="email" id="email" name="email" value="<?= htmlspecialchars($user_data['email'] ?? '') ?>" readonly disabled title="Email cannot be changed here">
                <?php endif; ?>


                <?php if (in_array($user_role, ['Branch', 'Admin'])): // Location only visible/editable for relevant roles ?>
                    <label for="new_location">Location/Branch Name:</label>
                    <input type="text" id="new_location" name="new_location" value="<?= htmlspecialchars($user_data['Location'] ?? '') ?>">
                <?php endif; ?>

                <button type="submit" name="update_profile">Update Profile Details</button>
            </form>
        </div>

        <div class="form-section">
            <h2>Change Password</h2>
             <!-- Removed paragraph about leaving fields blank as it's less relevant for plain text check -->
            <form method="POST" action="settings.php">
                <label for="current_password">Current Password:</label>
                <input type="password" id="current_password" name="current_password" required>

                <label for="new_password">New Password:</label>
                <input type="password" id="new_password" name="new_password" required pattern=".{8,}" title="Password must be at least 8 characters long">

                <label for="confirm_password">Confirm New Password:</label>
                <input type="password" id="confirm_password" name="confirm_password" required>

                <button type="submit" name="change_password">Change Password</button>
            </form>
        </div>
    </div> <!-- /page-content -->

    <!-- ****** EMBEDDED JavaScript for Hamburger Menu ****** -->
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const hamburgerButton = document.getElementById('hamburger-button');
            const navLinks = document.getElementById('main-nav-links');

            if (hamburgerButton && navLinks) {
                hamburgerButton.addEventListener('click', function() {
                    navLinks.classList.toggle('show-menu');
                });
            }
        });
    </script>

</body>
</html>

