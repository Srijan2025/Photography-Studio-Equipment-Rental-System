<?php
session_start();
if (!isset($_SESSION['username'])) {
    header("Location: login.php");
    exit();
}

$conn = new mysqli('localhost', 'root', '', 'photography_rental');
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

$username = $_SESSION['username'];
$product_name = $conn->real_escape_string($_POST['product_name']);
$rental_start = $_POST['rental_start'];
$rental_end = $_POST['rental_end'];

if (strtotime($rental_end) < strtotime($rental_start)) {
    echo "<script>alert('End date must be after start date.'); history.back();</script>";
    exit();
}

// Optional: Add quantity if you want to support it in rental_requests
$quantity = isset($_POST['quantity']) && is_numeric($_POST['quantity']) && $_POST['quantity'] > 0 ? (int)$_POST['quantity'] : 1;

$stmt = $conn->prepare("INSERT INTO rental_requests (username, product_name, rental_start, rental_end, status, quantity) VALUES (?, ?, ?, ?, 'pending', ?)");
$stmt->bind_param("ssssi", $username, $product_name, $rental_start, $rental_end, $quantity);

if ($stmt->execute()) {
    echo "<script>alert('Rental request submitted!'); window.location.href='userpanel.php';</script>";
} else {
    echo "Error: " . $stmt->error;
}

$stmt->close();
$conn->close();
?>