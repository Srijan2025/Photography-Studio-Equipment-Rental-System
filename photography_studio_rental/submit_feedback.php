<?php
ob_start(); // Start output buffering
session_start();

// Prevent caching
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");
header('Content-Type: application/json');

// Force debug mode for logging, but disable display
error_reporting(E_ALL);
ini_set('display_errors', 0);
$debug = true;

// Check if user is logged in
if (!isset($_SESSION['user_id']) || !isset($_SESSION['username'])) {
    error_log('Unauthorized access attempt in submit_feedback.php');
    ob_end_clean();
    echo json_encode(['success' => false, 'message' => 'Unauthorized access. Please log in.']);
    exit();
}

// Verify CSRF token
if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
    error_log('Invalid CSRF token in submit_feedback.php for user_id ' . ($_SESSION['user_id'] ?? 'unknown'));
    ob_end_clean();
    echo json_encode(['success' => false, 'message' => 'Invalid CSRF token.']);
    exit();
}

// Log raw POST data
error_log('Raw POST data: ' . print_r($_POST, true));

// Database connection
try {
    require 'config.php';
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    if ($conn->connect_error) {
        throw new Exception('Database connection failed: ' . $conn->connect_error);
    }
    error_log('Database connection established in submit_feedback.php for user_id ' . $_SESSION['user_id']);
} catch (Exception $e) {
    error_log('Database connection error in submit_feedback.php: ' . $e->getMessage());
    ob_end_clean();
    echo json_encode(['success' => false, 'message' => 'Database connection error. Please try again later.']);
    exit();
}

// Function to add admin notifications
function addAdminNotification($conn, $type, $item_id) {
    $stmt = $conn->prepare("INSERT INTO admin_notifications (type, item_id) VALUES (?, ?)");
    $stmt->bind_param("si", $type, $item_id);
    $result = $stmt->execute();
    $stmt->close();
    return $result;
}

// Sanitize input
$user_id = (int)$_SESSION['user_id'];
$item_id = isset($_POST['item_id']) ? filter_var($_POST['item_id'], FILTER_VALIDATE_INT) : 0;
$item_type = isset($_POST['item_type']) ? trim(strtolower($_POST['item_type'])) : '';
$rating = isset($_POST['rating']) ? filter_var($_POST['rating'], FILTER_VALIDATE_INT) : 0;
$comment = isset($_POST['comment']) ? trim(filter_var($_POST['comment'], FILTER_SANITIZE_STRING)) : '';

error_log('Sanitized data: user_id=' . $user_id . ', item_id=' . var_export($item_id, true) . ', item_type=' . $item_type . ', rating=' . $rating . ', comment=' . $comment);

// Validate input
$errors = [];
if ($item_id === false || $item_id <= 0) {
    $errors[] = 'Invalid item ID.';
}
$valid_types = ['rental', 'booking'];
if (!in_array($item_type, $valid_types)) {
    $errors[] = 'Invalid item type. Must be one of: ' . implode(', ', $valid_types);
}
if ($rating < 1 || $rating > 5) {
    $errors[] = 'Rating must be between 1 and 5.';
}
if (empty($comment)) {
    $errors[] = 'Comment is required.';
}

// Verify user_id
$stmt = $conn->prepare("SELECT id FROM users WHERE id = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$result = $stmt->get_result();
if ($result->num_rows === 0) {
    $errors[] = 'Invalid user ID.';
}
$stmt->close();

if (!empty($errors)) {
    error_log('Validation errors in submit_feedback.php: ' . implode(' ', $errors));
    ob_end_clean();
    echo json_encode(['success' => false, 'message' => implode(' ', $errors)]);
    $conn->close();
    exit();
}

// Set nullable IDs
$rental_id = ($item_type === 'rental') ? $item_id : null;
$booking_id = ($item_type === 'booking') ? $item_id : null;

// Check for duplicate feedback
$stmt = $conn->prepare("SELECT id FROM feedback WHERE user_id = ? AND ((rental_id = ? AND ? IS NOT NULL) OR (booking_id = ? AND ? IS NOT NULL))");
$stmt->bind_param("iiiii", $user_id, $rental_id, $rental_id, $booking_id, $booking_id);
$stmt->execute();
$result = $stmt->get_result();
if ($result->num_rows > 0) {
    $errors[] = 'Feedback already submitted for this item.';
}
$stmt->close();

if (!empty($errors)) {
    error_log('Duplicate feedback error in submit_feedback.php: ' . implode(' ', $errors));
    ob_end_clean();
    echo json_encode(['success' => false, 'message' => implode(' ', $errors)]);
    $conn->close();
    exit();
}

// Validate item existence
$valid_statuses = ['completed', 'delivered', 'returned'];
$placeholders = implode(',', array_fill(0, count($valid_statuses), '?'));
if ($item_type === 'rental') {
    $query = "SELECT id FROM rentals WHERE id = ? AND user_id = ? AND status IN ($placeholders)";
    $stmt = $conn->prepare($query);
    $params = [$rental_id, $user_id, ...$valid_statuses];
    $stmt->bind_param(str_repeat('s', count($params)), ...$params);
} else {
    $query = "SELECT id FROM bookings WHERE id = ? AND user_id = ? AND status IN ($placeholders)";
    $stmt = $conn->prepare($query);
    $params = [$booking_id, $user_id, ...$valid_statuses];
    $stmt->bind_param(str_repeat('s', count($params)), ...$params);
}
$stmt->execute();
$result = $stmt->get_result();
if ($result->num_rows === 0) {
    $errors[] = 'Invalid or non-completed item.';
}
$stmt->close();

if (!empty($errors)) {
    error_log('Item validation error in submit_feedback.php: ' . implode(' ', $errors));
    ob_end_clean();
    echo json_encode(['success' => false, 'message' => implode(' ', $errors)]);
    $conn->close();
    exit();
}

// Insert feedback
try {
    $conn->begin_transaction();
    $stmt = $conn->prepare("INSERT INTO feedback (user_id, rental_id, booking_id, rating, comment, created_at) VALUES (?, ?, ?, ?, ?, NOW())");
    $stmt->bind_param("iiiss", $user_id, $rental_id, $booking_id, $rating, $comment);
    $stmt->execute();
    $feedback_id = $conn->insert_id;
    $stmt->close();

    // ✅ CRITICAL: ADD ADMIN NOTIFICATION FOR NEW FEEDBACK
    addAdminNotification($conn, 'feedback', $feedback_id);
    error_log('Admin notification created for feedback_id: ' . $feedback_id);

    // Update notification
    if ($rental_id) {
        $update_stmt = $conn->prepare("UPDATE notifications SET feedback_id = ? WHERE rental_id = ? AND user_id = ?");
        $update_stmt->bind_param("iii", $feedback_id, $rental_id, $user_id);
    } else {
        $update_stmt = $conn->prepare("UPDATE notifications SET feedback_id = ? WHERE booking_id = ? AND user_id = ?");
        $update_stmt->bind_param("iii", $feedback_id, $booking_id, $user_id);
    }
    if (!$update_stmt->execute()) {
        error_log('Failed to update notification: ' . $update_stmt->error);
    }
    $update_stmt->close();

    $conn->commit();
    error_log('Feedback submitted successfully for feedback_id: ' . $feedback_id);
    ob_end_clean();
    echo json_encode(['success' => true, 'message' => 'Feedback submitted successfully! The admin has been notified.']);
} catch (Exception $e) {
    $conn->rollback();
    error_log('Feedback submission failed: ' . $e->getMessage());
    ob_end_clean();
    echo json_encode(['success' => false, 'message' => $debug ? $e->getMessage() : 'Error submitting feedback.']);
} finally {
    $conn->close();
}
?>