<?php
session_start();

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Not logged in']);
    exit();
}

// Validate CSRF token
if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
    echo json_encode(['success' => false, 'message' => 'Invalid CSRF token']);
    exit();
}

// Get POST data
$product_id = isset($_POST['product_id']) ? intval($_POST['product_id']) : 0;
$start_date = isset($_POST['start_date']) ? $_POST['start_date'] : '';
$end_date = isset($_POST['end_date']) ? $_POST['end_date'] : '';

// Validate input
if ($product_id <= 0 || empty($start_date) || empty($end_date)) {
    echo json_encode(['success' => false, 'message' => 'Invalid input']);
    exit();
}

// Validate dates
$today = date('Y-m-d');
$start_timestamp = strtotime($start_date);
$end_timestamp = strtotime($end_date);
$today_timestamp = strtotime($today);

// Check if dates are valid
if ($start_timestamp === false || $end_timestamp === false) {
    echo json_encode(['success' => false, 'message' => 'Invalid date format']);
    exit();
}

// Allow today's date as start date (compare timestamps)
if ($start_timestamp < $today_timestamp) {
    echo json_encode(['success' => false, 'message' => 'Start date cannot be in the past']);
    exit();
}

if ($end_timestamp < $start_timestamp) {
    echo json_encode(['success' => false, 'message' => 'End date must be after start date']);
    exit();
}

// DB connection
require 'config.php';
$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
if ($conn->connect_error) {
    echo json_encode(['success' => false, 'message' => 'Database connection failed']);
    exit();
}

// Get product stock quantity
$stmt = $conn->prepare("SELECT stock_quantity FROM products WHERE id = ?");
$stmt->bind_param("i", $product_id);
$stmt->execute();
$result = $stmt->get_result();
$product = $result->fetch_assoc();
$stmt->close();

if (!$product) {
    echo json_encode(['success' => false, 'message' => 'Product not found']);
    $conn->close();
    exit();
}

$stock_quantity = $product['stock_quantity'];

// Check for overlapping rentals
$stmt = $conn->prepare("
    SELECT SUM(quantity) as rented_quantity 
    FROM rentals 
    WHERE product_id = ? 
    AND status IN ('pending', 'approved', 'active')
    AND (
        (start_date <= ? AND end_date >= ?) OR
        (start_date <= ? AND end_date >= ?) OR
        (start_date >= ? AND end_date <= ?)
    )
");
$stmt->bind_param("issssss", $product_id, $end_date, $start_date, $start_date, $end_date, $start_date, $end_date);
$stmt->execute();
$result = $stmt->get_result();
$rental_data = $result->fetch_assoc();
$stmt->close();

$rented_quantity = $rental_data['rented_quantity'] ?? 0;
$available_units = $stock_quantity - $rented_quantity;

// Check if available
$is_available = $available_units > 0;

echo json_encode([
    'success' => true,
    'available' => $is_available,
    'available_units' => $available_units > 0 ? $available_units : 0,
    'stock_quantity' => $stock_quantity,
    'rented_quantity' => $rented_quantity
]);

$conn->close();
?>