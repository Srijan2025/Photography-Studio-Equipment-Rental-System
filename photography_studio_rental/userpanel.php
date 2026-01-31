<?php
// Set session cookie to expire when browser closes
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
    'httponly' => true,
    'samesite' => 'Strict'
]);
session_start();

// Regenerate session ID to prevent session fixation
if (!isset($_SESSION['regenerated'])) {
    session_regenerate_id(true);
    $_SESSION['regenerated'] = true;
}

// Prevent caching
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

// Check if user is logged in
if (!isset($_SESSION['username']) || !isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit();
}

// Generate CSRF token
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// DB connection
try {
    if (!file_exists('config.php')) {
        throw new Exception('Configuration file (config.php) is missing.');
    }
    require 'config.php';
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    if ($conn->connect_error) {
        throw new Exception('Database connection failed: ' . $conn->connect_error);
    }
} catch (Exception $e) {
    error_log('Database connection error in userpanel.php: ' . $e->getMessage());
    die('Sorry, something went wrong. Please try again later.');
}

// Fetch user details
$username = $_SESSION['username'];
$stmt = $conn->prepare("SELECT * FROM users WHERE username = ?");
if (!$stmt) {
    error_log('Prepare failed for user fetch in userpanel.php: ' . $conn->error);
    die('Sorry, something went wrong. Please try again later.');
}
$stmt->bind_param("s", $username);
$stmt->execute();
$userResult = $stmt->get_result();
if ($userResult->num_rows === 0) {
    session_destroy();
    header('Location: login.php');
    exit();
}
$user = $userResult->fetch_assoc();
$stmt->close();
$_SESSION['user_id'] = $user['id'];
$user_id = $user['id'];

// Fetch unread notification count
$stmt = $conn->prepare("SELECT COUNT(*) as unread_count FROM notifications WHERE user_id = ? AND is_read = 0");
if (!$stmt) {
    error_log('Prepare failed for notification count in userpanel.php: ' . $conn->error);
    $unread_count = 0;
} else {
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $unread_count = $stmt->get_result()->fetch_assoc()['unread_count'];
    $stmt->close();
}

// Fetch all categories from the database
$categories_result = $conn->query("SELECT * FROM categories ORDER BY name");
$categories = [];
if ($categories_result && $categories_result->num_rows > 0) {
    while ($category = $categories_result->fetch_assoc()) {
        $categories[$category['name']] = ucwords(str_replace('-', ' ', $category['name']));
    }
} else {
    // Default categories if none exist
    $categories = [
        'digital-cameras' => 'Digital Cameras',
        'lenses' => 'Lenses',
        'memory-cards' => 'Memory Cards',
        'camera-bags' => 'Camera Bags',
        'tripods' => 'Tripods',
        'lighting' => 'Lighting',
        'accessories' => 'Accessories',
        'air-drones' => 'Air Drones'
    ];
}

// Fetch products by category
$products_by_category = [];
foreach ($categories as $cat_key => $cat_name) {
    $stmt = $conn->prepare("SELECT id, name, price, image_url, description, stock_quantity, category FROM products WHERE category = ?");
    if (!$stmt) {
        error_log('Prepare failed for category ' . $cat_key . ' in userpanel.php: ' . $conn->error);
        continue;
    }
    $stmt->bind_param("s", $cat_key);
    $stmt->execute();
    $products_by_category[$cat_key] = $stmt->get_result();
    $stmt->close();
}

// Sanitize profile image URL
$profile_image = !empty($_SESSION['profile_image']) ? htmlspecialchars($_SESSION['profile_image']) : (!empty($user['profile_image']) ? htmlspecialchars($user['profile_image']) : '');
if ($profile_image && !preg_match('/^https?:\/\/[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}(\/.*)?$/', $profile_image)) {
    $profile_image = 'https://ui-avatars.com/api/?name=' . urlencode($user['fullname'] ?: $_SESSION['username']) . '&size=36&background=4a6fa5&color=fff&bold=true';
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>User Panel - Photography Equipment Rental</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" integrity="sha512-iecdLmaskl7CVkqkXNQ/ZH/XLlvWZOJyj7Yy7tcenmpD1ypASozpmT/E0iPtmFIB46ZmdtAc9eNBvH0H/ZpiBw==" crossorigin="anonymous" referrerpolicy="no-referrer" />
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/swiper@10/swiper-bundle.min.css" />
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
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background-color: var(--light);
            color: var(--dark);
            display: flex;
            flex-direction: column;
            min-height: 100vh;
        }
        header.navbar {
            background: linear-gradient(to right, #dbeeff, #c9ddff);
            padding: 0.4rem 0.8rem;
            border-bottom: 3px solid var(--primary);
            position: fixed;
            top: 0;
            left: 0;
            z-index: 1000;
            width: 100%;
            box-shadow: 0 2px 5px rgba(42, 111, 219, 0.2);
        }
        .container.nav-container {
            max-width: 100%;
            margin: 0;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: nowrap;
            padding: 0.2rem 0;
        }
        .logo {
            font-weight: 700;
            font-size: 1.4rem;
            color: var(--primary);
            margin: 0;
            padding: 0;
            white-space: nowrap;
        }
        nav.nav-links {
            display: flex;
            align-items: center;
            gap: 0.2rem;
            margin: 0 0.3rem;
            flex-grow: 1;
            justify-content: center;
            margin-left: 2rem;
        }
        nav.nav-links a {
            color: #4a6bbf;
            text-decoration: none;
            font-weight: 600;
            padding: 0.4rem 0.8rem;
            border-radius: 6px;
            transition: all 0.3s ease;
            white-space: nowrap;
            font-size: 0.95rem;
        }
        nav.nav-links a:hover {
            background-color: var(--primary);
            color: var(--light);
            transform: scale(1.05);
        }
        .nav-user-section {
            display: flex;
            align-items: center;
            gap: 0.3rem;
            font-weight: 600;
            color: var(--dark);
            white-space: nowrap;
            max-width: 250px;
            margin-left: 4rem;
        }
        .btn {
            padding: 8px 16px;
            background: var(--primary);
            border: none;
            border-radius: 20px;
            font-weight: 700;
            cursor: pointer;
            color: var(--light);
            transition: background-color 0.3s ease;
            text-decoration: none;
            display: inline-block;
            font-size: 0.9rem;
        }
        .btn:hover {
            background-color: var(--primary-dark);
        }
        .btn.logout-btn {
            background: var(--primary);
            color: var(--light);
            padding: 0.4rem 0.8rem;
            border-radius: 6px;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            transition: all 0.3s ease;
            white-space: nowrap;
        }
        .btn.logout-btn:hover {
            background-color: var(--primary-dark);
        }
        .category-card .btn,
        .package-card .btn {
            display: inline-block;
            margin: 0.2rem;
        }
        .btn.rent-now,
        .btn.check-availability,
        .btn.book-now {
            padding: 8px 16px;
            background: var(--primary);
            border: none;
            border-radius: 20px;
            font-weight: 700;
            cursor: pointer;
            color: var(--light);
            transition: background-color 0.3s ease;
            text-decoration: none;
            display: inline-block;
            font-size: 0.9rem;
        }
        .btn.rent-now:hover,
        .btn.check-availability:hover,
        .btn.book-now:hover {
            background-color: var(--primary-dark);
        }
        section.hero {
            background: #c9ddff;
            padding: 5rem 2rem 2rem;
            text-align: center;
            padding-top: 70px;
        }
        .hero-content h2 {
            color: var(--primary);
            margin-bottom: 0.5rem;
            font-size: 2rem;
        }
        .hero-content p {
            color: #2a4b8d;
            font-size: 1.2rem;
        }
        .search-container {
            max-width: 600px;
            margin: 20px auto;
            position: relative;
        }
        .search-box {
            width: 100%;
            padding: 14px 20px;
            border: 2px solid var(--primary);
            border-radius: 30px;
            font-size: 16px;
            outline: none;
            box-shadow: 0 4px 15px rgba(42, 111, 219, 0.15);
            transition: all 0.3s ease;
        }
        .search-box:focus {
            border-color: var(--primary-dark);
            box-shadow: 0 4px 20px rgba(42, 111, 219, 0.25);
        }
        .search-icon {
            position: absolute;
            right: 35px;
            top: 50%;
            transform: translateY(-50%);
            color: var(--primary);
            font-size: 18px;
        }
        .search-results {
            position: absolute;
            top: 100%;
            left: 0;
            right: 0;
            background: var(--white);
            border-radius: 10px;
            box-shadow: 0 5px 25px rgba(0, 0, 0, 0.15);
            max-height: 300px;
            overflow-y: auto;
            z-index: 1000;
            display: none;
            margin-top: 5px;
        }
        .search-result-item {
            padding: 12px 20px;
            border-bottom: 1px solid var(--gray);
            cursor: pointer;
            transition: background-color 0.2s ease;
            display: flex;
            align-items: center;
        }
        .search-result-item:hover {
            background-color: #f8f9fa;
        }
        .search-result-item:last-child {
            border-bottom: none;
        }
        .search-result-icon {
            margin-right: 12px;
            color: var(--primary);
            font-size: 16px;
        }
        .search-result-content {
            flex: 1;
        }
        .search-result-name {
            font-weight: 600;
            color: #2a4b8d;
            margin-bottom: 4px;
        }
        .search-result-desc {
            font-size: 12px;
            color: #666;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }
        .search-result-price {
            font-weight: 700;
            color: var(--primary);
            margin-left: 10px;
            white-space: nowrap;
        }
        .search-result-type {
            background: #e3f2fd;
            color: var(--info);
            padding: 2px 8px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: 600;
            margin-left: 10px;
        }
        .no-results {
            padding: 20px;
            text-align: center;
            color: #666;
            font-style: italic;
        }
        .search-loading {
            display: none;
            text-align: center;
            padding: 15px;
        }
        .search-loading::after {
            content: "";
            display: inline-block;
            width: 20px;
            height: 20px;
            border: 2px solid #f3f3f3;
            border-top: 2px solid var(--primary);
            border-radius: 50%;
            animation: spin 1s linear infinite;
        }
        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }
        .recommended-section {
            max-width: 1200px;
            margin: 2rem auto;
            padding: 0 15px;
        }
        .recommended-section h2 {
            font-size: 1.8rem;
            color: var(--primary);
            text-align: center;
            margin-bottom: 1.5rem;
        }
        .swiper {
            width: 100%;
            padding-bottom: 2rem;
        }
        .swiper-slide {
            display: flex;
            justify-content: center;
        }
        .recommended-card {
            background: var(--white);
            border-radius: 12px;
            box-shadow: 0 0 15px rgba(42, 111, 219, 0.2);
            padding: 1rem;
            text-align: center;
            width: 300px;
            position: relative;
            transition: transform 0.3s ease, box-shadow 0.3s ease;
        }
        .recommended-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 0 20px rgba(42, 111, 219, 0.4);
        }
        .recommended-card img {
            width: 100%;
            height: 150px;
            object-fit: cover;
            border-radius: 8px;
            margin-bottom: 0.8rem;
        }
        .recommended-card h4 {
            color: var(--primary);
            font-size: 1.2rem;
            margin-bottom: 0.5rem;
        }
        .recommended-card p.description {
            color: #2a4b8d;
            font-size: 0.9rem;
            margin-bottom: 0.8rem;
            display: -webkit-box;
            -webkit-line-clamp: 3;
            -webkit-box-orient: vertical;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .recommended-card .price {
            font-weight: 700;
            color: var(--primary);
            margin-bottom: 0.8rem;
        }
        .recommended-card .item-type {
            position: absolute;
            top: 10px;
            left: 10px;
            padding: 4px 10px;
            border-radius: 12px;
            font-size: 0.8rem;
            font-weight: 600;
            color: var(--white);
        }
        .recommended-card .item-type.product {
            background: var(--info);
        }
        .recommended-card .item-type.package {
            background: var(--success);
        }
        .swiper-button-prev,
        .swiper-button-next {
            color: var(--primary);
            background: rgba(255, 255, 255, 0.8);
            border-radius: 50%;
            width: 40px;
            height: 40px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .swiper-button-prev::after,
        .swiper-button-next::after {
            font-size: 20px;
        }
        .swiper-pagination-bullet {
            background: var(--primary);
        }
        .category-section, .section {
            padding: 2rem 3rem;
            max-width: 1200px;
            margin: 0 auto 3rem auto;
        }
        .section-title {
            font-size: 1.8rem;
            margin-bottom: 1.5rem;
            color: var(--primary);
            text-align: center;
        }
        .category-grid {
            display: flex;
            overflow-x: auto;
            gap: 1.5rem;
            padding-bottom: 0.5rem;
            -webkit-overflow-scrolling: touch;
        }
        .category-grid::-webkit-scrollbar {
            height: 8px;
        }
        .category-grid::-webkit-scrollbar-thumb {
            background-color: var(--primary);
            border-radius: 4px;
        }
        .category-card {
            flex: 0 0 250px;
            background: #c9ddff;
            padding: 0.8rem;
            border-radius: 12px;
            box-shadow: 0 0 10px rgba(42, 111, 219, 0.3);
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
            transition: transform 0.3s ease;
        }
        .category-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 0 15px var(--primary);
        }
        .category-img {
            width: 100%;
            height: 120px;
            object-fit: cover;
            border-radius: 10px;
            margin-bottom: 0.7rem;
            background-color: #c3dbff;
        }
        .category-card h3 {
            color: var(--primary);
            margin-bottom: 0.4rem;
            font-size: 1.1rem;
        }
        .category-card .description {
            font-size: 13px;
            color: #2a4b8d;
            flex-grow: 1;
            margin-bottom: 0.4rem;
            display: -webkit-box;
            -webkit-line-clamp: 3;
            -webkit-box-orient: vertical;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .category-card .description.expanded {
            -webkit-line-clamp: unset;
            overflow: visible;
        }
        .category-card .read-more {
            color: var(--primary);
            font-size: 0.85rem;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            margin-bottom: 0.4rem;
        }
        .category-card .read-more:hover {
            text-decoration: underline;
        }
        .category-card p strong {
            color: var(--primary);
            font-weight: 700;
        }
        .slider-container {
            position: relative;
            overflow: hidden;
            max-width: 1200px;
            margin: 0 auto;
            padding: 0 3rem;
        }
        .slider-track {
            display: flex;
            overflow-x: auto;
            scroll-behavior: smooth;
            gap: 1.5rem;
            padding: 1rem 0;
            scrollbar-width: none;
        }
        .slider-track::-webkit-scrollbar {
            display: none;
        }
        .package-card {
            flex: 0 0 300px;
            background: #a3c4ff;
            border-radius: 12px;
            padding: 2rem;
            box-shadow: 0 0 15px rgba(42, 111, 219, 0.4);
            text-align: center;
            transition: transform 0.3s;
        }
        .package-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 0 20px rgba(42, 111, 219, 0.5);
        }
        .package-img {
            width: 100%;
            max-height: 150px;
            object-fit: cover;
            border-radius: 8px;
            margin-bottom: 0.8rem;
        }
        .package-card h4 {
            color: var(--primary);
            margin-bottom: 0.5rem;
        }
        .package-card .description {
            color: #2a4b8d;
            margin-bottom: 1rem;
            font-size: 0.9rem;
            display: -webkit-box;
            -webkit-line-clamp: 3;
            -webkit-box-orient: vertical;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .package-card .description.expanded {
            -webkit-line-clamp: unset;
            overflow: visible;
        }
        .package-card .read-more {
            color: var(--primary);
            font-size: 0.85rem;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            display: inline-block;
            margin-bottom: 1rem;
        }
        .package-card .read-more:hover {
            text-decoration: underline;
        }
        .slider-btn {
            position: absolute;
            top: 50%;
            transform: translateY(-50%);
            background: var(--primary);
            color: var(--white);
            border: none;
            font-size: 2rem;
            padding: 0.4rem 1rem;
            border-radius: 50%;
            cursor: pointer;
            z-index: 1;
            transition: background 0.3s;
        }
        .slider-btn:hover {
            background: var(--primary-dark);
        }
        .slider-btn.left {
            left: 10px;
        }
        .slider-btn.right {
            right: 10px;
        }
        .availability-form {
            display: flex;
            flex-wrap: wrap;
            gap: 0.5rem;
            margin: 0.5rem 0;
            justify-content: center;
        }
        .availability-form input[type="date"] {
            padding: 6px;
            border: 1.5px solid var(--gray);
            border-radius: 6px;
            font-size: 0.9rem;
            width: 120px;
        }
        .availability-form .date-error {
            color: var(--danger);
            font-size: 0.8rem;
            display: none;
            width: 100%;
            text-align: center;
        }
        .availability-message {
            font-size: 0.9rem;
            font-weight: 600;
            margin: 0.5rem 0;
            text-align: center;
        }
        .availability-message.available {
            color: var(--success);
        }
        .availability-message.unavailable {
            color: var(--danger);
        }
        .availability-message.loading::before {
            content: '';
            display: inline-block;
            width: 16px;
            height: 16px;
            border: 2px solid var(--primary);
            border-top-color: transparent;
            border-radius: 50%;
            animation: spin 1s linear infinite;
            margin-right: 8px;
        }
        .footer {
            background: linear-gradient(to right, #e6f0ff, #f0f4ff);
            color: var(--dark);
            padding: 50px 20px;
            border-top: 3px solid var(--primary);
            box-shadow: 0 -5px 15px rgba(42, 111, 219, 0.1);
            margin-top: auto;
        }
        .footer-content {
            max-width: 1200px;
            margin: auto;
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
            gap: 40px;
            padding-bottom: 30px;
        }
        .footer h3 {
            color: var(--primary);
            font-size: 1.25rem;
            margin-bottom: 15px;
        }
        .footer h3::after {
            content: "";
            display: block;
            width: 40px;
            height: 3px;
            background-color: var(--primary);
            margin-top: 6px;
            border-radius: 2px;
        }
        .footer p, .footer a {
            font-size: 0.95rem;
            color: var(--dark);
            line-height: 1.6;
        }
        .footer a {
            text-decoration: none;
            font-weight: 500;
            transition: color 0.3s ease;
        }
        .footer a:hover {
            color: var(--primary-dark);
            text-decoration: underline;
        }
        .footer-contact p,
        .footer-about p,
        .footer-developer p {
            background: #ffffffd0;
            padding: 10px 15px;
            border-left: 4px solid var(--primary);
            border-radius: 8px;
            margin-bottom: 10px;
            box-shadow: 0 2px 5px rgba(42, 111, 219, 0.05);
        }
        .footer-bottom {
            text-align: center;
            border-top: 1px solid #c3d9f7;
            padding-top: 20px;
            font-size: 0.9rem;
            color: #555;
            margin-top: 20px;
        }
        .welcome-user {
            font-weight: 500;
            color: var(--dark);
            font-size: 0.95rem;
        }
        .user-profile {
            cursor: pointer;
        }
        .profile-circle {
            width: 36px;
            height: 36px;
            border-radius: 50%;
            background: var(--primary);
            color: var(--white);
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: bold;
            font-size: 0.95rem;
            transition: background 0.3s ease;
        }
        .profile-circle:hover {
            background: var(--primary-dark);
        }
        .notification-bell {
            position: relative;
            cursor: pointer;
            font-size: 1.2rem;
            color: var(--primary);
            margin-left: -80px;
            margin-right: 0.6rem;
        }
        .notification-count {
            position: absolute;
            top: -8px;
            right: -8px;
            background: var(--danger);
            color: var(--white);
            border-radius: 50%;
            padding: 2px 6px;
            font-size: 0.75rem;
            font-weight: bold;
        }
        .modal-overlay, .notification-modal, .feedback-modal {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0, 0, 0, 0.5);
            display: none;
            justify-content: center;
            align-items: center;
            z-index: 1000;
        }
        .modal-content {
            background: var(--white);
            padding: 20px 30px;
            border-radius: 10px;
            max-width: 400px;
            width: 90%;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.2);
        }
        .modal-content form label {
            display: block;
            margin: 10px 0 5px 0;
            font-weight: 600;
            color: var(--primary);
        }
        .modal-content form input,
        .modal-content form select,
        .modal-content form textarea {
            width: 100%;
            padding: 8px 10px;
            border: 1.5px solid var(--gray);
            border-radius: 6px;
            font-size: 1rem;
        }
        .modal-content form textarea {
            min-height: 100px;
            resize: vertical;
            max-height: 200px;
        }
        .modal-content form div:has(button) {
            display: flex;
            justify-content: space-between;
            margin-top: 1rem;
        }
        .modal-content form button {
            width: 48%;
            font-weight: 700;
            padding: 8px;
        }
        .notification-modal-content {
            background: var(--white);
            padding: 40px 20px 20px 20px;
            border-radius: 10px;
            max-width: 500px;
            width: 90%;
            max-height: 80vh;
            overflow-y: auto;
            box-shadow: 0 2px 15px rgba(0, 0, 0, 0.3);
            position: relative;
        }
        .notification-modal-content h3 {
            color: var(--primary);
            margin-bottom: 15px;
            font-size: 1.5rem;
        }
        .notification-item {
            padding: 10px;
            margin-bottom: 10px;
            border-left: 4px solid var(--primary);
            background: var(--light);
            border-radius: 6px;
            cursor: pointer;
            transition: background 0.3s;
        }
        .notification-item.unread {
            background: #e6f0ff;
            font-weight: 500;
        }
        .notification-item:hover {
            background: #d9e6ff;
        }
        .notification-item p {
            margin: 5px 0;
            font-size: 0.9rem;
            color: var(--dark);
        }
        .notification-item .status {
            display: inline-block;
            padding: 5px 10px;
            border-radius: 12px;
            font-size: 0.8rem;
            font-weight: 600;
        }
        .notification-item .status.pending {
            background: #fff3e0;
            color: var(--warning);
        }
        .notification-item .status.active,
        .notification-item .status.approved {
            background: #e8f5e9;
            color: var(--success);
        }
        .notification-item .status.completed {
            background: #e3f2fd;
            color: var(--info);
        }
        .notification-item .status.canceled,
        .notification-item .status.rejected {
            background: #ffebee;
            color: var(--danger);
        }
        .notification-item .timestamp {
            font-size: 0.75rem;
            color: #555;
        }
        .notification-buttons {
            display: flex;
            justify-content: space-between;
            margin-top: 15px;
        }
        .feedback-modal-content {
            position: relative;
            background: var(--white);
            padding: 40px 25px 25px 25px;
            border-radius: 12px;
            max-width: 450px;
            width: 90%;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.15);
            border: 1px solid var(--gray);
        }
        .feedback-modal-content h3 {
            color: var(--primary);
            font-size: 1.6rem;
            margin-bottom: 20px;
            font-weight: 700;
            text-align: center;
        }
        .feedback-modal-content h3::after {
            content: "";
            display: block;
            width: 50px;
            height: 3px;
            background-color: var(--primary);
            margin: 8px auto;
            border-radius: 2px;
        }
        .feedback-modal-content form label {
            display: block;
            margin: 15px 0 5px 0;
            font-weight: 600;
            color: var(--primary);
            font-size: 1rem;
        }
        .feedback-modal-content form input,
        .feedback-modal-content form select,
        .feedback-modal-content form textarea {
            width: 100%;
            padding: 10px 12px;
            border: 1px solid var(--gray);
            border-radius: 8px;
            font-size: 0.95rem;
            background: #f9f9f9;
            transition: border-color 0.3s ease, box-shadow 0.3s ease;
            box-sizing: border-box;
        }
        .feedback-modal-content form input:focus,
        .feedback-modal-content form select:focus,
        .feedback-modal-content form textarea:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 8px rgba(42, 111, 219, 0.2);
        }
        .feedback-modal-content form input[readonly] {
            background: #e8ecef;
            cursor: not-allowed;
        }
        .feedback-modal-content form textarea {
            min-height: 120px;
            resize: vertical;
        }
        .feedback-message {
            font-size: 0.9rem;
            margin: 12px 0;
            text-align: center;
            font-weight: 500;
        }
        .feedback-message.success {
            color: var(--success);
            background: #e8f5e9;
            padding: 8px;
            border-radius: 6px;
        }
        .feedback-message.error {
            color: var(--danger);
            background: #ffebee;
            padding: 8px;
            border-radius: 6px;
        }
        .feedback-form-buttons {
            display: flex;
            justify-content: space-between;
            gap: 10px;
            margin-top: 20px;
        }
        .feedback-form-buttons .btn {
            flex: 1;
            padding: 12px;
            font-size: 0.95rem;
            font-weight: 700;
            border-radius: 8px;
            transition: all 0.3s ease;
        }
        .modal-close-btn {
            position: absolute;
            top: 10px;
            right: 10px;
            background: none;
            color: var(--danger);
            border: none;
            font-size: 1.5rem;
            font-weight: bold;
            cursor: pointer;
            transition: color 0.3s ease;
        }
        .modal-close-btn:hover {
            color: #c62828;
        }
        @media (max-width: 768px) {
            .container.nav-container {
                flex-direction: column;
                align-items: flex-start;
                gap: 0.6rem;
                max-width: 100%;
                padding: 0.2rem 0.5rem;
            }
            nav.nav-links {
                margin: 0;
                width: 100%;
                justify-content: flex-start;
                flex-wrap: wrap;
                gap: 0.4rem;
            }
            nav.nav-links a {
                padding: 0.3rem 0.6rem;
                font-size: 0.9rem;
            }
            .nav-user-section {
                width: 100%;
                justify-content: space-between;
                gap: 0.4rem;
                max-width: none;
            }
            section.category-section,
            section.section {
                padding: 1rem;
            }
            .availability-form input[type="date"] {
                width: 100px;
            }
            .notification-modal-content,
            .feedback-modal-content {
                width: 95%;
                max-height: 70vh;
            }
            .search-container {
                padding: 0 15px;
            }
            .search-box {
                padding: 12px 16px;
                font-size: 14px;
            }
            .search-icon {
                right: 30px;
                font-size: 16px;
            }
            .search-results {
                left: 15px;
                right: 15px;
            }
            .recommended-card {
                width: 250px;
            }
        }
        @media (max-width: 480px) {
            .logo {
                font-size: 1.2rem;
            }
            .nav-user-section {
                flex-wrap: wrap;
            }
            .btn.logout-btn {
                padding: 0.3rem 0.6rem;
                font-size: 0.85rem;
            }
            .welcome-user {
                font-size: 0.9rem;
            }
            .profile-circle {
                width: 32px;
                height: 32px;
                font-size: 0.9rem;
            }
            .notification-modal-content,
            .feedback-modal-content {
                padding: 30px 15px 15px 15px;
            }
            .notification-item {
                padding: 8px;
            }
            .recommended-card {
                width: 200px;
            }
        }
        .popular-packages-label {
            font-size: 1.8rem;
            color: var(--primary);
            text-align: center;
            margin: 2rem 0 1rem 0;
            font-weight: 600;
        }
        .highlight {
            animation: highlight 2s ease;
            box-shadow: 0 0 25px rgba(42, 111, 219, 0.8);
            transform: scale(1.05);
            z-index: 10;
            position: relative;
        }
        @keyframes highlight {
            0% { box-shadow: 0 0 0 rgba(42, 111, 219, 0); transform: scale(1); }
            50% { box-shadow: 0 0 25px rgba(42, 111, 219, 0.8); transform: scale(1.05); }
            100% { box-shadow: 0 0 0 rgba(42, 111, 219, 0); transform: scale(1); }
        }
        .highlight-permanent {
            box-shadow: 0 0 25px rgba(42, 111, 219, 0.8);
            transform: scale(1.05);
            z-index: 10;
            position: relative;
            transition: all 0.3s ease;
        }
    </style>
</head>
<body>
    <header class="navbar">
        <div class="container nav-container">
            <h1 class="logo">Photography Studio Equipment Rental</h1>
            <nav class="nav-links">
                <a href="#categories">All Categories</a>
                <a href="#digital-cameras">Cameras</a>
                <a href="#packages">Packages</a>
                <a href="#contact">Contact</a>
                <a href="rental_history.php">Rental History</a>
            </nav>
            <div class="nav-user-section" aria-label="User navigation">
                <div class="notification-bell" onclick="toggleNotificationModal()" aria-label="Notifications, click to view" role="button" tabindex="0" onkeypress="if(event.key==='Enter'){toggleNotificationModal();}">
                    <i class="fa fa-bell"></i>
                    <?php if ($unread_count > 0): ?>
                        <span class="notification-count"><?= htmlspecialchars($unread_count) ?></span>
                    <?php endif; ?>
                </div>
                <div class="welcome-user">
                    Welcome, <?= htmlspecialchars($user['fullname']) ?>
                </div>
                <div class="user-profile" onclick="window.location.href='update_profile.php'"
                     aria-label="User profile, click to edit profile" role="button" tabindex="0"
                     onkeypress="if(event.key==='Enter'){window.location.href='update_profile.php';}">
                    <div class="profile-circle"
                         style="background-image: url('<?php
                             if (!empty($_SESSION['profile_image'])) {
                                 echo htmlspecialchars($_SESSION['profile_image']);
                             } elseif (!empty($user['profile_image'])) {
                                 echo htmlspecialchars($user['profile_image']);
                             } else {
                                 echo 'https://ui-avatars.com/api/?name=' . urlencode($user['fullname'] ?: $_SESSION['username']) . '&size=36&background=4a6fa5&color=fff&bold=true';
                             }
                         ?>');
                         background-size: cover;
                         background-position: center;">
                        <?php
                            if (empty($_SESSION['profile_image']) && empty($user['profile_image'])) {
                                echo strtoupper(substr($user['fullname'] ?: $_SESSION['username'], 0, 1));
                            }
                        ?>
                    </div>
                </div>
                <a href="logout.php" class="btn logout-btn">Logout</a>
            </div>
        </div>
    </header>

    <section class="hero" id="packages">
        <div class="hero-content">
            <h2>Welcome, <?= htmlspecialchars($_SESSION['username']) ?>!</h2>
            <p>Check availability, rent equipment, book packages, or provide feedback via notifications below.</p>
            <div class="search-container">
                <input type="text" id="searchInput" class="search-box" placeholder="Search for products..."
                       aria-label="Search for products or packages">
                <div class="search-icon">
                    <i class="fas fa-search"></i>
                </div>
                <div id="searchResults" class="search-results">
                    <div class="search-loading"></div>
                </div>
            </div>
        </div>
        <!-- Recommended Slider -->
        <div class="recommended-section">
            <h2>Recommended For You</h2>
            <div class="recommended-slider-container">
                <div class="swiper" id="recommendedSlider">
                    <div class="swiper-wrapper" id="recommendedItems"></div>
                    <div class="swiper-button-prev"></div>
                    <div class="swiper-button-next"></div>
                    <div class="swiper-pagination"></div>
                </div>
            </div>
        </div>
    </section>

    <!-- Popular Packages Label -->
    <div class="popular-packages-label">Popular Packages</div>

    <!-- Packages Slider -->
    <div class="slider-container">
        <div class="slider-track" id="packageSlider">
            <?php
            $packages = $conn->query("SELECT * FROM packages");
            if (!$packages) {
                error_log('Query failed for packages in userpanel.php: ' . $conn->error);
                echo '<p>Error loading packages. Please try again later.</p>';
            } elseif ($packages->num_rows === 0) {
                echo '<p>No packages available at this time.</p>';
            } else {
                while ($package = $packages->fetch_assoc()):
            ?>
                <div class="package-card" data-package-id="<?= $package['id'] ?>">
                    <img src="<?= htmlspecialchars($package['image_url'] ?? 'placeholder.jpg') ?>" alt="<?= htmlspecialchars($package['name']) ?>" class="package-img" />
                    <h4><?= htmlspecialchars($package['name']) ?></h4>
                    <p class="description" data-full-description="<?= htmlspecialchars($package['description']) ?>"><?= htmlspecialchars($package['description']) ?></p>
                    <a href="javascript:void(0)" class="read-more" onclick="toggleDescription(this)">Read More</a>
                    <p><strong>Price:</strong> Rs <?= number_format($package['price'], 2) ?>/day</p>
                    <a href="bookings.php?package_id=<?= $package['id'] ?>" class="btn book-btn">Book Now</a>
                </div>
            <?php endwhile; } ?>
        </div>
    </div>

    <!-- Categories Section -->
    <section class="section" id="categories">
        <h2 class="section-title">Browse Categories</h2>
        <div class="category-grid">
            <?php foreach ($categories as $cat_key => $cat_name): ?>
                <?php
                    $products_count = 0;
                    if (isset($products_by_category[$cat_key])) {
                        $products_count = $products_by_category[$cat_key]->num_rows;
                    }
                    if ($products_count > 0):
                ?>
                    <div class="category-card">
                        <div class="category-img" style="background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); display: flex; align-items: center; justify-content: center; color: white; font-size: 2rem;">
                            <?php
                                // Category icons
                                $icons = [
                                    'digital-cameras' => '📷',
                                    'lenses' => '🔍',
                                    'memory-cards' => '💾',
                                    'camera-bags' => '🎒',
                                    'tripods' => '📐',
                                    'lighting' => '💡',
                                    'accessories' => '🔧',
                                    'air-drones' => '🚁'
                                ];
                                echo $icons[$cat_key] ?? '📦';
                            ?>
                        </div>
                        <h3><?= htmlspecialchars($cat_name) ?></h3>
                        <p><?= $products_count ?> product<?= $products_count !== 1 ? 's' : '' ?> available</p>
                        <a href="#<?= htmlspecialchars($cat_key) ?>" class="btn">Browse</a>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- Display products by category -->
    <?php foreach ($categories as $cat_key => $cat_name): ?>
        <?php
            if (isset($products_by_category[$cat_key]) && $products_by_category[$cat_key]->num_rows > 0):
                // Reset pointer for the result set
                $products_by_category[$cat_key]->data_seek(0);
        ?>
        <section class="category-section" id="<?= htmlspecialchars($cat_key) ?>">
            <h2 class="section-title"><?= htmlspecialchars($cat_name) ?></h2>
            <div class="category-grid">
                <?php while ($product = $products_by_category[$cat_key]->fetch_assoc()): ?>
                    <div class="category-card" data-product-id="<?= $product['id'] ?>">
                        <img src="<?= htmlspecialchars($product['image_url'] ?? 'placeholder.jpg') ?>" alt="<?= htmlspecialchars($product['name']) ?>" class="category-img" />
                        <h3><?= htmlspecialchars($product['name']) ?></h3>
                        <p><strong>Price:</strong> Rs <?= number_format($product['price'], 2) ?>/day</p>
                        <p><strong>Stock:</strong> <?= $product['stock_quantity'] ?></p>
                        <p class="description" data-full-description="<?= htmlspecialchars($product['description']) ?>"><?= htmlspecialchars($product['description']) ?></p>
                        <a href="javascript:void(0)" class="read-more" onclick="toggleDescription(this)">Read More</a>
                        <form class="availability-form" onsubmit="checkAvailability(event, <?= $product['id'] ?>, <?= $product['stock_quantity'] ?>)">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                            <input type="hidden" name="product_id" value="<?= $product['id'] ?>">
                            <input type="date" name="start_date" required min="<?= date('Y-m-d') ?>" onchange="validateDates(this)">
                            <input type="date" name="end_date" required min="<?= date('Y-m-d') ?>" onchange="validateDates(this)">
                            <div class="date-error" id="date-error-<?= $product['id'] ?>"></div>
                            <button type="submit" class="btn">Check Availability</button>
                        </form>
                        <p class="availability-message" id="availability-product-<?= $product['id'] ?>"></p>
                        <a href="#" class="btn rent-btn" id="rent-btn-<?= $product['id'] ?>" data-product-id="<?= $product['id'] ?>" style="opacity: 0.5;" onclick="return false;">Rent Now</a>
                    </div>
                <?php endwhile; ?>
            </div>
        </section>
        <?php endif; ?>
    <?php endforeach; ?>

    <!-- Modals -->
    <div id="profileModal" class="modal-overlay" role="dialog" aria-modal="true" aria-labelledby="profileModalTitle" tabindex="-1">
        <div class="modal-content">
            <h3 id="profileModalTitle">Edit Profile</h3>
            <form action="update_profile.php" method="post" autocomplete="off" novalidate>
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                <label for="fullname">Full Name:</label>
                <input type="text" id="fullname" name="fullname" value="<?= htmlspecialchars($user['fullname']) ?>" required />
                <label for="username">Username:</label>
                <input type="text" id="username" name="username" value="<?= htmlspecialchars($user['username']) ?>" readonly />
                <label for="email">Email:</label>
                <input type="email" id="email" name="email" value="<?= htmlspecialchars($user['email']) ?>" required />
                <label for="phone">Phone Number:</label>
                <input type="tel" id="phone" name="phone" value="<?= htmlspecialchars($user['phone']) ?>" required />
                <label for="password">New Password:</label>
                <input type="password" id="password" name="password" placeholder="Leave blank to keep current password" />
                <div style="margin-top: 1rem;">
                    <button type="submit" class="btn">Update Profile</button>
                    <button type="button" class="btn" onclick="toggleProfileModal()">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <div id="notificationModal" class="notification-modal" role="dialog" aria-modal="true" aria-labelledby="notificationModalTitle" tabindex="-1">
        <div class="notification-modal-content">
            <h3 id="notificationModalTitle">Notifications</h3>
            <button type="button" class="modal-close-btn" onclick="toggleNotificationModal()" aria-label="Close notification modal">&times;</button>
            <div class="notification-buttons">
                <button type="button" class="btn" onclick="markAllNotificationsAsRead()">Mark All as Read</button>
            </div>
            <div id="notificationList"></div>
        </div>
    </div>

    <div id="feedbackModal" class="feedback-modal" role="dialog" aria-modal="true" aria-labelledby="feedbackModalTitle" tabindex="-1">
        <div class="feedback-modal-content">
            <h3 id="feedbackModalTitle">Submit Feedback</h3>
            <button type="button" class="modal-close-btn" onclick="closeFeedbackModal()" aria-label="Close feedback modal">&times;</button>
            <form id="feedbackForm" onsubmit="submitFeedback(event)">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="item_id" id="feedbackItemId">
                <input type="hidden" name="item_type" id="feedbackItemType">
                <label for="feedbackItem">Item:</label>
                <input type="text" id="feedbackItem" readonly />
                <label for="rating">Rating (1-5):</label>
                <select id="rating" name="rating" required>
                    <option value="">Select Rating</option>
                    <option value="1">1</option>
                    <option value="2">2</option>
                    <option value="3">3</option>
                    <option value="4">4</option>
                    <option value="5">5</option>
                </select>
                <label for="comment">Comment:</label>
                <textarea id="comment" name="comment"></textarea>
                <p id="feedbackMessage" class="feedback-message"></p>
                <div class="feedback-form-buttons">
                    <button type="submit" class="btn btn-submit">Submit</button>
                    <button type="button" class="btn btn-cancel" onclick="closeFeedbackModal()">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <footer class="footer" id="contact">
        <div class="footer-content">
            <div class="footer-contact">
                <h3>Contact Us</h3>
                <p>Photography Studio and Equipment Rental Store, Kathmandu, Nepal</p>
                <p>Email: 888srijanacharya@gmail.com</p>
                <p>Phone: +977 9849756474</p>
            </div>
            <div class="footer-about">
                <h3>About Us</h3>
                <p>We provide high-quality photography equipment rental and professional photographer packages for all occasions.</p>
            </div>
            <div class="footer-developer">
                <h3>Developer</h3>
                <p>Srijan Acharya</p>
                <p>Email: srijan@gmail.com</p>
            </div>
        </div>
        <div class="footer-bottom">
            &copy; <?= date('Y') ?> Photography Studio Equipment Rental. All rights reserved.
        </div>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/swiper@10/swiper-bundle.min.js"></script>
    <script>
        // Date validation
        function validateDates(input) {
            const form = input.closest('.availability-form');
            const productId = form.querySelector('input[name="product_id"]').value;
            const startDateInput = form.querySelector('input[name="start_date"]');
            const endDateInput = form.querySelector('input[name="end_date"]');
            const errorDiv = form.querySelector('.date-error');
            const startDate = startDateInput.value;
            const endDate = endDateInput.value;

            // Get today's date in YYYY-MM-DD format
            const today = new Date();
            today.setHours(0, 0, 0, 0);
            const todayStr = today.toISOString().split('T')[0];

            errorDiv.style.display = 'none';
            errorDiv.textContent = '';

            if (startDate && endDate) {
                const startDateObj = new Date(startDate);
                const endDateObj = new Date(endDate);

                if (startDateObj < today) {
                    errorDiv.textContent = 'Start date cannot be in the past.';
                    errorDiv.style.display = 'block';
                    startDateInput.value = todayStr;
                    return false;
                }

                if (endDateObj < startDateObj) {
                    errorDiv.textContent = 'End date must be after start date.';
                    errorDiv.style.display = 'block';
                    endDateInput.value = startDate;
                    return false;
                }
            }

            return true;
        }

        // Set min dates for date inputs on page load
        document.addEventListener('DOMContentLoaded', function() {
            const today = new Date();
            today.setHours(0, 0, 0, 0);
            const todayStr = today.toISOString().split('T')[0];

            const dateInputs = document.querySelectorAll('input[type="date"]');
            dateInputs.forEach(input => {
                input.min = todayStr;
            });
        });

        // Search functionality
        const searchInput = document.getElementById('searchInput');
        const searchResults = document.getElementById('searchResults');
        let searchTimeout = null;

        searchInput.addEventListener('input', function() {
            const query = this.value.trim();
            clearTimeout(searchTimeout);
            if (query.length === 0) {
                searchResults.style.display = 'none';
                return;
            }
            searchResults.innerHTML = '<div class="search-loading"></div>';
            searchResults.style.display = 'block';
            searchTimeout = setTimeout(() => {
                searchProductsAndPackages(query);
            }, 300);
        });

        document.addEventListener('click', function(e) {
            if (!searchInput.contains(e.target) && !searchResults.contains(e.target)) {
                searchResults.style.display = 'none';
            }
        });

        searchInput.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                searchResults.style.display = 'none';
                searchInput.blur();
            }
            if (e.key === 'Enter') {
                e.preventDefault();
                const firstResult = searchResults.querySelector('.search-result-item');
                if (firstResult) {
                    firstResult.click();
                }
            }
        });

        function searchProductsAndPackages(query) {
            if (query.length < 2) {
                searchResults.innerHTML = '<div class="no-results">Type at least 2 characters to search</div>';
                return;
            }

            fetch('search.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: `query=${encodeURIComponent(query)}&csrf_token=<?= htmlspecialchars($_SESSION['csrf_token']) ?>`
            })
            .then(response => {
                if (!response.ok) {
                    throw new Error('Network response was not ok');
                }
                return response.json();
            })
            .then(data => {
                displaySearchResults(data);
            })
            .catch(error => {
                console.error('Search error:', error);
                searchResults.innerHTML = '<div class="no-results">Error loading search results</div>';
            });
        }

        function displaySearchResults(results) {
            if (results.error) {
                searchResults.innerHTML = `<div class="no-results">${results.error}</div>`;
                return;
            }

            if (results.products.length === 0 && results.packages.length === 0) {
                searchResults.innerHTML = '<div class="no-results">No results found</div>';
                return;
            }

            let html = '';
            results.products.forEach(product => {
                html += `
                    <div class="search-result-item" onclick="navigateToProduct('${product.id}', '${product.category || ''}')">
                        <div class="search-result-icon">
                            <i class="fas fa-camera"></i>
                        </div>
                        <div class="search-result-content">
                            <div class="search-result-name">${escapeHtml(product.name)}</div>
                            <div class="search-result-desc">${escapeHtml(product.description.substring(0, 100))}...</div>
                        </div>
                        <div class="search-result-price">Rs ${product.price}/day</div>
                        <span class="search-result-type">Product</span>
                    </div>
                `;
            });

            results.packages.forEach(pkg => {
                html += `
                    <div class="search-result-item" onclick="navigateToPackage('${pkg.id}')">
                        <div class="search-result-icon">
                            <i class="fas fa-box"></i>
                        </div>
                        <div class="search-result-content">
                            <div class="search-result-name">${escapeHtml(pkg.name)}</div>
                            <div class="search-result-desc">${escapeHtml(pkg.description.substring(0, 100))}...</div>
                        </div>
                        <div class="search-result-price">Rs ${pkg.price}</div>
                        <span class="search-result-type">Package</span>
                    </div>
                `;
            });

            searchResults.innerHTML = html;
        }

        // Product navigation function
        function navigateToProduct(productId, category) {
            console.log('Navigating to product:', productId, 'Category:', category);
            
            // Hide search results
            searchResults.style.display = 'none';
            searchInput.value = '';
            
            // Try to find the product card
            let targetProduct = null;
            
            // Method 1: Look for product by data-product-id attribute
            const productCards = document.querySelectorAll('.category-card[data-product-id]');
            productCards.forEach(card => {
                if (parseInt(card.dataset.productId) === parseInt(productId)) {
                    targetProduct = card;
                }
            });
            
            if (targetProduct) {
                // Find the category section
                const categorySection = targetProduct.closest('.category-section');
                if (categorySection) {
                    // Scroll to the category section
                    categorySection.scrollIntoView({ 
                        behavior: 'smooth', 
                        block: 'center' 
                    });
                    
                    // After scrolling, highlight the product and ensure it's visible
                    setTimeout(() => {
                        highlightProduct(targetProduct);
                    }, 800);
                } else {
                    // If category section not found, try using the provided category
                    if (category) {
                        const catSection = document.getElementById(category);
                        if (catSection) {
                            catSection.scrollIntoView({ 
                                behavior: 'smooth', 
                                block: 'center' 
                            });
                            setTimeout(() => {
                                highlightProduct(targetProduct);
                            }, 800);
                        } else {
                            highlightProduct(targetProduct);
                        }
                    }
                }
            } else {
                console.log('Product card not found for ID:', productId);
                // Try to at least scroll to the category if provided
                if (category) {
                    const catSection = document.getElementById(category);
                    if (catSection) {
                        catSection.scrollIntoView({ 
                            behavior: 'smooth', 
                            block: 'center' 
                        });
                    }
                }
            }
        }

        // Package navigation function - FIXED VERSION
        // Package navigation function - IMPROVED VERSION
function navigateToPackage(packageId) {
    console.log('Navigating to package ID:', packageId);

    // Hide search results
    searchResults.style.display = 'none';
    searchInput.value = '';

    // Find the package card
    const targetPackage = document.querySelector(`.package-card[data-package-id="${packageId}"]`);

    if (!targetPackage) {
        console.warn('Package card not found for ID:', packageId);
        // Fallback: scroll to the "Popular Packages" section
        const packagesSection = document.querySelector('.popular-packages-label') || document.querySelector('section.hero#packages');
        if (packagesSection) {
            packagesSection.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
        return;
    }

    // Scroll to the "Popular Packages" section
    const packagesSection = document.querySelector('.popular-packages-label') || document.querySelector('section.hero#packages');
    if (packagesSection) {
        packagesSection.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    // Wait for the page scroll to complete, then scroll the slider
    setTimeout(() => {
        const slider = document.getElementById('packageSlider');
        if (!slider) {
            console.warn('Package slider container not found');
            highlightPackage(targetPackage);
            return;
        }

        // Calculate the scroll position to center the package
        const cardLeft = targetPackage.offsetLeft;
        const cardWidth = targetPackage.offsetWidth;
        const sliderWidth = slider.clientWidth;
        const targetScroll = cardLeft - (sliderWidth / 2) + (cardWidth / 2);

        // Clamp the scroll position to valid range
        const maxScroll = slider.scrollWidth - sliderWidth;
        const safeScroll = Math.max(0, Math.min(targetScroll, maxScroll));

        console.log('Scrolling slider to:', safeScroll);

        // Scroll the slider smoothly
        slider.scrollTo({ left: safeScroll, behavior: 'smooth' });

        // Highlight the package after the slider scroll
        setTimeout(() => {
            highlightPackage(targetPackage);
        }, 400);
    }, 900); // Increased delay for reliability on slower devices
}

// Improved highlightPackage function
function highlightPackage(packageElement) {
    if (!packageElement) return;

    // Remove previous highlights
    document.querySelectorAll('.package-card.highlight, .package-card.highlight-permanent')
        .forEach(el => {
            el.classList.remove('highlight', 'highlight-permanent');
        });

    // Add highlight with animation
    packageElement.classList.add('highlight');

    // Scroll the package into view inside the slider
    packageElement.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'center' });

    // Keep it highlighted permanently for a while
    setTimeout(() => {
        packageElement.classList.remove('highlight');
        packageElement.classList.add('highlight-permanent');
    }, 2000);

    // Remove permanent highlight after 7 seconds
    setTimeout(() => {
        packageElement.classList.remove('highlight-permanent');
    }, 7000);
}


        function escapeHtml(unsafe) {
            if (!unsafe) return '';
            return unsafe
                .replace(/&/g, "&amp;")
                .replace(/</g, "&lt;")
                .replace(/>/g, "&gt;")
                .replace(/"/g, "&quot;")
                .replace(/'/g, "&#039;");
        }

        // Recommended Slider
        function loadRecommendedItems() {
            fetch('recommendations.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: `user_id=<?= $user_id ?>&csrf_token=<?= htmlspecialchars($_SESSION['csrf_token']) ?>`
            })
            .then(response => {
                if (!response.ok) {
                    throw new Error('Network response was not ok');
                }
                return response.json();
            })
            .then(data => {
                const recommendedItems = document.getElementById('recommendedItems');
                recommendedItems.innerHTML = '';
                if (data.error) {
                    recommendedItems.innerHTML = `<div class="text-center text-muted">Error: ${data.error}</div>`;
                    return;
                }
                if (data.products.length === 0 && data.packages.length === 0) {
                    recommendedItems.innerHTML = '<div class="text-center text-muted">No recommendations available.</div>';
                    return;
                }
                data.products.forEach(product => {
                    const slide = document.createElement('div');
                    slide.className = 'swiper-slide';
                    slide.innerHTML = `
                        <div class="recommended-card">
                            <span class="item-type product">Product</span>
                            <img src="${escapeHtml(product.image_url || 'placeholder.jpg')}" alt="${escapeHtml(product.name)}" />
                            <h4>${escapeHtml(product.name)}</h4>
                            <p class="description">${escapeHtml(product.description.substring(0, 100))}...</p>
                            <p class="price">Rs ${product.price}/day</p>
                            <a href="javascript:void(0)" class="btn btn-primary" onclick="navigateToProduct(${product.id}, '${product.category}')">View</a>
                        </div>
                    `;
                    recommendedItems.appendChild(slide);
                });
                data.packages.forEach(pkg => {
                    const slide = document.createElement('div');
                    slide.className = 'swiper-slide';
                    slide.innerHTML = `
                        <div class="recommended-card">
                            <span class="item-type package">Package</span>
                            <img src="${escapeHtml(pkg.image_url || 'placeholder.jpg')}" alt="${escapeHtml(pkg.name)}" />
                            <h4>${escapeHtml(pkg.name)}</h4>
                            <p class="description">${escapeHtml(pkg.description.substring(0, 100))}...</p>
                            <p class="price">Rs ${pkg.price}/day</p>
                            <a href="javascript:void(0)" class="btn btn-primary" onclick="navigateToPackage(${pkg.id})">View</a>
                        </div>
                    `;
                    recommendedItems.appendChild(slide);
                });
                // Initialize Swiper
                new Swiper('#recommendedSlider', {
                    slidesPerView: 1,
                    spaceBetween: 20,
                    autoplay: {
                        delay: 5000,
                        disableOnInteraction: false,
                    },
                    navigation: {
                        nextEl: '.swiper-button-next',
                        prevEl: '.swiper-button-prev',
                    },
                    pagination: {
                        el: '.swiper-pagination',
                        clickable: true,
                    },
                    breakpoints: {
                        768: {
                            slidesPerView: 3,
                            spaceBetween: 30,
                        },
                        576: {
                            slidesPerView: 2,
                            spaceBetween: 20,
                        },
                    },
                });
            })
            .catch(error => {
                console.error('Error loading recommendations:', error);
                document.getElementById('recommendedItems').innerHTML = '<div class="text-center text-muted">Error loading recommendations.</div>';
            });
        }

        // Profile modal toggle
        function toggleProfileModal() {
            const modal = document.getElementById('profileModal');
            modal.style.display = modal.style.display === 'flex' ? 'none' : 'flex';
            if (modal.style.display === 'flex') modal.focus();
        }

        // Notification modal toggle
        function toggleNotificationModal() {
            const modal = document.getElementById('notificationModal');
            modal.style.display = modal.style.display === 'flex' ? 'none' : 'flex';
            if (modal.style.display === 'flex') {
                fetchNotifications();
                modal.focus();
            }
        }

        // Feedback modal toggle
        function openFeedbackModal(itemId, itemName, itemType) {
            const modal = document.getElementById('feedbackModal');
            document.getElementById('feedbackItemId').value = itemId;
            document.getElementById('feedbackItemType').value = itemType;
            document.getElementById('feedbackItem').value = itemName;
            document.getElementById('rating').value = '';
            document.getElementById('comment').value = '';
            document.getElementById('feedbackMessage').textContent = '';
            document.getElementById('feedbackMessage').className = 'feedback-message';
            modal.style.display = 'flex';
            modal.focus();
        }

        function closeFeedbackModal() {
            document.getElementById('feedbackModal').style.display = 'none';
        }

        // Fetch notifications
        function fetchNotifications() {
            fetch('get_notification.php', {
                method: 'GET',
                headers: {
                    'Content-Type': 'application/json',
                }
            })
            .then(response => {
                if (!response.ok) {
                    throw new Error('Network response was not ok: ' + response.status);
                }
                return response.json();
            })
            .then(data => {
                const notificationList = document.getElementById('notificationList');
                notificationList.innerHTML = '';
                if (data.error) {
                    notificationList.innerHTML = `<p>Error: ${data.error}</p>`;
                    console.error('Notification fetch error:', data.error);
                } else if (data.length === 0) {
                    notificationList.innerHTML = '<p>No notifications available.</p>';
                } else {
                    data.forEach(notification => {
                        const statusClass = notification.status.toLowerCase();
                        const notificationItem = document.createElement('div');
                        notificationItem.className = `notification-item ${notification.is_read ? '' : 'unread'}`;
                        notificationItem.setAttribute('aria-label', `Notification: ${notification.message}`);
                        notificationItem.tabIndex = 0;

                        let feedbackButton = '';
                        if (notification.status === 'completed' && !notification.feedback_id) {
                            const itemId = notification.rental_id || notification.booking_id;
                            const itemType = notification.rental_id ? 'rental' : 'booking';

                            if (itemId && itemType) {
                                feedbackButton = `
                                    <button class="btn feedback-btn"
                                            onclick="event.stopPropagation(); openFeedbackModal(
                                                ${itemId},
                                                '${escapeHtml(notification.item_name)}',
                                                '${itemType}'
                                            )"
                                            style="margin-left: 10px; padding: 6px 12px; font-size: 0.8rem; background: var(--success);">
                                        Submit Feedback
                                    </button>
                                `;
                            }
                        }

                        notificationItem.innerHTML = `
                            <p><strong>${notification.item_name}</strong>: ${notification.message}</p>
                            <p class="status ${statusClass}">${notification.status.charAt(0).toUpperCase() + notification.status.slice(1)}</p>
                            ${feedbackButton}
                            <p class="timestamp">${new Date(notification.created_at).toLocaleString()}</p>
                        `;
                        notificationItem.onclick = () => markNotificationAsRead(notification.id);
                        notificationItem.onkeypress = (e) => {
                            if (e.key === 'Enter') markNotificationAsRead(notification.id);
                        };
                        notificationList.appendChild(notificationItem);
                    });
                }
            })
            .catch(error => {
                console.error('Error fetching notifications:', error);
                document.getElementById('notificationList').innerHTML = '<p>Error loading notifications. Please try again.</p>';
            });
        }

        // Mark notification as read
        function markNotificationAsRead(notificationId) {
            fetch('mark_notification_read.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: `notification_id=${notificationId}&csrf_token=<?= htmlspecialchars($_SESSION['csrf_token']) ?>`
            })
            .then(response => {
                if (!response.ok) {
                    throw new Error('Network response was not ok');
                }
                return response.json();
            })
            .then(data => {
                if (data.success) {
                    const notificationCount = document.querySelector('.notification-count');
                    if (notificationCount) {
                        let count = parseInt(notificationCount.textContent);
                        count--;
                        if (count > 0) {
                            notificationCount.textContent = count;
                        } else {
                            notificationCount.remove();
                        }
                    }
                    fetchNotifications();
                } else {
                    console.error('Failed to mark notification as read:', data.message);
                }
            })
            .catch(error => {
                console.error('Error marking notification as read:', error);
            });
        }

        // Mark all notifications as read
        function markAllNotificationsAsRead() {
            fetch('mark_all_notifications_read.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: `user_id=<?= $user_id ?>&csrf_token=<?= htmlspecialchars($_SESSION['csrf_token']) ?>`
            })
            .then(response => {
                if (!response.ok) {
                    throw new Error('Network response was not ok');
                }
                return response.json();
            })
            .then(data => {
                if (data.success) {
                    const notificationCount = document.querySelector('.notification-count');
                    if (notificationCount) {
                        notificationCount.remove();
                    }
                    fetchNotifications();
                } else {
                    console.error('Failed to mark all notifications as read:', data.message);
                    document.getElementById('notificationList').innerHTML = '<p>Error marking notifications as read. Please try again.</p>';
                }
            })
            .catch(error => {
                console.error('Error marking all notifications as read:', error);
                document.getElementById('notificationList').innerHTML = '<p>Error marking notifications as read. Please try again.</p>';
            });
        }

        // Submit feedback
        function submitFeedback(event) {
            event.preventDefault();
            const form = document.getElementById('feedbackForm');
            const formData = new FormData(form);
            const messageEl = document.getElementById('feedbackMessage');
            messageEl.textContent = 'Submitting feedback...';
            messageEl.className = 'feedback-message';
            fetch('submit_feedback.php', {
                method: 'POST',
                body: formData
            })
            .then(response => {
                if (!response.ok) {
                    return response.json().then(err => {
                        throw new Error(err.message || 'Network response was not ok');
                    });
                }
                return response.json();
            })
            .then(data => {
                if (data.success) {
                    messageEl.textContent = data.message || 'Feedback submitted successfully!';
                    messageEl.className = 'feedback-message success';
                    setTimeout(() => {
                        closeFeedbackModal();
                        fetchNotifications();
                    }, 1500);
                } else {
                    messageEl.textContent = data.message || 'Error submitting feedback.';
                    messageEl.className = 'feedback-message error';
                }
            })
            .catch(error => {
                console.error('Error submitting feedback:', error);
                messageEl.textContent = error.message || 'Error submitting feedback. Please try again.';
                messageEl.className = 'feedback-message error';
            });
        }

        // Toggle description
        function toggleDescription(element) {
            const description = element.previousElementSibling;
            const isExpanded = description.classList.contains('expanded');
            description.classList.toggle('expanded');
            element.textContent = isExpanded ? 'Read More' : 'Read Less';
        }

        // Smooth scroll for nav links
        document.querySelectorAll('.nav-links a:not([href="rental_history.php"])').forEach(anchor => {
            anchor.addEventListener('click', function(e) {
                e.preventDefault();
                const sectionId = this.getAttribute('href');
                const section = document.querySelector(sectionId);
                if (section) {
                    section.scrollIntoView({ behavior: 'smooth' });
                }
            });
        });

        // Package slider navigation
        document.addEventListener('DOMContentLoaded', () => {
            const slider = document.getElementById('packageSlider');
            const itemWidth = 300 + 24;
            const leftBtn = document.createElement('button');
            leftBtn.className = 'slider-btn left';
            leftBtn.innerHTML = '&lt;';
            leftBtn.setAttribute('aria-label', 'Previous package');
            leftBtn.onclick = () => {
                slider.scrollBy({ left: -itemWidth, behavior: 'smooth' });
            };
            const rightBtn = document.createElement('button');
            rightBtn.className = 'slider-btn right';
            rightBtn.innerHTML = '&gt;';
            rightBtn.setAttribute('aria-label', 'Next package');
            rightBtn.onclick = () => {
                slider.scrollBy({ left: itemWidth, behavior: 'smooth' });
            };
            slider.parentElement.appendChild(leftBtn);
            slider.parentElement.appendChild(rightBtn);
            const checkButtons = () => {
                leftBtn.style.display = slider.scrollLeft <= 10 ? 'none' : 'block';
                rightBtn.style.display = slider.scrollLeft >= (slider.scrollWidth - slider.clientWidth - 10) ? 'none' : 'block';
            };
            slider.addEventListener('scroll', checkButtons);
            checkButtons();
            // Load recommended items
            loadRecommendedItems();
        });

        // Availability check
        function checkAvailability(event, productId, stockQuantity) {
            event.preventDefault();

            const form = event.target;
            const startDateInput = form.querySelector('input[name="start_date"]');
            const endDateInput = form.querySelector('input[name="end_date"]');
            const messageEl = document.getElementById(`availability-product-${productId}`);
            const rentBtn = document.getElementById(`rent-btn-${productId}`);
            const errorDiv = form.querySelector('.date-error');

            const startDate = startDateInput.value;
            const endDate = endDateInput.value;

            // Clear previous messages
            errorDiv.style.display = 'none';
            errorDiv.textContent = '';
            messageEl.textContent = '';
            messageEl.className = 'availability-message';

            // Validate dates
            if (!startDate || !endDate) {
                errorDiv.textContent = 'Please select both start and end dates.';
                errorDiv.style.display = 'block';
                disableRentButton(rentBtn);
                return;
            }

            // Parse dates without time component for proper comparison
            const today = new Date();
            today.setHours(0, 0, 0, 0);

            const startDateObj = new Date(startDate);
            startDateObj.setHours(0, 0, 0, 0);

            const endDateObj = new Date(endDate);
            endDateObj.setHours(0, 0, 0, 0);

            // Check if start date is today or in the future
            if (startDateObj < today) {
                errorDiv.textContent = 'Start date cannot be in the past.';
                errorDiv.style.display = 'block';

                // Set start date to today
                const todayStr = today.toISOString().split('T')[0];
                startDateInput.value = todayStr;

                disableRentButton(rentBtn);
                return;
            }

            if (endDateObj < startDateObj) {
                errorDiv.textContent = 'End date must be after start date.';
                errorDiv.style.display = 'block';

                // Set end date to start date
                endDateInput.value = startDate;

                disableRentButton(rentBtn);
                return;
            }

            // Show loading message
            messageEl.textContent = 'Checking availability...';
            messageEl.className = 'availability-message loading';

            // Send AJAX request to check availability
            fetch('check_availability.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: `product_id=${productId}&start_date=${encodeURIComponent(startDate)}&end_date=${encodeURIComponent(endDate)}&csrf_token=<?= htmlspecialchars($_SESSION['csrf_token']) ?>`
            })
            .then(response => {
                if (!response.ok) {
                    throw new Error('Network response was not ok');
                }
                return response.json();
            })
            .then(data => {
                if (data.success) {
                    if (data.available) {
                        messageEl.textContent = `Available! ${data.available_units} units available out of ${stockQuantity}`;
                        messageEl.className = 'availability-message available';

                        // Enable rent now button with proper URL
                        const rentUrl = `rent_form.php?product_id=${productId}&start_date=${encodeURIComponent(startDate)}&end_date=${encodeURIComponent(endDate)}`;
                        rentBtn.href = rentUrl;
                        rentBtn.style.opacity = '1';
                        rentBtn.removeAttribute('onclick');
                        rentBtn.onclick = null;
                    } else {
                        messageEl.textContent = `Not available for selected dates. ${data.available_units} units available out of ${stockQuantity}`;
                        messageEl.className = 'availability-message unavailable';
                        disableRentButton(rentBtn);
                    }
                } else {
                    messageEl.textContent = 'Error checking availability: ' + (data.message || 'Unknown error');
                    messageEl.className = 'availability-message unavailable';
                    disableRentButton(rentBtn);
                }
            })
            .catch(error => {
                console.error('Error checking availability:', error);
                messageEl.textContent = 'Error checking availability. Please try again.';
                messageEl.className = 'availability-message unavailable';
                disableRentButton(rentBtn);
            });
        }

        function disableRentButton(rentBtn) {
            rentBtn.href = '#';
            rentBtn.style.opacity = '0.5';
            rentBtn.onclick = function(event) {
                event.preventDefault();
                return false;
            };
        }
    </script>
</body>
</html>

<?php $conn->close(); ?>