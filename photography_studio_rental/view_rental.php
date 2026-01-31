<?php
session_start();

// Prevent back-button access
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");
header('Content-Type: application/json');

// Check if user is logged in
if (!isset($_SESSION['user_id']) || !isset($_SESSION['username'])) {
    echo json_encode(['error' => 'Unauthorized access.']);
    exit();
}

// Validate CSRF token
if (!isset($_GET['csrf_token']) || $_GET['csrf_token'] !== $_SESSION['csrf_token']) {
    echo json_encode(['error' => 'Invalid CSRF token.']);
    exit();
}

// DB connection
try {
    require 'config.php';
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    if ($conn->connect_error) {
        throw new Exception('Database connection failed: ' . $conn->connect_error);
    }
} catch (Exception $e) {
    error_log('Database connection error in view_rental.php: ' . $e->getMessage());
    echo json_encode(['error' => 'Database connection failed.']);
    exit();
}

// Get type and id from query parameters
$type = isset($_GET['type']) ? $_GET['type'] : '';
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if (!in_array($type, ['product', 'package']) || $id <= 0) {
    echo json_encode(['error' => 'Invalid request.']);
    exit();
}

// Fetch details based on type
if ($type === 'product') {
    $stmt = $conn->prepare("
        SELECT r.id, r.start_date AS rental_date, r.end_date AS return_date, 
               r.duration_days, r.total_price, r.quantity, r.status,
               p.name AS item_name, p.image_url, p.description
        FROM rentals r
        JOIN products p ON r.product_id = p.id
        WHERE r.id = ? AND r.user_id = ?
    ");
} else {
    $stmt = $conn->prepare("
        SELECT b.id, b.booking_date AS rental_date, b.end_date AS return_date, 
               b.duration_days, b.total_price, b.quantity, b.status, b.special_requests,
               pk.name AS item_name, pk.image_url, pk.description
        FROM bookings b
        JOIN packages pk ON b.package_id = pk.id
        WHERE b.id = ? AND b.user_id = ?
    ");
}

if (!$stmt) {
    error_log('Prepare failed in view_rental.php: ' . $conn->error);
    echo json_encode(['error' => 'Database query preparation failed.']);
    exit();
}

$stmt->bind_param("ii", $id, $_SESSION['user_id']);
$stmt->execute();
$result = $stmt->get_result();
$details = $result->fetch_assoc();
$stmt->close();
$conn->close();

if (!$details) {
    echo json_encode(['error' => 'No details found for this request.']);
    exit();
}

// Prepare response data
$response = [
    'item_name' => htmlspecialchars($details['item_name']),
    'type' => ucfirst($type),
    'description' => htmlspecialchars($details['description'] ?? 'No description available.'),
    'rental_date' => !empty($details['rental_date']) ? date('M d, Y', strtotime($details['rental_date'])) : 'N/A',
    'return_date' => !empty($details['return_date']) ? date('M d, Y', strtotime($details['return_date'])) : 'N/A',
    'duration_days' => htmlspecialchars($details['duration_days']),
    'total_price' => number_format($details['total_price'], 2),
    'status' => ucfirst(htmlspecialchars($details['status'])),
    'status_class' => strtolower($details['status']),
    'image_url' => !empty($details['image_url']) ? htmlspecialchars($details['image_url']) : ''
];

if ($type === 'product') {
    $response['quantity'] = htmlspecialchars($details['quantity']);
} else {
    $response['special_requests'] = !empty($details['special_requests']) ? htmlspecialchars($details['special_requests']) : 'None';
}

echo json_encode($response);
?>