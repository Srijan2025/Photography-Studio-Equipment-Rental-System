<?php
session_start();
// Prevent caching
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

// Admin authentication check
if (!isset($_SESSION['username']) || !isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit();
}

// Generate CSRF token
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Database connection
$conn = new mysqli('localhost', 'root', '', 'photography_rental');
if ($conn->connect_error) {
    error_log('Database connection failed in admin.php: ' . $conn->connect_error);
    die("Connection failed: " . $conn->connect_error);
}

// Create tables if they don't exist
$conn->query("
    CREATE TABLE IF NOT EXISTS categories (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL UNIQUE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
");

$conn->query("
    CREATE TABLE IF NOT EXISTS admin_notifications (
        id INT AUTO_INCREMENT PRIMARY KEY,
        type ENUM('rental', 'booking', 'feedback') NOT NULL,
        item_id INT NOT NULL,
        is_read BOOLEAN DEFAULT FALSE,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_type_read (type, is_read),
        INDEX idx_item_id (item_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
");

// Insert default categories if the table is empty
$result = $conn->query("SELECT COUNT(*) as count FROM categories");
$row = $result->fetch_assoc();
if ($row['count'] == 0) {
    $default_categories = [
        'digital-cameras', 'lenses', 'memory-cards', 'camera-bags',
        'tripods', 'lighting', 'accessories', 'Air Drones'
    ];
    foreach ($default_categories as $category) {
        $conn->query("INSERT INTO categories (name) VALUES ('$category')");
    }
}

// Function to add notification
function addAdminNotification($conn, $type, $item_id) {
    $stmt = $conn->prepare("INSERT INTO admin_notifications (type, item_id) VALUES (?, ?)");
    $stmt->bind_param("si", $type, $item_id);
    $stmt->execute();
    $stmt->close();
}

// Function to mark notifications as read
function markNotificationsAsRead($conn, $type, $item_id = null) {
    if ($item_id) {
        $stmt = $conn->prepare("UPDATE admin_notifications SET is_read = TRUE WHERE type = ? AND item_id = ?");
        $stmt->bind_param("si", $type, $item_id);
    } else {
        $stmt = $conn->prepare("UPDATE admin_notifications SET is_read = TRUE WHERE type = ?");
        $stmt->bind_param("s", $type);
    }
    $stmt->execute();
    $stmt->close();
}

// Function to get notification counts
function getNotificationCounts($conn) {
    $counts = [
        'rental' => 0,
        'booking' => 0,
        'feedback' => 0,
        'total' => 0
    ];
    $result = $conn->query("
        SELECT type, COUNT(*) as count
        FROM admin_notifications
        WHERE is_read = FALSE
        GROUP BY type
    ");
    while ($row = $result->fetch_assoc()) {
        $counts[$row['type']] = $row['count'];
        $counts['total'] += $row['count'];
    }
    return $counts;
}

// Secure image upload function
function uploadImage($file, $target_dir = "uploads/") {
    if (!isset($file['tmp_name']) || empty($file['tmp_name'])) {
        return null;
    }
    if (!is_dir($target_dir)) {
        mkdir($target_dir, 0755, true);
    }
    $ext = strtolower(pathinfo($file["name"], PATHINFO_EXTENSION));
    $check = getimagesize($file["tmp_name"]);
    if ($check === false) return "File is not an image.";
    if ($file["size"] > 2000000) return "File is too large (max 2MB).";
    if (!in_array($ext, ['jpg','jpeg','png','gif'])) return "Only JPG, JPEG, PNG & GIF files are allowed.";
    $unique = uniqid('img_', true) . '.' . $ext;
    $target = $target_dir . $unique;
    return move_uploaded_file($file["tmp_name"], $target) ? $target : "Upload failed.";
}

// Delete category and its associated products
if (isset($_GET['delete_category'])) {
    $category_name = $_GET['delete_category'];

    // Start a transaction
    $conn->begin_transaction();

    try {
        // Disable foreign key checks temporarily
        $conn->query("SET FOREIGN_KEY_CHECKS = 0");

        // 1. Get all product IDs in this category
        $stmt = $conn->prepare("SELECT id FROM products WHERE category = ?");
        $stmt->bind_param("s", $category_name);
        $stmt->execute();
        $product_ids_result = $stmt->get_result();
        $product_ids = [];
        while ($row = $product_ids_result->fetch_assoc()) {
            $product_ids[] = $row['id'];
        }
        $stmt->close();

        // 2. Delete all rentals associated with these products
        if (!empty($product_ids)) {
            $placeholders = implode(',', array_fill(0, count($product_ids), '?'));
            $types = str_repeat('i', count($product_ids));
            $stmt = $conn->prepare("DELETE FROM rentals WHERE product_id IN ($placeholders)");
            $stmt->bind_param($types, ...$product_ids);
            $stmt->execute();
            $stmt->close();
        }

        // 3. Delete all rental_history associated with these rentals
        if (!empty($product_ids)) {
            $stmt = $conn->prepare("DELETE FROM rental_history WHERE rental_id IN (SELECT id FROM rentals WHERE product_id IN ($placeholders))");
            $stmt->bind_param($types, ...$product_ids);
            $stmt->execute();
            $stmt->close();
        }

        // 4. Delete all stock_adjustments associated with these products
        if (!empty($product_ids)) {
            $stmt = $conn->prepare("DELETE FROM stock_adjustments WHERE product_id IN ($placeholders)");
            $stmt->bind_param($types, ...$product_ids);
            $stmt->execute();
            $stmt->close();
        }

        // 5. Delete all notifications associated with these rentals
        if (!empty($product_ids)) {
            $stmt = $conn->prepare("DELETE FROM notifications WHERE rental_id IN (SELECT id FROM rentals WHERE product_id IN ($placeholders))");
            $stmt->bind_param($types, ...$product_ids);
            $stmt->execute();
            $stmt->close();
        }

        // 6. Delete all admin_notifications associated with these rentals
        if (!empty($product_ids)) {
            $stmt = $conn->prepare("DELETE FROM admin_notifications WHERE item_id IN (SELECT id FROM rentals WHERE product_id IN ($placeholders))");
            $stmt->bind_param($types, ...$product_ids);
            $stmt->execute();
            $stmt->close();
        }

        // 7. Delete all product images and products in this category
        $stmt = $conn->prepare("SELECT id, image_url FROM products WHERE category = ?");
        $stmt->bind_param("s", $category_name);
        $stmt->execute();
        $products_result = $stmt->get_result();
        while ($product = $products_result->fetch_assoc()) {
            if (!empty($product['image_url']) && file_exists($product['image_url'])) {
                @unlink($product['image_url']);
            }
        }
        $stmt->close();

        $stmt = $conn->prepare("DELETE FROM products WHERE category = ?");
        $stmt->bind_param("s", $category_name);
        $stmt->execute();
        $stmt->close();

        // 8. Delete the category
        $stmt = $conn->prepare("DELETE FROM categories WHERE name = ?");
        $stmt->bind_param("s", $category_name);
        $stmt->execute();
        $stmt->close();

        // Re-enable foreign key checks
        $conn->query("SET FOREIGN_KEY_CHECKS = 1");

        // Commit the transaction
        $conn->commit();

        header("Location: admin.php?page=products");
        exit();
    } catch (Exception $e) {
        // Rollback the transaction if any error occurs
        $conn->rollback();
        $conn->query("SET FOREIGN_KEY_CHECKS = 1"); // Ensure foreign key checks are re-enabled
        error_log("Error deleting category: " . $e->getMessage());
        header("Location: admin.php?page=products&error=category_deletion_failed");
        exit();
    }
}

// Add new category
if (isset($_POST['add_category'])) {
    $category_name = trim($_POST['category_name']);
    if (!empty($category_name)) {
        $stmt = $conn->prepare("INSERT INTO categories (name) VALUES (?)");
        $stmt->bind_param("s", $category_name);
        $stmt->execute();
        $stmt->close();
        header("Location: admin.php?page=products");
        exit();
    }
}

// Add new product
if (isset($_POST['add_product'])) {
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
        die("Invalid CSRF token");
    }
    $name = trim($_POST['name']);
    $description = trim($_POST['description']);
    $price = floatval($_POST['price']);
    $category = trim($_POST['category']);
    $stock_quantity = intval($_POST['stock_quantity']);
    $errors = [];

    if (empty($name) || empty($description) || $price <= 0 || empty($category) || $stock_quantity < 0) {
        $errors[] = "All fields are required and must be valid.";
    }

    $image_url = "";
    if (isset($_FILES["image"]) && $_FILES["image"]["error"] === UPLOAD_ERR_OK) {
        $result = uploadImage($_FILES["image"]);
        if (is_string($result) && file_exists($result)) {
            $image_url = $result;
        } else {
            $errors[] = is_string($result) ? $result : "Image upload failed.";
        }
    } else {
        $errors[] = "Product image is required.";
    }

    if (empty($errors)) {
        $stmt = $conn->prepare("INSERT INTO products (name, description, price, category, stock_quantity, image_url) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("ssdsis", $name, $description, $price, $category, $stock_quantity, $image_url);
        $stmt->execute();
        $stmt->close();
        header("Location: admin.php?page=products");
        exit();
    }
}

// Update product
if (isset($_POST['update_product'])) {
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
        die("Invalid CSRF token");
    }
    $product_id = intval($_POST['product_id']);
    $name = trim($_POST['name']);
    $description = trim($_POST['description']);
    $price = floatval($_POST['price']);
    $category = trim($_POST['category']);
    $stock_quantity = intval($_POST['stock_quantity']);
    $errors = [];

    if (empty($name) || empty($description) || $price <= 0 || empty($category) || $stock_quantity < 0) {
        $errors[] = "All fields are required and must be valid.";
    }

    $stmt = $conn->prepare("SELECT image_url FROM products WHERE id = ?");
    $stmt->bind_param("i", $product_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $current = $result->fetch_assoc();
    $stmt->close();
    $image_url = $current['image_url'] ?? '';

    if (isset($_FILES["image"]) && $_FILES["image"]["error"] === UPLOAD_ERR_OK) {
        $result = uploadImage($_FILES["image"]);
        if (is_string($result) && file_exists($result)) {
            if (!empty($image_url) && file_exists($image_url)) {
                @unlink($image_url);
            }
            $image_url = $result;
        } else {
            $errors[] = is_string($result) ? $result : "Image upload failed.";
        }
    }

    if (empty($errors)) {
        $stmt = $conn->prepare("UPDATE products SET name = ?, description = ?, price = ?, category = ?, stock_quantity = ?, image_url = ? WHERE id = ?");
        $stmt->bind_param("ssdsisi", $name, $description, $price, $category, $stock_quantity, $image_url, $product_id);
        $stmt->execute();
        $stmt->close();
        header("Location: admin.php?page=products");
        exit();
    }
}

// Delete product
if (isset($_GET['delete_product'])) {
    if (!isset($_GET['csrf_token']) || $_GET['csrf_token'] !== $_SESSION['csrf_token']) {
        die("Invalid CSRF token");
    }

    $product_id = intval($_GET['delete_product']);

    // Start a transaction
    $conn->begin_transaction();

    try {
        // Disable foreign key checks temporarily
        $conn->query("SET FOREIGN_KEY_CHECKS = 0");

        // 1. Delete related records in rental_history
        $stmt = $conn->prepare("DELETE FROM rental_history WHERE product_id = ?");
        $stmt->bind_param("i", $product_id);
        $stmt->execute();
        $stmt->close();

        // 2. Get rental IDs for this product
        $stmt = $conn->prepare("SELECT id FROM rentals WHERE product_id = ?");
        $stmt->bind_param("i", $product_id);
        $stmt->execute();
        $rental_ids_result = $stmt->get_result();
        $rental_ids = [];
        while ($row = $rental_ids_result->fetch_assoc()) {
            $rental_ids[] = $row['id'];
        }
        $stmt->close();

        // 3. Delete related records in rentals
        $stmt = $conn->prepare("DELETE FROM rentals WHERE product_id = ?");
        $stmt->bind_param("i", $product_id);
        $stmt->execute();
        $stmt->close();

        // 4. Delete related records in notifications using rental IDs
        if (!empty($rental_ids)) {
            $placeholders = implode(',', array_fill(0, count($rental_ids), '?'));
            $types = str_repeat('i', count($rental_ids));
            $stmt = $conn->prepare("DELETE FROM notifications WHERE rental_id IN ($placeholders)");
            $stmt->bind_param($types, ...$rental_ids);
            $stmt->execute();
            $stmt->close();
        }

        // 5. Delete related records in admin_notifications using rental IDs
        if (!empty($rental_ids)) {
            $stmt = $conn->prepare("DELETE FROM admin_notifications WHERE item_id IN ($placeholders)");
            $stmt->bind_param($types, ...$rental_ids);
            $stmt->execute();
            $stmt->close();
        }

        // 6. Delete related records in stock_adjustments
        $stmt = $conn->prepare("DELETE FROM stock_adjustments WHERE product_id = ?");
        $stmt->bind_param("i", $product_id);
        $stmt->execute();
        $stmt->close();

        // 7. Get the product image URL for deletion
        $stmt = $conn->prepare("SELECT image_url FROM products WHERE id = ?");
        $stmt->bind_param("i", $product_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $product = $result->fetch_assoc();
        $stmt->close();

        // 8. Delete the product image if it exists
        if (!empty($product['image_url']) && file_exists($product['image_url'])) {
            @unlink($product['image_url']);
        }

        // 9. Delete the product
        $stmt = $conn->prepare("DELETE FROM products WHERE id = ?");
        $stmt->bind_param("i", $product_id);
        $stmt->execute();
        $stmt->close();

        // Re-enable foreign key checks
        $conn->query("SET FOREIGN_KEY_CHECKS = 1");

        // Commit the transaction
        $conn->commit();

        header("Location: admin.php?page=products");
        exit();
    } catch (Exception $e) {
        // Rollback the transaction if any error occurs
        $conn->rollback();
        $conn->query("SET FOREIGN_KEY_CHECKS = 1"); // Ensure foreign key checks are re-enabled
        error_log("Error deleting product: " . $e->getMessage());
        header("Location: admin.php?page=products&error=product_deletion_failed");
        exit();
    }
}

// Add new package
if (isset($_POST['add_package'])) {
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
        die("Invalid CSRF token");
    }
    $name = trim($_POST['name']);
    $description = trim($_POST['description']);
    $price = floatval($_POST['price']);
    $duration = intval($_POST['duration']);
    $errors = [];

    if (empty($name) || empty($description) || $price <= 0 || $duration <= 0) {
        $errors[] = "All fields are required and must be valid.";
    }

    $image_url = "";
    if (isset($_FILES["image"]) && $_FILES["image"]["error"] === UPLOAD_ERR_OK) {
        $result = uploadImage($_FILES["image"]);
        if (is_string($result) && file_exists($result)) {
            $image_url = $result;
        } else {
            $errors[] = is_string($result) ? $result : "Image upload failed.";
        }
    } else {
        $errors[] = "Package image is required.";
    }

    if (empty($errors)) {
        $stmt = $conn->prepare("INSERT INTO packages (name, description, price, duration, image_url) VALUES (?, ?, ?, ?, ?)");
        $stmt->bind_param("ssdis", $name, $description, $price, $duration, $image_url);
        $stmt->execute();
        $stmt->close();
        header("Location: admin.php?page=packages");
        exit();
    }
}

// Update package
if (isset($_POST['update_package'])) {
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
        die("Invalid CSRF token");
    }
    $package_id = intval($_POST['package_id']);
    $name = trim($_POST['name']);
    $description = trim($_POST['description']);
    $price = floatval($_POST['price']);
    $duration = intval($_POST['duration']);
    $errors = [];

    if (empty($name) || empty($description) || $price <= 0 || $duration <= 0) {
        $errors[] = "All fields are required and must be valid.";
    }

    $stmt = $conn->prepare("SELECT image_url FROM packages WHERE id = ?");
    $stmt->bind_param("i", $package_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $current = $result->fetch_assoc();
    $stmt->close();
    $image_url = $current['image_url'] ?? '';

    if (isset($_FILES["image"]) && $_FILES["image"]["error"] === UPLOAD_ERR_OK) {
        $result = uploadImage($_FILES["image"]);
        if (is_string($result) && file_exists($result)) {
            if (!empty($image_url) && file_exists($image_url)) {
                @unlink($image_url);
            }
            $image_url = $result;
        } else {
            $errors[] = is_string($result) ? $result : "Image upload failed.";
        }
    }

    if (empty($errors)) {
        $stmt = $conn->prepare("UPDATE packages SET name = ?, description = ?, price = ?, duration = ?, image_url = ? WHERE id = ?");
        $stmt->bind_param("ssdisi", $name, $description, $price, $duration, $image_url, $package_id);
        $stmt->execute();
        $stmt->close();
        header("Location: admin.php?page=packages");
        exit();
    }
}

// Delete package
if (isset($_GET['delete_package'])) {
    if (!isset($_GET['csrf_token']) || $_GET['csrf_token'] !== $_SESSION['csrf_token']) {
        die("Invalid CSRF token");
    }

    $package_id = intval($_GET['delete_package']);

    // Start a transaction
    $conn->begin_transaction();

    try {
        // Disable foreign key checks temporarily
        $conn->query("SET FOREIGN_KEY_CHECKS = 0");

        // 1. Delete related records in bookings
        $stmt = $conn->prepare("DELETE FROM bookings WHERE package_id = ?");
        $stmt->bind_param("i", $package_id);
        $stmt->execute();
        $stmt->close();

        // 2. Get booking IDs for this package
        $stmt = $conn->prepare("SELECT id FROM bookings WHERE package_id = ?");
        $stmt->bind_param("i", $package_id);
        $stmt->execute();
        $booking_ids_result = $stmt->get_result();
        $booking_ids = [];
        while ($row = $booking_ids_result->fetch_assoc()) {
            $booking_ids[] = $row['id'];
        }
        $stmt->close();

        // 3. Delete related records in notifications using booking IDs
        if (!empty($booking_ids)) {
            $placeholders = implode(',', array_fill(0, count($booking_ids), '?'));
            $types = str_repeat('i', count($booking_ids));
            $stmt = $conn->prepare("DELETE FROM notifications WHERE booking_id IN ($placeholders)");
            $stmt->bind_param($types, ...$booking_ids);
            $stmt->execute();
            $stmt->close();
        }

        // 4. Delete related records in admin_notifications using booking IDs
        if (!empty($booking_ids)) {
            $stmt = $conn->prepare("DELETE FROM admin_notifications WHERE item_id IN ($placeholders)");
            $stmt->bind_param($types, ...$booking_ids);
            $stmt->execute();
            $stmt->close();
        }

        // 5. Get the package image URL for deletion
        $stmt = $conn->prepare("SELECT image_url FROM packages WHERE id = ?");
        $stmt->bind_param("i", $package_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $package = $result->fetch_assoc();
        $stmt->close();

        // 6. Delete the package image if it exists
        if (!empty($package['image_url']) && file_exists($package['image_url'])) {
            @unlink($package['image_url']);
        }

        // 7. Delete the package
        $stmt = $conn->prepare("DELETE FROM packages WHERE id = ?");
        $stmt->bind_param("i", $package_id);
        $stmt->execute();
        $stmt->close();

        // Re-enable foreign key checks
        $conn->query("SET FOREIGN_KEY_CHECKS = 1");

        // Commit the transaction
        $conn->commit();

        header("Location: admin.php?page=packages");
        exit();
    } catch (Exception $e) {
        // Rollback the transaction if any error occurs
        $conn->rollback();
        $conn->query("SET FOREIGN_KEY_CHECKS = 1"); // Ensure foreign key checks are re-enabled
        error_log("Error deleting package: " . $e->getMessage());
        header("Location: admin.php?page=packages&error=package_deletion_failed");
        exit();
    }
}

// Delete feedback
if (isset($_GET['delete_feedback'])) {
    if (!isset($_GET['csrf_token']) || $_GET['csrf_token'] !== $_SESSION['csrf_token']) {
        die("Invalid CSRF token");
    }
    $feedback_id = intval($_GET['delete_feedback']);
    $stmt = $conn->prepare("DELETE FROM feedback WHERE id = ?");
    $stmt->bind_param("i", $feedback_id);
    $stmt->execute();
    $stmt->close();
    header("Location: admin.php?page=feedback");
    exit();
}

// Status Update Functionality
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_status'])) {
    header('Content-Type: application/json');
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
        echo json_encode(['success' => false, 'message' => 'Invalid CSRF token']);
        exit();
    }
    $action = $_POST['action'] ?? null;
    $type = $_POST['type'] ?? null;
    $id = intval($_POST['id'] ?? 0);
    if (!$action || !$type || $id <= 0) {
        echo json_encode(['success' => false, 'message' => 'Missing required parameters']);
        exit();
    }
    try {
        $conn->begin_transaction();
        if ($type === 'rental') {
            $statusMap = [
                'approve' => 'approved',
                'reject' => 'rejected',
                'complete' => 'completed'
            ];
            if (!isset($statusMap[$action])) {
                throw new Exception('Invalid action for rental');
            }
            $status = $statusMap[$action];
            $stmt = $conn->prepare("SELECT r.user_id, r.product_id, r.quantity, p.name FROM rentals r JOIN products p ON r.product_id = p.id WHERE r.id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->num_rows === 0) {
                throw new Exception('Rental not found');
            }
            $rental = $result->fetch_assoc();
            $stmt->close();
            $stmt = $conn->prepare("UPDATE rentals SET status = ? WHERE id = ?");
            $stmt->bind_param("si", $status, $id);
            if (!$stmt->execute()) {
                throw new Exception('Failed to update rental status');
            }
            $stmt->close();
            $stmt = $conn->prepare("UPDATE rental_history SET status = ? WHERE rental_id = ?");
            $stmt->bind_param("si", $status, $id);
            $stmt->execute();
            $stmt->close();
            markNotificationsAsRead($conn, 'rental', $id);
            if ($action === 'approve') {
                $stmt = $conn->prepare("UPDATE products SET stock_quantity = stock_quantity - ? WHERE id = ? AND stock_quantity >= ?");
                $stmt->bind_param("iii", $rental['quantity'], $rental['product_id'], $rental['quantity']);
                if (!$stmt->execute() || $stmt->affected_rows === 0) {
                    throw new Exception('Insufficient stock or failed to update inventory');
                }
                $stmt->close();
                $adjustment_type = 'subtract';
                $reason = "Rental approved (Rental ID: $id)";
                $admin_id = $_SESSION['user_id'];
                $stmt = $conn->prepare("INSERT INTO stock_adjustments (product_id, adjustment_type, quantity, adjustment_date, reason, admin_id, created_at) VALUES (?, ?, ?, CURDATE(), ?, ?, NOW())");
                $stmt->bind_param("isisi", $rental['product_id'], $adjustment_type, $rental['quantity'], $reason, $admin_id);
                $stmt->execute();
                $stmt->close();
            } elseif ($action === 'complete') {
                $stmt = $conn->prepare("UPDATE products SET stock_quantity = stock_quantity + ? WHERE id = ?");
                $stmt->bind_param("ii", $rental['quantity'], $rental['product_id']);
                $stmt->execute();
                $stmt->close();
                $adjustment_type = 'add';
                $reason = "Rental completed (Rental ID: $id)";
                $admin_id = $_SESSION['user_id'];
                $stmt = $conn->prepare("INSERT INTO stock_adjustments (product_id, adjustment_type, quantity, adjustment_date, reason, admin_id, created_at) VALUES (?, ?, ?, CURDATE(), ?, ?, NOW())");
                $stmt->bind_param("isisi", $rental['product_id'], $adjustment_type, $rental['quantity'], $reason, $admin_id);
                $stmt->execute();
                $stmt->close();
            }
            $messages = [
                'approve' => "Your rental request for '{$rental['name']}' has been approved and is now active.",
                'reject' => "Your rental request for '{$rental['name']}' has been rejected.",
                'complete' => "Your rental for '{$rental['name']}' is completed. Please submit your feedback!"
            ];
            $message = $messages[$action] ?? "Your rental status has been updated.";
            $notification_status = $status;
            $stmt = $conn->prepare("INSERT INTO notifications (user_id, rental_id, message, status, created_at) VALUES (?, ?, ?, ?, NOW())");
            $stmt->bind_param("iiss", $rental['user_id'], $id, $message, $notification_status);
            $stmt->execute();
            $stmt->close();
        } elseif ($type === 'booking') {
            $status = '';
            if ($action === 'approve') {
                $status = 'approved';
            } elseif ($action === 'complete') {
                $status = 'completed';
            } elseif ($action === 'reject') {
                $status = 'rejected';
            } else {
                throw new Exception('Invalid action for booking');
            }
            $stmt = $conn->prepare("SELECT b.user_id, b.package_id, p.name FROM bookings b JOIN packages p ON b.package_id = p.id WHERE b.id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->num_rows === 0) {
                throw new Exception('Booking not found');
            }
            $booking = $result->fetch_assoc();
            $stmt->close();
            $stmt = $conn->prepare("UPDATE bookings SET status = ? WHERE id = ?");
            $stmt->bind_param("si", $status, $id);
            if (!$stmt->execute()) {
                throw new Exception('Failed to update booking status');
            }
            $stmt->close();
            markNotificationsAsRead($conn, 'booking', $id);
            $messages = [
                'approved' => "Your booking for '{$booking['name']}' has been approved.",
                'completed' => "Your booking for '{$booking['name']}' is now completed. Please leave feedback!",
                'rejected' => "Your booking for '{$booking['name']}' has been rejected."
            ];
            $message = $messages[$status] ?? "Your booking status has been updated.";
            $notification_status = $status;
            $stmt = $conn->prepare("INSERT INTO notifications (user_id, booking_id, message, status, created_at) VALUES (?, ?, ?, ?, NOW())");
            $stmt->bind_param("iiss", $booking['user_id'], $id, $message, $notification_status);
            $stmt->execute();
            $stmt->close();
        } else {
            throw new Exception('Invalid type parameter');
        }
        $conn->commit();
        echo json_encode([
            'success' => true,
            'message' => 'Status updated successfully',
            'new_status' => $status,
            'action' => $action,
            'type' => $type
        ]);
    } catch (Exception $e) {
        $conn->rollback();
        echo json_encode([
            'success' => false,
            'message' => 'Error: ' . $e->getMessage()
        ]);
    }
    exit();
}

// Mark all notifications as read for a specific page
if (isset($_GET['mark_read'])) {
    $type = $_GET['mark_read'];
    if (in_array($type, ['rental', 'booking', 'feedback'])) {
        markNotificationsAsRead($conn, $type);
        header("Location: admin.php?page=" .
            ($type === 'rental' ? 'equipment-rentals' :
             ($type === 'booking' ? 'package-bookings' : 'feedback')));
        exit();
    }
}

// Filter Counts Endpoint
if (isset($_GET['get-filter-counts'])) {
    header('Content-Type: application/json');
    $type = $_GET['get-filter-counts'];
    if ($type === 'rental') {
        $result = $conn->query("
            SELECT
                COUNT(*) as total,
                SUM(r.status = 'pending') as pending,
                SUM(r.status = 'approved') as approved,
                SUM(r.status = 'completed') as completed,
                SUM(r.status = 'rejected') as rejected
            FROM rentals r
        ");
        echo json_encode($result->fetch_assoc());
    } elseif ($type === 'booking') {
        $result = $conn->query("
            SELECT
                COUNT(*) as total,
                SUM(b.status = 'pending') as pending,
                SUM(b.status = 'approved') as approved,
                SUM(b.status = 'completed') as completed,
                SUM(b.status = 'rejected') as rejected
            FROM bookings b
        ");
        echo json_encode($result->fetch_assoc());
    }
    exit();
}

// Get notification counts for navbar
$notification_counts = getNotificationCounts($conn);

// Pagination Logic
$items_per_page = 10;
$page = isset($_GET['page_num']) ? intval($_GET['page_num']) : 1;
$offset = ($page - 1) * $items_per_page;

// Determine active page
$active_page = isset($_GET['page']) ? $_GET['page'] : 'home';

// Equipment Rentals Section
if ($active_page === 'equipment-rentals') {
    $filter = isset($_GET['filter']) ? $conn->real_escape_string($_GET['filter']) : 'all';
    $where = '';
    if ($filter !== 'all') {
        $where = "WHERE r.status = '$filter'";
    }
    $unread_rentals = [];
    $unread_result = $conn->query("
        SELECT item_id FROM admin_notifications
        WHERE type = 'rental' AND is_read = FALSE
    ");
    while ($row = $unread_result->fetch_assoc()) {
        $unread_rentals[$row['item_id']] = true;
    }
    $rentals = $conn->query("
        SELECT r.*, p.name AS product_name, u.username, u.fullname, u.email, u.phone
        FROM rentals r
        JOIN products p ON r.product_id = p.id
        LEFT JOIN users u ON r.user_id = u.id
        $where
        ORDER BY r.created_at DESC
        LIMIT $offset, $items_per_page
    ");
    $total_rentals = $conn->query("SELECT COUNT(*) as total FROM rentals r $where")->fetch_assoc()['total'];
    $total_pages = ceil($total_rentals / $items_per_page);
    $all_count = $conn->query("SELECT COUNT(*) as c FROM rentals r")->fetch_assoc()['c'];
    $pending_count = $conn->query("SELECT COUNT(*) as c FROM rentals r WHERE r.status = 'pending'")->fetch_assoc()['c'];
    $approved_count = $conn->query("SELECT COUNT(*) as c FROM rentals r WHERE r.status = 'approved'")->fetch_assoc()['c'];
    $completed_count = $conn->query("SELECT COUNT(*) as c FROM rentals r WHERE r.status = 'completed'")->fetch_assoc()['c'];
    $rejected_count = $conn->query("SELECT COUNT(*) as c FROM rentals r WHERE r.status = 'rejected'")->fetch_assoc()['c'];
    $current_filter = $filter;
}

// Package Bookings Section
if ($active_page === 'package-bookings') {
    $filter = isset($_GET['filter']) ? $conn->real_escape_string($_GET['filter']) : 'all';
    $where = '';
    if ($filter !== 'all') {
        $where = "WHERE b.status = '$filter'";
    }
    $unread_bookings = [];
    $unread_result = $conn->query("
        SELECT item_id FROM admin_notifications
        WHERE type = 'booking' AND is_read = FALSE
    ");
    while ($row = $unread_result->fetch_assoc()) {
        $unread_bookings[$row['item_id']] = true;
    }
    $bookings = $conn->query("
        SELECT b.*, p.name AS package_name, u.username, u.fullname, u.email, u.phone
        FROM bookings b
        JOIN packages p ON b.package_id = p.id
        LEFT JOIN users u ON b.user_id = u.id
        $where
        ORDER BY b.id DESC
        LIMIT $offset, $items_per_page
    ");
    $total_bookings = $conn->query("SELECT COUNT(*) as total FROM bookings b $where")->fetch_assoc()['total'];
    $total_pages = ceil($total_bookings / $items_per_page);
    $all_count = $conn->query("SELECT COUNT(*) as c FROM bookings b")->fetch_assoc()['c'];
    $pending_count = $conn->query("SELECT COUNT(*) as c FROM bookings b WHERE b.status = 'pending'")->fetch_assoc()['c'];
    $approved_count = $conn->query("SELECT COUNT(*) as c FROM bookings b WHERE b.status = 'approved'")->fetch_assoc()['c'];
    $completed_count = $conn->query("SELECT COUNT(*) as c FROM bookings b WHERE b.status = 'completed'")->fetch_assoc()['c'];
    $rejected_count = $conn->query("SELECT COUNT(*) as c FROM bookings b WHERE b.status = 'rejected'")->fetch_assoc()['c'];
    $current_filter = $filter;
}

// Products Management
if ($active_page === 'products') {
    $products = $conn->query("SELECT * FROM products ORDER BY category, name");
    $categories = $conn->query("SELECT * FROM categories ORDER BY name");
}

// Packages Management
if ($active_page === 'packages') {
    $packages = $conn->query("SELECT * FROM packages ORDER BY name");
}

// Feedback Management
if ($active_page === 'feedback') {
    $unread_feedback = [];
    $unread_result = $conn->query("
        SELECT item_id FROM admin_notifications
        WHERE type = 'feedback' AND is_read = FALSE
    ");
    while ($row = $unread_result->fetch_assoc()) {
        $unread_feedback[$row['item_id']] = true;
    }
    $feedback = $conn->query("
        SELECT f.*, u.username, u.fullname,
               r.product_id AS rental_product_id, r.id AS rental_id, p.name AS rental_product_name,
               b.package_id AS booking_package_id, b.id AS booking_id, pk.name AS booking_package_name
        FROM feedback f
        LEFT JOIN users u ON f.user_id = u.id
        LEFT JOIN rentals r ON f.rental_id = r.id
        LEFT JOIN products p ON r.product_id = p.id
        LEFT JOIN bookings b ON f.booking_id = b.id
        LEFT JOIN packages pk ON b.package_id = pk.id
        ORDER BY f.created_at DESC
    ");
}

// Edit Product
if ($active_page === 'edit-product' && isset($_GET['edit_product'])) {
    $product_id = intval($_GET['edit_product']);
    $stmt = $conn->prepare("SELECT * FROM products WHERE id = ?");
    $stmt->bind_param("i", $product_id);
    $stmt->execute();
    $product = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

// Edit Package
if ($active_page === 'edit-package' && isset($_GET['edit_package'])) {
    $package_id = intval($_GET['edit_package']);
    $stmt = $conn->prepare("SELECT * FROM packages WHERE id = ?");
    $stmt->bind_param("i", $package_id);
    $stmt->execute();
    $package = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Admin Dashboard</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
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
    .container {
      max-width: 1800px;
      width: 95%;
      margin: 2rem auto;
      padding: 20px;
    }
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
      position: relative;
    }
    .nav-link:hover, .nav-link.active {
      background-color: var(--primary);
      color: var(--white);
    }
    .logout-btn {
      background-color: var(--primary);
      color: var(--white) !important;
    }
    .notification-badge {
      position: absolute;
      top: -5px;
      right: -5px;
      background-color: var(--danger);
      color: white;
      border-radius: 50%;
      width: 18px;
      height: 18px;
      font-size: 0.7rem;
      display: flex;
      align-items: center;
      justify-content: center;
      font-weight: bold;
    }
    .new-item-indicator {
      display: inline-block;
      width: 8px;
      height: 8px;
      background-color: var(--danger);
      border-radius: 50%;
      margin-right: 8px;
      animation: pulse 2s infinite;
    }
    @keyframes pulse {
      0% { opacity: 1; }
      50% { opacity: 0.5; }
      100% { opacity: 1; }
    }
    .new-row {
      background-color: #fff8f8 !important;
      border-left: 3px solid var(--danger);
    }
    .mark-all-read {
      background-color: var(--info);
      color: white;
      border: none;
      padding: 6px 12px;
      border-radius: 4px;
      cursor: pointer;
      font-size: 0.8rem;
      margin-left: 10px;
    }
    .mark-all-read:hover {
      background-color: var(--primary);
    }
    .card {
      background: var(--white);
      border-radius: 12px;
      box-shadow: 0 8px 20px rgba(42, 111, 219, 0.15);
      padding: 25px;
      margin-bottom: 30px;
    }
    .card-header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 20px;
      padding-bottom: 15px;
      border-bottom: 1px solid var(--gray);
    }
    .card-title {
      font-size: 1.8rem;
      color: var(--primary);
    }
    .table-responsive {
      width: 100%;
      overflow-x: auto;
      max-width: 100%;
      margin-bottom: 20px;
      border: 1px solid var(--gray);
      border-radius: 8px;
    }
    table {
      width: 100%;
      border-collapse: collapse;
      margin: 0;
      table-layout: auto;
      border-spacing: 0;
    }
    th, td {
      padding: 12px 8px;
      text-align: left;
      border-bottom: 1px solid var(--gray);
      border-right: 1px solid var(--gray);
      word-wrap: break-word;
      vertical-align: middle;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }
    th {
      background-color: var(--light);
      font-weight: 600;
      color: var(--primary);
      padding: 15px 8px;
      position: sticky;
      top: 0;
      z-index: 10;
    }
    th:last-child, td:last-child {
      border-right: none;
    }
    tr:last-child td {
      border-bottom: none;
    }
    tr:hover {
      background-color: rgba(42, 111, 219, 0.05);
    }
    .btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      padding: 8px 12px;
      background-color: var(--primary);
      color: var(--white);
      text-decoration: none;
      border-radius: 6px;
      font-weight: 600;
      transition: background-color 0.3s;
      border: none;
      cursor: pointer;
      font-size: 0.85rem;
      height: 36px;
      min-width: 80px;
    }
    .btn:hover {
      background-color: var(--primary-dark);
    }
    .btn-sm {
      padding: 6px 10px;
      font-size: 0.8rem;
      border-radius: 4px;
      min-width: 70px;
      height: 32px;
      text-align: center;
      margin: 2px;
    }
    .btn-danger {
      background-color: var(--danger);
    }
    .btn-success {
      background-color: var(--success);
    }
    .btn-warning {
      background-color: var(--warning);
    }
    .btn-info {
      background-color: var(--info);
    }
    .actions-column {
      display: flex;
      flex-direction: row;
      align-items: center;
      justify-content: center;
      gap: 6px;
      min-width: 180px;
      flex-wrap: nowrap;
      padding: 8px;
      white-space: nowrap;
    }
    .badge {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      font-size: 0.85rem;
      padding: 5px 12px;
      border-radius: 20px;
      font-weight: 500;
      min-width: 80px;
    }
    .badge-pending {
      background-color: #fff3e0;
      color: var(--warning);
    }
    .badge-approved {
      background-color: #e8f5e9;
      color: var(--success);
    }
    .badge-rejected {
      background-color: #ffebee;
      color: var(--danger);
    }
    .badge-completed {
      background-color: #f3e5f5;
      color: #7b1fa2;
    }
    .img-preview {
      max-width: 100px;
      height: auto;
      border-radius: 4px;
      margin-top: 10px;
      border: 1px solid var(--gray);
    }
    .no-image-placeholder {
      width: 100px;
      height: 100px;
      background: #f0f0f0;
      border: 1px dashed #ccc;
      display: flex;
      align-items: center;
      justify-content: center;
      border-radius: 4px;
      color: #999;
      font-size: 0.9rem;
    }
    .filter-bar {
      display: flex;
      gap: 8px;
      margin-bottom: 20px;
      flex-wrap: wrap;
    }
    .filter-link {
      padding: 8px 12px;
      border-radius: 4px;
      text-decoration: none;
      color: var(--primary);
      background-color: var(--white);
      border: 1px solid var(--primary);
      transition: all 0.3s;
      font-size: 0.85rem;
    }
    .filter-link:hover, .filter-link.active {
      background-color: var(--primary);
      color: var(--white);
    }
    .form-container {
      max-width: 1800px;
      width: 90%;
      margin: 0 auto;
      background: var(--white);
      padding: 3rem;
      border-radius: 12px;
      box-shadow: 0 8px 20px rgba(42, 111, 219, 0.15);
    }
    .form-group {
      margin-bottom: 1.2rem;
      display: flex;
      flex-direction: column;
      gap: 0.5rem;
    }
    .form-group label {
      font-weight: 600;
      color: var(--primary);
    }
    .form-group input,
    .form-group textarea,
    .form-group select {
      width: 100%;
      padding: 10px 12px;
      border: 1px solid #a3c4ff;
      border-radius: 6px;
      font-size: 0.95rem;
    }
    .form-group input:focus,
    .form-group textarea:focus,
    .form-group select:focus {
      outline: none;
      border-color: var(--primary);
      box-shadow: 0 0 0 3px rgba(42, 111, 219, 0.2);
    }
    .form-group textarea {
      min-height: 100px;
      resize: vertical;
      max-height: 200px;
    }
    .form-actions {
      display: flex;
      gap: 1rem;
      justify-content: center;
    }
    .error-message {
      color: var(--danger);
      font-size: 0.9rem;
      margin-top: 5px;
    }
    .status-update-notification {
      position: fixed;
      top: 20px;
      right: 20px;
      padding: 15px 20px;
      border-radius: 6px;
      color: white;
      font-weight: 600;
      z-index: 1000;
      animation: slideIn 0.3s ease;
      max-width: 400px;
      background-color: var(--info);
    }
    .status-update-notification.error {
      background-color: var(--danger);
    }
    @keyframes slideIn {
      from { transform: translateX(400px); opacity: 0; }
      to { transform: translateX(0); opacity: 1; }
    }
    @keyframes slideOut {
      from { transform: translateX(0); opacity: 1; }
      to { transform: translateX(400px); opacity: 0; }
    }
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
    .modal {
      display: none;
      position: fixed;
      z-index: 1000;
      left: 0;
      top: 0;
      width: 100%;
      height: 100%;
      background-color: rgba(0,0,0,0.5);
    }
    .modal-content {
      background-color: var(--white);
      margin: 10% auto;
      padding: 20px;
      border-radius: 8px;
      width: 50%;
      max-width: 500px;
      box-shadow: 0 5px 15px rgba(0,0,0,0.3);
    }
    .close {
      color: #aaa;
      float: right;
      font-size: 28px;
      font-weight: bold;
      cursor: pointer;
    }
    .close:hover {
      color: var(--dark);
    }
    .category-tag {
      display: inline-flex;
      align-items: center;
      background: var(--light);
      padding: 8px 12px;
      border-radius: 20px;
      border: 1px solid var(--gray);
      margin: 5px;
      position: relative;
    }
    .category-tag .delete-category {
      margin-left: 8px;
      color: var(--gray);
      cursor: pointer;
      font-size: 16px;
      transition: color 0.3s;
    }
    .category-tag .delete-category:hover {
      color: var(--danger);
    }
    @media (max-width: 768px) {
      .header-container { flex-direction: column; }
      .nav-links { margin-top: 15px; flex-wrap: wrap; justify-content: center; gap: 6px; }
      .card-header { flex-direction: column; align-items: flex-start; gap: 15px; }
      th, td { padding: 8px 6px; }
      .actions-column { gap: 4px; min-width: 120px; }
      .btn-sm { min-width: 70px; }
      .modal-content { width: 90%; }
    }
    @media (max-width: 480px) {
      .status-update-notification { left: 10px; right: 10px; max-width: none; }
      .form-container { padding: 1.5rem; }
    }
  </style>
</head>
<body>
  <header>
    <div class="header-container">
      <div class="logo">Admin Dashboard</div>
      <div class="nav-links">
        <a href="admin.php?page=home" class="nav-link <?= $active_page === 'home' ? 'active' : '' ?>">Home</a>
        <a href="admin.php?page=equipment-rentals" class="nav-link <?= $active_page === 'equipment-rentals' ? 'active' : '' ?>">
          Equipment Rentals
          <?php if ($notification_counts['rental'] > 0): ?>
            <span class="notification-badge"><?= $notification_counts['rental'] ?></span>
          <?php endif; ?>
        </a>
        <a href="admin.php?page=package-bookings" class="nav-link <?= $active_page === 'package-bookings' ? 'active' : '' ?>">
          Package Bookings
          <?php if ($notification_counts['booking'] > 0): ?>
            <span class="notification-badge"><?= $notification_counts['booking'] ?></span>
          <?php endif; ?>
        </a>
        <a href="admin.php?page=products" class="nav-link <?= $active_page === 'products' ? 'active' : '' ?>">Products</a>
        <a href="admin.php?page=packages" class="nav-link <?= $active_page === 'packages' ? 'active' : '' ?>">Packages</a>
        <a href="admin.php?page=feedback" class="nav-link <?= $active_page === 'feedback' ? 'active' : '' ?>">
          Feedback
          <?php if ($notification_counts['feedback'] > 0): ?>
            <span class="notification-badge"><?= $notification_counts['feedback'] ?></span>
          <?php endif; ?>
        </a>
        <a href="stock_management.php" class="nav-link">Stock Management</a>
        <a href="logout.php" class="nav-link logout-btn">Logout</a>
      </div>
    </div>
  </header>
  <main class="container">
    <?php if ($active_page === 'home'): ?>
      <?php
      $total_rentals = $conn->query("SELECT COUNT(*) as total FROM rentals")->fetch_assoc()['total'];
      $pending_rentals = $conn->query("SELECT COUNT(*) as total FROM rentals WHERE status = 'pending'")->fetch_assoc()['total'];
      $approved_rentals = $conn->query("SELECT COUNT(*) as total FROM rentals WHERE status = 'approved'")->fetch_assoc()['total'];
      $completed_rentals = $conn->query("SELECT COUNT(*) as total FROM rentals WHERE status = 'completed'")->fetch_assoc()['total'];
      $rejected_rentals = $conn->query("SELECT COUNT(*) as total FROM rentals WHERE status = 'rejected'")->fetch_assoc()['total'];
      $total_bookings = $conn->query("SELECT COUNT(*) as total FROM bookings")->fetch_assoc()['total'];
      $pending_bookings = $conn->query("SELECT COUNT(*) as total FROM bookings WHERE status = 'pending'")->fetch_assoc()['total'];
      $approved_bookings = $conn->query("SELECT COUNT(*) as total FROM bookings WHERE status = 'approved'")->fetch_assoc()['total'];
      $completed_bookings = $conn->query("SELECT COUNT(*) as total FROM bookings WHERE status = 'completed'")->fetch_assoc()['total'];
      $total_products = $conn->query("SELECT COUNT(*) as total FROM products")->fetch_assoc()['total'];
      $total_packages = $conn->query("SELECT COUNT(*) as total FROM packages")->fetch_assoc()['total'];
      $total_feedback = $conn->query("SELECT COUNT(*) as total FROM feedback")->fetch_assoc()['total'];
      ?>
      <div class="card" style="background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white;">
        <h1 style="margin-bottom: 10px;">Welcome, <?= htmlspecialchars($_SESSION['username']) ?>! 👋</h1>
        <p style="font-size: 1.1rem; opacity: 0.9;">Here's your photography rental system overview</p>
      </div>
      <div class="card">
        <div class="card-header">
          <h2 class="card-title">📊 System Overview</h2>
        </div>
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 20px; margin-top: 20px;">
          <div style="background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; padding: 25px; border-radius: 12px; box-shadow: 0 8px 20px rgba(102, 126, 234, 0.3);">
            <div style="display: flex; align-items: center; margin-bottom: 15px;">
              <div style="font-size: 2rem; margin-right: 15px;">📸</div>
              <h3 style="margin: 0; font-size: 1.3rem;">Equipment Rentals</h3>
            </div>
            <div style="font-size: 2.5rem; font-weight: bold; margin-bottom: 15px;"><?= $total_rentals ?></div>
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; font-size: 0.9rem;">
              <div style="background: rgba(255,255,255,0.2); padding: 8px; border-radius: 6px; text-align: center;">
                <div>Pending</div>
                <div style="font-weight: bold; font-size: 1.1rem;"><?= $pending_rentals ?></div>
              </div>
              <div style="background: rgba(255,255,255,0.2); padding: 8px; border-radius: 6px; text-align: center;">
                <div>Approved</div>
                <div style="font-weight: bold; font-size: 1.1rem;"><?= $approved_rentals ?></div>
              </div>
              <div style="background: rgba(255,255,255,0.2); padding: 8px; border-radius: 6px; text-align: center;">
                <div>Completed</div>
                <div style="font-weight: bold; font-size: 1.1rem;"><?= $completed_rentals ?></div>
              </div>
              <div style="background: rgba(255,255,255,0.2); padding: 8px; border-radius: 6px; text-align: center;">
                <div>Rejected</div>
                <div style="font-weight: bold; font-size: 1.1rem;"><?= $rejected_rentals ?></div>
              </div>
            </div>
          </div>
          <div style="background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%); color: white; padding: 25px; border-radius: 12px; box-shadow: 0 8px 20px rgba(245, 87, 108, 0.3);">
            <div style="display: flex; align-items: center; margin-bottom: 15px;">
              <div style="font-size: 2rem; margin-right: 15px;">🎯</div>
              <h3 style="margin: 0; font-size: 1.3rem;">Package Bookings</h3>
            </div>
            <div style="font-size: 2.5rem; font-weight: bold; margin-bottom: 15px;"><?= $total_bookings ?></div>
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; font-size: 0.9rem;">
              <div style="background: rgba(255,255,255,0.2); padding: 8px; border-radius: 6px; text-align: center;">
                <div>Pending</div>
                <div style="font-weight: bold; font-size: 1.1rem;"><?= $pending_bookings ?></div>
              </div>
              <div style="background: rgba(255,255,255,0.2); padding: 8px; border-radius: 6px; text-align: center;">
                <div>Approved</div>
                <div style="font-weight: bold; font-size: 1.1rem;"><?= $approved_bookings ?></div>
              </div>
              <div style="background: rgba(255,255,255,0.2); padding: 8px; border-radius: 6px; text-align: center;">
                <div>Completed</div>
                <div style="font-weight: bold; font-size: 1.1rem;"><?= $completed_bookings ?></div>
              </div>
              <div style="background: rgba(255,255,255,0.2); padding: 8px; border-radius: 6px; text-align: center;">
                <div>Rejected</div>
                <div style="font-weight: bold; font-size: 1.1rem;"><?= $total_bookings - $pending_bookings - $approved_bookings - $completed_bookings ?></div>
              </div>
            </div>
          </div>
          <div style="background: linear-gradient(135deg, #4facfe 0%, #00f2fe 100%); color: white; padding: 25px; border-radius: 12px; box-shadow: 0 8px 20px rgba(79, 172, 254, 0.3);">
            <div style="display: flex; align-items: center; margin-bottom: 15px;">
              <div style="font-size: 2rem; margin-right: 15px;">📦</div>
              <h3 style="margin: 0; font-size: 1.3rem;">Inventory</h3>
            </div>
            <div style="font-size: 2.5rem; font-weight: bold; margin-bottom: 15px;"><?= $total_products + $total_packages ?></div>
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; font-size: 0.9rem;">
              <div style="background: rgba(255,255,255,0.2); padding: 8px; border-radius: 6px; text-align: center;">
                <div>Products</div>
                <div style="font-weight: bold; font-size: 1.1rem;"><?= $total_products ?></div>
              </div>
              <div style="background: rgba(255,255,255,0.2); padding: 8px; border-radius: 6px; text-align: center;">
                <div>Packages</div>
                <div style="font-weight: bold; font-size: 1.1rem;"><?= $total_packages ?></div>
              </div>
              <div style="background: rgba(255,255,255,0.2); padding: 8px; border-radius: 6px; text-align: center;">
                <div>Feedback</div>
                <div style="font-weight: bold; font-size: 1.1rem;"><?= $total_feedback ?></div>
              </div>
              <div style="background: rgba(255,255,255,0.2); padding: 8px; border-radius: 6px; text-align: center;">
                <div>Total Items</div>
                <div style="font-weight: bold; font-size: 1.1rem;"><?= $total_products + $total_packages ?></div>
              </div>
            </div>
          </div>
        </div>
        <div style="margin-top: 40px;">
          <h3 style="color: var(--primary); margin-bottom: 25px; text-align: center; font-size: 1.8rem; font-weight: 700;">🚀 Quick Actions</h3>
          <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 25px;">
            <a href="admin.php?page=equipment-rentals&filter=pending" class="btn" style="background: linear-gradient(135deg, #ff9a9e 0%, #fad0c4 100%); color: #333; text-align: center; padding: 30px 20px; border-radius: 15px; text-decoration: none; font-weight: 600; display: flex; flex-direction: column; align-items: center; justify-content: center; box-shadow: 0 6px 20px rgba(255, 154, 158, 0.25); transition: all 0.3s ease; min-height: 180px; border: 1px solid rgba(255,255,255,0.6);">
              <div style="font-size: 2rem; margin-bottom: 8px;">⏳</div>
              <div style="font-size: 1rem; margin-bottom: 8px; font-weight: 600;">Pending Rentals</div>
              <div style="font-size: 1.4rem; font-weight: 700; background: rgba(255,255,255,0.7); padding: 4px 12px; border-radius: 15px; min-width: 50px;">
                <?= $pending_rentals ?>
              </div>
            </a>
            <a href="admin.php?page=package-bookings&filter=pending" class="btn" style="background: linear-gradient(135deg, #a1c4fd 0%, #c2e9fb 100%); color: #333; text-align: center; padding: 30px 20px; border-radius: 15px; text-decoration: none; font-weight: 600; display: flex; flex-direction: column; align-items: center; justify-content: center; box-shadow: 0 6px 20px rgba(161, 196, 253, 0.25); transition: all 0.3s ease; min-height: 180px; border: 1px solid rgba(255,255,255,0.6);">
              <div style="font-size: 2rem; margin-bottom: 8px;">📅</div>
              <div style="font-size: 1rem; margin-bottom: 8px; font-weight: 600;">Pending Bookings</div>
              <div style="font-size: 1.4rem; font-weight: 700; background: rgba(255,255,255,0.7); padding: 4px 12px; border-radius: 15px; min-width: 50px;">
                <?= $pending_bookings ?>
              </div>
            </a>
            <a href="admin.php?page=products" class="btn" style="background: linear-gradient(135deg, #84fab0 0%, #8fd3f4 100%); color: #333; text-align: center; padding: 30px 20px; border-radius: 15px; text-decoration: none; font-weight: 600; display: flex; flex-direction: column; align-items: center; justify-content: center; box-shadow: 0 6px 20px rgba(132, 250, 176, 0.25); transition: all 0.3s ease; min-height: 180px; border: 1px solid rgba(255,255,255,0.6);">
              <div style="font-size: 2rem; margin-bottom: 8px;">📷</div>
              <div style="font-size: 1rem; margin-bottom: 8px; font-weight: 600;">Manage Products</div>
              <div style="font-size: 1.4rem; font-weight: 700; background: rgba(255,255,255,0.7); padding: 4px 12px; border-radius: 15px; min-width: 50px;">
                <?= $total_products ?>
              </div>
            </a>
            <a href="admin.php?page=packages" class="btn" style="background: linear-gradient(135deg, #d4fc79 0%, #96e6a1 100%); color: #333; text-align: center; padding: 30px 20px; border-radius: 15px; text-decoration: none; font-weight: 600; display: flex; flex-direction: column; align-items: center; justify-content: center; box-shadow: 0 6px 20px rgba(212, 252, 121, 0.25); transition: all 0.3s ease; min-height: 180px; border: 1px solid rgba(255,255,255,0.6);">
              <div style="font-size: 2rem; margin-bottom: 8px;">🎁</div>
              <div style="font-size: 1rem; margin-bottom: 8px; font-weight: 600;">Manage Packages</div>
              <div style="font-size: 1.4rem; font-weight: 700; background: rgba(255,255,255,0.7); padding: 4px 12px; border-radius: 15px; min-width: 50px;">
                <?= $total_packages ?>
              </div>
            </a>
          </div>
        </div>
      </div>
    <?php elseif ($active_page === 'equipment-rentals'): ?>
      <div class="card">
        <div class="card-header">
          <h2 class="card-title">📸 Equipment Rentals</h2>
          <div style="display: flex; align-items: center;">
            <div class="filter-bar">
              <a href="?page=equipment-rentals&filter=all" class="filter-link <?= $current_filter === 'all' ? 'active' : '' ?>">All (<span id="rental-all-count"><?= $all_count ?></span>)</a>
              <a href="?page=equipment-rentals&filter=pending" class="filter-link <?= $current_filter === 'pending' ? 'active' : '' ?>">Pending (<span id="rental-pending-count"><?= $pending_count ?></span>)</a>
              <a href="?page=equipment-rentals&filter=approved" class="filter-link <?= $current_filter === 'approved' ? 'active' : '' ?>">Approved (<span id="rental-approved-count"><?= $approved_count ?></span>)</a>
              <a href="?page=equipment-rentals&filter=completed" class="filter-link <?= $current_filter === 'completed' ? 'active' : '' ?>">Completed (<span id="rental-completed-count"><?= $completed_count ?></span>)</a>
              <a href="?page=equipment-rentals&filter=rejected" class="filter-link <?= $current_filter === 'rejected' ? 'active' : '' ?>">Rejected (<span id="rental-rejected-count"><?= $rejected_count ?></span>)</a>
            </div>
            <?php if ($notification_counts['rental'] > 0): ?>
              <button class="mark-all-read" onclick="markAllAsRead('rental')">Mark All as Read</button>
            <?php endif; ?>
          </div>
        </div>
        <div class="table-responsive">
          <table id="rentals-table">
            <thead>
              <tr>
                <th>ID</th>
                <th>Customer</th>
                <th>Email</th>
                <th>Phone</th>
                <th>Equipment</th>
                <th>Quantity</th>
                <th>Rental Period</th>
                <th>Duration</th>
                <th>Total</th>
                <th>Payment Method</th>
                <th>Address</th>
                <th>Status</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php if ($rentals && $rentals->num_rows > 0): ?>
                <?php while($rental = $rentals->fetch_assoc()):
                  $status = $rental['status'] ?? 'pending';
                  $status_class = 'badge-' . $status;
                  $customer_name = htmlspecialchars($rental['fullname'] ?? $rental['username'] ?? 'N/A');
                  $payment_method = $rental['payment_method'] ?? 'N/A';
                  $payment_display = $payment_method === 'cash_on_delivery' ? 'Cash on Delivery' : ($payment_method === 'online_payment' ? 'Online Payment' : 'N/A');
                  $is_new = isset($unread_rentals[$rental['id']]);
                ?>
                  <tr data-rental-id="<?= $rental['id'] ?>" data-status="<?= $status ?>" class="<?= $is_new ? 'new-row' : '' ?>">
                    <td>
                      <?php if ($is_new): ?>
                        <span class="new-item-indicator" title="New Request"></span>
                      <?php endif; ?>
                      <?= $rental['id'] ?>
                    </td>
                    <td style="max-width: 120px; word-wrap: break-word;"><?= $customer_name ?></td>
                    <td style="max-width: 150px; word-wrap: break-word;"><?= htmlspecialchars($rental['email']) ?></td>
                    <td style="max-width: 100px; word-wrap: break-word;"><?= htmlspecialchars($rental['phone']) ?></td>
                    <td style="max-width: 120px; word-wrap: break-word;"><?= htmlspecialchars($rental['product_name']) ?></td>
                    <td><?= $rental['quantity'] ?></td>
                    <td style="max-width: 150px; word-wrap: break-word;">
                      <?= date('M d, Y', strtotime($rental['start_date'])) ?> -
                      <?= date('M d, Y', strtotime($rental['end_date'])) ?>
                    </td>
                    <td><?= $rental['duration_days'] ?> days</td>
                    <td>Rs. <?= number_format($rental['total_price'], 2) ?></td>
                    <td style="max-width: 120px; word-wrap: break-word;"><?= htmlspecialchars($payment_display) ?></td>
                    <td style="max-width: 150px; word-wrap: break-word;" title="<?= htmlspecialchars($rental['address'] ?? 'N/A') ?>">
                      <?= htmlspecialchars($rental['address'] ?? 'N/A') ?>
                    </td>
                    <td>
                      <span class="badge <?= $status_class ?>" data-status-badge>
                        <?= ucfirst($status) ?>
                      </span>
                    </td>
                    <td class="actions-column">
                      <?php if ($status === 'pending'): ?>
                        <button class="btn btn-sm btn-success status-btn" onclick="confirmUpdateStatus('rental', <?= $rental['id'] ?>, 'approve', '<?= $_SESSION['csrf_token'] ?>')">Approve</button>
                        <button class="btn btn-sm btn-danger status-btn" onclick="confirmUpdateStatus('rental', <?= $rental['id'] ?>, 'reject', '<?= $_SESSION['csrf_token'] ?>')">Reject</button>
                      <?php elseif ($status === 'approved'): ?>
                        <button class="btn btn-sm btn-info status-btn" onclick="confirmUpdateStatus('rental', <?= $rental['id'] ?>, 'complete', '<?= $_SESSION['csrf_token'] ?>')">Complete</button>
                      <?php else: ?>
                        <span>-</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endwhile; ?>
              <?php else: ?>
                <tr>
                  <td colspan="13" style="text-align: center; padding: 40px;">
                    <div style="font-size: 1.2rem; color: #666; margin-bottom: 10px;">📭</div>
                    No equipment rentals found
                  </td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
        <div class="pagination">
          <?php for ($i = 1; $i <= $total_pages; $i++): ?>
            <a href="?page=equipment-rentals&filter=<?= $current_filter ?>&page_num=<?= $i ?>" class="<?= $i === $page ? 'active' : '' ?>"><?= $i ?></a>
          <?php endfor; ?>
        </div>
      </div>
    <?php elseif ($active_page === 'package-bookings'): ?>
      <div class="card">
        <div class="card-header">
          <h2 class="card-title">Package Bookings</h2>
          <div style="display: flex; align-items: center;">
            <div class="filter-bar">
              <a href="?page=package-bookings&filter=all" class="filter-link <?= $current_filter === 'all' ? 'active' : '' ?>">All (<span id="booking-all-count"><?= $all_count ?></span>)</a>
              <a href="?page=package-bookings&filter=pending" class="filter-link <?= $current_filter === 'pending' ? 'active' : '' ?>">Pending (<span id="booking-pending-count"><?= $pending_count ?></span>)</a>
              <a href="?page=package-bookings&filter=approved" class="filter-link <?= $current_filter === 'approved' ? 'active' : '' ?>">Approved (<span id="booking-approved-count"><?= $approved_count ?></span>)</a>
              <a href="?page=package-bookings&filter=completed" class="filter-link <?= $current_filter === 'completed' ? 'active' : '' ?>">Completed (<span id="booking-completed-count"><?= $completed_count ?></span>)</a>
              <a href="?page=package-bookings&filter=rejected" class="filter-link <?= $current_filter === 'rejected' ? 'active' : '' ?>">Rejected (<span id="booking-rejected-count"><?= $rejected_count ?></span>)</a>
            </div>
            <?php if ($notification_counts['booking'] > 0): ?>
              <button class="mark-all-read" onclick="markAllAsRead('booking')">Mark All as Read</button>
            <?php endif; ?>
          </div>
        </div>
        <div class="table-responsive">
          <table id="bookings-table">
            <thead>
              <tr>
                <th>ID</th>
                <th>Customer</th>
                <th>Email</th>
                <th>Phone</th>
                <th>Package</th>
                <th>Booking Dates</th>
                <th>Duration</th>
                <th>Total</th>
                <th>Payment Method</th>
                <th>Special Requests</th>
                <th>Status</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php if ($bookings && $bookings->num_rows > 0): ?>
                <?php while($booking = $bookings->fetch_assoc()):
                  $status = $booking['status'] ?? 'pending';
                  $status_class = 'badge-' . $status;
                  $customer_name = htmlspecialchars($booking['fullname'] ?? $booking['username'] ?? 'N/A');
                  $payment_method = $booking['payment_method'] ?? 'N/A';
                  $payment_display = $payment_method === 'cash_on_delivery' ? 'Cash on Delivery' : ($payment_method === 'online_payment' ? 'Online Payment' : 'N/A');
                  $is_new = isset($unread_bookings[$booking['id']]);
                ?>
                  <tr data-booking-id="<?= $booking['id'] ?>" data-status="<?= $status ?>" class="<?= $is_new ? 'new-row' : '' ?>">
                    <td>
                      <?php if ($is_new): ?>
                        <span class="new-item-indicator" title="New Request"></span>
                      <?php endif; ?>
                      <?= $booking['id'] ?>
                    </td>
                    <td style="max-width: 120px; word-wrap: break-word;"><?= $customer_name ?></td>
                    <td style="max-width: 150px; word-wrap: break-word;"><?= htmlspecialchars($booking['email']) ?></td>
                    <td style="max-width: 100px; word-wrap: break-word;"><?= htmlspecialchars($booking['phone']) ?></td>
                    <td style="max-width: 120px; word-wrap: break-word;"><?= htmlspecialchars($booking['package_name']) ?></td>
                    <td style="max-width: 150px; word-wrap: break-word;">
                      <?= date('M d, Y', strtotime($booking['booking_date'])) ?> -
                      <?= date('M d, Y', strtotime($booking['end_date'])) ?>
                    </td>
                    <td><?= $booking['duration_days'] ?> days</td>
                    <td>Rs. <?= number_format($booking['total_price'], 2) ?></td>
                    <td style="max-width: 120px; word-wrap: break-word;"><?= htmlspecialchars($payment_display) ?></td>
                    <td style="max-width: 150px; word-wrap: break-word;" title="<?= htmlspecialchars($booking['special_requests'] ?? 'N/A') ?>">
                      <?= htmlspecialchars($booking['special_requests'] ?? 'None') ?>
                    </td>
                    <td>
                      <span class="badge <?= $status_class ?>" data-status-badge>
                        <?= ucfirst($status) ?>
                      </span>
                    </td>
                    <td class="actions-column">
                      <?php if ($status === 'pending'): ?>
                        <button class="btn btn-sm btn-success status-btn" onclick="confirmUpdateStatus('booking', <?= $booking['id'] ?>, 'approve', '<?= $_SESSION['csrf_token'] ?>')">Approve</button>
                        <button class="btn btn-sm btn-danger status-btn" onclick="confirmUpdateStatus('booking', <?= $booking['id'] ?>, 'reject', '<?= $_SESSION['csrf_token'] ?>')">Reject</button>
                      <?php elseif ($status === 'approved'): ?>
                        <button class="btn btn-sm btn-info status-btn" onclick="confirmUpdateStatus('booking', <?= $booking['id'] ?>, 'complete', '<?= $_SESSION['csrf_token'] ?>')">Complete</button>
                      <?php else: ?>
                        <span>-</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endwhile; ?>
              <?php else: ?>
                <tr>
                  <td colspan="12" style="text-align: center; padding: 40px;">
                    <div style="font-size: 1.2rem; color: #666; margin-bottom: 10px;">📭</div>
                    No package bookings found
                  </td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
        <div class="pagination">
          <?php for ($i = 1; $i <= $total_pages; $i++): ?>
            <a href="?page=package-bookings&filter=<?= $current_filter ?>&page_num=<?= $i ?>" class="<?= $i === $page ? 'active' : '' ?>"><?= $i ?></a>
          <?php endfor; ?>
        </div>
      </div>
    <?php elseif ($active_page === 'products'): ?>
      <div class="card">
        <div class="card-header">
          <h2 class="card-title">Manage Products</h2>
          <div style="display: flex; gap: 10px;">
            <button class="btn" onclick="openAddCategoryModal()">Add Category</button>
            <a href="admin.php?page=add-product" class="btn">Add New Product</a>
          </div>
        </div>
        <?php if (isset($_GET['error']) && $_GET['error'] === 'category_deletion_failed'): ?>
            <div class="error-message" style="color: #e53935; font-weight: bold; margin-bottom: 15px; text-align: center;">
                ❌ Failed to delete the category. Please try again.
            </div>
        <?php endif; ?>
        <?php if (isset($_GET['error']) && $_GET['error'] === 'product_deletion_failed'): ?>
            <div class="error-message" style="color: #e53935; font-weight: bold; margin-bottom: 15px; text-align: center;">
                ❌ Failed to delete the product. Please try again.
            </div>
        <?php endif; ?>
        <?php if (isset($_GET['error']) && $_GET['error'] === 'package_deletion_failed'): ?>
            <div class="error-message" style="color: #e53935; font-weight: bold; margin-bottom: 15px; text-align: center;">
                ❌ Failed to delete the package. Please try again.
            </div>
        <?php endif; ?>
        <div style="margin-bottom: 20px;">
          <h3>Categories</h3>
          <div style="display: flex; gap: 10px; flex-wrap: wrap;">
            <?php if ($categories && $categories->num_rows > 0): ?>
              <?php while($category = $categories->fetch_assoc()): ?>
                <div class="category-tag">
                  <?= htmlspecialchars($category['name']) ?>
                  <span class="delete-category" onclick="confirmDeleteCategory('<?= htmlspecialchars($category['name']) ?>')">✕</span>
                </div>
              <?php endwhile; ?>
            <?php endif; ?>
          </div>
        </div>
        <div class="table-responsive">
          <table>
            <thead>
              <tr>
                <th>ID</th>
                <th>Name</th>
                <th>Description</th>
                <th>Price</th>
                <th>Category</th>
                <th>Stock</th>
                <th>Image</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php if ($products && $products->num_rows > 0): ?>
                <?php while($product = $products->fetch_assoc()): ?>
                  <tr>
                    <td><?= $product['id'] ?></td>
                    <td style="max-width: 150px; word-wrap: break-word;"><?= htmlspecialchars($product['name']) ?></td>
                    <td style="max-width: 200px; word-wrap: break-word;"><?= htmlspecialchars(substr($product['description'], 0, 50)) . (strlen($product['description']) > 50 ? '...' : '') ?></td>
                    <td>Rs. <?= number_format($product['price'], 2) ?></td>
                    <td><?= htmlspecialchars($product['category']) ?></td>
                    <td><?= $product['stock_quantity'] ?></td>
                    <td>
                      <?php if (!empty($product['image_url']) && file_exists($product['image_url'])): ?>
                        <img src="<?= htmlspecialchars($product['image_url']) ?>" class="img-preview" alt="Product Image">
                      <?php else: ?>
                        <div class="no-image-placeholder">No Image</div>
                      <?php endif; ?>
                    </td>
                    <td class="actions-column">
                      <a href="?page=edit-product&edit_product=<?= $product['id'] ?>" class="btn btn-sm">Edit</a>
                      <a href="?page=products&delete_product=<?= $product['id'] ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>" class="btn btn-sm btn-danger" onclick="return confirm('Are you sure you want to delete this product? This will also delete associated rental history, rentals, and stock adjustments.')">Delete</a>
                    </td>
                  </tr>
                <?php endwhile; ?>
              <?php else: ?>
                <tr>
                  <td colspan="8" style="text-align: center; padding: 40px;">
                    <div style="font-size: 1.2rem; color: #666; margin-bottom: 10px;">📭</div>
                    No products found
                  </td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php elseif ($active_page === 'add-product'): ?>
      <div class="card">
        <div class="card-header">
          <h2 class="card-title">Add New Product</h2>
        </div>
        <div class="form-container">
          <?php if (!empty($errors)): ?>
            <div class="error-message">
              <ul>
                <?php foreach ($errors as $error): ?>
                  <li><?= htmlspecialchars($error) ?></li>
                <?php endforeach; ?>
              </ul>
            </div>
          <?php endif; ?>
          <form method="POST" enctype="multipart/form-data" action="admin.php?page=add-product" id="add-product-form">
            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
            <div class="form-group">
              <label for="name">Product Name</label>
              <input type="text" id="name" name="name" required>
              <div class="error-message" id="name-error"></div>
            </div>
            <div class="form-group">
              <label for="description">Description</label>
              <textarea id="description" name="description" required></textarea>
            </div>
            <div class="form-group">
              <label for="price">Price (Rs per day)</label>
              <input type="number" id="price" name="price" step="0.01" min="0" required>
              <div class="error-message" id="price-error"></div>
            </div>
            <div class="form-group">
              <label for="category">Category</label>
              <select id="category" name="category" required>
                <option value="">Select Category</option>
                <?php
                $categories = $conn->query("SELECT * FROM categories ORDER BY name");
                if ($categories && $categories->num_rows > 0):
                  while($category = $categories->fetch_assoc()):
                ?>
                  <option value="<?= htmlspecialchars($category['name']) ?>"><?= htmlspecialchars($category['name']) ?></option>
                <?php endwhile; endif; ?>
              </select>
            </div>
            <div class="form-group">
              <label for="stock_quantity">Initial Stock Quantity</label>
              <input type="number" id="stock_quantity" name="stock_quantity" min="0" value="1" required>
            </div>
            <div class="form-group">
              <label for="image">Product Image</label>
              <input type="file" id="image" name="image" accept="image/*" required>
            </div>
            <div class="form-actions">
              <button type="submit" name="add_product" class="btn">Add Product</button>
              <a href="admin.php?page=products" class="btn btn-danger">Cancel</a>
            </div>
          </form>
        </div>
      </div>
    <?php elseif ($active_page === 'edit-product' && isset($product)): ?>
      <div class="card">
        <div class="card-header">
          <h2 class="card-title">Edit Product: <?= htmlspecialchars($product['name']) ?></h2>
        </div>
        <div class="form-container">
          <form method="POST" enctype="multipart/form-data" action="admin.php?page=edit-product">
            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
            <input type="hidden" name="product_id" value="<?= $product['id'] ?>">
            <div class="form-group">
              <label for="name">Product Name</label>
              <input type="text" id="name" name="name" value="<?= htmlspecialchars($product['name']) ?>" required>
            </div>
            <div class="form-group">
              <label for="description">Description</label>
              <textarea id="description" name="description" required><?= htmlspecialchars($product['description']) ?></textarea>
            </div>
            <div class="form-group">
              <label for="price">Price (Rs per day)</label>
              <input type="number" id="price" name="price" step="0.01" min="0" value="<?= htmlspecialchars($product['price']) ?>" required>
            </div>
            <div class="form-group">
              <label for="category">Category</label>
              <select id="category" name="category" required>
                <?php
                $categories = $conn->query("SELECT * FROM categories ORDER BY name");
                if ($categories && $categories->num_rows > 0):
                  while($category = $categories->fetch_assoc()):
                    $selected = ($product['category'] === $category['name']) ? 'selected' : '';
                ?>
                  <option value="<?= htmlspecialchars($category['name']) ?>" <?= $selected ?>><?= htmlspecialchars($category['name']) ?></option>
                <?php endwhile; endif; ?>
              </select>
            </div>
            <div class="form-group">
              <label for="stock_quantity">Stock Quantity</label>
              <input type="number" id="stock_quantity" name="stock_quantity" min="0" value="<?= htmlspecialchars($product['stock_quantity']) ?>" required>
            </div>
            <div class="form-group">
              <label>Current Image</label>
              <?php if (!empty($product['image_url']) && file_exists($product['image_url'])): ?>
                <img src="<?= htmlspecialchars($product['image_url']) ?>" class="img-preview" alt="Current Product Image">
              <?php else: ?>
                <div class="no-image-placeholder">No Image</div>
              <?php endif; ?>
              <label for="image">Change Image (optional)</label>
              <input type="file" id="image" name="image" accept="image/*">
            </div>
            <div class="form-actions">
              <button type="submit" name="update_product" class="btn">Update Product</button>
              <a href="admin.php?page=products" class="btn btn-danger">Cancel</a>
            </div>
          </form>
        </div>
      </div>
    <?php elseif ($active_page === 'packages'): ?>
      <div class="card">
        <div class="card-header">
          <h2 class="card-title">Manage Packages</h2>
          <a href="admin.php?page=add-package" class="btn">Add New Package</a>
        </div>
        <div class="table-responsive">
          <table>
            <thead>
              <tr>
                <th>ID</th>
                <th>Name</th>
                <th>Description</th>
                <th>Price</th>
                <th>Duration</th>
                <th>Image</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php if ($packages && $packages->num_rows > 0): ?>
                <?php while($package = $packages->fetch_assoc()): ?>
                  <tr>
                    <td><?= $package['id'] ?></td>
                    <td style="max-width: 150px; word-wrap: break-word;"><?= htmlspecialchars($package['name']) ?></td>
                    <td style="max-width: 200px; word-wrap: break-word;"><?= htmlspecialchars(substr($package['description'], 0, 50)) . (strlen($package['description']) > 50 ? '...' : '') ?></td>
                    <td>Rs. <?= number_format($package['price'], 2) ?></td>
                    <td><?= $package['duration'] ?> days</td>
                    <td>
                      <?php if (!empty($package['image_url']) && file_exists($package['image_url'])): ?>
                        <img src="<?= htmlspecialchars($package['image_url']) ?>" class="img-preview" alt="Package Image">
                      <?php else: ?>
                        <div class="no-image-placeholder">No Image</div>
                      <?php endif; ?>
                    </td>
                    <td class="actions-column">
                      <a href="?page=edit-package&edit_package=<?= $package['id'] ?>" class="btn btn-sm">Edit</a>
                      <a href="?page=packages&delete_package=<?= $package['id'] ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>" class="btn btn-sm btn-danger" onclick="return confirm('Are you sure you want to delete this package? This will also delete associated bookings and notifications.')">Delete</a>
                    </td>
                  </tr>
                <?php endwhile; ?>
              <?php else: ?>
                <tr>
                  <td colspan="7" style="text-align: center; padding: 40px;">
                    <div style="font-size: 1.2rem; color: #666; margin-bottom: 10px;">📭</div>
                    No packages found
                  </td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php elseif ($active_page === 'add-package'): ?>
      <div class="card">
        <div class="card-header">
          <h2 class="card-title">Add New Package</h2>
        </div>
        <div class="form-container">
          <?php if (!empty($errors)): ?>
            <div class="error-message">
              <ul>
                <?php foreach ($errors as $error): ?>
                  <li><?= htmlspecialchars($error) ?></li>
                <?php endforeach; ?>
              </ul>
            </div>
          <?php endif; ?>
          <form method="POST" enctype="multipart/form-data" action="admin.php?page=add-package" id="add-package-form">
            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
            <div class="form-group">
              <label for="name">Package Name</label>
              <input type="text" id="name" name="name" required>
              <div class="error-message" id="name-error"></div>
            </div>
            <div class="form-group">
              <label for="description">Description</label>
              <textarea id="description" name="description" required></textarea>
            </div>
            <div class="form-group">
              <label for="price">Price (Rs)</label>
              <input type="number" id="price" name="price" step="0.01" min="0" required>
              <div class="error-message" id="price-error"></div>
            </div>
            <div class="form-group">
              <label for="duration">Duration (days)</label>
              <input type="number" id="duration" name="duration" min="1" value="1" required>
            </div>
            <div class="form-group">
              <label for="image">Package Image</label>
              <input type="file" id="image" name="image" accept="image/*" required>
            </div>
            <div class="form-actions">
              <button type="submit" name="add_package" class="btn">Add Package</button>
              <a href="admin.php?page=packages" class="btn btn-danger">Cancel</a>
            </div>
          </form>
        </div>
      </div>
    <?php elseif ($active_page === 'edit-package' && isset($package)): ?>
      <div class="card">
        <div class="card-header">
          <h2 class="card-title">Edit Package: <?= htmlspecialchars($package['name']) ?></h2>
        </div>
        <div class="form-container">
          <form method="POST" enctype="multipart/form-data" action="admin.php?page=edit-package">
            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
            <input type="hidden" name="package_id" value="<?= $package['id'] ?>">
            <div class="form-group">
              <label for="name">Package Name</label>
              <input type="text" id="name" name="name" value="<?= htmlspecialchars($package['name']) ?>" required>
            </div>
            <div class="form-group">
              <label for="description">Description</label>
              <textarea id="description" name="description" required><?= htmlspecialchars($package['description']) ?></textarea>
            </div>
            <div class="form-group">
              <label for="price">Price (Rs)</label>
              <input type="number" id="price" name="price" step="0.01" min="0" value="<?= htmlspecialchars($package['price']) ?>" required>
            </div>
            <div class="form-group">
              <label for="duration">Duration (days)</label>
              <input type="number" id="duration" name="duration" min="1" value="<?= htmlspecialchars($package['duration'] ?? 1) ?>" required>
            </div>
            <div class="form-group">
              <label>Current Image</label>
              <?php if (!empty($package['image_url']) && file_exists($package['image_url'])): ?>
                <img src="<?= htmlspecialchars($package['image_url']) ?>" class="img-preview" alt="Current Package Image">
              <?php else: ?>
                <div class="no-image-placeholder">No Image</div>
              <?php endif; ?>
              <label for="image">Change Image (optional)</label>
              <input type="file" id="image" name="image" accept="image/*">
            </div>
            <div class="form-actions">
              <button type="submit" name="update_package" class="btn">Update Package</button>
              <a href="admin.php?page=packages" class="btn btn-danger">Cancel</a>
            </div>
          </form>
        </div>
      </div>
    <?php elseif ($active_page === 'feedback'): ?>
      <div class="card">
        <div class="card-header">
          <h2 class="card-title">User Feedback</h2>
          <?php if ($notification_counts['feedback'] > 0): ?>
            <button class="mark-all-read" onclick="markAllAsRead('feedback')">Mark All as Read</button>
          <?php endif; ?>
        </div>
        <div class="table-responsive">
          <table>
            <thead>
              <tr>
                <th>ID</th>
                <th>User</th>
                <th>Item Type</th>
                <th>Item ID</th>
                <th>Item Name</th>
                <th>Rating</th>
                <th>Comment</th>
                <th>Submitted At</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php if ($feedback && $feedback->num_rows > 0): ?>
                <?php while($feedback_item = $feedback->fetch_assoc()):
                  $item_type = $feedback_item['rental_id'] ? 'Rental' : ($feedback_item['booking_id'] ? 'Booking' : 'Unknown');
                  $item_id = $feedback_item['rental_id'] ?? $feedback_item['booking_id'];
                  $item_name = $feedback_item['rental_product_name'] ?? $feedback_item['booking_package_name'] ?? 'N/A';
                  $customer_name = htmlspecialchars($feedback_item['fullname'] ?? $feedback_item['username'] ?? 'N/A');
                  $is_new = isset($unread_feedback[$feedback_item['id']]);
                ?>
                  <tr class="<?= $is_new ? 'new-row' : '' ?>">
                    <td>
                      <?php if ($is_new): ?>
                        <span class="new-item-indicator" title="New Feedback"></span>
                      <?php endif; ?>
                      <?= $feedback_item['id'] ?>
                    </td>
                    <td><?= $customer_name ?></td>
                    <td><?= $item_type ?></td>
                    <td><?= $item_id ?></td>
                    <td style="max-width: 150px; word-wrap: break-word;" title="<?= htmlspecialchars($item_name) ?>"><?= htmlspecialchars($item_name) ?></td>
                    <td><?= $feedback_item['rating'] ?> ★</td>
                    <td style="max-width: 250px; word-wrap: break-word;" title="<?= htmlspecialchars($feedback_item['comment'] ?? 'No comment') ?>"><?= htmlspecialchars($feedback_item['comment'] ?? 'No comment') ?></td>
                    <td><?= date('M d, Y H:i', strtotime($feedback_item['created_at'])) ?></td>
                    <td class="actions-column">
                      <a href="?page=feedback&delete_feedback=<?= $feedback_item['id'] ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>" class="btn btn-sm btn-danger" onclick="return confirm('Are you sure you want to delete this feedback?')">Delete</a>
                    </td>
                  </tr>
                <?php endwhile; ?>
              <?php else: ?>
                <tr>
                  <td colspan="9" style="text-align: center; padding: 40px;">
                    <div style="font-size: 1.2rem; color: #666; margin-bottom: 10px;">📭</div>
                    No feedback submitted yet
                  </td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php else: ?>
      <div class="card">
        <h2>Page Not Found</h2>
        <p>The requested page could not be found.</p>
      </div>
    <?php endif; ?>
  </main>
  <!-- Add Category Modal -->
  <div id="addCategoryModal" class="modal">
    <div class="modal-content">
      <span class="close" onclick="closeAddCategoryModal()">&times;</span>
      <h2>Add New Category</h2>
      <form method="POST" action="admin.php?page=products">
        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
        <div class="form-group">
          <label for="category_name">Category Name</label>
          <input type="text" id="category_name" name="category_name" required>
        </div>
        <div class="form-actions">
          <button type="submit" name="add_category" class="btn">Add Category</button>
          <button type="button" class="btn btn-danger" onclick="closeAddCategoryModal()">Cancel</button>
        </div>
      </form>
    </div>
  </div>
  <!-- AJAX event listeners and real-time update functionality -->
  <script>
    // Store current filter state
    let currentRentalFilter = '<?= $current_filter ?? 'all' ?>';
    let currentBookingFilter = '<?= $current_filter ?? 'all' ?>';

    // Confirmation dialog for status updates
    function confirmUpdateStatus(type, id, action, csrf) {
      const actions = {
        'approve': 'approve',
        'reject': 'reject',
        'complete': 'complete'
      };
      const actionText = actions[action];
      const confirmMessage = `Do you want to ${actionText} this request?`;
      if (confirm(confirmMessage)) {
        updateStatus(type, id, action, csrf);
      }
    }

    // Update status via AJAX
    async function updateStatus(type, id, action, csrf) {
      const button = document.querySelector(`[onclick="confirmUpdateStatus('${type}', ${id}, '${action}', '${csrf}')"]`);
      if (button) {
        button.classList.add('loading');
        button.disabled = true;
      }
      try {
        const formData = new FormData();
        formData.append('update_status', 'true');
        formData.append('action', action);
        formData.append('type', type);
        formData.append('id', id);
        formData.append('csrf_token', csrf);
        const response = await fetch('admin.php', {
          method: 'POST',
          body: formData
        });
        const data = await response.json();
        if (data.success) {
          showNotification('Status updated successfully!', 'success');
          updateUI(type, id, data.new_status, csrf);
          setTimeout(() => {
            updateAllCounts();
          }, 100);
        } else {
          showNotification('Error: ' + (data.message || 'Failed to update'), 'error');
        }
      } catch (error) {
        console.error("Error updating status:", error);
        showNotification('Network error: ' + error.message, 'error');
      } finally {
        if (button) {
          button.classList.remove('loading');
          button.disabled = false;
        }
      }
    }

    // Update UI after status change
    function updateUI(type, id, newStatus, csrf) {
      if (type === 'rental') {
        const row = document.querySelector(`tr[data-rental-id="${id}"]`);
        if (row) {
          row.setAttribute('data-status', newStatus);
          const badge = row.querySelector('[data-status-badge]');
          if (badge) {
            badge.className = `badge badge-${newStatus}`;
            badge.textContent = newStatus.charAt(0).toUpperCase() + newStatus.slice(1);
          }
          const actionsCell = row.querySelector('.actions-column');
          if (actionsCell) {
            if (newStatus === 'pending') {
              actionsCell.innerHTML = `
                <button class="btn btn-sm btn-success status-btn" onclick="confirmUpdateStatus('rental', ${id}, 'approve', '${csrf}')">Approve</button>
                <button class="btn btn-sm btn-danger status-btn" onclick="confirmUpdateStatus('rental', ${id}, 'reject', '${csrf}')">Reject</button>
              `;
            } else if (newStatus === 'approved') {
              actionsCell.innerHTML = `
                <button class="btn btn-sm btn-info status-btn" onclick="confirmUpdateStatus('rental', ${id}, 'complete', '${csrf}')">Complete</button>
              `;
            } else {
              actionsCell.innerHTML = '<span>-</span>';
            }
          }
          row.style.backgroundColor = '#e8f5e9';
          setTimeout(() => row.style.backgroundColor = '', 2000);
          if (currentRentalFilter !== 'all' && currentRentalFilter !== newStatus) {
            row.style.display = 'none';
          }
          // Remove new item indicator
          const indicator = row.querySelector('.new-item-indicator');
          if (indicator) {
            indicator.remove();
            row.classList.remove('new-row');
          }
        }
      } else if (type === 'booking') {
        const row = document.querySelector(`tr[data-booking-id="${id}"]`);
        if (row) {
          row.setAttribute('data-status', newStatus);
          const badge = row.querySelector('[data-status-badge]');
          if (badge) {
            badge.className = `badge badge-${newStatus}`;
            badge.textContent = newStatus.charAt(0).toUpperCase() + newStatus.slice(1);
          }
          const actionsCell = row.querySelector('.actions-column');
          if (actionsCell) {
            if (newStatus === 'pending') {
              actionsCell.innerHTML = `
                <button class="btn btn-sm btn-success status-btn" onclick="confirmUpdateStatus('booking', ${id}, 'approve', '${csrf}')">Approve</button>
                <button class="btn btn-sm btn-danger status-btn" onclick="confirmUpdateStatus('booking', ${id}, 'reject', '${csrf}')">Reject</button>
              `;
            } else if (newStatus === 'approved') {
              actionsCell.innerHTML = `
                <button class="btn btn-sm btn-info status-btn" onclick="confirmUpdateStatus('booking', ${id}, 'complete', '${csrf}')">Complete</button>
              `;
            } else {
              actionsCell.innerHTML = '<span>-</span>';
            }
          }
          row.style.backgroundColor = '#e8f5e9';
          setTimeout(() => row.style.backgroundColor = '', 2000);
          if (currentBookingFilter !== 'all' && currentBookingFilter !== newStatus) {
            row.style.display = 'none';
          }
          // Remove new item indicator
          const indicator = row.querySelector('.new-item-indicator');
          if (indicator) {
            indicator.remove();
            row.classList.remove('new-row');
          }
        }
      }
    }

    // Mark all notifications as read
    function markAllAsRead(type) {
      if (confirm('Mark all notifications as read?')) {
        window.location.href = `admin.php?mark_read=${type}`;
      }
    }

    // Show notification
    function showNotification(message, type) {
      const notificationContainer = document.createElement('div');
      notificationContainer.className = `status-update-notification ${type}`;
      notificationContainer.textContent = message;
      document.body.appendChild(notificationContainer);
      setTimeout(() => {
        notificationContainer.style.animation = 'slideOut 0.3s ease forwards';
        notificationContainer.addEventListener('animationend', () => {
          notificationContainer.remove();
        });
      }, 2000);
    }

    // Update all counts
    async function updateAllCounts() {
      try {
        const rentalResponse = await fetch('admin.php?get-filter-counts=rental');
        const rentalCounts = await rentalResponse.json();
        const rentalCountElements = {
          'rental-all-count': rentalCounts.total,
          'rental-pending-count': rentalCounts.pending,
          'rental-approved-count': rentalCounts.approved,
          'rental-completed-count': rentalCounts.completed,
          'rental-rejected-count': rentalCounts.rejected
        };
        for (const [id, count] of Object.entries(rentalCountElements)) {
          const element = document.getElementById(id);
          if (element) element.textContent = count;
        }
        const bookingResponse = await fetch('admin.php?get-filter-counts=booking');
        const bookingCounts = await bookingResponse.json();
        const bookingCountElements = {
          'booking-all-count': bookingCounts.total,
          'booking-pending-count': bookingCounts.pending,
          'booking-approved-count': bookingCounts.approved,
          'booking-completed-count': bookingCounts.completed,
          'booking-rejected-count': bookingCounts.rejected
        };
        for (const [id, count] of Object.entries(bookingCountElements)) {
          const element = document.getElementById(id);
          if (element) element.textContent = count;
        }
        // Update notification badges
        const notificationResponse = await fetch('admin.php?get-notification-counts');
        const notificationCounts = await notificationResponse.json();
        updateNotificationBadges(notificationCounts);
      } catch (error) {
        console.error("Error updating counts:", error);
      }
    }

    // Update notification badges
    function updateNotificationBadges(counts) {
      const badges = {
        'rental': document.querySelector('a[href*="equipment-rentals"] .notification-badge'),
        'booking': document.querySelector('a[href*="package-bookings"] .notification-badge'),
        'feedback': document.querySelector('a[href*="feedback"] .notification-badge')
      };
      for (const [type, badge] of Object.entries(badges)) {
        if (badge) {
          if (counts[type] > 0) {
            badge.textContent = counts[type];
            badge.style.display = 'flex';
          } else {
            badge.style.display = 'none';
          }
        }
      }
    }

    // Modal functions
    function openAddCategoryModal() {
      document.getElementById('addCategoryModal').style.display = 'block';
    }
    function closeAddCategoryModal() {
      document.getElementById('addCategoryModal').style.display = 'none';
    }

    // Confirm delete category
    function confirmDeleteCategory(categoryName) {
      if (confirm('Are you sure you want to remove this category? This will also delete all products in this category and their associated data.')) {
        window.location.href = `admin.php?page=products&delete_category=${encodeURIComponent(categoryName)}`;
      }
    }

    // Close modal when clicking outside
    window.onclick = function(event) {
      const modal = document.getElementById('addCategoryModal');
      if (event.target === modal) {
        closeAddCategoryModal();
      }
    }

    // Auto-refresh notification counts every 30 seconds
    setInterval(updateAllCounts, 30000);
  </script>
  <!-- Existing validation script -->
  <script>
    function validateForm(formId) {
      const form = document.getElementById(formId);
      const nameInput = form.querySelector('#name');
      const priceInput = form.querySelector('#price');
      const nameError = form.querySelector('#name-error');
      const priceError = form.querySelector('#price-error');
      let isValid = true;
      if (nameError) nameError.textContent = '';
      if (priceError) priceError.textContent = '';
      const namePattern = /^[a-zA-Z][a-zA-Z0-9\s]*$/;
      if (nameInput && !namePattern.test(nameInput.value.trim())) {
        if (nameError) nameError.textContent = 'Name must start with a letter and can only contain letters, numbers, and spaces.';
        isValid = false;
      }
      if (priceInput) {
        const price = parseFloat(priceInput.value);
        if (isNaN(price) || price <= 1) {
          if (priceError) priceError.textContent = 'Price must be greater than 1.';
          isValid = false;
        }
      }
      return isValid;
    }
    document.getElementById('add-product-form')?.addEventListener('submit', function (event) {
      if (!validateForm('add-product-form')) {
        event.preventDefault();
      }
    });
    document.getElementById('add-package-form')?.addEventListener('submit', function (event) {
      if (!validateForm('add-package-form')) {
        event.preventDefault();
      }
    });
  </script>
</body>
</html>
<?php $conn->close(); ?>
