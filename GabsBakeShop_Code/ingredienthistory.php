<?php
session_start();
include("gabsdb.php"); // Include DB connection

// --- 1. Embedded Access Control ---
// Access Control: Allow Admin and Moderator only
if (!isset($_SESSION['user_ID']) || !in_array($_SESSION['role'], ['Admin', 'Moderator'])) {
    header("Location: welcome.php"); // Lowercase
    exit();
}
$user_id = $_SESSION['user_ID']; // Needed for potential future actions
$user_role = $_SESSION['role'] ?? '';

// --- 2. Embedded Session Message Handling ---
$msg = "";
$error = "";
if (isset($_SESSION['message'])) {
    // Wrap simple messages, assume complex ones already have divs
    if (strpos($_SESSION['message'], 'error') !== false || strpos($_SESSION['message'], '❌') !== false) {
         if (strpos($_SESSION['message'], '<div') === false) { $error = "<div class='message error'>" . htmlspecialchars($_SESSION['message']) . "</div>"; } else { $error = $_SESSION['message']; }
    } else { // *** FIX: Removed stray 'd' from here ***
         if (strpos($_SESSION['message'], '<div') === false) { $msg = "<div class='message success'>" . htmlspecialchars($_SESSION['message']) . "</div>"; } else { $msg = $_SESSION['message']; }
    }
    unset($_SESSION['message']);
}


// --- 3. Page Variables & Navbar Logic ---
$page_title = "Ingredient Audit Report - Gab's Bakeshop";
$current_page = basename($_SERVER['PHP_SELF']);

// Determine which links to show based on user role (Copied from orders.php)
$show_inventory_link = true; // Always true for Admin/Mod
$show_reports_link = true; // Always true for this page
$show_accounts_link = $user_role === 'Admin';
$show_orders_link = true; // Admin/Mod can see orders


// --- SECURE DATE FILTER LOGIC ---
$start_date = $_GET['start_date'] ?? '';
$end_date = $_GET['end_date'] ?? '';
$date_filters_sql = ""; // SQL part
$date_params = [];    // Parameters for binding
$date_types = "";     // Parameter types
$filter_applied = false;

// Ensure $conn is available before using it
if (isset($conn) && $conn instanceof mysqli) {
    if (!empty($start_date) && DateTime::createFromFormat('Y-m-d', $start_date)) {
        $date_filters_sql .= " AND ih.action_date >= ?";
        $date_params[] = $start_date . " 00:00:00";
        $date_types .= "s";
        $filter_applied = true;
    }
    if (!empty($end_date) && DateTime::createFromFormat('Y-m-d', $end_date)) {
        $date_filters_sql .= " AND ih.action_date <= ?";
        $date_params[] = $end_date . " 23:59:59";
        $date_types .= "s";
        $filter_applied = true;
    }
} else {
    // Handle case where DB connection failed earlier
    $error .= " | ❌ Database connection is not available for filtering.";
    $inventory_history = false; // Prevent query execution
}


// --- NEW: Pagination Logic ---
$limit = 50; // Items per page
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
if ($page < 1) $page = 1;
$offset = ($page - 1) * $limit;


// --- Fetch Inventory History ---
// Only proceed if DB connection is valid
if (isset($conn) && $conn instanceof mysqli && !isset($inventory_history)) { // Check if not already set to false
    
    // --- 1. Get TOTAL count for pagination ---
    $sql_where = " WHERE 1=1 {$date_filters_sql}";
    $sql_count = "SELECT COUNT(*) FROM inventory_history ih {$sql_where}";
    $stmt_count = $conn->prepare($sql_count);
    if (!$stmt_count) {
         $error .= " | ❌ Error preparing count query: " . htmlspecialchars($conn->error);
         $total_results = 0;
         $total_pages = 0;
         $inventory_history = false; // Don't try to fetch results
    } else {
        if (!empty($date_params)) {
            $stmt_count->bind_param($date_types, ...$date_params);
        }
        $stmt_count->execute();
        $total_results = $stmt_count->get_result()->fetch_row()[0];
        $total_pages = ceil($total_results / $limit);
        $stmt_count->close();
    }
    // --- END: Pagination Count ---
    
    // --- 2. Get Paginated RESULTS (if count was successful) ---
    if (!isset($inventory_history)) {
        $sql_inventory_history = "
            SELECT
                ih.action_date AS timestamp,
                i.ingredients AS ingredient_name,
                i.type AS ingredient_type,
                ih.action AS activity_type,
                ih.old_stock,
                ih.new_stock,
                (ih.new_stock - ih.old_stock) AS quantity_change,
                a.name AS user_name,
                p.product_name AS produced_product_name
            FROM inventory_history ih
            JOIN ingredients i ON ih.ingredients_ID = i.ingredients_ID
            JOIN accounts a ON ih.user_ID = a.user_ID
            LEFT JOIN products p ON ih.product_ID = p.product_ID
            {$sql_where} -- Inject date filter
            ORDER BY ih.action_date DESC
            LIMIT ? OFFSET ?"; // <-- MODIFIED: Replaced hardcoded limit
        
        $stmt = $conn->prepare($sql_inventory_history);
        
        if (!$stmt) {
             $error .= " | ❌ Error preparing history query: " . htmlspecialchars($conn->error);
             $inventory_history = false;
        } else {
            // Bind date parameters if they exist
            $current_params = $date_params; // Copy date params
            $current_types = $date_types;   // Copy date types
            
            // Add pagination params
            $current_params[] = $limit;
            $current_params[] = $offset;
            $current_types .= "ii";

            $stmt->bind_param($current_types, ...$current_params);
            
            $stmt->execute();
            $inventory_history = $stmt->get_result();
        }
    }

} elseif (!isset($inventory_history)) {
     // Ensure $inventory_history is defined even if DB connection failed
     $inventory_history = false;
     $total_pages = 0; // Ensure pagination doesn't run
}


// Formatting functions (Keep for display)
function format_stock_display($value, $type) {
    $value = (float)$value;
    $unit_label = '';
    $details = '';
    if ($type === 'Dry') {
        $unit_label = 'kg';
    } elseif ($type === 'Wet') {
        $unit_label = 'gal';
    }
     // Format main value with appropriate precision
    return number_format($value, 4) . " " . $unit_label;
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
        .page-content { max-width: 1500px; /* Wider for this report */ width: 95%; margin: 20px auto; background: #fff; padding: 20px; border-radius: 8px; box-shadow: 0 0 10px rgba(0, 0, 0, 0.05); }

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

        /* --- Reports Page Specific Styles --- */
         .sub-nav { margin-bottom: 25px; border-bottom: 2px solid #ccc; padding-bottom: 5px; display: flex; flex-wrap: wrap; gap: 5px;}
         .sub-nav a { display: inline-block; padding: 10px 15px; text-decoration: none; color: #333; font-weight: bold; border-bottom: 3px solid transparent; margin-bottom: -2px; }
         .sub-nav a.active-tab { border-bottom-color: #f2a154; color: #f2a154; }

        /* --- Filter Form Styles --- */
         .filter-form { margin-bottom: 25px; padding: 15px; border: 1px solid #eee; border-radius: 6px; background-color: #f9f9f9; display: flex; flex-wrap: wrap; gap: 15px; align-items: center; }
         .filter-form label { font-weight: bold; margin-right: 5px;}
         .filter-form input[type="date"] { padding: 8px; border: 1px solid #ccc; border-radius: 4px; }
         .filter-form button, .filter-form .btn { padding: 8px 15px; color: white; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; text-decoration: none; font-size: 0.95em;}
         .filter-form button { background-color: #f2a154; }
         .filter-form a.btn { background-color: #6c757d; } /* Grey for reset */


         /* --- Responsive Table Container --- */
        .table-container { overflow-x: auto; -webkit-overflow-scrolling: touch; margin-bottom: 30px;}
        table { width: 100%; border-collapse: collapse; min-width: 900px; /* Adjust min-width */ font-size: 0.9em; } /* Slightly smaller font */
        table, th, td { border: 1px solid #ccc; }
        th, td { padding: 8px 10px; text-align: left; vertical-align: middle; } /* Adjusted padding */
        th { background-color: #f2a154; color: white; text-transform: uppercase; white-space: nowrap; }
        tr:nth-child(even) { background: #f9f9f9; }

        /* Align numeric columns */
         td:nth-child(5), td:nth-child(6), td:nth-child(7) { text-align: right; }
         th:nth-child(5), th:nth-child(6), th:nth-child(7) { text-align: right; }

         /* Change Indicator Colors */
         .change-positive { color: #155724; /* Dark Green */ font-weight: bold; }
         .change-negative { color: #721c24; /* Dark Red */ font-weight: bold; }

        /* --- NEW: Pagination Styles --- */
        .pagination {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 5px;
            margin-top: 25px;
            flex-wrap: wrap;
        }
        .pagination a, .pagination span {
            display: inline-block;
            padding: 8px 12px;
            text-decoration: none;
            color: #333;
            background-color: #f4f4f4;
            border: 1px solid #ccc;
            border-radius: 4px;
            font-weight: bold;
        }
        .pagination a:hover {
            background-color: #e9e9e9;
        }
        .pagination .current {
            background-color: #f2a154;
            color: white;
            border-color: #f2a154;
        }
        .pagination .disabled {
            background-color: #f9f9f9;
            color: #aaa;
            border-color: #ddd;
            cursor: not-allowed;
        }


        /* ****** RESPONSIVE ADJUSTMENTS ****** */
         @media (max-width: 992px) { /* Medium screens / Tablets */
            .page-content { width: 98%; padding: 15px; }
            .navbar a { font-size: 15px; padding: 0 8px; }
            h1 { font-size: 1.6em; } h2 { font-size: 1.4em; }
            th, td { padding: 6px 8px; font-size: 0.85em; } /* Smaller padding/font */
            .logout-link { font-size: 15px; padding: 0 10px; }
            table { min-width: 750px; }
             .sub-nav a { padding: 8px 10px; font-size: 0.95em; }
             .filter-form { gap: 10px; }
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
             .main-nav a.logout-link { display: flex !important; background-color: #c0392b !important; color: white !important; margin-left: 0; border-radius: 0; align-self: stretch; height: auto; min-height: 44px; line-height: initial; padding: 12px 20px; border-bottom: none; font-weight: bold; }
             .main-nav a.logout-link:hover { background-color: #e74c3c !important; }

             h1 { font-size: 1.4em; } h2 { font-size: 1.2em; }
             .sub-nav { justify-content: center;} /* Center tabs */
             .filter-form { flex-direction: column; align-items: stretch; } /* Stack filters */
             .filter-form label { margin-bottom: 5px; }
             .filter-form input[type="date"] { width: 100%; }
             .filter-form button, .filter-form .btn { width: 100%; margin-top: 5px;}

             table { min-width: 600px; } /* Further reduce min-width */
             th, td { padding: 6px; font-size: 0.8em; } /* Even smaller */
        }

         @media (max-width: 480px) { /* Extra small screens */
             body { padding: 0; }
             .page-content { width: 100%; margin: 10px 0 0 0; padding: 10px; border-radius: 0; box-shadow: none; }
             .logo-container { min-width: 140px; padding: 0 10px;}
             .logo-container h1 { font-size: 20px; }
             h1 { font-size: 1.3em; }
             .navbar a { padding: 0 8px;}
             .hamburger { padding: 0 10px;}
             th, td { padding: 5px; font-size: 0.75em; } /* Smallest */
             .sub-nav a { padding: 8px; font-size: 0.9em;}
             table { min-width: 450px; } /* Minimal width */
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
                        // *** FIX: Correct active class logic for reports section ***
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
        <h1>System Reports Dashboard</h1>

         <?php
            // Display messages if any
             if (!empty($msg)) echo $msg; // Assumes $msg is safe or already HTML
             if (!empty($error)) echo $error; // Assumes $error is safe or already HTML
        ?>

        <div class="sub-nav">
             <!-- *** FIX: Correct active tab logic *** -->
            <a href="reports.php" class="<?= ($current_page == 'reports.php') ? 'active-tab' : '' ?>">Sales Reports</a>
            <?php if (in_array($user_role, ['Admin', 'Moderator'])): ?>
                <a href="ingredienthistory.php" class="<?= ($current_page == 'ingredienthistory.php') ? 'active-tab' : '' ?>">Ingredient Audit</a>
                <a href="producthistory.php" class="<?= ($current_page == 'producthistory.php') ? 'active-tab' : '' ?>">Product Audit</a>
            <?php endif; ?>
             <!-- Receipt link visible to Branch too -->
             <a href="receipt.php" class="<?= ($current_page == 'receipt.php') ? 'active-tab' : '' ?>">Delivery Receipts</a>
        </div>

        <?php if (in_array($user_role, ['Admin', 'Moderator'])): ?>
            <h2>Ingredient Inventory History</h2>

             <?php // Filter Form ?>
             <div class="filter-form">
                 <form method="GET" action="ingredienthistory.php">
                     <label for="start_date">Filter by Date Range:</label>
                     <label for="start_date">Start:</label>
                     <input type="date" id="start_date" name="start_date" value="<?= htmlspecialchars($start_date) ?>">
                     <label for="end_date">End:</label>
                     <input type="date" id="end_date" name="end_date" value="<?= htmlspecialchars($end_date) ?>">
                     <button type="submit">Filter</button>
                     <a href="ingredienthistory.php" class="btn">Reset</a>
                 </form>
             </div>
             
            <?php if ($filter_applied): ?>
                <p style="text-align: center; font-weight: bold;">
                    Showing results from <?= htmlspecialchars($start_date) ?> to <?= htmlspecialchars($end_date) ?>.
                </p>
            <?php endif; ?>

             <!-- Responsive Table Container -->
             <div class="table-container">
                 <table>
                     <thead>
                         <tr>
                             <th>Timestamp</th>
                             <th>Ingredient</th>
                             <th>Activity Type</th>
                             <th>Details / Product</th>
                             <th>Old Stock</th>
                             <th>New Stock</th>
                             <th>Change</th>
                             <th>User</th>
                         </tr>
                     </thead>
                     <tbody>
                         <?php if ($inventory_history && $inventory_history->num_rows > 0): ?>
                             <?php while($row = $inventory_history->fetch_assoc()):
                                 $change = $row['quantity_change']; // Use value from DB
                                 $change_class = $change >= 0 ? 'change-positive' : 'change-negative';
                                 $change_sign = $change >= 0 ? '+' : '';
                                 $activity_type_display = htmlspecialchars(str_replace('_', ' ', $row['activity_type']));
                             ?>
                             <tr>
                                 <td><?= htmlspecialchars(date('M d, Y H:i:s', strtotime($row['timestamp']))) ?></td>
                                 <td><?= htmlspecialchars($row['ingredient_name']) ?></td>
                                 <td><?= $activity_type_display ?></td>
                                 <td>
                                     <?php
                                         if (!empty($row['produced_product_name'])) {
                                             echo "Used for: " . htmlspecialchars($row['produced_product_name']);
                                         } else {
                                             echo "N/A"; // Or show activity type again if preferred
                                         }
                                     ?>
                                 </td>
                                 <td><?= format_stock_display($row['old_stock'], $row['ingredient_type']) ?></td>
                                 <td><?= format_stock_display($row['new_stock'], $row['ingredient_type']) ?></td>
                                 <td class="<?= $change_class ?>"><?= $change_sign . format_stock_display(abs($change), $row['ingredient_type']) ?></td>
                                 <td><?= htmlspecialchars($row['user_name']) ?></td>
                             </tr>
                             <?php endwhile; ?>
                         <?php else: ?>
                             <tr><td colspan="8">No ingredient history records found<?php if(!empty($date_params)) echo " for the selected date range"; ?>.</td></tr>
                         <?php endif; ?>
                          <?php if ($stmt ?? null) $stmt->close(); // Close statement if it exists ?>
                     </tbody>
                 </table>
             </div> <!-- /table-container -->
             
            <!-- --- NEW: Pagination Links --- -->
            <div class="pagination">
                <?php
                // --- Build query string for pagination links ---
                $query_params = [];
                if ($filter_applied) {
                    $query_params['start_date'] = $start_date;
                    $query_params['end_date'] = $end_date;
                }
    
                // Previous Button
                if ($page > 1) {
                    $query_params['page'] = $page - 1;
                    echo '<a href="ingredienthistory.php?' . http_build_query($query_params) . '">&laquo; Previous</a>';
                } else {
                    echo '<span class="disabled">&laquo; Previous</span>';
                }
    
                // Page Numbers
                $window = 2;
                for ($i = 1; $i <= $total_pages; $i++) {
                    if ($i == 1 || $i == $total_pages || ($i >= $page - $window && $i <= $page + $window)) {
                        if ($i == $page) {
                            echo '<span class="current">' . $i . '</span>';
                        } else {
                            $query_params['page'] = $i;
                            echo '<a href="ingredienthistory.php?' . http_build_query($query_params) . '">' . $i . '</a>';
                        }
                    } elseif ($i == $page - $window - 1 || $i == $page + $window + 1) {
                        echo '<span>...</span>'; // Add ellipsis
                    }
                }
    
                // Next Button
                if ($page < $total_pages) {
                    $query_params['page'] = $page + 1;
                    echo '<a href="ingredienthistory.php?' . http_build_query($query_params) . '">Next &raquo;</a>';
                } else {
                    echo '<span class="disabled">Next &raquo;</span>';
                }
                ?>
            </div>
            <!-- --- END: Pagination Links --- -->

        <?php else: ?>
            <p>Access denied. Ingredient history is available only for Admin and Moderator roles.</p>
        <?php endif; ?>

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