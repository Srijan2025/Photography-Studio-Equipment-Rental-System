<?php
session_start();
// Prevent caching
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");
// Check if user is logged in and is an admin
if (!isset($_SESSION['username']) || !isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit();
}
// Generate or verify CSRF token
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
// Establish database connection
try {
    require 'config.php';
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    if ($conn->connect_error) {
        throw new Exception('Database connection failed: ' . $conn->connect_error);
    }
} catch (Exception $e) {
    error_log('Database connection error in stock_management.php: ' . $e->getMessage());
    die('Sorry, something went wrong. Please try again later.');
}

// Pagination setup
$items_per_page = 10;
$current_page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$offset = ($current_page - 1) * $items_per_page;

// Initialize variables
$errors = [];
$success = false;
$products = [];
$adjustments = [];

// Fetch all products
$stmt = $conn->prepare("SELECT id, name, stock_quantity FROM products ORDER BY name");
if (!$stmt) {
    error_log('Prepare failed for products fetch in stock_management.php: ' . $conn->error);
    die('Sorry, something went wrong.');
}
$stmt->execute();
$result = $stmt->get_result();
while ($row = $result->fetch_assoc()) {
    $products[] = $row;
}
$stmt->close();

// Get total count for pagination
$count_stmt = $conn->prepare("SELECT COUNT(*) as total FROM stock_adjustments");
$count_stmt->execute();
$count_result = $count_stmt->get_result();
$total_items = $count_result->fetch_assoc()['total'];
$total_pages = ceil($total_items / $items_per_page);
$count_stmt->close();

// Fetch stock adjustments with pagination
$stmt = $conn->prepare("SELECT sa.id, sa.product_id, p.name, sa.adjustment_type, sa.quantity, sa.adjustment_date, sa.reason, sa.created_at
                        FROM stock_adjustments sa
                        JOIN products p ON sa.product_id = p.id
                        ORDER BY sa.created_at DESC 
                        LIMIT ? OFFSET ?");
if (!$stmt) {
    error_log('Prepare failed for adjustments fetch in stock_management.php: ' . $conn->error);
    die('Sorry, something went wrong.');
}
$stmt->bind_param("ii", $items_per_page, $offset);
$stmt->execute();
$result = $stmt->get_result();
while ($row = $result->fetch_assoc()) {
    $adjustments[] = $row;
}
$stmt->close();

// Process stock adjustment form
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'adjust_stock') {
    // Verify CSRF token
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
        $errors[] = 'Invalid CSRF token.';
        error_log('CSRF token validation failed in stock_management.php');
    } else {
        // Collect and sanitize form data
        $product_id = filter_var($_POST['product_id'] ?? 0, FILTER_VALIDATE_INT);
        $adjustment_type = $_POST['adjustment_type'] ?? '';
        $quantity = filter_var($_POST['quantity'] ?? 0, FILTER_VALIDATE_INT);
        $reason = trim($_POST['reason'] ?? '');
        // Validate form data
        if (!$product_id || $product_id <= 0) {
            $errors[] = 'Invalid product selected.';
        }
        if (!in_array($adjustment_type, ['add', 'subtract'])) {
            $errors[] = 'Invalid adjustment type.';
        }
        if ($quantity <= 0) {
            $errors[] = 'Quantity must be greater than 0.';
        }
        if (empty($reason)) {
            $errors[] = 'Reason is required.';
        }
        // Check current stock for subtraction
        if ($adjustment_type === 'subtract') {
            $stmt = $conn->prepare("SELECT stock_quantity FROM products WHERE id = ?");
            $stmt->bind_param("i", $product_id);
            $stmt->execute();
            $result = $stmt->get_result();
            $product = $result->fetch_assoc();
            $stmt->close();
            if ($product['stock_quantity'] < $quantity) {
                $errors[] = 'Insufficient stock to subtract ' . $quantity . ' units.';
            }
        }
        // Process adjustment if no errors
        if (empty($errors)) {
            $conn->begin_transaction();
            try {
                // Update product stock
                $operator = $adjustment_type === 'add' ? '+' : '-';
                $stmt = $conn->prepare("UPDATE products SET stock_quantity = stock_quantity $operator ? WHERE id = ?");
                if (!$stmt) {
                    throw new Exception('Prepare failed for stock update: ' . $conn->error);
                }
                $stmt->bind_param("ii", $quantity, $product_id);
                $stmt->execute();
                if ($stmt->affected_rows === 0) {
                    throw new Exception('Stock update failed: Invalid product ID.');
                }
                $stmt->close();
                // Log stock adjustment
                $admin_id = $_SESSION['user_id'];
                $stmt = $conn->prepare("
                    INSERT INTO stock_adjustments (product_id, adjustment_type, quantity, adjustment_date, reason, admin_id, created_at)
                    VALUES (?, ?, ?, CURDATE(), ?, ?, NOW())
                ");
                if (!$stmt) {
                    throw new Exception('Prepare failed for stock_adjustments insert: ' . $conn->error);
                }
                $stmt->bind_param("isisi", $product_id, $adjustment_type, $quantity, $reason, $admin_id);
                $stmt->execute();
                $stmt->close();
                // Commit transaction
                $conn->commit();
                $success = true;
                // Refresh products list after adjustment
                $stmt = $conn->prepare("SELECT id, name, stock_quantity FROM products ORDER BY name");
                $stmt->execute();
                $result = $stmt->get_result();
                $products = [];
                while ($row = $result->fetch_assoc()) {
                    $products[] = $row;
                }
                $stmt->close();
                // Refresh adjustments list
                $stmt = $conn->prepare("SELECT sa.id, sa.product_id, p.name, sa.adjustment_type, sa.quantity, sa.adjustment_date, sa.reason, sa.created_at
                                        FROM stock_adjustments sa
                                        JOIN products p ON sa.product_id = p.id
                                        ORDER BY sa.created_at DESC LIMIT 50");
                $stmt->execute();
                $result = $stmt->get_result();
                $adjustments = [];
                while ($row = $result->fetch_assoc()) {
                    $adjustments[] = $row;
                }
                $stmt->close();
                // Redirect to avoid form resubmission
                header("Location: stock_management.php?page=" . $current_page . "&success=1");
                exit();
            } catch (Exception $e) {
                $conn->rollback();
                $errors[] = 'Failed to process stock adjustment: ' . $e->getMessage();
                error_log('Stock adjustment failed in stock_management.php: ' . $e->getMessage());
            }
        }
    }
}

// Check for success parameter
if (isset($_GET['success']) && $_GET['success'] == 1) {
    $success = true;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Stock Management - Photography Equipment Rental</title>
    <style>
        :root {
            --primary: #2a6fdb;
            --primary-dark: #1e4eaa;
            --light: #f0f8ff;
            --dark: #1a1a2e;
            --white: #ffffff;
            --gray: #e0e0e0;
            --success: #4caf50;
            --warning: #ff9800;
            --danger: #e53935;
            --info: #2196f3;
        }
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background-color: var(--light);
            color: var(--dark);
            line-height: 1.6;
            display: flex;
            flex-direction: column;
            min-height: 100vh;
        }
        /* Header Styles */
        header {
            background-color: var(--white);
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            padding: 15px 0;
            position: sticky;
            top: 0;
            z-index: 100;
        }
        .header-container {
            display: flex;
            justify-content: space-between;
            align-items: center;
            max-width: 1800px;
            margin: 0 auto;
            padding: 0 20px;
        }
        .logo {
            font-size: 1.5rem;
            font-weight: bold;
            color: var(--primary);
        }
        .nav-links {
            display: flex;
            gap: 8px;
        }
        .nav-link {
            color: var(--primary);
            text-decoration: none;
            padding: 8px 12px;
            border-radius: 4px;
            transition: all 0.3s ease;
            font-weight: 500;
        }
        .nav-link:hover, .nav-link.active {
            background-color: var(--primary);
            color: var(--white);
        }
        .logout-btn {
            background-color: var(--primary);
            color: var(--white) !important;
        }
        /* Container Styles */
        .container {
            max-width: 1800px;
            width: 90%;
            margin: 2rem auto;
            padding: 3rem;
            background: var(--white);
            border-radius: 12px;
            box-shadow: 0 8px 20px rgba(42, 111, 219, 0.15);
        }
        /* Heading Styles */
        h2, h3 {
            font-size: 1.8rem;
            margin-bottom: 1.5rem;
            color: var(--primary);
            text-align: center;
        }
        h3 {
            font-size: 1.4rem;
            margin-top: 2rem;
        }
        /* Error and Success Messages */
        .error,
        .success {
            padding: 12px;
            margin-bottom: 1.5rem;
            border-radius: 6px;
            text-align: center;
            font-size: 0.9rem;
        }
        .error {
            background: #f8d7da;
            color: #721c24;
        }
        .success {
            background: #d4edda;
            color: #155724;
        }
        /* Form Group Styles */
        .form-group {
            display: flex;
            flex-direction: column;
            gap: 0.5rem;
            margin-bottom: 1.2rem;
        }
        .form-group label {
            font-weight: 600;
            color: var(--primary);
        }
        .form-group select,
        .form-group input,
        .form-group textarea {
            width: 100%;
            padding: 12px 15px;
            border: 1px solid #a3c4ff;
            border-radius: 6px;
            font-size: 1rem;
        }
        .form-group select:focus,
        .form-group input:focus,
        .form-group textarea:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(42, 111, 219, 0.2);
        }
        .form-group textarea {
            resize: vertical;
            min-height: 100px;
            max-height: 200px;
        }
        /* Table Styles */
        .table-responsive {
            width: 100%;
            overflow-x: auto;
            margin-bottom: 2rem;
            border: 1px solid var(--gray);
            border-radius: 8px;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            margin: 0;
        }
        th, td {
            padding: 12px;
            text-align: left;
            border-bottom: 1px solid #a3c4ff;
            border-right: 1px solid #a3c4ff;
        }
        th:last-child, td:last-child {
            border-right: none;
        }
        th {
            background: var(--primary);
            color: var(--white);
            font-weight: 600;
            position: sticky;
            top: 0;
        }
        tr:nth-child(even) {
            background: #f0f4ff;
        }
        /* Button Styles */
        .btn {
            background: var(--primary);
            color: var(--white);
            border: none;
            padding: 12px 20px;
            border-radius: 6px;
            font-size: 1rem;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            display: inline-block;
            transition: background-color 0.3s;
        }
        .btn:hover {
            background: var(--primary-dark);
        }
        .btn-cancel {
            background: var(--danger);
        }
        .btn-cancel:hover {
            background: #d32f2f;
        }
        .form-actions {
            display: flex;
            gap: 1rem;
            justify-content: center;
        }
        /* Pagination Styles */
        .pagination {
            display: flex;
            justify-content: center;
            margin-top: 20px;
            gap: 5px;
        }
        .pagination a, .pagination span {
            padding: 8px 12px;
            text-decoration: none;
            color: var(--primary);
            border: 1px solid var(--primary);
            border-radius: 4px;
            transition: all 0.3s;
        }
        .pagination a:hover {
            background-color: var(--primary);
            color: var(--white);
        }
        .pagination .active {
            background-color: var(--primary);
            color: var(--white);
        }
        .pagination .disabled {
            color: var(--gray);
            border-color: var(--gray);
            pointer-events: none;
        }
        /* Responsive Design */
        @media (max-width: 768px) {
            .header-container {
                flex-direction: column;
            }
            .nav-links {
                margin-top: 15px;
                flex-wrap: wrap;
                justify-content: center;
                gap: 8px;
            }
            .container {
                max-width: 100%;
                padding: 1.5rem;
            }
            table {
                font-size: 0.9rem;
            }
            th, td {
                padding: 8px;
            }
            .pagination {
                flex-wrap: wrap;
            }
        }
    </style>
</head>
<body>
    <header>
        <div class="header-container">
            <div class="logo">Stock Management</div>
            <div class="nav-links">
                <a href="admin.php?page=home" class="nav-link">Return to Dashboard</a>
                <a href="logout.php" class="nav-link logout-btn">Logout</a>
            </div>
        </div>
    </header>
    <div class="container">
        <h2>Stock Management</h2>
        <?php if ($success): ?>
            <div class="success">Stock adjustment completed successfully!</div>
        <?php endif; ?>
        <?php if (!empty($errors)): ?>
            <div class="error">
                <?php foreach ($errors as $error): ?>
                    <p><?= htmlspecialchars($error) ?></p>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        
        <!-- Stock Adjustment Form -->
        <h3>Adjust Stock</h3>
        <form method="POST" autocomplete="off" novalidate>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="action" value="adjust_stock">
            <div class="form-group">
                <label for="product_id">Product</label>
                <select id="product_id" name="product_id" required>
                    <option value="">Select Product</option>
                    <?php foreach ($products as $product): ?>
                        <option value="<?= $product['id'] ?>"><?= htmlspecialchars($product['name']) ?> (Stock: <?= $product['stock_quantity'] ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="adjustment_type">Adjustment Type</label>
                <select id="adjustment_type" name="adjustment_type" required>
                    <option value="">Select Type</option>
                    <option value="add">Add Stock</option>
                    <option value="subtract">Subtract Stock</option>
                </select>
            </div>
            <div class="form-group">
                <label for="quantity">Quantity</label>
                <input type="number" id="quantity" name="quantity" min="1" required>
            </div>
            <div class="form-group">
                <label for="reason">Reason</label>
                <textarea id="reason" name="reason" placeholder="Enter reason for stock adjustment..." required></textarea>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn">Adjust Stock</button>
                <a href="admin.php?page=home" class="btn btn-cancel">Cancel</a>
            </div>
        </form>

        <!-- Current Stock -->
        <h3>Current Stock</h3>
        <div class="table-responsive">
            <table>
                <thead>
                    <tr>
                        <th>Product ID</th>
                        <th>Name</th>
                        <th>Stock Quantity</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($products as $product): ?>
                        <tr>
                            <td><?= $product['id'] ?></td>
                            <td><?= htmlspecialchars($product['name']) ?></td>
                            <td><?= $product['stock_quantity'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- Stock Adjustment History -->
        <h3>Stock Adjustment History</h3>
        <div class="table-responsive">
            <table>
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Product</th>
                        <th>Type</th>
                        <th>Quantity</th>
                        <th>Date</th>
                        <th>Reason</th>
                        <th>Created At</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (count($adjustments) > 0): ?>
                        <?php foreach ($adjustments as $adj): ?>
                            <tr>
                                <td><?= $adj['id'] ?></td>
                                <td><?= htmlspecialchars($adj['name']) ?></td>
                                <td>
                                    <span style="color: <?= $adj['adjustment_type'] === 'add' ? 'var(--success)' : 'var(--danger)' ?>; font-weight: 600;">
                                        <?= ucfirst($adj['adjustment_type']) ?>
                                    </span>
                                </td>
                                <td><?= $adj['quantity'] ?></td>
                                <td><?= $adj['adjustment_date'] ?></td>
                                <td><?= htmlspecialchars($adj['reason']) ?></td>
                                <td><?= date('M d, Y H:i', strtotime($adj['created_at'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="7" style="text-align: center; padding: 40px;">
                                <div style="font-size: 1.2rem; color: #666; margin-bottom: 10px;">📭</div>
                                No stock adjustments found
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- Pagination -->
        <?php if ($total_pages > 1): ?>
            <div class="pagination">
                <!-- Previous Page -->
                <?php if ($current_page > 1): ?>
                    <a href="?page=<?= $current_page - 1 ?>">&laquo; Previous</a>
                <?php else: ?>
                    <span class="disabled">&laquo; Previous</span>
                <?php endif; ?>

                <!-- Page Numbers -->
                <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                    <?php if ($i == $current_page): ?>
                        <span class="active"><?= $i ?></span>
                    <?php else: ?>
                        <a href="?page=<?= $i ?>"><?= $i ?></a>
                    <?php endif; ?>
                <?php endfor; ?>

                <!-- Next Page -->
                <?php if ($current_page < $total_pages): ?>
                    <a href="?page=<?= $current_page + 1 ?>">Next &raquo;</a>
                <?php else: ?>
                    <span class="disabled">Next &raquo;</span>
                <?php endif; ?>
            </div>
            <div style="text-align: center; margin-top: 10px; color: #666;">
                Page <?= $current_page ?> of <?= $total_pages ?> (Total: <?= $total_items ?> adjustments)
            </div>
        <?php endif; ?>
    </div>
</body>
</html>
<?php $conn->close(); ?>
