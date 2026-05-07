<?php
session_start();
include("gabsdb.php"); // Include DB connection (might be needed for future dashboard elements)

// --- 1. Embedded Access Control (from security_utils.php logic) ---
if (!isset($_SESSION['user_ID'])) {
    // Not logged in, redirect to login page
    header("Location: index.php"); // Lowercase confirmed
    exit();
}
// Roles check isn't strictly needed here as all logged-in users can see welcome.
$user_id   = $_SESSION['user_ID'];
$user_name = $_SESSION['name'] ?? 'User'; // Provide default
$user_role = $_SESSION['role'] ?? null; // Get role

// --- 2. Embedded Session Message Handling (from security_utils.php logic) ---
$msg = "";
$error = "";
if (isset($_SESSION['message'])) {
    // Differentiate based on content/class presence
    if (strpos($_SESSION['message'], 'error') !== false || strpos($_SESSION['message'], '❌') !== false) {
        $error = $_SESSION['message'];
    } else {
        $msg = $_SESSION['message']; // Assume success if not error
    }
    unset($_SESSION['message']); // Clear message
}

// --- 3. Page Variables ---
$page_title = "Dashboard - Gab's Bakeshop";
$current_page = basename($_SERVER['PHP_SELF']); // For navbar active state

// Determine which links to show based on user role for the embedded navbar
$show_inventory_link = in_array($user_role, ['Admin', 'Moderator', 'Branch']);
$show_reports_link = in_array($user_role, ['Admin', 'Moderator', 'Branch']);
$show_accounts_link = $user_role === 'Admin'; // Specific name for clarity
$show_orders_link = in_array($user_role, ['Admin', 'Moderator', 'Branch', 'Delivery']);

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
        .page-content { max-width: 1100px; width: 95%; margin: 20px auto; background: #fff; padding: 20px; border-radius: 8px; box-shadow: 0 0 10px rgba(0, 0, 0, 0.05); }

        /* --- Navbar (Copied from orders.php) --- */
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


        /* --- Welcome Page Specific Styles --- */
        .dashboard-content { text-align: center; }
        .user-info { font-size: 1.1em; color: #555; margin-bottom: 25px; }
        .welcome-card { background: #fff; padding: 25px 30px; margin-top: 20px; border-radius: 8px; box-shadow: 0 4px 12px rgba(0, 0, 0, 0.08); text-align: left; border: 1px solid #eee; }
        .welcome-card h2 { color: #f2a154; margin-top: 0; border-bottom: 2px solid #ffdd99; padding-bottom: 10px; font-size: 1.6em; }
        .welcome-card p { line-height: 1.7; color: #444; font-size: 1.05em; }
        .welcome-card hr { border: 0; height: 1px; background: #eee; margin: 25px 0; }
        .welcome-card strong { color: #d88e49; }
        .welcome-card b { font-weight: bold; } /* Ensure <b> tags are bold */

        /* ****** RESPONSIVE ADJUSTMENTS ****** */
         @media (max-width: 992px) { /* Medium screens / Tablets */
            .page-content { width: 98%; padding: 15px; }
            .navbar a { font-size: 15px; padding: 0 8px; }
            h1 { font-size: 1.6em; } h2 { font-size: 1.4em; }
            .welcome-card { padding: 20px; }
            .welcome-card h2 { font-size: 1.4em; }
            .welcome-card p { font-size: 1em; }
            .user-info { font-size: 1em; }
            .logout-link { font-size: 15px; padding: 0 10px; }
        }

        @media (max-width: 768px) { /* Small screens / Mobile */
            .header-bar { flex-wrap: nowrap; }
             .navbar { position: relative; justify-content: space-between; }
             .hamburger { display: block; } /* Show hamburger */
             .logout-link { display: none; } /* Hide desktop logout link */
             /* Dropdown container */
             .main-nav { display: none; /* Hide by default */ position: absolute; top: 100%; left: 0; right: 0; background-color: #ffda63; box-shadow: 0 4px 8px rgba(0,0,0,0.1); flex-direction: column; width: 100%; z-index: 100; border-top: 1px solid rgba(0,0,0,0.1); }
             .main-nav.show-menu { display: flex; } /* Class to show dropdown */
             /* Links inside dropdown */
             .main-nav a { width: 100%; text-align: left; padding: 12px 20px; border-bottom: 1px solid rgba(0, 0, 0, 0.05); height: auto; min-height: 44px; }
             .main-nav a:last-child { border-bottom: none; } /* Remove border from last item (logout) */
             .main-nav a.active { background-color: rgba(255, 255, 255, 0.8); }
             /* Dropdown Logout Link Styling */
             .main-nav a.logout-link {
                 background-color: #c0392b !important; color: white !important;
                 margin-left: 0; border-radius: 0; align-self: stretch;
                 height: auto; min-height: 44px; line-height: initial;
                 padding: 12px 20px; border-bottom: none; font-weight: bold;
             }
             .main-nav a.logout-link:hover { background-color: #e74c3c !important; }

             h1 { font-size: 1.4em; } h2 { font-size: 1.2em; }
             .welcome-card { padding: 15px; }
        }

         @media (max-width: 480px) { /* Extra small screens */
             body { padding: 0; }
             .page-content { width: 100%; margin: 10px 0 0 0; padding: 10px; border-radius: 0; box-shadow: none; }
             .logo-container { min-width: 140px; padding: 0 10px;}
             .logo-container h1 { font-size: 20px; }
             h1 { font-size: 1.3em; }
             .user-info { font-size: 0.9em; margin-bottom: 15px;}
             .welcome-card p { font-size: 0.95em; }
             .navbar a { padding: 0 8px;} /* Further reduce padding */
             .hamburger { padding: 0 10px;} /* Adjust hamburger padding */
        }

    </style>
</head>
<body>
    <!-- ****** EMBEDDED Navbar HTML (Copied from orders.php) ****** -->
    <div class="header-bar">
        <div class="logo-container">
            <h1>Gab <span style="color: #c0392b;">Shawn</span></h1>
        </div>
        <nav class="navbar">
            <!-- Navigation Links Container -->
            <div class="main-nav" id="main-nav-links">
                 <!-- *** FIX: Corrected active class logic for Dashboard *** -->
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

                <?php $settings_active_class = ($current_page == 'settings.php') ? 'active' : ''; ?>
                <a href="settings.php" class="<?= $settings_active_class ?>">Settings</a>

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
        <div class="dashboard-content">
            <h1>Welcome to Gab's Bakeshop System</h1>
            <p class="user-info">
                Logged in as: <strong><?= htmlspecialchars($user_name); ?></strong>
                (Role: <?= htmlspecialchars($user_role ?? 'Unknown') ?>)
            </p>

            <?php
                // Display messages if any
                 if (!empty($msg) && strpos($msg, '<div') === false) { echo "<div class='message success'>" . htmlspecialchars($msg) . "</div>"; } elseif (!empty($msg)) { echo $msg; }
                 if (!empty($error) && strpos($error, '<div') === false) { echo "<div class='message error'>" . htmlspecialchars($error) . "</div>"; } elseif (!empty($error)) { echo $error; }
            ?>

            <div class="welcome-card">
                <h2>System Overview</h2>
                <p>Welcome! Use the navigation bar above to access different sections based on your role.</p>
                <hr>
                <p style="font-style: italic; color: #555;">
                <?php
                if ($user_role === 'Admin') { echo "As an <b>Admin</b>, you have full access to manage inventory, approve/deny orders, generate reports, handle user accounts, and configure system settings."; }
                elseif ($user_role === 'Moderator') { echo "As a <b>Moderator</b>, you can manage inventory, approve or deny pending orders, and view various system reports."; }
                elseif ($user_role === 'Branch') { echo "As a <b>Branch</b> user, you can view product inventory, place new orders for your branch, and view sales reports specific to your location."; }
                elseif ($user_role === 'Delivery') { echo "As a <b>Delivery</b> user, you can view approved orders assigned to you and mark them as delivered after uploading proof."; }
                else { echo "Navigate using the links above to begin managing the system based on your assigned permissions."; }
                ?>
                </p>
            </div>
        </div>
    </div>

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

