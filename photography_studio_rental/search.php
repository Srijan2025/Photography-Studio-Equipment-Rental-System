<?php
session_start();

// Check if user is logged in
if (!isset($_SESSION['username']) || !isset($_SESSION['user_id'])) {
    header('HTTP/1.1 401 Unauthorized');
    echo json_encode(['error' => 'Please log in to search']);
    exit();
}

// Validate CSRF token
if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
    header('HTTP/1.1 403 Forbidden');
    echo json_encode(['error' => 'Invalid request']);
    exit();
}

// DB connection
try {
    require 'config.php';
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    if ($conn->connect_error) {
        throw new Exception('Database connection failed');
    }
} catch (Exception $e) {
    header('HTTP/1.1 500 Internal Server Error');
    echo json_encode(['error' => 'Database connection failed']);
    exit();
}

// Get search query
$query = isset($_POST['query']) ? trim($_POST['query']) : '';

if (empty($query) || strlen($query) < 2) {
    echo json_encode(['products' => [], 'packages' => []]);
    exit();
}

// Search products
$products = [];
$stmt = $conn->prepare("SELECT id, name, description, price, category FROM products WHERE name LIKE ? OR description LIKE ? LIMIT 5");
$searchTerm = "%$query%";
$stmt->bind_param("ss", $searchTerm, $searchTerm);
$stmt->execute();
$result = $stmt->get_result();
while ($row = $result->fetch_assoc()) {
    $products[] = $row;
}
$stmt->close();

// Search packages
$packages = [];
$stmt = $conn->prepare("SELECT id, name, description, price FROM packages WHERE name LIKE ? OR description LIKE ? LIMIT 5");
$stmt->bind_param("ss", $searchTerm, $searchTerm);
$stmt->execute();
$result = $stmt->get_result();
while ($row = $result->fetch_assoc()) {
    $packages[] = $row;
}
$stmt->close();

$conn->close();

// Return results as JSON
header('Content-Type: application/json');
echo json_encode([
    'products' => $products,
    'packages' => $packages
]);
?>