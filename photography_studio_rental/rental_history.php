<?php
session_start();

// Prevent back-button access after logout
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
    require 'config.php';
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    if ($conn->connect_error) {
        throw new Exception('Database connection failed: ' . $conn->connect_error);
    }
} catch (Exception $e) {
    error_log('Database connection error in rental_history.php: ' . $e->getMessage());
    die('Sorry, something went wrong. Please try again later.');
}

// Fetch user details
$username = $_SESSION['username'];
$stmt = $conn->prepare("SELECT * FROM users WHERE username = ?");
if (!$stmt) {
    error_log('Prepare failed for user fetch in rental_history.php: ' . $conn->error);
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

// Fetch rental history
$history = $conn->prepare("
    (SELECT 
        r.id,
        r.start_date AS rental_date,
        r.end_date AS return_date,
        r.duration_days,
        r.total_price,
        r.quantity,
        p.name AS item_name,
        'product' AS type,
        p.image_url,
        r.status
    FROM rentals r
    JOIN products p ON r.product_id = p.id
    WHERE r.user_id = ?)
    
    UNION ALL
    
    (SELECT 
        b.id,
        b.booking_date AS rental_date,
        b.end_date AS return_date,
        b.duration_days,
        b.total_price,
        b.quantity,
        pk.name AS item_name,
        'package' AS type,
        pk.image_url,
        b.status
    FROM bookings b
    JOIN packages pk ON b.package_id = pk.id
    WHERE b.user_id = ?)
    
    ORDER BY rental_date DESC
");
if (!$history) {
    error_log('Prepare failed for rental history in rental_history.php: ' . $conn->error);
    die('Sorry, something went wrong. Please try again later.');
}
$history->bind_param("ii", $user_id, $user_id);
$history->execute();
$history_result = $history->get_result();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Rental History - Photography Equipment Rental</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" integrity="sha512-iecdLmaskl7CVkqkXNQ/ZH/XLlvWZOJyj7Yy7tcenmpD1ypASozpmT/E0iPtmFIB46ZmdtAc9eNBvH0H/ZpiBw==" crossorigin="anonymous" referrerpolicy="no-referrer" />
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

        /* Base Styles */
        body {
            margin: 0;
            padding: 0;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background-color: var(--light);
            color: var(--dark);
            display: flex;
            flex-direction: column;
            min-height: 100vh;
        }

        /* Header Styles */
        header.navbar {
            background: linear-gradient(to right, #dbeeff, #c9ddff);
            padding: 0.4rem 0.8rem;
            border-bottom: 3px solid var(--primary);
            position: fixed;
            top: 0;
            left: 0;
            z-index: 1000;
            overflow-x: hidden;
            border-radius: 8px;
            box-shadow: 0 2px 5px rgba(42, 111, 219, 0.2);
            margin: 0;
            width: 100%;
        }

        .container.nav-container {
            max-width: 1000px;
            margin: 0 auto;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: nowrap;
            padding: 0.2rem 0.5rem;
        }

        .logo {
            font-weight: 700;
            font-size: 1.4rem;
            color: var(--primary);
            margin: 0 !important;
            padding: 0;
            white-space: nowrap;
        }

        .return-to-dashboard {
            color: #4a6bbf;
            text-decoration: none;
            font-weight: 600;
            padding: 0.4rem 0.8rem;
            border-radius: 6px;
            transition: all 0.3s ease;
            white-space: nowrap;
            font-size: 0.95rem;
        }

        .return-to-dashboard:hover {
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
        }

        /* Button Styles */
        .btn {
            padding: 8px 16px;
            background: var(--primary);
            border: none;
            border-radius: 8px;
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

        /* Tabular Rental History Styles */
        .section-title {
            margin-top: 6.5rem;
            font-size: 1.8rem;
            color: var(--primary);
            text-align: center;
            margin-bottom: 1.5rem;
        }

        .rental-history-container {
            padding: 1rem;
        }

        .card {
            background: var(--white);
            padding: 1.5rem;
            border-radius: 10px;
            box-shadow: 0 2px 5px rgba(0, 0, 0, 0.1);
            text-align: center;
        }

        .history-table {
            width: 100%;
            border-collapse: collapse;
            background: var(--white);
            box-shadow: 0 2px 5px rgba(0, 0, 0, 0.1);
            border-radius: 8px;
            overflow: hidden;
            margin-bottom: 2rem;
        }

        .history-table thead {
            background: #e6f0ff;
        }

        .history-table th,
        .history-table td {
            padding: 12px;
            text-align: left;
            border-bottom: 1px solid var(--gray);
        }

        .history-table th {
            color: var(--primary);
            font-weight: 600;
        }

        .history-table tr:hover {
            background: #f5faff;
        }

        .item-cell {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .item-img {
            width: 40px;
            height: 40px;
            object-fit: cover;
            border-radius: 4px;
        }

        .type-badge {
            display: inline-block;
            padding: 4px 8px;
            border-radius: 12px;
            font-size: 0.85rem;
            font-weight: 600;
        }

        .type-badge.type-product {
            background: #e3f2fd;
            color: var(--info);
        }

        .type-badge.type-package {
            background: #fff3e0;
            color: var(--warning);
        }

        .status-pending {
            color: var(--warning);
            font-weight: 600;
        }

        .status-active {
            color: var(--info);
            font-weight: 600;
        }

        .status-completed {
            color: var(--success);
            font-weight: 600;
        }

        .status-canceled {
            color: var(--danger);
            font-weight: 600;
        }

        .history-actions {
            display: flex;
            gap: 8px;
        }

        .btn-manage {
            padding: 6px 12px;
            background: var(--primary);
            color: var(--light);
            border: none;
            border-radius: 6px;
            font-weight: 600;
            text-decoration: none;
            font-size: 0.9rem;
            transition: background 0.3s ease;
        }

        .btn-manage:hover {
            background: var(--primary-dark);
        }

        /* Modal Styles */
        .modal {
            display: none;
            position: fixed;
            z-index: 1000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.5);
            overflow: hidden; /* Prevent scrolling on the modal background */
        }

        .modal-content {
            background-color: var(--white);
            margin: 5% auto; /* Adjusted to ensure visibility */
            padding: 20px;
            border-radius: 12px;
            box-shadow: 0 4px 8px rgba(0, 0, 0, 0.2);
            width: 80%;
            max-width: 600px;
            max-height: 80vh; /* Limit modal height */
            overflow-y: auto; /* Enable scrolling within modal content */
            -webkit-overflow-scrolling: touch; /* Smooth scrolling on touch devices */
        }

        .modal-close {
            color: var(--danger);
            float: right;
            font-size: 24px;
            font-weight: bold;
            cursor: pointer;
        }

        .modal-close:hover {
            color: var(--primary-dark);
        }

        .modal-footer {
            margin-top: 20px;
            text-align: right;
            position: sticky;
            bottom: 0;
            background: var(--white);
            padding-top: 10px;
            border-top: 1px solid var(--gray);
        }

        .modal-close-btn {
            background: var(--primary);
            color: var(--light);
        }

        .modal-close-btn:hover {
            background: var(--primary-dark);
        }

        .modal-body img {
            max-width: 200px;
            border-radius: 8px;
            margin-bottom: 1rem;
        }

        .modal-body p {
            margin: 0.5rem 0;
            color: var(--dark);
        }

        .modal-body p strong {
            color: var(--primary);
        }

        /* Footer Styles */
        .footer {
            background: linear-gradient(to right, #e6f0ff, #f0f4ff);
            color: var(--dark);
            padding: 50px 20px;
            font-family: 'Segoe UI', sans-serif;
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
            position: relative;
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

        .footer-content > div {
            transition: transform 0.3s ease;
        }

        .footer-content > div:hover {
            transform: translateY(-5px);
        }

        .footer-bottom {
            text-align: center;
            border-top: 1px solid #c3d9f7;
            padding-top: 20px;
            font-size: 0.9rem;
            color: #666;
            margin-top: 15px;
        }

        /* Responsive Styles */
        @media (max-width: 768px) {
            .container.nav-container {
                flex-direction: column;
                align-items: flex-start;
                gap: 0.6rem;
                max-width: 100%;
                padding: 0.2rem 0.5rem;
            }

            .nav-user-section {
                width: 100%;
                justify-content: flex-end;
                gap: 0.4rem;
                max-width: none;
            }

            .category-section {
                padding: 1rem;
            }

            .history-table {
                font-size: 0.8rem;
            }

            .history-table .item-cell {
                flex-direction: column;
                align-items: flex-start;
                gap: 5px;
            }

            .history-actions {
                flex-direction: column;
                gap: 5px;
            }

            .btn-manage {
                width: 100%;
                padding: 5px;
            }

            .footer-content {
                grid-template-columns: 1fr;
                gap: 15px;
            }

            .footer h3 {
                font-size: 1.1rem;
            }

            .footer p, .footer a {
                font-size: 0.85rem;
            }
        }

        @media (max-width: 480px) {
            .logo {
                font-size: 1.2rem;
            }

            .btn.logout-btn {
                padding: 0.3rem 0.6rem;
                font-size: 0.85rem;
            }

            .footer {
                padding: 20px 10px;
            }

            .footer-content {
                gap: 10px;
            }

            .footer h3 {
                font-size: 1rem;
            }

            .footer p, .footer a {
                font-size: 0.8rem;
            }

            .footer-bottom {
                font-size: 0.75rem;
                padding-top: 10px;
            }
        }
    </style>
</head>
<body>
    <header class="navbar">
        <div class="container nav-container">
            <a href="userpanel.php" class="return-to-dashboard">Return to Dashboard</a>
            <h1 class="logo">Photography Studio Equipment Rental</h1>
            <div class="nav-user-section">
                <a href="logout.php" class="btn logout-btn">Logout</a>
            </div>
        </div>
    </header>

    <section class="category-section">
        <h2 class="section-title">Your Rental History</h2>
        <div class="rental-history-container">
            <?php if ($history_result->num_rows > 0): ?>
                <table class="history-table">
                    <thead>
                        <tr>
                            <th>Item</th>
                            <th>Type</th>
                            <th>Quantity</th>
                            <th>Rental Date</th>
                            <th>Duration</th>
                            <th>Total Price</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php while ($row = $history_result->fetch_assoc()): ?>
                            <tr>
                                <td class="item-cell">
                                    <?php if (!empty($row['image_url'])): ?>
                                        <img src="<?= htmlspecialchars($row['image_url']) ?>" alt="<?= htmlspecialchars($row['item_name']) ?>" class="item-img">
                                    <?php endif; ?>
                                    <?= htmlspecialchars($row['item_name']) ?>
                                </td>
                                <td>
                                    <span class="type-badge type-<?= htmlspecialchars($row['type']) ?>">
                                        <?= ucfirst(htmlspecialchars($row['type'])) ?>
                                    </span>
                                </td>
                                <td><?= htmlspecialchars($row['type'] === 'package' ? '-' : $row['quantity']) ?> <?= $row['type'] === 'package' ? '' : 'unit(s)' ?></td>
                                <td><?= date('M d, Y', strtotime($row['rental_date'])) ?></td>
                                <td><?= htmlspecialchars($row['duration_days']) ?> day(s)</td>
                                <td>Rs <?= number_format($row['total_price'], 2) ?></td>
                                <td class="status-<?= strtolower(htmlspecialchars($row['status'])) ?>">
                                    <?= ucfirst(htmlspecialchars($row['status'])) ?>
                                </td>
                                <td>
                                    <div class="history-actions">
                                        <button class="btn btn-manage view-rental-btn" 
                                                data-type="<?= htmlspecialchars($row['type']) ?>" 
                                                data-id="<?= htmlspecialchars($row['id']) ?>">View</button>
                                    </div>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <div class="card">
                    <p>You have no rental history yet. Start by renting equipment or booking a package!</p>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Modal for Viewing Rental Details -->
    <div id="rentalModal" class="modal">
        <div class="modal-content">
            <span class="modal-close">&times;</span>
            <h2>Request Details</h2>
            <div class="modal-body" id="modal-body">
                <!-- Rental details will be loaded here via JavaScript -->
            </div>
            <div class="modal-footer">
                <button class="btn modal-close-btn">Close</button>
            </div>
        </div>
    </div>

    <footer class="footer">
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

    <script>
        // Modal handling
        const modal = document.getElementById('rentalModal');
        const closeModalBtn = document.querySelectorAll('.modal-close, .modal-close-btn');
        const modalBody = document.getElementById('modal-body');

        // Open modal when View button is clicked
        document.querySelectorAll('.view-rental-btn').forEach(button => {
            button.addEventListener('click', function() {
                const type = this.getAttribute('data-type');
                const id = this.getAttribute('data-id');
                
                // Fetch rental details via AJAX
                fetch(`view_rental.php?type=${encodeURIComponent(type)}&id=${encodeURIComponent(id)}&csrf_token=${encodeURIComponent('<?php echo $_SESSION['csrf_token']; ?>')}`)
                    .then(response => response.json())
                    .then(data => {
                        if (data.error) {
                            modalBody.innerHTML = `<p style="color: var(--danger);">${data.error}</p>`;
                        } else {
                            let html = '';
                            if (data.image_url) {
                                html += `<img src="${data.image_url}" alt="${data.item_name}">`;
                            }
                            html += `
                                <p><strong>Item:</strong> ${data.item_name}</p>
                                <p><strong>Type:</strong> ${data.type}</p>
                                <p><strong>Description:</strong> ${data.description}</p>
                                <p><strong>Rental/Booking Date:</strong> ${data.rental_date}</p>
                                <p><strong>Return/End Date:</strong> ${data.return_date}</p>
                                <p><strong>Duration:</strong> ${data.duration_days} day(s)</p>
                                <p><strong>Total Price:</strong> Rs ${data.total_price}</p>
                            `;
                            if (data.type.toLowerCase() === 'product') {
                                html += `<p><strong>Quantity:</strong> ${data.quantity} unit(s)</p>`;
                            } else {
                                html += `<p><strong>Special Requests:</strong> ${data.special_requests}</p>`;
                            }
                            html += `<p><strong>Status:</strong> <span class="status-${data.status_class}">${data.status}</span></p>`;
                            modalBody.innerHTML = html;
                        }
                        modal.style.display = 'block';
                    })
                    .catch(error => {
                        console.error('Error:', error);
                        modalBody.innerHTML = `<p style="color: var(--danger);">Failed to load details. Please try again.</p>`;
                        modal.style.display = 'block';
                    });
            });
        });

        // Close modal
        closeModalBtn.forEach(btn => {
            btn.addEventListener('click', () => {
                modal.style.display = 'none';
            });
        });

        // Close modal when clicking outside
        window.addEventListener('click', event => {
            if (event.target === modal) {
                modal.style.display = 'none';
            }
        });
        
    </script>
</body>
</html>
<?php
$history->close();
$conn->close();
?>