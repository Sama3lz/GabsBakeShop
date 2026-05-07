<?php
session_start();
include("gabsdb.php");

// --- CSV EXPORT HANDLER (Must be before any HTML output) ---
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    // Security check
    if (!isset($_SESSION['role']) || !in_array($_SESSION['role'], ['Admin', 'Moderator', 'Branch'])) {
        header("HTTP/1.1 403 Forbidden");
        exit('Access Denied');
    }

    // Get filter and search parameters
    $filter = $_GET['filter'] ?? 'all';
    $search = $_GET['search'] ?? '';

    $sql_params = [];
    $sql_types = "";
    $sql_where = [];

    if ($filter === 'wet') {
        $sql_where[] = "type = ?";
        $sql_params[] = 'Wet';
        $sql_types .= 's';
    } elseif ($filter === 'dry') {
        $sql_where[] = "type = ?";
        $sql_params[] = 'Dry';
        $sql_types .= 's';
    }

    if (!empty($search)) {
        $sql_where[] = "ingredients LIKE ?";
        $sql_params[] = '%' . $search . '%';
        $sql_types .= 's';
    }

    $sql = "SELECT ingredients, stock, type FROM ingredients";
    if (!empty($sql_where)) {
        $sql .= " WHERE " . implode(" AND ", $sql_where);
    }
    $sql .= " ORDER BY ingredients";

    $stmt = $conn->prepare($sql);
    if ($stmt) {
        if (!empty($sql_params)) {
            $stmt->bind_param($sql_types, ...$sql_params);
        }
        $stmt->execute();
        $result = $stmt->get_result();

        // Set headers for CSV download
        $filename = "ingredients_export_" . date('Y-m-d_His') . ".csv";
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');

        // Create output stream
        $output = fopen('php://output', 'w');

        // Add BOM for proper Excel UTF-8 support
        fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));

        // CSV Headers
        if ($filter === 'dry') {
            fputcsv($output, ['Ingredient Name', 'Stock (Kilos)', 'Stock (Grams)', 'Stock (Milligrams)', 'Type']);
        } elseif ($filter === 'wet') {
            fputcsv($output, ['Ingredient Name', 'Stock (Gallons)', 'Stock (Liters)', 'Stock (Milliliters)', 'Type']);
        } else {
            fputcsv($output, ['Ingredient Name', 'Stock', 'Unit', 'Type']);
        }

        // Data rows
        while ($row = $result->fetch_assoc()) {
            if ($filter === 'dry') {
                $kg = $row['stock'];
                $g = $kg * 1000;
                $mg = $g * 1000;
                fputcsv($output, [
                    $row['ingredients'],
                    number_format($kg, 3, '.', ''),
                    number_format($g, 2, '.', ''),
                    number_format($mg, 0, '.', ''),
                    $row['type']
                ]);
            } elseif ($filter === 'wet') {
                $gal = $row['stock'];
                $l = $gal * 3.78541;
                $ml = $l * 1000;
                fputcsv($output, [
                    $row['ingredients'],
                    number_format($gal, 3, '.', ''),
                    number_format($l, 2, '.', ''),
                    number_format($ml, 0, '.', ''),
                    $row['type']
                ]);
            } else {
                $unit = ($row['type'] === 'Dry') ? 'kg' : 'gal';
                fputcsv($output, [
                    $row['ingredients'],
                    number_format($row['stock'], 3, '.', ''),
                    $unit,
                    $row['type']
                ]);
            }
        }

        fclose($output);
        $stmt->close();
        exit();
    } else {
        header("HTTP/1.1 500 Internal Server Error");
        exit('Export failed');
    }
}
// --- END CSV EXPORT HANDLER ---

// --- AJAX Handler for Ingredient Autocomplete ---
if (isset($_GET['fetch_ingredients_json'])) {
    if (!isset($conn) || !$conn instanceof mysqli) {
        header("HTTP/1.1 500 Internal Server Error");
        echo json_encode(['error' => 'Database connection failed.']);
        exit();
    }
    if (!isset($_SESSION['role']) || !in_array($_SESSION['role'], ['Admin', 'Moderator', 'Branch'])) {
         header("HTTP/1.1 403 Forbidden");
         echo json_encode(['error' => 'Access Denied.']);
         exit();
    }

    header('Content-Type: application/json');
    $result = $conn->query("SELECT ingredients FROM ingredients ORDER BY ingredients");
    $ingredients = [];
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $ingredients[] = $row['ingredients'];
        }
        $result->close();
    }
    echo json_encode($ingredients);
    exit();
}

// --- NEW: AJAX Handler for fetching live ingredient data ---
if (isset($_GET['action']) && $_GET['action'] === 'fetch_ingredients') {
    if (!isset($_SESSION['role']) || !in_array($_SESSION['role'], ['Admin', 'Moderator', 'Branch'])) {
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Unauthorized']);
        exit();
    }
    
    $filter = $_GET['filter'] ?? 'all';
    $search = $_GET['search'] ?? '';
    
    $sql_params = [];
    $sql_types = "";
    $sql_where = [];

    if ($filter === 'wet') {
        $sql_where[] = "type = ?";
        $sql_params[] = 'Wet';
        $sql_types .= 's';
    } elseif ($filter === 'dry') {
        $sql_where[] = "type = ?";
        $sql_params[] = 'Dry';
        $sql_types .= 's';
    }

    if (!empty($search)) {
        $sql_where[] = "ingredients LIKE ?";
        $sql_params[] = '%' . $search . '%';
        $sql_types .= 's';
    }

    $sql = "SELECT * FROM ingredients";
    if (!empty($sql_where)) {
        $sql .= " WHERE " . implode(" AND ", $sql_where);
    }
    $sql .= " ORDER BY ingredients";

    $stmt = $conn->prepare($sql);
    $ingredients = [];
    
    if ($stmt) {
        if (!empty($sql_params)) {
            $stmt->bind_param($sql_types, ...$sql_params);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        
        while ($row = $result->fetch_assoc()) {
            $ingredients[] = $row;
        }
        $stmt->close();
    }
    
    header('Content-Type: application/json');
    echo json_encode([
        'ingredients' => $ingredients,
        'current_time' => date('Y-m-d H:i:s')
    ]);
    exit();
}

// --- Access Control ---
if (!isset($_SESSION['user_ID']) || !in_array($_SESSION['role'], ['Admin', 'Moderator', 'Branch'])) {
    header("Location: welcome.php");
    exit();
}
$user_id = $_SESSION['user_ID'];
$user_role = $_SESSION['role'] ?? '';

// --- Session Message Handling ---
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

// --- Page Variables ---
$page_title = "Inventory - Ingredients";
$current_page = basename($_SERVER['PHP_SELF']);
$show_inventory_link = true;
$show_reports_link = in_array($user_role, ['Admin', 'Moderator', 'Branch']);
$show_accounts_link = $user_role === 'Admin';
$show_orders_link = true;

// --- Unit Conversion Functions ---
function get_dry_conversions($kilos) {
    $grams = $kilos * 1000;
    $milligrams = $grams * 1000;
    return ['kg' => $kilos, 'g' => $grams, 'mg' => $milligrams];
}
function get_wet_conversions($gallons) {
    $liters = $gallons * 3.78541;
    $milliliters = $liters * 1000;
    return ['gal' => $gallons, 'l' => $liters, 'ml' => $milliliters];
}

// --- INGREDIENT CRUD OPERATIONS ---
if ($user_role === 'Admin' || $user_role === 'Moderator') {
    if (isset($_POST['update_ingredient'])) {
        $iid = intval($_POST['ingredients_ID']);
        $newStock = floatval($_POST['stock']);

        $old_stock_res = $conn->query("SELECT stock FROM ingredients WHERE ingredients_ID = $iid");
        $old_stock = ($old_stock_res && $old_stock_res->num_rows > 0) ? $old_stock_res->fetch_assoc()['stock'] : 0;

        $stmt = $conn->prepare("UPDATE ingredients SET stock=? WHERE ingredients_ID=?");
        if ($stmt) {
            $stmt->bind_param("di", $newStock, $iid);
            if ($stmt->execute()) {
                $action_str = "Stock Update";
                $action_date = date('Y-m-d H:i:s');
                $log_stmt = $conn->prepare("INSERT INTO inventory_history (ingredients_ID, product_ID, user_ID, `action`, old_stock, new_stock, action_date) VALUES (?, 0, ?, ?, ?, ?, ?)");
                if ($log_stmt) {
                    $log_stmt->bind_param("iisdds", $iid, $user_id, $action_str, $old_stock, $newStock, $action_date);
                    $log_stmt->execute();
                    $log_stmt->close();
                }
                $_SESSION['message'] = "✅ Ingredient stock updated successfully.";
            } else {
                $_SESSION['message'] = "❌ Error updating stock: " . htmlspecialchars($stmt->error);
            }
            $stmt->close();
        }
        header("Location: " . $_SERVER['REQUEST_URI']); exit();
    }
}

if ($user_role === 'Admin') {
    if (isset($_POST['add_ingredient'])) {
        $name = trim($_POST['ingredient_name']);
        $stock = floatval($_POST['stock']);
        $type = $_POST['type'];

        if (!in_array($type, ['Dry', 'Wet'])) {
             $_SESSION['message'] = "❌ Invalid ingredient type selected.";
        } else {
            $stmt = $conn->prepare("INSERT INTO ingredients (ingredients, stock, type) VALUES (?, ?, ?)");
            if ($stmt) {
                $stmt->bind_param("sds", $name, $stock, $type);
                if ($stmt->execute()) {
                     $new_iid = $conn->insert_id;
                     if ($stock > 0) {
                         $action_str = "Initial Stock";
                         $action_date = date('Y-m-d H:i:s');
                         $log_stmt = $conn->prepare("INSERT INTO inventory_history (ingredients_ID, product_ID, user_ID, `action`, old_stock, new_stock, action_date) VALUES (?, 0, ?, ?, 0, ?, ?)");
                         if ($log_stmt) {
                             $log_stmt->bind_param("iisds", $new_iid, $user_id, $action_str, $stock, $action_date);
                             $log_stmt->execute();
                             $log_stmt->close();
                         }
                     }
                    $_SESSION['message'] = "✅ Ingredient added successfully.";
                } else {
                    if ($conn->errno == 1062) {
                         $_SESSION['message'] = "❌ Error: Ingredient '{$name}' already exists.";
                    } else {
                         $_SESSION['message'] = "❌ Error adding ingredient: " . htmlspecialchars($stmt->error);
                    }
                }
                $stmt->close();
            }
        }
        header("Location: inventory.php"); exit();
    }

    if (isset($_POST['delete_ingredient'])) {
        $iid = intval($_POST['ingredients_ID']);
        $conn->begin_transaction();
        try {
            $check = $conn->prepare("SELECT COUNT(*) FROM product_ingredients WHERE ingredient_ID=?");
            if (!$check) throw new Exception("Prepare failed: ".$conn->error);
            $check->bind_param("i", $iid);
            $check->execute();
            $check->bind_result($count);
            $check->fetch();
            $check->close();
            if ($count > 0) {
                throw new Exception("Cannot delete: Ingredient is part of $count recipe(s).");
            }

            $del_hist = $conn->prepare("DELETE FROM inventory_history WHERE ingredients_ID = ?");
            if ($del_hist) {
                $del_hist->bind_param("i", $iid);
                $del_hist->execute();
                $del_hist->close();
            }

            $stmt = $conn->prepare("DELETE FROM ingredients WHERE ingredients_ID=?");
            if (!$stmt) throw new Exception("Prepare failed: ".$conn->error);
            $stmt->bind_param("i", $iid);
            $stmt->execute();
             if ($stmt->affected_rows === 0) {
                 throw new Exception("Ingredient not found.");
             }
            $stmt->close();

            $conn->commit();
            $_SESSION['message'] = "✅ Ingredient deleted.";
        } catch (Exception $e) {
            if ($conn->ping()) $conn->rollback();
            $_SESSION['message'] = "❌ " . htmlspecialchars($e->getMessage());
        }
        header("Location: inventory.php"); exit();
    }
}

// --- Fetch Data ---
$filter = $_GET['filter'] ?? 'all';
$search = $_GET['search'] ?? '';

$sql_params = [];
$sql_types = "";
$sql_where = [];

if ($filter === 'wet') {
    $sql_where[] = "type = ?";
    $sql_params[] = 'Wet';
    $sql_types .= 's';
} elseif ($filter === 'dry') {
    $sql_where[] = "type = ?";
    $sql_params[] = 'Dry';
    $sql_types .= 's';
}

if (!empty($search)) {
    $sql_where[] = "ingredients LIKE ?";
    $sql_params[] = '%' . $search . '%';
    $sql_types .= 's';
}

$sql = "SELECT * FROM ingredients";
if (!empty($sql_where)) {
    $sql .= " WHERE " . implode(" AND ", $sql_where);
}
$sql .= " ORDER BY ingredients";

$stmt_results = $conn->prepare($sql);
if ($stmt_results) {
    if (!empty($sql_params)) {
        $stmt_results->bind_param($sql_types, ...$sql_params);
    }
    $stmt_results->execute();
    $ingredients_result = $stmt_results->get_result();
} else {
    $error .= "Error: " . $conn->error;
    $ingredients_result = false;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($page_title) ?></title>
    <style>
        body { font-family: Arial, sans-serif; background: #f7f7f7; margin: 0; color: #333; line-height: 1.6; }
        * { box-sizing: border-box; }
        .page-content { max-width: 1400px; width: 95%; margin: 20px auto; background: #fff; padding: 20px; border-radius: 8px; box-shadow: 0 0 10px rgba(0, 0, 0, 0.05); }

        /* Modal Styles */
        .modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background-color: rgba(0, 0, 0, 0.5); z-index: 1000; }
        .modal-overlay.active { display: flex; align-items: center; justify-content: center; }
        .modal-content { background: white; padding: 30px; border-radius: 8px; max-width: 400px; width: 90%; box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1); }
        .modal-content h3 { margin: 0 0 20px 0; font-size: 1.3em; text-align: center; color: #333; border: none; padding: 0; }
        .modal-content p { text-align: center; margin-bottom: 25px; color: #666; }
        .modal-buttons { display: flex; gap: 10px; justify-content: center; }
        .modal-buttons button { padding: 10px 30px; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; font-size: 1em; }
        .modal-buttons .btn-yes { background-color: #5F8B4C; color: white; }
        .modal-buttons .btn-yes:hover { background-color: #4d7a3c; }
        .modal-buttons .btn-no { background-color: #6c757d; color: white; }
        .modal-buttons .btn-no:hover { background-color: #5a6268; }

        .header-bar { background-color: #ffc72c; display: flex; align-items: stretch; box-shadow: 0 2px 4px rgba(0,0,0,0.1); min-height: 60px; position: relative; }
        .logo-container { background-color: #fff; display: flex; align-items: center; padding: 0 15px; min-width: 180px; flex-shrink: 0; }
        .logo-container h1 { color: #ffc72c; font-size: 24px; margin: 0; white-space: nowrap; }
        .logo-container h1 span { color: #c0392b; }
        .navbar { flex-grow: 1; display: flex; align-items: stretch; padding: 0 10px; }
        .main-nav { display: flex; align-items: stretch; width: 100%; }
        .hamburger { display: none; background: none; border: none; font-size: 24px; cursor: pointer; padding: 0 15px; color: #333; margin-left: auto; align-self: center; }
        .navbar a { color: #333; text-align: center; padding: 0 12px; text-decoration: none; font-size: 16px; display: flex; align-items: center; font-weight: bold; transition: background-color 0.3s; white-space: nowrap; }
        .navbar a:hover:not(.logout-link) { background-color: rgba(0, 0, 0, 0.05); }
        .navbar a.active { background-color: #fff; color: #333; }
        .logout-link { margin-left: auto; background-color: #c0392b; color: white !important; padding: 0 15px; border-radius: 4px; align-self: center; height: 38px; line-height: 38px; font-weight: bold; font-size: 16px; text-decoration: none; }
        .logout-link:hover { background-color: #e74c3c; }

        h1, h2, h3 { color: #333; border-bottom: 1px solid #eee; padding-bottom: 8px; margin-top: 25px; margin-bottom: 15px; }
        h1 { font-size: 1.8em; } h2 { font-size: 1.5em; } h3 { font-size: 1.2em; }
        .message { padding: 12px 15px; margin: 15px 0; border-radius: 5px; border: 1px solid transparent; }
        .message.success { background: #dff0d8; border-color: #d6e9c6; color: #3c763d; }
        .message.error { background: #f2dede; border-color: #ebccd1; color: #a94442; }

        .sub-nav { margin-bottom: 20px; border-bottom: 2px solid #ccc; padding-bottom: 5px;}
        .sub-nav a { display: inline-block; padding: 10px 15px; text-decoration: none; color: #333; font-weight: bold; border-bottom: 3px solid transparent; margin-bottom: -2px; }
        .sub-nav a.active-tab { border-bottom-color: #f2a154; color: #f2a154; }

        .add-ingredient-form { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; margin-bottom: 25px; padding: 15px; background: #f9f9f9; border: 1px solid #eee; border-radius: 6px; }
        .add-ingredient-form > div { flex: 1 1 180px; display: flex; flex-direction: column; }
        .add-ingredient-form label { font-weight: bold; margin-bottom: 5px; font-size: 0.9em; }
        .add-ingredient-form input, .add-ingredient-form select { padding: 8px 10px; border: 1px solid #ccc; border-radius: 4px; width: 100%; }
        .add-ingredient-form button { padding: 8px 15px; background-color: #5F8B4C; color: white; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; height: 37px; }
        .add-ingredient-form button:hover { background-color: #4d7a3c; }

        .search-export-bar { margin-bottom: 20px; padding: 15px; background: #f9f9f9; border: 1px solid #eee; border-radius: 6px; display: flex; gap: 10px; align-items: flex-end; flex-wrap: wrap; }
        .search-export-bar > div { flex-grow: 1; min-width: 200px; }
        .search-export-bar label { font-weight: bold; margin-bottom: 5px; font-size: 0.9em; display: block; }
        .search-export-bar input[type="text"] { width: 100%; padding: 8px 10px; border: 1px solid #ccc; border-radius: 4px; }
        .search-export-bar button, .search-export-bar a.btn { padding: 8px 15px; color: white; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; height: 37px; text-decoration: none; display: inline-flex; align-items: center; justify-content: center; gap: 5px; }
        .search-export-bar button { background-color: #f2a154; }
        .search-export-bar button:hover { background-color: #e08a2e; }
        .search-export-bar a.btn-reset { background-color: #6c757d; }
        .search-export-bar a.btn-reset:hover { background-color: #5a6268; }
        .search-export-bar a.btn-export { background-color: #28a745; }
        .search-export-bar a.btn-export:hover { background-color: #218838; }

        .filter-nav { margin-bottom: 20px; padding: 10px 0; border-bottom: 1px solid #eee;}
        .filter-nav h3 { border: none; margin: 0 0 10px 0; padding: 0; font-size: 1.1em;}
        .filter-nav label { margin-right: 20px; cursor: pointer; }

        .table-container { overflow-x: auto; -webkit-overflow-scrolling: touch; margin-bottom: 20px;}
        table { width: 100%; border-collapse: collapse; min-width: 800px; }
        table, th, td { border: 1px solid #ccc; }
        th, td { padding: 10px 12px; text-align: center; vertical-align: middle; }
        th { background-color: #f2a154; color: white; white-space: nowrap; }
        tr:nth-child(even) { background: #f9f9f9; }
        td:first-child { text-align: left; }

        .action-cell { min-width: 220px; }
        .action-cell input[type="number"] { width: calc(100% - 90px); padding: 6px 8px; margin-right: 5px; }
        .action-cell button { width: 80px; padding: 6px 10px; font-size: 0.9em; border: none; color: white; cursor: pointer; border-radius: 3px; font-weight: bold;}
        button[name='delete_ingredient'] { background-color: #800000; }
        button[name='delete_ingredient']:hover { background-color: #6b0000; }
        button[name='update_ingredient'] { background-color: #007bff; }
        button[name='update_ingredient']:hover { background-color: #0056b3; }

        @media (max-width: 768px) {
            .header-bar { flex-wrap: nowrap; }
            .navbar { position: relative; }
            .hamburger { display: block; }
            .logout-link { display: none; }
            .main-nav { display: none; position: absolute; top: 100%; left: 0; right: 0; background-color: #ffda63; flex-direction: column; width: 100%; z-index: 100; }
            .main-nav.show-menu { display: flex; }
            .main-nav a { width: 100%; padding: 12px 20px; }
            .main-nav a.logout-link { display:flex !important; background-color: #c0392b !important; margin-left: 0; border-radius: 0; }
            
            .add-ingredient-form { flex-direction: column; }
            .add-ingredient-form button { width: 100%; }
            .search-export-bar { flex-direction: column; }
            .search-export-bar button, .search-export-bar a.btn { width: 100%; }
        }
    </style>
</head>
<body>
    <div class="header-bar">
        <div class="logo-container">
            <h1>Gab <span>Shawn</span></h1>
        </div>
        <nav class="navbar">
            <div class="main-nav" id="main-nav-links">
                <a href="welcome.php">Dashboard</a>
                <?php if ($show_inventory_link): ?>
                    <a href="<?= ($user_role === 'Branch') ? 'productinventory.php' : 'inventory.php' ?>" class="active">Inventory</a>
                <?php endif; ?>
                <?php if ($show_orders_link): ?>
                    <a href="orders.php">Orders</a>
                <?php endif; ?>
                <?php if ($show_reports_link): ?>
                    <a href="reports.php">Reports</a>
                <?php endif; ?>
                <?php if ($show_accounts_link): ?>
                    <a href="accounts.php">Accounts</a>
                <?php endif; ?>
                <a href="settings.php">Settings</a>
                <a href="logout.php" class="logout-link">Logout</a>
            </div>
            <button class="hamburger" id="hamburger-button">&#9776;</button>
        </nav>
    </div>

<div class="page-content">
    <h1>Inventory Management</h1>
    
    <?php
        if (!empty($msg)) echo $msg;
        if (!empty($error)) echo $error;
    ?>

    <div class="sub-nav">
        <a href="inventory.php" class="active-tab">Ingredients</a>
        <a href="productinventory.php">Supply</a>
    </div>

    <h2>Ingredients</h2>

    <?php if($user_role === 'Admin'): ?>
    <h3>Add New Ingredient</h3>
    <form method="post" class="add-ingredient-form" id="addIngredientForm" onsubmit="event.preventDefault(); openModal('addModal', this);">
        <div>
            <label for="ing_name">Name:</label>
            <input type="text" id="ing_name" name="ingredient_name" placeholder="Ingredient Name" required>
        </div>
        <div>
            <label for="ing_stock">Initial Stock:</label>
            <input type="number" id="ing_stock" step="any" name="stock" min="0" value="0" required>
        </div>
         <div>
            <label for="ing_type">Type:</label>
            <select name="type" id="ing_type" required>
                <option value="">-- Select --</option>
                <option value="Dry">Dry (Kilos)</option>
                <option value="Wet">Wet (Gallons)</option>
            </select>
        </div>
        <div>
             <label>&nbsp;</label>
             <button type="submit" name="add_ingredient">Add Ingredient</button>
        </div>
    </form>
    <?php endif; ?>

    <!-- Search and Export Bar -->
    <form method="GET" class="search-export-bar">
        <div>
            <label for="search_box">Search Ingredient:</label>
            <input type="text" id="search_box" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="e.g. Flour..." list="ingredient-list">
            <datalist id="ingredient-list"></datalist>
        </div>
        <input type="hidden" name="filter" value="<?= htmlspecialchars($filter) ?>">
        <button type="submit">Search</button>
        <a href="inventory.php?filter=<?= htmlspecialchars($filter) ?>" class="btn btn-reset">↺ Reset</a>
        <a href="?export=csv&filter=<?= htmlspecialchars($filter) ?>&search=<?= htmlspecialchars($search) ?>" class="btn btn-export">Export to CSV</a>
    </form>

    <div class="filter-nav">
        <h3>Filter by Type</h3>
        <form method="get">
            <input type="hidden" name="search" value="<?= htmlspecialchars($search) ?>">
            <label><input type="radio" name="filter" value="all" onchange="this.form.submit()" <?= ($filter === 'all') ? 'checked' : '' ?>> All</label>
            <label><input type="radio" name="filter" value="dry" onchange="this.form.submit()" <?= ($filter === 'dry') ? 'checked' : '' ?>> Dry</label>
            <label><input type="radio" name="filter" value="wet" onchange="this.form.submit()" <?= ($filter === 'wet') ? 'checked' : '' ?>> Wet</label>
        </form>
    </div>

    <div class="table-container">
        <table id="ingredients-table">
            <thead>
                <tr>
                    <th rowspan="2">Name</th>
                    <th colspan="<?= ($filter === 'all') ? 2 : 3 ?>">Current Stock</th>
                    <th rowspan="2">Update Stock</th>
                    <?php if($user_role === 'Admin'): ?><th rowspan="2">Delete</th><?php endif; ?>
                </tr>
                <tr>
                    <?php if ($filter === 'dry'): ?>
                        <th>Kilos (kg)</th><th>Grams (g)</th><th>Milligrams (mg)</th>
                    <?php elseif ($filter === 'wet'): ?>
                        <th>Gallons (gal)</th><th>Liters (L)</th><th>Milliliters (ml)</th>
                    <?php else: ?>
                        <th>Kilos (kg)</th><th>Gallons (gal)</th>
                    <?php endif; ?>
                </tr>
            </thead>
            <tbody id="ingredients-tbody">
            <?php if ($ingredients_result && $ingredients_result->num_rows > 0): ?>
                <?php while($row = $ingredients_result->fetch_assoc()): ?>
                <tr data-ingredient-id="<?= $row['ingredients_ID'] ?>">
                    <td><?= htmlspecialchars($row['ingredients']) ?></td>
                    <?php if ($filter === 'dry'): ?>
                        <?php $u = get_dry_conversions($row['stock']); ?>
                        <td><?= number_format($u['kg'], 3) ?></td>
                        <td><?= number_format($u['g'], 2) ?></td>
                        <td><?= number_format($u['mg'], 0) ?></td>
                    <?php elseif ($filter === 'wet'): ?>
                        <?php $u = get_wet_conversions($row['stock']); ?>
                        <td><?= number_format($u['gal'], 3) ?></td>
                        <td><?= number_format($u['l'], 2) ?></td>
                        <td><?= number_format($u['ml'], 0) ?></td>
                    <?php else: ?>
                        <td><?= ($row['type'] === 'Dry') ? number_format($row['stock'], 3) : '---' ?></td>
                        <td><?= ($row['type'] === 'Wet') ? number_format($row['stock'], 3) : '---' ?></td>
                    <?php endif; ?>

                    <td class="action-cell">
                        <?php if($user_role === 'Admin' || $user_role === 'Moderator'): ?>
                        <form method="post" action="inventory.php?filter=<?= htmlspecialchars($filter) ?>&search=<?= htmlspecialchars($search) ?>" onsubmit="event.preventDefault(); openModal('updateModal', this);">
                            <input type="hidden" name="ingredients_ID" value="<?= $row['ingredients_ID'] ?>">
                            <input type="number" step="any" name="stock" value="<?= floatval($row['stock']) ?>" min="0" required>
                            <button name="update_ingredient">Update</button>
                        </form>
                        <?php else: ?>
                        <span>View Only</span>
                        <?php endif; ?>
                    </td>
                    <?php if($user_role === 'Admin'): ?>
                    <td class="action-cell">
                        <form method="post" onsubmit="event.preventDefault(); document.getElementById('deleteModalText').textContent = 'Are you sure you want to delete <?= htmlspecialchars(addslashes($row['ingredients'])) ?>? This cannot be undone!'; openModal('deleteModal', this);">
                            <input type="hidden" name="ingredients_ID" value="<?= $row['ingredients_ID'] ?>">
                            <button name="delete_ingredient">Delete</button>
                        </form>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endwhile; ?>
             <?php else: ?>
                <tr id="no-ingredients-row"><td colspan="<?= ($user_role === 'Admin') ? ($filter === 'all' ? 5 : 6) : ($filter === 'all' ? 4 : 5) ?>">No ingredients found<?php if(!empty($search)) echo " matching '" . htmlspecialchars($search) . "'"; ?>.</td></tr>
            <?php endif; ?>
             <?php if ($stmt_results ?? null) $stmt_results->close(); ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Modal for Add Ingredient -->
<div class="modal-overlay" id="addModal">
    <div class="modal-content">
        <h3>Confirm Action</h3>
        <p>Are you sure you want to add this ingredient?</p>
        <div class="modal-buttons">
            <button class="btn-yes" onclick="confirmAddIngredient()">Yes</button>
            <button class="btn-no" onclick="closeModal('addModal')">No</button>
        </div>
    </div>
</div>

<!-- Modal for Update Stock -->
<div class="modal-overlay" id="updateModal">
    <div class="modal-content">
        <h3>Confirm Action</h3>
        <p>Are you sure you want to update this stock?</p>
        <div class="modal-buttons">
            <button class="btn-yes" onclick="confirmUpdate()">Yes</button>
            <button class="btn-no" onclick="closeModal('updateModal')">No</button>
        </div>
    </div>
</div>

<!-- Modal for Delete Ingredient -->
<div class="modal-overlay" id="deleteModal">
    <div class="modal-content">
        <h3>Confirm Action</h3>
        <p id="deleteModalText">Are you sure you want to delete this ingredient?</p>
        <div class="modal-buttons">
            <button class="btn-yes" onclick="confirmDelete()">Yes</button>
            <button class="btn-no" onclick="closeModal('deleteModal')">No</button>
        </div>
    </div>
</div>

<script>
    // Modal handling
    let pendingForm = null;
    
    function openModal(modalId, form = null) {
        // Check if form is already confirmed (to prevent re-opening modal on submit)
        if (form && form.getAttribute('data-confirmed') === 'true') {
            return;
        }
        pendingForm = form;
        document.getElementById(modalId).classList.add('active');
    }
    
    function closeModal(modalId) {
        document.getElementById(modalId).classList.remove('active');
        pendingForm = null;
    }
    
    function confirmAddIngredient() {
        if (pendingForm) {
            // Create hidden input for the submit button
            const submitInput = document.createElement('input');
            submitInput.type = 'hidden';
            submitInput.name = 'add_ingredient';
            submitInput.value = '1';
            pendingForm.appendChild(submitInput);
            
            // Submit the original form with a flag to skip modal
            pendingForm.setAttribute('data-confirmed', 'true');
            pendingForm.submit();
        }
    }
    
    function confirmUpdate() {
        if (pendingForm) {
            // Create hidden input for the submit button
            const submitInput = document.createElement('input');
            submitInput.type = 'hidden';
            submitInput.name = 'update_ingredient';
            submitInput.value = '1';
            pendingForm.appendChild(submitInput);
            
            // Submit the original form with a flag to skip modal
            pendingForm.setAttribute('data-confirmed', 'true');
            pendingForm.submit();
        }
    }
    
    function confirmDelete() {
        if (pendingForm) {
            // Create hidden input for the submit button
            const submitInput = document.createElement('input');
            submitInput.type = 'hidden';
            submitInput.name = 'delete_ingredient';
            submitInput.value = '1';
            pendingForm.appendChild(submitInput);
            
            // Submit the original form with a flag to skip modal
            pendingForm.setAttribute('data-confirmed', 'true');
            pendingForm.submit();
        }
    }
    
    // Auto-update functionality
    let updateCheckInterval = null;
    const userRole = '<?= $user_role ?>';
    const currentFilter = '<?= $filter ?>';
    const currentSearch = '<?= htmlspecialchars($search, ENT_QUOTES) ?>';
    
    function fetchAndUpdateIngredients() {
        const params = new URLSearchParams({
            action: 'fetch_ingredients',
            filter: currentFilter,
            search: currentSearch
        });
        
        fetch(`inventory.php?${params}`)
            .then(response => response.json())
            .then(data => {
                if (data.error) {
                    console.error('Error:', data.error);
                    return;
                }
                
                updateIngredientsDisplay(data.ingredients);
            })
            .catch(error => {
                console.error('Error fetching ingredients:', error);
            });
    }
    
    function updateIngredientsDisplay(ingredients) {
        const tbody = document.getElementById('ingredients-tbody');
        if (!tbody) return;
        
        if (ingredients.length === 0) {
            const colSpan = (userRole === 'Admin') ? (currentFilter === 'all' ? 5 : 6) : (currentFilter === 'all' ? 4 : 5);
            tbody.innerHTML = `<tr id="no-ingredients-row"><td colspan="${colSpan}">No ingredients found${currentSearch ? ` matching '${escapeHtml(currentSearch)}'` : ''}.</td></tr>`;
            return;
        }
        
        // Build HTML for all ingredients
        let html = '';
        ingredients.forEach(ingredient => {
            html += buildIngredientRow(ingredient);
        });
        
        // Only update if content changed
        if (tbody.innerHTML !== html) {
            tbody.innerHTML = html;
            attachFormListeners();
        }
    }
    
    function buildIngredientRow(ingredient) {
        let stockCells = '';
        
        if (currentFilter === 'dry') {
            const kg = parseFloat(ingredient.stock);
            const g = kg * 1000;
            const mg = g * 1000;
            stockCells = `
                <td>${formatNumber(kg, 3)}</td>
                <td>${formatNumber(g, 2)}</td>
                <td>${formatNumber(mg, 0)}</td>
            `;
        } else if (currentFilter === 'wet') {
            const gal = parseFloat(ingredient.stock);
            const l = gal * 3.78541;
            const ml = l * 1000;
            stockCells = `
                <td>${formatNumber(gal, 3)}</td>
                <td>${formatNumber(l, 2)}</td>
                <td>${formatNumber(ml, 0)}</td>
            `;
        } else {
            const isDry = ingredient.type === 'Dry';
            stockCells = `
                <td>${isDry ? formatNumber(parseFloat(ingredient.stock), 3) : '---'}</td>
                <td>${!isDry ? formatNumber(parseFloat(ingredient.stock), 3) : '---'}</td>
            `;
        }
        
        let actionCell = '';
        if (userRole === 'Admin' || userRole === 'Moderator') {
            actionCell = `
                <form method="post" action="inventory.php?filter=${escapeHtml(currentFilter)}&search=${escapeHtml(currentSearch)}" onsubmit="event.preventDefault(); openModal('updateModal', this);">
                    <input type="hidden" name="ingredients_ID" value="${ingredient.ingredients_ID}">
                    <input type="number" step="any" name="stock" value="${parseFloat(ingredient.stock)}" min="0" required>
                    <button name="update_ingredient">Update</button>
                </form>
            `;
        } else {
            actionCell = '<span>View Only</span>';
        }
        
        let deleteCell = '';
        if (userRole === 'Admin') {
            deleteCell = `
                <td class="action-cell">
                    <form method="post" onsubmit="event.preventDefault(); document.getElementById('deleteModalText').textContent = 'Are you sure you want to delete ${escapeHtml(ingredient.ingredients)}? This cannot be undone!'; openModal('deleteModal', this);">
                        <input type="hidden" name="ingredients_ID" value="${ingredient.ingredients_ID}">
                        <button name="delete_ingredient">Delete</button>
                    </form>
                </td>
            `;
        }
        
        return `
            <tr data-ingredient-id="${ingredient.ingredients_ID}">
                <td>${escapeHtml(ingredient.ingredients)}</td>
                ${stockCells}
                <td class="action-cell">${actionCell}</td>
                ${deleteCell}
            </tr>
        `;
    }
    
    function formatNumber(num, decimals) {
        return num.toLocaleString('en-US', {
            minimumFractionDigits: decimals,
            maximumFractionDigits: decimals
        });
    }
    
    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }
    
    function attachFormListeners() {
        // Re-attach modal handlers for dynamically loaded forms
        const updateForms = document.querySelectorAll('form[name="update_ingredient"]');
        updateForms.forEach(form => {
            form.onsubmit = function(e) {
                e.preventDefault();
                openModal('updateModal', this);
            };
        });
        
        const deleteForms = document.querySelectorAll('button[name="delete_ingredient"]');
        deleteForms.forEach(button => {
            const form = button.closest('form');
            if (form) {
                form.onsubmit = function(e) {
                    e.preventDefault();
                    const ingredientName = this.closest('tr').querySelector('td:first-child').textContent;
                    document.getElementById('deleteModalText').textContent = 
                        `Are you sure you want to delete ${ingredientName}? This cannot be undone!`;
                    openModal('deleteModal', this);
                };
            }
        });
    }
    
    function startAutoUpdate() {
        updateCheckInterval = setInterval(fetchAndUpdateIngredients, 60000);
    }
    
    function stopAutoUpdate() {
        if (updateCheckInterval) {
            clearInterval(updateCheckInterval);
            updateCheckInterval = null;
        }
    }
    
    document.addEventListener('DOMContentLoaded', function() {
        // Start auto-update
        startAutoUpdate();
        attachFormListeners();
        
        const hamburgerButton = document.getElementById('hamburger-button');
        const navLinks = document.getElementById('main-nav-links');

        if (hamburgerButton && navLinks) {
            hamburgerButton.addEventListener('click', function() {
                navLinks.classList.toggle('show-menu');
            });
        }

        // Autocomplete
        const datalist = document.getElementById('ingredient-list');
        async function fetchIngredientNames() {
            if (!datalist) return;
            try {
                const response = await fetch('inventory.php?fetch_ingredients_json=1');
                if (!response.ok) return;
                const ingredients = await response.json();
                if (ingredients && ingredients.length > 0) {
                    datalist.innerHTML = '';
                    ingredients.forEach(name => {
                        const option = document.createElement('option');
                        option.value = name;
                        datalist.appendChild(option);
                    });
                }
            } catch (error) {
                console.error('Autocomplete error:', error);
            }
        }
        fetchIngredientNames();
    });
    
    // Stop polling when user leaves the page
    window.addEventListener('beforeunload', function() {
        stopAutoUpdate();
    });
</script>

</body>
</html>
