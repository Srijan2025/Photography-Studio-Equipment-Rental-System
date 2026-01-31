<?php
session_start();
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

if (!isset($_SESSION['user_id'])) { 
    header('Location: login.php'); 
    exit(); 
}
if (!isset($_SESSION['csrf_token'])) { 
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); 
}
require 'config.php';
require 'recommend.php';

// Function to add admin notifications
function addAdminNotification($conn, $type, $item_id) {
    $stmt = $conn->prepare("INSERT INTO admin_notifications (type, item_id) VALUES (?, ?)");
    $stmt->bind_param("si", $type, $item_id);
    $result = $stmt->execute();
    $stmt->close();
    return $result;
}

// Simple PDF generation function for bookings
function generateBookingPDF($booking_data) {
    $html = '
    <!DOCTYPE html>
    <html>
    <head>
        <meta charset="UTF-8">
        <style>
            body { 
                font-family: Arial, sans-serif; 
                margin: 20px; 
                line-height: 1.4;
                color: #333;
            }
            .header { 
                color: #2a6fdb; 
                font-size: 24px; 
                font-weight: bold; 
                text-align: center; 
                margin-bottom: 30px; 
                border-bottom: 2px solid #2a6fdb; 
                padding-bottom: 10px; 
            }
            .section { 
                margin: 25px 0; 
            }
            .section-title { 
                color: #2c3e50; 
                font-size: 18px; 
                font-weight: bold; 
                margin-bottom: 15px; 
                border-bottom: 1px solid #ddd; 
                padding-bottom: 5px; 
            }
            .detail-row { 
                margin: 10px 0; 
                padding: 8px 0;
            }
            .label { 
                font-weight: bold; 
                color: #34495e; 
                width: 160px; 
                display: inline-block;
            }
            .value { 
                color: #2c3e50;
            }
            .success-box { 
                background-color: #e8f4fc; 
                padding: 20px; 
                border-radius: 5px; 
                margin: 25px 0; 
                border-left: 4px solid #2a6fdb; 
            }
            .footer { 
                margin-top: 40px; 
                padding-top: 15px; 
                border-top: 1px solid #ddd; 
                font-size: 12px; 
                color: #7f8c8d; 
                text-align: center; 
            }
            .next-steps {
                background-color: #f8f9fa;
                padding: 15px;
                border-radius: 5px;
                margin: 20px 0;
            }
        </style>
    </head>
    <body>
        <div class="header">Booking Confirmation</div>
        
        <div class="success-box">
            <strong>Thank you for your booking!</strong><br>
            Your package booking has been confirmed successfully. We will contact you soon via phone/email.
        </div>
        
        <div class="section">
            <div class="section-title">Booking Details</div>
            <div class="detail-row">
                <span class="label">Package:</span>
                <span class="value">' . htmlspecialchars($booking_data['package_name']) . '</span>
            </div>
            <div class="detail-row">
                <span class="label">Duration:</span>
                <span class="value">' . $booking_data['duration_days'] . ' day(s)</span>
            </div>
            <div class="detail-row">
                <span class="label">Total Amount:</span>
                <span class="value">Rs ' . number_format($booking_data['total_amount'], 2) . '</span>
            </div>
            <div class="detail-row">
                <span class="label">Payment Method:</span>
                <span class="value">' . htmlspecialchars($booking_data['payment_method']) . '</span>
            </div>
            <div class="detail-row">
                <span class="label">Booking Date:</span>
                <span class="value">' . $booking_data['booking_date'] . '</span>
            </div>
            <div class="detail-row">
                <span class="label">End Date:</span>
                <span class="value">' . $booking_data['end_date'] . '</span>
            </div>
        </div>
        
        <div class="section">
            <div class="section-title">Contact Information</div>
            <div class="detail-row">
                <span class="label">Email:</span>
                <span class="value">' . htmlspecialchars($booking_data['email']) . '</span>
            </div>
            <div class="detail-row">
                <span class="label">Phone:</span>
                <span class="value">' . htmlspecialchars($booking_data['phone']) . '</span>
            </div>
        </div>
        
        <div class="section">
            <div class="section-title">What happens next?</div>
            <div class="next-steps">
                1. Our team will verify your booking within 24 hours<br>
                2. We will contact you to confirm service details<br>
                3. Service will be delivered as scheduled<br>
                4. Payment will be collected upon service delivery
            </div>
        </div>
        
        <div class="footer">
            Generated on ' . date('F j, Y g:i A') . '<br>
            For any queries, contact: support@yourcompany.com
        </div>
    </body>
    </html>';
    
    return $html;
}

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
if ($conn->connect_error) die("Connection failed");

$user_id = $_SESSION['user_id'];
$stmt = $conn->prepare("SELECT email, phone FROM users WHERE id = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

$error = $success = "";
$package = null;
$recommendations = [];
$payment_method_display = '';
$transaction_code = '';
$submitted_email = $submitted_phone = $booking_date = $end_date = $duration_days = $actual_price = 0;
$special_requests = '';

// Handle eSewa payment success redirect
if (isset($_GET['payment_success']) && isset($_SESSION['payment_success'])) {
    $payment_data = $_SESSION['payment_success'];
    
    $booking_id = $payment_data['id'];
    $stmt = $conn->prepare("SELECT b.*, p.name as package_name FROM bookings b 
                           JOIN packages p ON b.package_id = p.id 
                           WHERE b.id = ?");
    $stmt->bind_param("i", $booking_id);
    $stmt->execute();
    $booking = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $success = $payment_data['message'];
    $actual_price = $payment_data['amount'];
    $transaction_code = $payment_data['transaction_code'];
    $package = ['name' => $booking['package_name']];
    $duration_days = $booking['duration_days'];
    $booking_date = $booking['booking_date'];
    $end_date = $booking['end_date'];
    $submitted_email = $booking['email'];
    $submitted_phone = $booking['phone'];
    $special_requests = $booking['special_requests'];
    $payment_method_display = 'Online Payment (eSewa)';

    $recommendations = getPackageRecommendations($conn, $booking['package_id']);
    
    unset($_SESSION['payment_success']);
}

// Handle PDF export
if (isset($_GET['export_pdf']) && $_GET['export_pdf'] == '1' && isset($_SESSION['last_booking_data'])) {
    $booking_data = $_SESSION['last_booking_data'];
    $pdf_content = generateBookingPDF($booking_data);
    
    header('Content-Type: text/html');
    header('Content-Disposition: attachment; filename="booking_confirmation_' . date('Y-m-d') . '.html"');
    echo $pdf_content;
    exit();
}

if (isset($_GET['package_id'])) {
    $pid = (int)$_GET['package_id'];
    $stmt = $conn->prepare("SELECT * FROM packages WHERE id = ?");
    $stmt->bind_param("i", $pid);
    $stmt->execute();
    $package = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$package) $error = "Package not found.";
} else $error = "No package selected.";

if ($_SERVER["REQUEST_METHOD"] === "POST" && $package && !$success) {
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
        $error = "Invalid CSRF token.";
    } else {
        $booking_date_input = trim($_POST['booking_date']);
        $duration_days = (int)$_POST['duration_days'];
        $phone = trim($_POST['phone'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $special_requests = trim($_POST['special_requests'] ?? '');
        $payment_method = trim($_POST['payment_method'] ?? '');

        if (empty($booking_date_input) || $duration_days <= 0) $error = "Valid date & duration required.";
        elseif (strtotime($booking_date_input) < strtotime(date('Y-m-d'))) $error = "Cannot book in the past.";
        elseif (empty($phone) || !preg_match("/^[0-9]{10}$/", $phone)) $error = "Phone must be 10 digits.";
        elseif (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) $error = "Valid email required.";
        elseif (!in_array($payment_method, ['cash_on_delivery','online_payment'])) $error = "Invalid payment method.";
        else {
            try {
                $booking_date = date('Y-m-d', strtotime($booking_date_input));
                $end_date = date('Y-m-d', strtotime($booking_date . " +$duration_days days -1 day"));
                $actual_price = $package['price'] * $duration_days;

                $payment_method_display = ($payment_method === 'cash_on_delivery') ? 'Cash on Delivery' : 'Online Payment (eSewa)';

                $conn->begin_transaction();

                $stmt = $conn->prepare("
                    INSERT INTO bookings (user_id, package_id, booking_date, end_date, duration_days,
                                          total_price, payment_method, special_requests, email, phone, status)
                    VALUES (?,?,?,?,?,?,?,?,?,?, 'pending')
                ");
                $stmt->bind_param("iissidssss", $user_id, $pid, $booking_date, $end_date,
                                  $duration_days, $actual_price, $payment_method, $special_requests, $email, $phone);
                $stmt->execute();
                $booking_id = $conn->insert_id;
                $stmt->close();

                // ✅ ADD ADMIN NOTIFICATION FOR NEW BOOKING
                addAdminNotification($conn, 'booking', $booking_id);

                $transaction_id = 'BOOK-'.$booking_id.'-'.time();
                $stmt = $conn->prepare("
                    INSERT INTO payments (user_id, booking_id, amount, payment_method, transaction_id, status)
                    VALUES (?,?,?,?,?,'pending')
                ");
                $stmt->bind_param("iidss", $user_id, $booking_id, $actual_price, $payment_method, $transaction_id);
                $stmt->execute();
                $stmt->close();

                if ($payment_method === 'online_payment') {
                    $total_amount_formatted = (floor($actual_price) == $actual_price) 
                        ? (int)$actual_price 
                        : number_format((float)$actual_price, 2, '.', '');
                    
                    logEsewaDebug("eSewa Payment Processing (Booking)", [
                        'actual_price' => $actual_price,
                        'formatted_amount' => $total_amount_formatted,
                        'transaction_id' => $transaction_id
                    ]);
                    
                    $form_data = [
                        'amount'            => $total_amount_formatted,
                        'tax_amount'        => '0',
                        'service_charge'    => '0',
                        'delivery_charge'   => '0',
                        'total_amount'      => $total_amount_formatted,
                        'transaction_uuid'  => $transaction_id,
                        'product_code'      => ESEWA_MERCHANT_CODE,
                        'product_service_charge' => '0',
                        'product_delivery_charge' => '0',
                        'success_url'       => ESEWA_SUCCESS_URL . '?type=booking',
                        'failure_url'       => ESEWA_FAILURE_URL,
                        'signed_field_names'=> 'total_amount,transaction_uuid,product_code',
                        'signature'         => generateEsewaSignature([
                            'total_amount'      => $actual_price,
                            'transaction_uuid'  => $transaction_id,
                            'product_code'      => ESEWA_MERCHANT_CODE
                        ])
                    ];
                    
                    logEsewaDebug("eSewa Form Data (Booking)", $form_data);
                    
                    echo '<!DOCTYPE html>
                    <html>
                    <head>
                        <title>Redirecting to eSewa - Package Booking</title>
                        <meta charset="UTF-8">
                        <meta name="viewport" content="width=device-width, initial-scale=1.0">
                        <style>
                            body { 
                                margin: 0; 
                                padding: 0; 
                                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                                display: flex; 
                                justify-content: center; 
                                align-items: center; 
                                height: 100vh; 
                                font-family: "Segoe UI", Tahoma, Geneva, Verdana, sans-serif;
                            }
                            .loading-container { 
                                text-align: center; 
                                background: white; 
                                padding: 40px; 
                                border-radius: 15px; 
                                box-shadow: 0 20px 40px rgba(0,0,0,0.1);
                                max-width: 400px;
                                width: 90%;
                            }
                            .spinner { 
                                border: 4px solid #f3f3f3; 
                                border-top: 4px solid #2a6fdb; 
                                border-radius: 50%; 
                                width: 60px; 
                                height: 60px; 
                                animation: spin 1s linear infinite; 
                                margin: 0 auto 20px; 
                            }
                            @keyframes spin { 
                                0% { transform: rotate(0deg); } 
                                100% { transform: rotate(360deg); } 
                            }
                            h2 { 
                                color: #2c3e50; 
                                margin-bottom: 15px; 
                            }
                            p { 
                                color: #7f8c8d; 
                                margin-bottom: 10px; 
                            }
                            .amount { 
                                font-size: 24px; 
                                font-weight: bold; 
                                color: #2a6fdb; 
                                margin: 10px 0; 
                            }
                            .product-info {
                                background: #f8f9fa;
                                padding: 15px;
                                border-radius: 8px;
                                margin: 15px 0;
                                text-align: left;
                            }
                            .product-info strong {
                                color: #2c3e50;
                            }
                        </style>
                    </head>
                    <body>
                        <div class="loading-container">
                            <div class="spinner"></div>
                            <h2>Redirecting to eSewa</h2>
                            <p>Please wait while we redirect you to eSewa for secure payment processing.</p>
                            
                            <div class="product-info">
                                <strong>Package:</strong> ' . htmlspecialchars($package['name']) . '<br>
                                <strong>Duration:</strong> ' . $duration_days . ' day(s)
                            </div>
                            
                            <div class="amount">Rs ' . number_format($actual_price, 2) . '</div>
                            <p><small>Do not refresh or close this page.</small></p>
                        </div>
                        <form id="esewaForm" action="' . ESEWA_API_URL . '" method="POST">';

                    foreach ($form_data as $k => $v) {
                        echo '<input type="hidden" name="' . htmlspecialchars($k) . '" value="' . htmlspecialchars($v) . '">';
                    }

                    echo '</form>
                        <script>
                            setTimeout(function() {
                                document.getElementById("esewaForm").submit();
                            }, 2000);
                        </script>
                    </body>
                    </html>';
                    
                    $conn->commit();
                    exit();
                } else {
                    $conn->commit();
                    $success = "The package booking of Rs ".number_format($actual_price,2)." is completed. We will contact you soon via phone/email.";
                    $recommendations = getPackageRecommendations($conn, $pid);
                    
                    $_SESSION['last_booking_data'] = [
                        'package_name' => $package['name'],
                        'duration_days' => $duration_days,
                        'total_amount' => $actual_price,
                        'payment_method' => $payment_method_display,
                        'booking_date' => $booking_date,
                        'end_date' => $end_date,
                        'email' => $email,
                        'phone' => $phone,
                        'special_requests' => $special_requests
                    ];
                }
            } catch (Exception $e) {
                $conn->rollback();
                $error = "Error: ".$e->getMessage();
                error_log($e->getMessage());
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Book Package</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        body { background-color: #f5f7fa; color: #1a1a2e; margin: 0; padding: 0; }
        .container { max-width: 600px; margin: 2rem auto; padding: 0 2rem; }
        .card { background: #ffffff; padding: 2rem; border-radius: 10px; box-shadow: 0 4px 10px rgba(0, 0, 0, 0.1); }
        .booking-form { display: flex; flex-direction: column; gap: 1rem; }
        .form-group { display: flex; flex-direction: column; }
        .form-group label { font-weight: 600; margin-bottom: 0.5rem; }
        .form-group input, .form-group select, .form-group textarea {
            padding: 0.75rem; border: 1px solid #2a6fdb; border-radius: 6px; font-size: 1rem; transition: border-color 0.3s;
        }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus {
            outline: none; border-color: #1e4eaa; box-shadow: 0 0 0 3px rgba(42, 111, 219, 0.1);
        }
        .form-group textarea { resize: vertical; min-height: 80px; }
        .form-actions { display: flex; gap: 1rem; }
        .btn { background: #2a6fdb; color: #ffffff; padding: 0.75rem 1.5rem; border: none; border-radius: 6px; cursor: pointer; font-weight: 600; text-decoration: none; text-align: center; transition: background 0.3s; }
        .btn:hover { background: #1e4eaa; }
        .btn-cancel { background: #d32f2f; }
        .btn-cancel:hover { background: #b71c1c; }
        .btn-pdf { background: #e74c3c; }
        .btn-pdf:hover { background: #c0392b; }
        .error { background: #b22222; color: #fff; padding: 1rem; border-radius: 6px; text-align: center; margin-bottom: 1rem; }

        /* SUCCESS PAGE STYLES */
        .success-container { background-color: white; border-radius: 12px; box-shadow: 0 10px 30px rgba(0, 0, 0, 0.08); padding: 40px; max-width: 500px; width: 100%; text-align: center; position: relative; overflow: hidden; margin: 0 auto; }
        .success-icon { width: 100px; height: 100px; background-color: #3498db; border-radius: 50%; margin: 0 auto 25px; display: flex; justify-content: center; align-items: center; position: relative; animation: pulse 2s infinite; }
        .success-icon::before { content: ''; position: absolute; width: 100%; height: 100%; border-radius: 50%; background-color: rgba(52, 152, 219, 0.3); animation: ripple 2s infinite; }
        .success-icon::after { content: ''; width: 40px; height: 20px; border-left: 4px solid white; border-bottom: 4px solid white; transform: rotate(-45deg); margin-top: -5px; }
        h1 { color: #2c3e50; margin-bottom: 15px; font-size: 28px; }
        .success-message { color: #7f8c8d; margin-bottom: 30px; line-height: 1.6; }
        .order-details { background-color: #f8f9fa; border-radius: 8px; padding: 25px; margin-bottom: 30px; text-align: left; }
        .order-details h2 { color: #2c3e50; margin-bottom: 15px; font-size: 20px; border-bottom: 1px solid #eaeaea; padding-bottom: 10px; }
        .detail-row { display: flex; margin-bottom: 12px; padding-bottom: 12px; border-bottom: 1px dashed #eaeaea; }
        .detail-row:last-child { border-bottom: none; margin-bottom: 0; padding-bottom: 0; }
        .detail-label { font-weight: 600; color: #34495e; width: 40%; }
        .detail-value { color: #2c3e50; width: 60%; }
        .next-steps { background-color: #e8f4fc; border-radius: 8px; padding: 20px; text-align: left; }
        .next-steps h3 { color: #2980b9; margin-bottom: 10px; font-size: 18px; }
        .next-steps p { color: #34495e; line-height: 1.6; }
        .contact-info { margin-top: 25px; padding-top: 20px; border-top: 1px solid #eaeaea; font-size: 14px; color: #7f8c8d; }
        .success-actions { display: flex; gap: 1rem; justify-content: center; margin-top: 2rem; flex-wrap: wrap; }
        .transaction-info { background: #e8f4fc; border-radius: 8px; padding: 15px; margin: 15px 0; border-left: 4px solid #27ae60; }

        @keyframes pulse { 0% { box-shadow: 0 0 0 0 rgba(52, 152, 219, 0.7); } 70% { box-shadow: 0 0 0 15px rgba(52, 152, 219, 0); } 100% { box-shadow: 0 0 0 0 rgba(52, 152, 219, 0); } }
        @keyframes ripple { 0% { transform: scale(1); opacity: 1; } 100% { transform: scale(1.5); opacity: 0; } }

        /* CAROUSEL STYLES */
        .recommendations { margin-top: 2rem; text-align: center; }
        .recommendations h4 { color: #2a6fdb; font-size: 1.3rem; margin-bottom: 1rem; }
        .carousel-container { position: relative; max-width: 600px; margin: 0 auto; overflow: hidden; border-radius: 12px; background: #ffffff; box-shadow: 0 4px 10px rgba(0, 0, 0, 0.1); }
        .carousel { display: flex; transition: transform 0.5s ease-in-out; width: 100%; }
        .carousel-item { min-width: 100%; box-sizing: border-box; display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 2rem 1rem; opacity: 0; transition: opacity 0.5s ease-in-out; position: absolute; top: 0; left: 0; }
        .carousel-item.active { opacity: 1; position: relative; }
        .carousel-item img { width: 80%; max-width: 250px; height: auto; max-height: 200px; object-fit: contain; border-radius: 8px; margin-bottom: 1rem; box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1); }
        .carousel-item p { margin: 0.5rem 0; color: #1a1a2e; font-size: 1.1rem; font-weight: 600; text-align: center; }
        .carousel-item a { background: #2a6fdb; color: white; padding: 0.6rem 1.2rem; border-radius: 6px; text-decoration: none; font-weight: 600; margin-top: 0.5rem; transition: background 0.3s; }
        .carousel-item a:hover { background: #1e4eaa; }
        .carousel-controls { display: flex; justify-content: center; align-items: center; padding: 1rem; gap: 1rem; }
        .carousel-btn { background: #2a6fdb; color: white; border: none; border-radius: 50%; width: 40px; height: 40px; cursor: pointer; font-size: 1.2rem; display: flex; align-items: center; justify-content: center; transition: background 0.3s; }
        .carousel-btn:hover { background: #1e4eaa; }
        .carousel-dots { display: flex; gap: 0.5rem; }
        .dot { width: 12px; height: 12px; border-radius: 50%; background: #ccc; cursor: pointer; transition: background 0.3s; }
        .dot.active { background: #2a6fdb; }
        .help-text { color: #666; font-size: 0.9rem; margin-top: 0.25rem; }

        @media (max-width: 480px) {
            .success-container { padding: 25px 20px; }
            .detail-row { flex-direction: column; }
            .detail-label, .detail-value { width: 100%; }
            .detail-label { margin-bottom: 5px; }
            .success-actions { flex-direction: column; }
        }
    </style>
</head>
<body>
<div class="container">
    <?php if ($error): ?>
        <div class="error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="success-container">
            <div class="success-icon"></div>
            <h1>Order Confirmed!</h1>
            <p class="success-message"><?= htmlspecialchars($success) ?></p>
            
            <?php if ($transaction_code): ?>
            <div class="transaction-info">
                <strong>Transaction Code:</strong> <?= htmlspecialchars($transaction_code) ?><br>
                <strong>Payment Method:</strong> Online Payment (eSewa)
            </div>
            <?php endif; ?>
            
            <div class="order-details">
                <h2>Order Details:</h2>
                <div class="detail-row">
                    <div class="detail-label">Package:</div>
                    <div class="detail-value"><?= htmlspecialchars($package['name']) ?></div>
                </div>
                <div class="detail-row">
                    <div class="detail-label">Duration:</div>
                    <div class="detail-value"><?= $duration_days ?> day(s)</div>
                </div>
                <div class="detail-row">
                    <div class="detail-label">Total Amount:</div>
                    <div class="detail-value">Rs <?= number_format($actual_price, 2) ?></div>
                </div>
                <div class="detail-row">
                    <div class="detail-label">Payment Method:</div>
                    <div class="detail-value"><?= htmlspecialchars($payment_method_display) ?></div>
                </div>
                <div class="detail-row">
                    <div class="detail-label">Booking Date:</div>
                    <div class="detail-value"><?= htmlspecialchars($booking_date) ?></div>
                </div>
                <div class="detail-row">
                    <div class="detail-label">End Date:</div>
                    <div class="detail-value"><?= htmlspecialchars($end_date) ?></div>
                </div>
                <div class="detail-row">
                    <div class="detail-label">Contact Email:</div>
                    <div class="detail-value"><?= htmlspecialchars($_SESSION['last_booking_data']['email'] ?? $submitted_email ?? '') ?></div>
                </div>
                <div class="detail-row">
                    <div class="detail-label">Contact Phone:</div>
                    <div class="detail-value"><?= htmlspecialchars($_SESSION['last_booking_data']['phone'] ?? $submitted_phone ?? '') ?></div>
                </div>
                <?php if (!empty($_SESSION['last_booking_data']['special_requests'] ?? $special_requests)): ?>
                <div class="detail-row">
                    <div class="detail-label">Special Requests:</div>
                    <div class="detail-value"><?= htmlspecialchars($_SESSION['last_booking_data']['special_requests'] ?? $special_requests) ?></div>
                </div>
                <?php endif; ?>
            </div>
            
            <div class="next-steps">
                <h3>What happens next?</h3>
                <p>Our team will review your booking and contact you within 24 hours to confirm all details and answer any questions you may have.</p>
            </div>
            
            <div class="contact-info">
                Need immediate assistance? Call us at <?= htmlspecialchars($_SESSION['last_booking_data']['phone'] ?? $submitted_phone ?? '') ?> or email <?= htmlspecialchars($_SESSION['last_booking_data']['email'] ?? $submitted_email ?? '') ?>
            </div>

            <?php if (!empty($recommendations)): ?>
                <div class="recommendations">
                    <h4>You May Also Like</h4>
                    <div class="carousel-container">
                        <div class="carousel" id="recommendationCarousel">
                            <?php foreach ($recommendations as $index => $rec): ?>
                                <div class="carousel-item <?= $index === 0 ? 'active' : '' ?>">
                                    <img src="<?= htmlspecialchars($rec['image_url'] ?: 'https://via.placeholder.com/300x200') ?>" alt="<?= htmlspecialchars($rec['name']) ?>">
                                    <p><?= htmlspecialchars($rec['name']) ?> - Rs <?= number_format($rec['price'], 2) ?> per day</p>
                                    <a href="bookings.php?package_id=<?= $rec['id'] ?>">Book</a>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="carousel-controls">
                            <button class="carousel-btn prev" onclick="prevSlide()">←</button>
                            <div class="carousel-dots">
                                <?php foreach ($recommendations as $index => $rec): ?>
                                    <span class="dot <?= $index === 0 ? 'active' : '' ?>" onclick="goToSlide(<?= $index ?>)"></span>
                                <?php endforeach; ?>
                            </div>
                            <button class="carousel-btn next" onclick="nextSlide()">→</button>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <div class="success-actions">
                <a href="bookings.php?export_pdf=1" class="btn btn-pdf">Download Receipt</a>
                <a href="userpanel.php" class="btn">Go to Dashboard</a>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($package && !$success): ?>
        <div class="card">
            <h2>Book Package</h2>
            <form method="POST" class="booking-form" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                <div class="form-group">
                    <label>Package Name</label>
                    <input type="text" value="<?= htmlspecialchars($package['name']) ?>" readonly>
                </div>
                <div class="form-group">
                    <label>Price per Day</label>
                    <input type="text" value="Rs <?= number_format($package['price'], 2) ?>" readonly>
                </div>
                <div class="form-group">
                    <label>Payment Method</label>
                    <select name="payment_method" required>
                        <option value="cash_on_delivery">Cash on Delivery</option>
                        <option value="online_payment">Online Payment (eSewa)</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Email</label>
                    <input type="email" name="email" value="<?= htmlspecialchars($user['email'] ?? '') ?>" required>
                </div>
                <div class="form-group">
                    <label>Phone Number</label>
                    <input type="tel" name="phone" pattern="[0-9]{10}" maxlength="10" value="<?= htmlspecialchars($user['phone'] ?? '') ?>" required placeholder="10-digit number">
                </div>
                <div class="form-group">
                    <label>Booking Date</label>
                    <input type="date" id="booking_date" name="booking_date" required>
                </div>
                <div class="form-group">
                    <label>Duration (Days)</label>
                    <input type="number" name="duration_days" min="1" value="1" required>
                </div>
                <div class="form-group">
                    <label>Special Requests (Optional)</label>
                    <textarea name="special_requests" rows="4" placeholder="Any extra needs..."></textarea>
                </div>
                <div class="form-actions">
                    <button type="submit" class="btn">Submit Booking</button>
                    <a href="userpanel.php" class="btn btn-cancel">Cancel</a>
                </div>
            </form>
        </div>
    <?php elseif (!$package && !$success): ?>
        <p>Invalid package. <a href="userpanel.php">Return to dashboard</a>.</p>
    <?php endif; ?>
</div>

<script>
// Set default booking date to tomorrow
document.addEventListener('DOMContentLoaded', () => {
    const tomorrow = new Date();
    tomorrow.setDate(tomorrow.getDate() + 1);
    const input = document.getElementById('booking_date');
    if (input) {
        input.min = new Date().toISOString().split('T')[0];
        input.value = tomorrow.toISOString().split('T')[0];
    }
});

// Carousel Logic
let currentSlide = 0;
let slideInterval;

function showSlide(index) {
    const carousel = document.getElementById('recommendationCarousel');
    const items = carousel.getElementsByClassName('carousel-item');
    const dots = document.getElementsByClassName('dot');
    
    // Hide all slides
    for (let i = 0; i < items.length; i++) {
        items[i].classList.remove('active');
        dots[i].classList.remove('active');
    }
    
    // Show current slide
    items[index].classList.add('active');
    dots[index].classList.add('active');
    currentSlide = index;
}

function nextSlide() {
    const items = document.getElementsByClassName('carousel-item');
    const nextIndex = (currentSlide + 1) % items.length;
    showSlide(nextIndex);
    resetTimer();
}

function prevSlide() {
    const items = document.getElementsByClassName('carousel-item');
    const prevIndex = (currentSlide - 1 + items.length) % items.length;
    showSlide(prevIndex);
    resetTimer();
}

function goToSlide(index) {
    showSlide(index);
    resetTimer();
}

function startCarousel() {
    const items = document.getElementsByClassName('carousel-item');
    if (items.length > 1) {
        slideInterval = setInterval(nextSlide, 2000); // Auto slide every 2 seconds
    }
}

function resetTimer() {
    clearInterval(slideInterval);
    startCarousel();
}

// Initialize carousel when page loads
document.addEventListener('DOMContentLoaded', function() {
    const items = document.getElementsByClassName('carousel-item');
    if (items.length > 0) {
        showSlide(0);
        startCarousel();
        
        // Pause on hover
        const container = document.querySelector('.carousel-container');
        if (container) {
            container.addEventListener('mouseenter', () => clearInterval(slideInterval));
            container.addEventListener('mouseleave', startCarousel);
        }
    }
});
</script>
</body>
</html>
<?php $conn->close(); ?>