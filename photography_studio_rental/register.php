<?php
session_start();

$conn = new mysqli("localhost", "root", "", "photography_rental");
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

$error = "";
$success = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    // Get and clean inputs
    $fullname = trim($_POST["fullname"] ?? '');
    $email    = trim($_POST["email"] ?? '');
    $phone    = trim($_POST["phone"] ?? '');
    $username = trim($_POST["username"] ?? '');
    $password = $_POST["password"] ?? '';   // do not trim password
    $role     = "user";

    // ─────────────────────────────────────────────
    //              VALIDATION
    // ─────────────────────────────────────────────

    $errors = [];

    // 1. Full name → must have first & last name, both starting with capital letter
    if (empty($fullname)) {
        $errors[] = "Full name is required.";
    } else {
        // Split by spaces (allow multiple names, but at least two parts)
        $name_parts = preg_split('/\s+/', trim($fullname));
        if (count($name_parts) < 2) {
            $errors[] = "Please enter both first name and surname.";
        } else {
            foreach ($name_parts as $part) {
                if (!empty($part) && !preg_match('/^[A-Z][a-zA-Z]*$/', $part)) {
                    $errors[] = "Each part of the name must start with a capital letter and contain only letters.";
                    break;
                }
            }
        }
    }

    // 2. Email
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Invalid email format.";
    }

    // 3. Phone → must start with 9 and be exactly 10 digits
    $phone_clean = preg_replace('/[^0-9]/', '', $phone); // Remove anything that's not a digit
    
    if (empty($phone_clean)) {
        $errors[] = "Phone number is required.";
    } elseif (strlen($phone_clean) !== 10) {
        $errors[] = "Phone number must be exactly 10 digits.";
    } elseif (!preg_match('/^9/', $phone_clean)) {
        $errors[] = "Phone number must start with digit 9.";
    }

    // 4. Username
    if (empty($username) || strlen($username) < 4 || strlen($username) > 30) {
        $errors[] = "Username must be between 4 and 30 characters.";
    } elseif (!preg_match('/^[a-zA-Z0-9_]+$/', $username)) {
        $errors[] = "Username can only contain letters, numbers, and underscore.";
    }

    // 5. Password
    if (strlen($password) < 6) {
        $errors[] = "Password must be at least 6 characters long.";
    }

    // ─────────────────────────────────────────────
    //          If no errors → proceed
    // ─────────────────────────────────────────────
    if (empty($errors)) {
        // Check if username or email already exists
        $stmt = $conn->prepare("SELECT id FROM users WHERE username = ? OR email = ? LIMIT 1");
        $stmt->bind_param("ss", $username, $email);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result->num_rows > 0) {
            $errors[] = "Username or email is already taken.";
        }
        $stmt->close();

        // If still no errors → insert
        if (empty($errors)) {
            // IMPORTANT: hash the password!
            $hashed_password = password_hash($password, PASSWORD_DEFAULT);

            $stmt = $conn->prepare(
                "INSERT INTO users (fullname, email, phone, username, password, role)
                 VALUES (?, ?, ?, ?, ?, ?)"
            );
            $stmt->bind_param("ssssss", $fullname, $email, $phone_clean, $username, $hashed_password, $role);

            if ($stmt->execute()) {
                $success = "Account created successfully! <a href='login.php'>Login now</a>";
            } else {
                $errors[] = "Registration failed. Please try again later.";
            }
            $stmt->close();
        }
    }

    // Prepare error display
    if (!empty($errors)) {
        $error = implode("<br>", $errors);
    }
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Register - Photography Rental</title>
  <style>
    body {
      background-color: #fff;
      color: #1a1a2e;
      font-family: 'Segoe UI', sans-serif;
      margin: 0;
      padding: 20px;
    }

    .register-container {
      max-width: 450px;
      margin: 40px auto;
      padding: 40px;
      background: #f0f4ff;
      border-radius: 12px;
      box-shadow: 0 0 15px rgba(42, 111, 219, 0.25);
    }

    h2 {
      text-align: center;
      color: #2a6fdb;
      margin-bottom: 24px;
    }

    .form-group {
      margin-bottom: 16px;
    }

    label {
      display: block;
      margin-bottom: 6px;
      font-weight: 500;
      color: #2a6fdb;
    }

    input[type="text"],
    input[type="email"],
    input[type="password"] {
      width: 100%;
      padding: 12px;
      border: 1px solid #2a6fdb;
      border-radius: 6px;
      font-size: 16px;
      box-sizing: border-box;
    }

    input[type="submit"] {
      width: 100%;
      padding: 14px;
      background: #2a6fdb;
      color: white;
      border: none;
      border-radius: 6px;
      font-size: 17px;
      font-weight: bold;
      cursor: pointer;
      margin-top: 12px;
    }

    input[type="submit"]:hover {
      background: #1e4eaa;
    }

    .error-msg {
      background: #ffebee;
      color: #c62828;
      padding: 12px;
      border-radius: 6px;
      margin-bottom: 20px;
      text-align: center;
    }

    .success-msg {
      background: #e8f5e9;
      color: #2e7d32;
      padding: 12px;
      border-radius: 6px;
      margin-bottom: 20px;
      text-align: center;
    }

    .login-link {
      text-align: center;
      margin-top: 20px;
    }

    .login-link a {
      color: #2a6fdb;
      text-decoration: none;
      font-weight: 600;
    }

    .login-link a:hover {
      text-decoration: underline;
    }

    .hint {
      font-size: 0.85rem;
      color: #555;
      margin-top: 4px;
    }
  </style>
</head>
<body>
  <div class="register-container">
    <h2>Create Your Account</h2>

    <?php if ($error): ?>
      <div class="error-msg"><?= $error ?></div>
    <?php endif; ?>

    <?php if ($success): ?>
      <div class="success-msg"><?= $success ?></div>
    <?php endif; ?>

    <form method="POST" action="" id="registerForm">
      <div class="form-group">
        <label for="fullname">Full Name</label>
        <input type="text" id="fullname" name="fullname" placeholder="e.g. Srijan Sharma" required value="<?= htmlspecialchars($fullname ?? '') ?>">
        <div class="hint">First and last name must start with a capital letter</div>
      </div>

      <div class="form-group">
        <label for="email">Email</label>
        <input type="email" id="email" name="email" placeholder="example@gmail.com" required value="<?= htmlspecialchars($email ?? '') ?>">
      </div>

      <div class="form-group">
        <label for="phone">Phone Number</label>
        <input type="text" id="phone" name="phone" placeholder="9841234567" required value="<?= htmlspecialchars($phone ?? '') ?>">
        <div class="hint">Must start with 9 and be exactly 10 digits (e.g., 9841234567)</div>
      </div>

      <div class="form-group">
        <label for="username">Username</label>
        <input type="text" id="username" name="username" placeholder="srijan123" required value="<?= htmlspecialchars($username ?? '') ?>">
      </div>

      <div class="form-group">
        <label for="password">Password</label>
        <input type="password" id="password" name="password" placeholder="At least 6 characters" required>
      </div>

      <input type="submit" value="Register">
    </form>

    <div class="login-link">
      <p>Already have an account? <a href="login.php">Login here</a></p>
    </div>
  </div>

  <script>
    // Phone number validation on form submission
    document.getElementById('registerForm').addEventListener('submit', function(e) {
      const phoneInput = document.getElementById('phone');
      const phoneValue = phoneInput.value.replace(/\D/g, ''); // Remove non-digit characters
      
      // Check if phone number is exactly 10 digits and starts with 9
      if (!/^9\d{9}$/.test(phoneValue)) {
        e.preventDefault();
        alert('Phone number must start with 9 and be exactly 10 digits (e.g., 9841234567).');
        phoneInput.focus();
        phoneInput.select();
        return false;
      }
      
      // Update the input field with clean numeric value
      phoneInput.value = phoneValue;
      
      return true;
    });

    // Real-time validation while typing
    document.getElementById('phone').addEventListener('input', function(e) {
      // Remove any non-digit characters
      this.value = this.value.replace(/\D/g, '');
      
      // Limit to 10 characters
      if (this.value.length > 10) {
        this.value = this.value.slice(0, 10);
      }
    });
  </script>
</body>
</html>