<?php
require 'config.php';
initSecureSession();

logEsewaDebug("eSewa Success Page Accessed", $_GET);

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
if ($conn->connect_error) {
    logEsewaDebug("DB Connection Failed");
    die("Connection failed.");
}

// === Normalize ALL possible eSewa parameters ===
$transaction_uuid = $_GET['transaction_uuid'] ?? $_GET['oid'] ?? '';
$amount           = $_GET['total_amount'] ?? $_GET['amt'] ?? '';
$transaction_code = $_GET['transaction_code'] ?? $_GET['refId'] ?? '';
$status           = strtoupper($_GET['status'] ?? '');

logEsewaDebug("Normalized eSewa Params", [
    'transaction_uuid' => $transaction_uuid,
    'amount' => $amount,
    'transaction_code' => $transaction_code,
    'status' => $status,
    'raw_GET' => $_GET
]);

// === Validate Status (only proceed if COMPLETE) ===
if ($status !== 'COMPLETE' && $status !== 'SUCCESS') {
    logEsewaDebug("Payment not completed", ['status' => $status]);
    $_SESSION['payment_error'] = "Payment was not completed. Status: " . htmlspecialchars($status);
    header("Location: esewa_failure.php");
    exit();
}

// === Validate Transaction UUID ===
if (empty($transaction_uuid)) {
    logEsewaDebug("Missing transaction reference");
    $_SESSION['payment_error'] = "Payment reference missing. Please try again.";
    header("Location: esewa_failure.php");
    exit();
}

// === Determine Type & ID ===
$type = null;
$id = 0;

if (strpos($transaction_uuid, 'RENT-') === 0) {
    $type = 'rental';
    $parts = explode('-', $transaction_uuid);
    $id = isset($parts[1]) ? (int)$parts[1] : 0;
} elseif (strpos($transaction_uuid, 'BOOK-') === 0) {
    $type = 'booking';
    $parts = explode('-', $transaction_uuid);
    $id = isset($parts[1]) ? (int)$parts[1] : 0;
} else {
    logEsewaDebug("Invalid transaction prefix", $transaction_uuid);
    $_SESSION['payment_error'] = "Invalid transaction format.";
    header("Location: esewa_failure.php");
    exit();
}

if ($id <= 0) {
    logEsewaDebug("Invalid ID extracted", ['id' => $id]);
    $_SESSION['payment_error'] = "Invalid booking/rental ID.";
    header("Location: esewa_failure.php");
    exit();
}

logEsewaDebug("Processing $type Payment", [
    'id' => $id,
    'transaction_uuid' => $transaction_uuid
]);

// === Fetch Payment Record ===
$payment = null;
if ($type === 'rental') {
    $stmt = $conn->prepare("
        SELECT p.*, r.total_price, r.user_id 
        FROM payments p 
        JOIN rentals r ON p.rental_id = r.id 
        WHERE p.transaction_id = ? AND r.id = ?
    ");
} else {
    $stmt = $conn->prepare("
        SELECT p.*, b.total_price, b.user_id 
        FROM payments p 
        JOIN bookings b ON p.booking_id = b.id 
        WHERE p.transaction_id = ? AND b.id = ?
    ");
}
$stmt->bind_param("si", $transaction_uuid, $id);
$stmt->execute();
$result = $stmt->get_result();
$payment = $result->fetch_assoc();
$stmt->close();

if (!$payment) {
    logEsewaDebug("Payment record not found", [
        'transaction_uuid' => $transaction_uuid,
        'id' => $id
    ]);
    $_SESSION['payment_error'] = "Payment not found in system. Contact support.";
    header("Location: esewa_failure.php");
    exit();
}

// === Prevent Double Processing ===
if ($payment['status'] === 'completed') {
    logEsewaDebug("Payment already completed (idempotent)");
} else {
    $conn->autocommit(false);
    try {
        // Update booking/rental
        $table = $type === 'rental' ? 'rentals' : 'bookings';
        $stmt = $conn->prepare("UPDATE $table SET status = 'confirmed' WHERE id = ?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $stmt->close();

        // Update payment
        $final_amount = $amount ?: $payment['total_price'];
        $final_code = $transaction_code ?: 'TEST-' . substr(md5($transaction_uuid), 0, 8);

        $stmt = $conn->prepare("
            UPDATE payments 
            SET status = 'completed',
                transaction_code = ?,
                amount = ?
            WHERE transaction_id = ?
        ");
        $stmt->bind_param("sds", $final_code, $final_amount, $transaction_uuid);
        $stmt->execute();
        $stmt->close();

        $conn->commit();
        logEsewaDebug("Payment confirmed in DB");
    } catch (Exception $e) {
        $conn->rollback();
        logEsewaDebug("DB Update Failed", ['error' => $e->getMessage()]);
        $_SESSION['payment_error'] = "Failed to confirm payment.";
        header("Location: esewa_failure.php");
        exit();
    }
}

// === Store Success in Session ===
$_SESSION['payment_success'] = [
    'message' => "Payment successful! Your " . ($type === 'booking' ? 'package booking' : 'equipment rental') . " is confirmed.",
    'transaction_code' => $transaction_code ?: 'TEST-' . substr(md5($transaction_uuid), 0, 8),
    'amount' => $amount ?: $payment['total_price'],
    'type' => $type,
    'id' => $id
];

// === Clear redirect flag ===
unset($_SESSION['esewa_redirect_active']);

// === Redirect to correct success page ===
$redirect = $type === 'rental' ? 'rent_form.php' : 'bookings.php';
header("Location: $redirect?payment_success=1");
exit();
?>