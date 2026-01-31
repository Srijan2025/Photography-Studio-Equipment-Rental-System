<?php
require 'config.php';
initSecureSession();
unset($_SESSION['esewa_redirect_active']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payment Failed - Test Mode</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        body {
            background: linear-gradient(135deg, #ff6b6b 0%, #ee5a52 100%);
            display: flex;
            justify-content: center;
            align-items: center;
            min-height: 100vh;
            padding: 20px;
        }
        .error-container {
            background: white;
            border-radius: 16px;
            box-shadow: 0 20px 50px rgba(0, 0, 0, 0.15);
            padding: 50px 40px;
            max-width: 520px;
            width: 100%;
            text-align: center;
            position: relative;
            overflow: hidden;
        }
        .error-icon {
            width: 90px; height: 90px;
            background: #e74c3c;
            border-radius: 50%;
            margin: 0 auto 25px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 42px;
            color: white;
            font-weight: bold;
            animation: pulse 2s infinite;
        }
        @keyframes pulse {
            0% { box-shadow: 0 0 0 0 rgba(231, 76, 60, 0.7); }
            70% { box-shadow: 0 0 0 20px rgba(231, 76, 60, 0); }
            100% { box-shadow: 0 0 0 0 rgba(231, 76, 60, 0); }
        }
        h1 {
            color: #2c3e50;
            margin-bottom: 18px;
            font-size: 30px;
            font-weight: 700;
        }
        .error-message {
            color: #7f8c8d;
            margin-bottom: 30px;
            line-height: 1.7;
            font-size: 16px;
        }
        .transaction-info {
            background: #fff5f5;
            border: 1px solid #ffcccc;
            border-radius: 10px;
            padding: 18px;
            margin: 25px 0;
            text-align: left;
            font-size: 14px;
        }
        .info-row {
            display: flex;
            justify-content: space-between;
            margin-bottom: 10px;
            padding-bottom: 8px;
            border-bottom: 1px dashed #ffcccc;
        }
        .info-row:last-child {
            border-bottom: none;
            margin-bottom: 0;
            padding-bottom: 0;
        }
        .info-label {
            font-weight: 600;
            color: #c0392b;
        }
        .info-value {
            color: #2c3e50;
            word-break: break-all;
        }
        .btn-group {
            display: flex;
            gap: 15px;
            justify-content: center;
            flex-wrap: wrap;
            margin-top: 20px;
        }
        .btn {
            padding: 12px 28px;
            border: none;
            border-radius: 8px;
            cursor: pointer;
            font-weight: 600;
            text-decoration: none;
            text-align: center;
            transition: all 0.3s ease;
            font-size: 15px;
            min-width: 130px;
        }
        .btn-primary {
            background: #3498db;
            color: white;
        }
        .btn-primary:hover {
            background: #2980b9;
            transform: translateY(-2px);
        }
        .btn-secondary {
            background: #95a5a6;
            color: white;
        }
        .btn-secondary:hover {
            background: #7f8c8d;
            transform: translateY(-2px);
        }
        .test-badge {
            position: absolute;
            top: 15px;
            right: 15px;
            background: #f39c12;
            color: white;
            padding: 5px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
            letter-spacing: 0.5px;
        }
        @media (max-width: 480px) {
            .error-container { padding: 35px 25px; }
            .btn-group { flex-direction: column; }
            .btn { width: 100%; }
        }
    </style>
</head>
<body>
    <div class="error-container">
        <div class="test-badge">TEST MODE</div>
        <div class="error-icon">X</div>
        <h1>Payment Failed</h1>
        <p class="error-message">
            <?php 
            $error = $_SESSION['payment_error'] ?? 'The payment could not be processed in test mode.';
            echo nl2br(htmlspecialchars($error));
            unset($_SESSION['payment_error']);
            ?>
        </p>

        <?php if (!empty($_GET['oid']) || !empty($_GET['transaction_uuid'])): ?>
        <div class="transaction-info">
            <div class="info-row">
                <span class="info-label">Ref ID:</span>
                <span class="info-value"><?= htmlspecialchars($_GET['oid'] ?? $_GET['transaction_uuid'] ?? 'N/A') ?></span>
            </div>
            <div class="info-row">
                <span class="info-label">Amount:</span>
                <span class="info-value">Rs <?= htmlspecialchars($_GET['amt'] ?? $_GET['total_amount'] ?? '0.00') ?></span>
            </div>
            <div class="info-row">
                <span class="info-label">eSewa Ref:</span>
                <span class="info-value"><?= htmlspecialchars($_GET['refId'] ?? $_GET['transaction_code'] ?? 'N/A') ?></span>
            </div>
        </div>
        <?php endif; ?>

        <div class="btn-group">
            <a href="userpanel.php" class="btn btn-primary">Back to Dashboard</a>
            <a href="javascript:history.back()" class="btn btn-secondary">Try Again</a>
        </div>
    </div>
</body>
</html>