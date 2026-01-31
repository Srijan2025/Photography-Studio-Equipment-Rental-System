<?php
session_start();

header('Content-Type: application/json');

try {
    if (!file_exists('config.php')) {
        throw new Exception('Configuration file (config.php) is missing.');
    }
    require 'config.php';
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    if ($conn->connect_error) {
        throw new Exception('Database connection failed: ' . $conn->connect_error);
    }

    if (!isset($_SESSION['user_id'])) {
        echo json_encode(['error' => 'Unauthorized access']);
        exit();
    }

    $user_id = $_SESSION['user_id'];
    $stmt = $conn->prepare("
        SELECT n.id, n.message, n.status, n.is_read, n.created_at, n.feedback_id,
               COALESCE(p.name, pkg.name, 'Unknown Item') AS item_name,
               n.rental_id, n.booking_id
        FROM notifications n
        LEFT JOIN rentals r ON n.rental_id = r.id
        LEFT JOIN products p ON r.product_id = p.id
        LEFT JOIN bookings b ON n.booking_id = b.id
        LEFT JOIN packages pkg ON b.package_id = pkg.id
        WHERE n.user_id = ?
        ORDER BY n.created_at DESC
    ");
    if (!$stmt) {
        throw new Exception('Prepare failed: ' . $conn->error);
    }
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $notifications = [];
    while ($row = $result->fetch_assoc()) {
        $notifications[] = [
            'id' => $row['id'],
            'message' => htmlspecialchars($row['message']),
            'status' => htmlspecialchars($row['status']),
            'is_read' => (bool)$row['is_read'],
            'created_at' => $row['created_at'],
            'item_name' => htmlspecialchars($row['item_name']),
            'rental_id' => $row['rental_id'],
            'booking_id' => $row['booking_id'],
            'feedback_id' => $row['feedback_id']
        ];
    }
    $stmt->close();
    echo json_encode($notifications);
} catch (Exception $e) {
    error_log('Error in get_notification.php for user_id ' . ($user_id ?? 'unknown') . ': ' . $e->getMessage());
    echo json_encode(['error' => 'Server error occurred']);
} finally {
    if (isset($conn) && $conn instanceof mysqli) {
        $conn->close();
    }
}
?>