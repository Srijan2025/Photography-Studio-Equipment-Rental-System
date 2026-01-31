<?php
session_start();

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
    error_log('Database connection error in update_profile.php: ' . $e->getMessage());
    die('Sorry, something went wrong. Please try again later.');
}

// Initialize variables
$error = $success = '';
$fullname = $email = $phone = $username = '';
$profile_image = '';

// Fetch current user details
$user_id = $_SESSION['user_id'];
$stmt = $conn->prepare("SELECT fullname, username, email, phone, profile_image FROM users WHERE id = ?");
if (!$stmt) {
    error_log('Prepare failed for user fetch in update_profile.php: ' . $conn->error);
    die('Sorry, something went wrong. Please try again later.');
}
$stmt->bind_param("i", $user_id);
$stmt->execute();
$result = $stmt->get_result();
if ($result->num_rows === 0) {
    session_destroy();
    header('Location: login.php');
    exit();
}
$user = $result->fetch_assoc();
$stmt->close();

// Set current values
$fullname = $user['fullname'];
$username = $user['username'];
$email = $user['email'];
$phone = $user['phone'];
$profile_image = $user['profile_image'];

// Check if there's a success message from a previous update
if (isset($_SESSION['profile_update_success'])) {
    $success = $_SESSION['profile_update_success'];
    unset($_SESSION['profile_update_success']);
}

// Process form submission
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    // Validate CSRF token
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
        $error = "Invalid form submission. Please try again.";
    } else {
        $fullname = trim($_POST['fullname']);
        $email = trim($_POST['email']);
        $phone = trim($_POST['phone']);
        $password = !empty(trim($_POST['password'])) ? trim($_POST['password']) : null;
        
        // Validate inputs
        if (empty($fullname) || empty($email) || empty($phone)) {
            $error = "Please fill in all required fields.";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = "Invalid email format.";
        } else {
            // Handle profile image upload
            $image_path = $profile_image; // Keep current image by default
            
            if (isset($_FILES['profile_image']) && $_FILES['profile_image']['error'] == UPLOAD_ERR_OK) {
                $allowed_types = ['image/jpeg', 'image/png', 'image/gif', 'image/jpg', 'image/webp'];
                $file_type = $_FILES['profile_image']['type'];
                
                if (in_array($file_type, $allowed_types)) {
                    // Generate unique filename
                    $file_extension = pathinfo($_FILES['profile_image']['name'], PATHINFO_EXTENSION);
                    $new_filename = uniqid() . '_' . $user_id . '.' . $file_extension;
                    $upload_path = 'uploads/profile_images/' . $new_filename;
                    
                    // Create directory if it doesn't exist
                    if (!file_exists('uploads/profile_images')) {
                        mkdir('uploads/profile_images', 0777, true);
                    }
                    
                    if (move_uploaded_file($_FILES['profile_image']['tmp_name'], $upload_path)) {
                        // Delete old profile image if it exists and is not the default
                        if (!empty($profile_image) && file_exists($profile_image) && 
                            !str_contains($profile_image, 'default-avatar')) {
                            unlink($profile_image);
                        }
                        
                        $image_path = $upload_path;
                    } else {
                        $error = "Failed to upload image. Please try again.";
                    }
                } else {
                    $error = "Invalid file type. Only JPG, JPEG, PNG, GIF, and WEBP are allowed.";
                }
            }
            
            // If there was no error during image upload, proceed with database update
            if (empty($error)) {
                // Prepare the update statement
                if ($password) {
                    // If password is provided, update it as well
                    $hashed_password = password_hash($password, PASSWORD_DEFAULT);
                    $stmt = $conn->prepare("UPDATE users SET fullname = ?, email = ?, phone = ?, password = ?, profile_image = ? WHERE id = ?");
                    $stmt->bind_param("sssssi", $fullname, $email, $phone, $hashed_password, $image_path, $user_id);
                } else {
                    // Update without changing the password
                    $stmt = $conn->prepare("UPDATE users SET fullname = ?, email = ?, phone = ?, profile_image = ? WHERE id = ?");
                    $stmt->bind_param("ssssi", $fullname, $email, $phone, $image_path, $user_id);
                }

                // Execute the statement
                if ($stmt->execute()) {
                    // Store success message in session to persist after redirect
                    $_SESSION['profile_update_success'] = "You have successfully updated your profile!";
                    // Update session variables
                    $_SESSION['fullname'] = $fullname;
                    $_SESSION['profile_image'] = $image_path;
                    
                    // Refresh the page to show updated image and success message
                    header("Location: update_profile.php");
                    exit();
                } else {
                    $error = "Error updating profile: " . $stmt->error;
                }
                $stmt->close();
            }
        }
    }
}
$conn->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Update Profile - Photography Equipment Rental</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        
        body {
            background: linear-gradient(135deg, #f5f7fa 0%, #c3cfe2 100%);
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 20px;
        }
        
        .container {
            width: 100%;
            max-width: 800px;
            background: white;
            border-radius: 15px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.15);
            overflow: hidden;
        }
        
        .header {
            background:  #2a6fdb;
            color: white;
            padding: 25px;
            text-align: center;
            font-size: 24px;
            font-weight: 600;
        }
        
        .profile-content {
            display: flex;
            padding: 30px;
        }
        
        .profile-image-section {
            flex: 1;
            display: flex;
            flex-direction: column;
            align-items: center;
            padding: 20px;
            border-right: 1px solid #eaeaea;
        }
        
        .profile-form {
            flex: 2;
            padding: 20px;
        }
        
        .image-container {
            width: 220px;
            height: 220px;
            border-radius: 50%;
            overflow: hidden;
            border: 4px solid  #2a6fdb;
            margin-bottom: 20px;
            position: relative;
            box-shadow: 0 5px 15px rgba(0, 0, 0, 0.2);
        }
        
        .profile-img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            object-position: center;
        }
        
        .upload-btn {
            background:  #2a6fdb;
            color: white;
            padding: 12px 24px;
            border-radius: 25px;
            cursor: pointer;
            margin-top: 15px;
            text-align: center;
            font-weight: 500;
            transition: all 0.3s ease;
            border: none;
            font-size: 16px;
        }
        
        .upload-btn:hover {
            background:  #2a6fdb;
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(0, 0, 0, 0.2);
        }
        
        .form-group {
            margin-bottom: 20px;
        }
        
        .form-group label {
            display: block;
            margin-bottom: 8px;
            font-weight: 500;
            color:  #2a6fdb;
        }
        
        .form-group input {
            width: 100%;
            padding: 14px 16px;
            border: 1px solid #ddd;
            border-radius: 8px;
            font-size: 16px;
            transition: border 0.3s ease;
        }
        
        .form-group input:focus {
            border-color:  #2a6fdb;
            outline: none;
            box-shadow: 0 0 0 3px rgba(74, 111, 165, 0.2);
        }
        
        .button-group {
            display: flex;
            gap: 15px;
            margin-top: 30px;
        }
        
        .btn {
            padding: 14px 25px;
            border: none;
            border-radius: 8px;
            font-size: 16px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
        }
        
        .btn-primary {
            background:  #2a6fdb;
            color: white;
            flex: 2;
        }
        
        .btn-primary:hover {
            background:  #2a6fdb;
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(0, 0, 0, 0.2);
        }
        
        .btn-secondary {
            background: #eaeaea;
            color: #555;
            flex: 1;
        }
        
        .btn-secondary:hover {
            background: #ddd;
            transform: translateY(-2px);
        }
        
        .btn-dashboard {
            background:  #2a6fdb;
            color: white;
            padding: 12px 24px;
            border-radius: 8px;
            text-decoration: none;
            display: inline-block;
            margin-top: 20px;
            text-align: center;
            transition: all 0.3s ease;
            font-weight: 600;
        }
        
        .btn-dashboard:hover {
            background:  #2a6fdb;
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(0, 0, 0, 0.2);
        }
        
        #file-input {
            display: none;
        }
        
        .upload-text {
            font-size: 14px;
            color: #777;
            margin-top: 10px;
            text-align: center;
        }
        
        .camera-icon {
            position: absolute;
            bottom: 15px;
            right: 15px;
            background:  #2a6fdb;
            color: white;
            width: 44px;
            height: 44px;
            border-radius: 50%;
            display: flex;
            justify-content: center;
            align-items: center;
            cursor: pointer;
            font-size: 20px;
            transition: all 0.3s ease;
            box-shadow: 0 3px 10px rgba(0, 0, 0, 0.2);
        }
        
        .camera-icon:hover {
            background:  #2a6fdb;
            transform: scale(1.1);
        }
        
        .error-msg {
            background: #ffebee;
            color: #c62828;
            padding: 12px;
            margin-bottom: 20px;
            border-radius: 6px;
            text-align: center;
            border-left: 4px solid #c62828;
        }
        
        .success-msg {
            background: #e8f5e9;
            color: #2e7d32;
            padding: 15px;
            margin-bottom: 20px;
            border-radius: 8px;
            text-align: center;
            border-left: 4px solid #2e7d32;
            font-weight: 500;
            box-shadow: 0 3px 10px rgba(46, 125, 50, 0.2);
            animation: fadeIn 0.5s ease-in-out;
        }
        
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(-10px); }
            to { opacity: 1; transform: translateY(0); }
        }
        
        .dashboard-link {
            text-align: center;
            margin-top: 20px;
            padding-top: 20px;
            border-top: 1px solid #eaeaea;
        }
        
        .quality-notice {
            background: #e3f2fd;
            color:  #2a6fdb;
            padding: 10px;
            border-radius: 6px;
            margin-top: 10px;
            font-size: 14px;
            text-align: center;
            border-left: 4px solid  #2a6fdb;
        }
        
        .no-limit-notice {
            background: #fff3e0;
            color: #ef6c00;
            padding: 8px;
            border-radius: 6px;
            margin-top: 5px;
            font-size: 13px;
            text-align: center;
            border-left: 4px solid #ef6c00;
        }
        
        @media (max-width: 768px) {
            .profile-content {
                flex-direction: column;
            }
            
            .profile-image-section {
                border-right: none;
                border-bottom: 1px solid #eaeaea;
            }
            
            .image-container {
                width: 180px;
                height: 180px;
            }
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            Edit Profile
        </div>
        
        <div class="profile-content">
            <div class="profile-image-section">
                <div class="image-container">
                    <img src="<?php echo !empty($profile_image) ? htmlspecialchars($profile_image) : 'https://ui-avatars.com/api/?name=' . urlencode($fullname) . '&size=400&background=4a6fa5&color=fff&bold=true&format=webp'; ?>" 
                         alt="Profile Image" class="profile-img" id="profile-preview">
                    <div class="camera-icon" onclick="document.getElementById('file-input').click()">
                        📷
                    </div>
                </div>
                
                <form action="update_profile.php" method="post" enctype="multipart/form-data">
                    <input type="file" id="file-input" name="profile_image" accept="image/*">
                    
                    <button type="button" class="upload-btn" onclick="document.getElementById('file-input').click()">
                        Upload High Quality Photo
                    </button>
                    
                    <p class="upload-text">JPG, PNG, WEBP or GIF formats supported</p>
                    <div class="quality-notice">
                        For best results, use high-quality images (min. 400x400 pixels)
                    </div>
                    <div class="no-limit-notice">
                        No file size restrictions - upload the highest quality available
                    </div>
            </div>
            
            <div class="profile-form">
                <?php if ($error): ?>
                    <div class="error-msg"><?php echo htmlspecialchars($error); ?></div>
                <?php endif; ?>
                
                <?php if ($success): ?>
                    <div class="success-msg"><?php echo htmlspecialchars($success); ?></div>
                <?php endif; ?>
                
                <div class="form-group">
                    <label for="fullname">Full Name</label>
                    <input type="text" id="fullname" name="fullname" value="<?php echo htmlspecialchars($fullname); ?>" required>
                </div>
                
                <div class="form-group">
                    <label for="username">Username</label>
                    <input type="text" id="username" name="username" value="<?php echo htmlspecialchars($username); ?>" readonly>
                </div>
                
                <div class="form-group">
                    <label for="email">Email</label>
                    <input type="email" id="email" name="email" value="<?php echo htmlspecialchars($email); ?>" required>
                </div>
                
                <div class="form-group">
                    <label for="phone">Phone Number</label>
                    <input type="tel" id="phone" name="phone" value="<?php echo htmlspecialchars($phone); ?>" required>
                </div>
                
                <div class="form-group">
                    <label for="password">New Password</label>
                    <input type="password" id="password" name="password" placeholder="Leave blank to keep current password">
                </div>
                
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                
                <div class="button-group">
                    <button type="submit" class="btn btn-primary">Update Profile</button>
                    <button type="button" class="btn btn-secondary" onclick="window.location.href='userpanel.php'">Cancel</button>
                </div>
                </form>
                
                <div class="dashboard-link">
                    <a href="userpanel.php" class="btn-dashboard">Return to Dashboard</a>
                </div>
            </div>
        </div>
    </div>

    <script>
        // Preview image when a new one is selected
        document.getElementById('file-input').addEventListener('change', function() {
            const file = this.files[0];
            if (file) {
                const reader = new FileReader();
                reader.onload = function(e) {
                    document.getElementById('profile-preview').src = e.target.result;
                    
                    // Check image dimensions for quality
                    const img = new Image();
                    img.onload = function() {
                        if (this.width < 400 || this.height < 400) {
                            alert('For best quality, we recommend using images at least 400x400 pixels. Your image is ' + 
                                  this.width + 'x' + this.height + ' pixels.');
                        } else {
                            // Show quality confirmation for high-res images
                            if (this.width >= 800 || this.height >= 800) {
                                alert('Excellent! Your high-quality image (' + this.width + 'x' + this.height + 
                                      ' pixels) will display beautifully on your profile.');
                            }
                        }
                    };
                    img.src = e.target.result;
                }
                reader.readAsDataURL(file);
            }
        });
        
        // Auto-hide success message after 5 seconds
        <?php if ($success): ?>
        setTimeout(function() {
            const successMsg = document.querySelector('.success-msg');
            if (successMsg) {
                successMsg.style.opacity = '0';
                successMsg.style.transition = 'opacity 0.5s ease';
                setTimeout(() => successMsg.remove(), 500);
            }
        }, 5000);
        <?php endif; ?>
    </script>
</body>
</html>