<?php
session_start();
include("gabsdb.php");

// --- 1. Embedded Access Control ---
// Access Control: ALLOW Admin, Moderator, AND Branch to view reports
if (!isset($_SESSION['user_ID']) || !in_array($_SESSION['role'], ['Admin', 'Moderator', 'Branch'])) {
    header("Location: welcome.php"); // Lowercase
    exit();
}
$user_id = $_SESSION['user_ID']; // Needed for branch filter potentially
$user_role = $_SESSION['role'] ?? '';

// *** NEW: Redirect Branch users directly to their receipts page ***
if ($user_role === 'Branch') {
    header("Location: receipt.php"); // Lowercase and singular
    exit();
}
// *** End of new logic ***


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
$page_title = "Sales Reports - Gab's Bakeshop";
$current_page = basename($_SERVER['PHP_SELF']);

// Determine which links to show based on user role
$show_inventory_link = in_array($user_role, ['Admin', 'Moderator', 'Branch']);
$show_reports_link = true; // Always true for this page
$show_accounts_link = $user_role === 'Admin';
$show_orders_link = true; // All roles accessing reports can also access orders

// --- 4. Date Filtering Logic (NEW) ---
$date_from = $_GET['date_from'] ?? '';
$date_to = $_GET['date_to'] ?? '';

// Variables for Prepared Statements
$date_filter_clause = "";
$params = [];
$types = "";

// Build the date filter and parameters
if (!empty($date_from) && !empty($date_to)) {
    $date_filter_clause = " AND o.order_date BETWEEN ? AND ?";
    $params[] = $date_from; 
    $params[] = $date_to . ' 23:59:59'; // Include the entire end day
    $types .= "ss";
} else if (!empty($date_from)) {
    $date_filter_clause = " AND o.order_date >= ?";
    $params[] = $date_from;
    $types .= "s";
} else if (!empty($date_to)) {
    $date_filter_clause = " AND o.order_date <= ?";
    $params[] = $date_to . ' 23:59:59'; // Include the entire end day
    $types .= "s";
}

// Branch filter is technically obsolete due to redirect, but kept for logic structure
$branch_filter_clause = ""; 
if ($user_role === 'Branch') {
    $branch_filter_clause = " AND a.user_ID = ? ";
    // Rebuild parameters: Branch ID first, then the dates
    array_unshift($params, $user_id);
    $types = "i" . $types;
}
// --- END Date Filtering Logic ---


// --- 1. Fetch Branch/Location Sales Subtotal Report (MODIFIED FOR COST/PROFIT) ---
$sql_branch_sales = "
    SELECT
        a.name AS branch_name,
        a.Location AS branch_location,
        SUM(o.quantity * p.price) AS branch_subtotal,
        SUM(o.quantity * p.Cost) AS branch_total_cost,
        (SUM(o.quantity * p.price) - SUM(o.quantity * p.Cost)) AS branch_total_profit
    FROM orders o
    JOIN products p ON o.product_ID = p.product_ID
    JOIN accounts a ON o.branch_ID = a.user_ID
    WHERE o.status = 'Delivered'
    {$branch_filter_clause}
    {$date_filter_clause}
    GROUP BY a.user_ID, a.name, a.Location
    ORDER BY branch_subtotal DESC";

$stmt_branch = $conn->prepare($sql_branch_sales);
if (!$stmt_branch) {
    $error .= " | ❌ DB Error preparing branch sales query: " . htmlspecialchars($conn->error);
    $branch_sales_report = false;
} else {
    // Bind parameters for Branch ID (if applicable) AND Dates
    if (!empty($params)) {
        // Use call_user_func_array as $params is already an array
        $bind_params = [$types];
        foreach ($params as $key => $value) {
            $bind_params[] = &$params[$key];
        }
        call_user_func_array([$stmt_branch, 'bind_param'], $bind_params);
    }
    
    $stmt_branch->execute();
    $branch_sales_report = $stmt_branch->get_result();
}


// --- 2. Fetch Sales Report by Product (MODIFIED FOR COST/PROFIT) ---
$sales_report = false; // Initialize
if ($user_role !== 'Branch') {
    // Parameters for product report are just the dates (since no branch filter)
    $product_params = $params;
    $product_types = $types;

    // If branch filter was active, we remove the first parameter (user_id)
    if ($user_role === 'Admin' || $user_role === 'Moderator') {
        // If the query was filtered by Branch ID, we remove it for the overall product report
        if (strpos($types, 'i') === 0 && count($params) > 1) {
            $product_types = substr($types, 1);
            $product_params = array_slice($params, 1);
        } else if (strpos($types, 'i') === 0 && count($params) == 1) {
            // Only user_id was set, but no date filters
            $product_types = "";
            $product_params = [];
        } else {
            // Only date filters were set, which is correct for Admin/Mod product view
        }
    }
    
    $sql_sales_report = "
        SELECT
            p.product_name,
            p.Cost AS unit_cost,
            SUM(o.quantity) AS total_quantity_sold,
            SUM(o.quantity * p.price) AS total_sales_value,
            SUM(o.quantity * p.Cost) AS total_cost_of_goods,
            (SUM(o.quantity * p.price) - SUM(o.quantity * p.Cost)) AS total_profit
        FROM orders o
        JOIN products p ON o.product_ID = p.product_ID
        WHERE o.status = 'Delivered'
        {$date_filter_clause}
        GROUP BY p.product_name, p.Cost
        ORDER BY total_sales_value DESC";

     $stmt_product = $conn->prepare($sql_sales_report);
     if (!$stmt_product) {
          $error .= " | ❌ DB Error preparing product sales query: " . htmlspecialchars($conn->error);
     } else {
        // Bind parameters for Dates only
        if (!empty($product_params)) {
             // Use call_user_func_array
             $bind_params_product = [$product_types];
             foreach ($product_params as $key => $value) {
                 $bind_params_product[] = &$product_params[$key];
             }
             call_user_func_array([$stmt_product, 'bind_param'], $bind_params_product);
        }
        
        $stmt_product->execute();
        $sales_report = $stmt_product->get_result();
     }
}


?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($page_title) ?></title>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.5.31/jspdf.plugin.autotable.min.js"></script>
    <style>
        /* --- EMBEDDED Base & Responsive CSS (Copied from orders.php) --- */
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
        h1 { font-size: 1.8em; text-align: center; } 
        h2 { font-size: 1.5em; } 
        h3 { font-size: 1.2em; }
        .message { padding: 12px 15px; margin: 15px 0; border-radius: 5px; border: 1px solid transparent; }
        .message.success { background: #dff0d8; border-color: #d6e9c6; color: #3c763d; }
        .message.error { background: #f2dede; border-color: #ebccd1; color: #a94442; }
        .message.info { background: #d9edf7; border-color: #bce8f1; color: #31708f;}
        .message a { color: inherit; text-decoration: underline; }

        /* --- Reports Page Specific Styles --- */
         .sub-nav { margin-bottom: 25px; border-bottom: 2px solid #ccc; padding-bottom: 5px; display: flex; flex-wrap: wrap; gap: 5px;}
         .sub-nav a { display: inline-block; padding: 10px 15px; text-decoration: none; color: #333; font-weight: bold; border-bottom: 3px solid transparent; margin-bottom: -2px; }
         .sub-nav a.active-tab { border-bottom-color: #f2a154; color: #f2a154; }

         /* --- Responsive Table Container --- */
        .table-container { overflow-x: auto; -webkit-overflow-scrolling: touch; margin-bottom: 30px;}
        table { width: 100%; border-collapse: collapse; min-width: 600px; font-size: 0.95em; }
        table, th, td { border: 1px solid #ccc; }
        th, td { padding: 10px 12px; text-align: left; vertical-align: middle; }
        th { background-color: #f2a154; color: white; text-transform: uppercase; white-space: nowrap; text-align: left; }
        tr:nth-child(even) { background: #f9f9f9; }

         /* Grand Total Row */
        .grand-total-row td { font-weight: bold; background: #ffe6cc; border-top: 2px solid #f2a154; }
        .branch-sales-table .grand-total-row td[colspan="2"],
        .product-sales-table .grand-total-row td[colspan="2"] { 
            text-align: right; padding-right: 15px; 
        }

        /* --- NEW: Specific Table Alignment --- */
        .product-sales-table th:nth-child(2) {
            text-align: center;
         }

        tbody td.col-numeric {
            text-align: center;
        }

        tbody td.col-money {
            text-align: left;
        }

        .branch-sales-table tbody td:first-child,
        .product-sales-table tbody td:first-child {
            text-align: left;
        }

        .branch-sales-table td:nth-child(3),
        .branch-sales-table td:nth-child(4),
        .branch-sales-table td:nth-child(5) {
            text-align: left;
        }

        hr { border: 0; height: 1px; background: #ccc; margin: 30px 0;}

        /* PDF Export Button */
        .pdf-export-btn {
            background-color: #e74c3c;
            color: white !important;
            padding: 10px 20px;
            border: none;
            border-radius: 4px;
            font-weight: bold;
            font-size: 16px;
            cursor: pointer;
            margin: 20px 0;
            display: inline-block;
            transition: background-color 0.3s;
        }
        .pdf-export-btn:hover {
            background-color: #c0392b;
        }
        
        .export-container {
            text-align: center;
            margin: 20px 0;
        }

        /* Hide buttons in print */
        @media print {
            .pdf-export-btn, .no-print { display: none !important; }
        }

        /* ****** RESPONSIVE ADJUSTMENTS ****** */
         @media (max-width: 992px) {
             .page-content { width: 98%; padding: 15px; }
             .navbar a { font-size: 15px; padding: 0 8px; }
             h1 { font-size: 1.6em; } h2 { font-size: 1.4em; }
             th, td { padding: 8px 10px; font-size: 0.9em; }
             .logout-link { font-size: 15px; padding: 0 10px; }
             table { min-width: 500px; }
             .sub-nav a { padding: 8px 10px; font-size: 0.95em; }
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
             .sub-nav { justify-content: center;}
             table { min-width: 400px; }
             th, td { padding: 8px; font-size: 0.85em; }
             .sub-nav a { padding: 8px; font-size: 0.9em;}
        }

         @media (max-width: 480px) {
             body { padding: 0; }
             .page-content { width: 100%; margin: 10px 0 0 0; padding: 10px; border-radius: 0; box-shadow: none; }
             .logo-container { min-width: 140px; padding: 0 10px;}
             .logo-container h1 { font-size: 20px; }
             h1 { font-size: 1.3em; }
             .navbar a { padding: 0 8px;}
             .hamburger { padding: 0 10px;}
             th, td { padding: 6px; font-size: 0.8em; }
             .sub-nav a { padding: 8px; font-size: 0.9em;}
             table { min-width: 300px; }
        }

    </style>
</head>
<body>
    <div class="header-bar">
        <div class="logo-container">
            <h1>Gab <span style="color: #c0392b;">Shawn</span></h1>
        </div>
        <nav class="navbar">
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

                <?php $settings_active_class = ($current_page == 'settings.php') ? 'active' : ''; ?>
                <a href="settings.php" class="<?= $settings_active_class ?>">Settings</a>

                <a href="logout.php" class="logout-link">Logout</a>
            </div>

            <button class="hamburger" id="hamburger-button" aria-label="Toggle navigation menu">
                &#9776;
            </button>

        </nav>
    </div>
    <div class="page-content">
    <h1>System Reports Dashboard</h1>

     <?php
         if (!empty($msg)) echo "<div class='message success'>{$msg}</div>";
         if (!empty($error)) echo "<div class='message error'>{$error}</div>";
    ?>

     <div class="sub-nav">
        <a href="reports.php" class="<?= ($current_page == 'reports.php') ? 'active-tab' : '' ?>">Sales Reports</a>
        <?php if (in_array($user_role, ['Admin', 'Moderator'])): ?>
             <a href="ingredienthistory.php" class="<?= ($current_page == 'ingredienthistory.php') ? 'active-tab' : '' ?>">Ingredient Audit</a>
             <a href="producthistory.php" class="<?= ($current_page == 'producthistory.php') ? 'active-tab' : '' ?>">Product Audit</a>
        <?php endif; ?>
         <a href="receipt.php" class="<?= ($current_page == 'receipt.php') ? 'active-tab' : '' ?>">Delivery Receipts</a>
    </div>

    <h2>Date Filter</h2>
    <form method="GET" action="reports.php" class="sub-nav no-print" style="border-bottom: 1px solid #eee; margin-bottom: 15px; padding-bottom: 10px; gap: 15px; justify-content: flex-start;">
        <div style="display: flex; flex-direction: column; flex-grow: 0; min-width: 150px;">
            <label for="date_from" style="font-weight: bold; margin-bottom: 5px; color: #333; font-size: 0.95em;">Date From:</label>
            <input type="date" id="date_from" name="date_from" value="<?= htmlspecialchars($date_from) ?>" 
                 style="padding: 8px; border: 1px solid #ccc; border-radius: 4px; font-size: 0.9em;">
        </div>
        
        <div style="display: flex; flex-direction: column; flex-grow: 0; min-width: 150px;">
            <label for="date_to" style="font-weight: bold; margin-bottom: 5px; color: #333; font-size: 0.95em;">Date To:</label>
            <input type="date" id="date_to" name="date_to" value="<?= htmlspecialchars($date_to) ?>" 
                 style="padding: 8px; border: 1px solid #ccc; border-radius: 4px; font-size: 0.9em;">
        </div>
        
        <div style="display: flex; align-items: flex-end; gap: 10px;">
            <button type="submit" class="logout-link" 
                 style="margin-left: 0; background-color: #f2a154 !important; color: white !important; height: 38px; line-height: 18px; padding: 10px 15px; align-self: flex-end; border: none;">Apply Filter</button>
            
            <button type="reset" onclick="window.location.href='reports.php';" class="logout-link" 
                 style="margin-left: 0; background-color: #ddd !important; color: #333 !important; height: 38px; line-height: 18px; padding: 10px 15px; align-self: flex-end; border: none;">Reset</button>
        </div>
    </form>

    <div class="export-container no-print">
        <button onclick="exportToPDF()" class="pdf-export-btn">📄 Export to PDF</button>
    </div>

    <h2>Branch Sales Subtotals</h2>
    <p style="text-align: center;">
    <?php if (!empty($date_from) || !empty($date_to)): ?>
        <strong>Filter Applied:</strong> Showing sales from <strong><?= htmlspecialchars($date_from ?: 'start of time') ?></strong> to <strong><?= htmlspecialchars($date_to ?: 'today') ?></strong>.
    <?php endif; ?>
    </p>
    <div class="table-container">
        <table class="branch-sales-table" id="branchSalesTable">
            <thead>
                <tr>
                    <th>Branch Name</th>
                    <th>Location</th>
                    <th>Total Sales</th>
                    <th>Total Cost (COGS)</th>
                    <th>Total Income (Profit)</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($branch_sales_report && $branch_sales_report->num_rows > 0): ?>
                    <?php 
                    $grand_total_branch = 0; 
                    $grand_total_branch_cost = 0;
                    $grand_total_branch_profit = 0;
                    ?>
                    <?php while($row = $branch_sales_report->fetch_assoc()): ?>
                    <?php 
                        $grand_total_branch += $row['branch_subtotal']; 
                        $grand_total_branch_cost += $row['branch_total_cost'];
                        $grand_total_branch_profit += $row['branch_total_profit'];
                    ?>
                    <tr>
                        <td><?= htmlspecialchars($row['branch_name']) ?></td>
                        <td><?= htmlspecialchars($row['branch_location'] ?? 'N/A') ?></td>
                        <td class="col-money">₱<?= number_format($row['branch_subtotal'], 2) ?></td>
                        <td class="col-money">₱<?= number_format($row['branch_total_cost'], 2) ?></td>
                        <td class="col-money" style="font-weight:bold; <?= $row['branch_total_profit'] < 0 ? 'color:red;' : 'color:green;' ?>">₱<?= number_format($row['branch_total_profit'], 2) ?></td>
                    </tr>
                    <?php endwhile; ?>
                    <tr class="grand-total-row">
                        <td colspan="2">GRAND TOTAL (ALL BRANCHES SHOWN):</td>
                        <td class="col-money">₱<?= number_format($grand_total_branch, 2) ?></td>
                        <td class="col-money">₱<?= number_format($grand_total_branch_cost, 2) ?></td>
                        <td class="col-money" style="font-weight:bold; <?= $grand_total_branch_profit < 0 ? 'color:red;' : 'color:green;' ?>">₱<?= number_format($grand_total_branch_profit, 2) ?></td>
                    </tr>
                <?php else: ?>
                    <tr><td colspan="5">No delivered sales records found.</td></tr>
                <?php endif; ?>
                 <?php if($stmt_branch) $stmt_branch->close(); ?>
            </tbody>
        </table>
    </div>

    <hr>

    <?php
    if (in_array($user_role, ['Admin', 'Moderator'])): ?>
    <h2>Sales Report by Product</h2>
    <p style="text-align: center;">
    <?php if (!empty($date_from) || !empty($date_to)): ?>
        <strong>Filter Applied:</strong> Showing sales from <strong><?= htmlspecialchars($date_from ?: 'start of time') ?></strong> to <strong><?= htmlspecialchars($date_to ?: 'today') ?></strong>.
    <?php endif; ?>
    </p>
    
    <div class="table-container">
        <table class="product-sales-table" id="productSalesTable">
            <thead>
                <tr>
                    <th>Product</th>
                    <th>Units Sold</th>
                    <th>Unit Cost</th>
                    <th>Total Cost (COGS)</th>
                    <th>Total Sales Value</th>
                    <th>Total Income (Profit)</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($sales_report && $sales_report->num_rows > 0): ?>
                    <?php 
                    $grand_total_product = 0; 
                    $grand_total_cost = 0;
                    $grand_total_profit = 0;
                    ?>
                    <?php while($row = $sales_report->fetch_assoc()): ?>
                    <?php 
                        $grand_total_product += $row['total_sales_value']; 
                        $grand_total_cost += $row['total_cost_of_goods'];
                        $grand_total_profit += $row['total_profit'];
                    ?>
                    <tr>
                        <td><?= htmlspecialchars($row['product_name']) ?></td>
                        <td class="col-numeric"><?= number_format($row['total_quantity_sold']) ?></td>
                        <td class="col-money">₱<?= number_format($row['unit_cost'], 2) ?></td>
                        <td class="col-money">₱<?= number_format($row['total_cost_of_goods'], 2) ?></td>
                        <td class="col-money">₱<?= number_format($row['total_sales_value'], 2) ?></td>
                        <td class="col-money" style="font-weight:bold; <?= $row['total_profit'] < 0 ? 'color:red;' : 'color:green;' ?>">₱<?= number_format($row['total_profit'], 2) ?></td>
                    </tr>
                    <?php endwhile; ?>
                    <tr class="grand-total-row">
                        <td colspan="2">GRAND TOTAL (ALL PRODUCTS):</td>
                        <td class="col-money">---</td>
                        <td class="col-money">₱<?= number_format($grand_total_cost, 2) ?></td>
                        <td class="col-money">₱<?= number_format($grand_total_product, 2) ?></td>
                        <td class="col-money" style="font-weight:bold; <?= $grand_total_profit < 0 ? 'color:red;' : 'color:green;' ?>">₱<?= number_format($grand_total_profit, 2) ?></td>
                    </tr>
                <?php else: ?>
                    <tr><td colspan="6">No delivered sales records found for any product.</td></tr>
                <?php endif; ?>
                 <?php if($stmt_product ?? null) $stmt_product->close(); ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>

</div> 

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

    function exportToPDF() {
        const { jsPDF } = window.jspdf;
        const doc = new jsPDF('l', 'mm', 'a4'); // Landscape orientation
        
        // Get date filter info
        const dateFrom = '<?= htmlspecialchars($date_from ?: "start of time") ?>';
        const dateTo = '<?= htmlspecialchars($date_to ?: "today") ?>';
        
        // Add header
        doc.setFontSize(18);
        doc.setTextColor(40);
        doc.text("Gab's Bakeshop - Sales Report", 148, 15, { align: 'center' });
        
        doc.setFontSize(11);
        doc.text(`Report Period: ${dateFrom} to ${dateTo}`, 148, 22, { align: 'center' });
        doc.text(`Generated: ${new Date().toLocaleString()}`, 148, 28, { align: 'center' });
        
        let yPosition = 35;
        
        // Branch Sales Table
        const branchTable = document.getElementById('branchSalesTable');
        if (branchTable) {
            doc.setFontSize(14);
            doc.setTextColor(40);
            doc.text('Branch Sales Subtotals', 14, yPosition);
            yPosition += 5;
            
            const branchRows = [];
            const tbody = branchTable.querySelector('tbody');
            const rows = tbody.querySelectorAll('tr');
            
            rows.forEach(row => {
                const cells = row.querySelectorAll('td');
                if (cells.length > 0) {
                    const rowData = Array.from(cells).map(cell => {
                        // Remove peso sign and preserve the text
                        return cell.textContent.trim();
                    });
                    branchRows.push(rowData);
                }
            });
            
            doc.autoTable({
                startY: yPosition,
                head: [['Branch Name', 'Location', 'Total Sales', 'Total Cost (COGS)', 'Total Income (Profit)']],
                body: branchRows,
                theme: 'striped',
                headStyles: { fillColor: [242, 161, 84], textColor: 255, fontStyle: 'bold' },
                styles: { fontSize: 9, cellPadding: 3 },
                columnStyles: {
                    0: { cellWidth: 45 },
                    1: { cellWidth: 45 },
                    2: { cellWidth: 35, halign: 'right' },
                    3: { cellWidth: 40, halign: 'right' },
                    4: { cellWidth: 40, halign: 'right' }
                },
                didParseCell: function(data) {
                    // Style the grand total row
                    if (data.row.index === branchRows.length - 1 && data.row.raw[0].includes('GRAND TOTAL')) {
                        data.cell.styles.fillColor = [255, 230, 204];
                        data.cell.styles.fontStyle = 'bold';
                    }
                }
            });
            
            yPosition = doc.lastAutoTable.finalY + 15;
        }
        
        // Product Sales Table (if exists)
        const productTable = document.getElementById('productSalesTable');
        if (productTable) {
            doc.setFontSize(14);
            doc.setTextColor(40);
            doc.text('Sales Report by Product', 14, yPosition);
            yPosition += 5;
            
            const productRows = [];
            const tbody = productTable.querySelector('tbody');
            const rows = tbody.querySelectorAll('tr');
            
            rows.forEach(row => {
                const cells = row.querySelectorAll('td');
                if (cells.length > 0) {
                    const rowData = Array.from(cells).map(cell => {
                        return cell.textContent.trim();
                    });
                    productRows.push(rowData);
                }
            });
            
            doc.autoTable({
                startY: yPosition,
                head: [['Product', 'Units Sold', 'Unit Cost', 'Total Cost (COGS)', 'Total Sales Value', 'Total Income (Profit)']],
                body: productRows,
                theme: 'striped',
                headStyles: { fillColor: [242, 161, 84], textColor: 255, fontStyle: 'bold' },
                styles: { fontSize: 9, cellPadding: 3 },
                columnStyles: {
                    0: { cellWidth: 55 },
                    1: { cellWidth: 25, halign: 'center' },
                    2: { cellWidth: 30, halign: 'right' },
                    3: { cellWidth: 35, halign: 'right' },
                    4: { cellWidth: 35, halign: 'right' },
                    5: { cellWidth: 35, halign: 'right' }
                },
                didParseCell: function(data) {
                    // Style the grand total row
                    if (data.row.index === productRows.length - 1 && data.row.raw[0].includes('GRAND TOTAL')) {
                        data.cell.styles.fillColor = [255, 230, 204];
                        data.cell.styles.fontStyle = 'bold';
                    }
                }
            });
        }
        
        // Save the PDF
        const filename = `Sales_Report_${dateFrom}_to_${dateTo}_${new Date().getTime()}.pdf`;
        doc.save(filename);
    }
</script>

</body>
</html>