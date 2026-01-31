<?php
session_start();

// Prevent session fixation
session_regenerate_id(true);

// Generate CSRF token if not exists
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrf_token = $_SESSION['csrf_token'];

// Database connection
$conn = new mysqli("localhost", "root", "", "photography_rental");

if ($conn->connect_error) {
    die("Database connection failed: " . $conn->connect_error);
}

$error = "";
$stmt = null;
$update_stmt = null;

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    // Verify CSRF token
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $csrf_token) {
        $error = "Invalid request. Please try again.";
    } else {
        $username = trim($_POST["username"] ?? '');
        $password = trim($_POST["password"] ?? '');

        // Basic input validation
        if (empty($username) || empty($password)) {
            $error = "Both username and password are required.";
        } elseif (strlen($username) > 50) { // prevent very long usernames
            $error = "Username is too long.";
        } else {
            try {
                $stmt = $conn->prepare("SELECT id, username, password, role, status FROM users WHERE username = ? LIMIT 1");
                $stmt->bind_param("s", $username);
                $stmt->execute();
                $result = $stmt->get_result();

                if ($user = $result->fetch_assoc()) {
                    if ($user['status'] === 'blocked') {
                        $error = "Your account has been blocked. Please contact the administrator.";
                    } else {
                        $stored_password = $user['password'];
                        $login_successful = false;

                        // Modern hashed password
                        if (password_verify($password, $stored_password)) {
                            $login_successful = true;

                            // Re-hash if algorithm or cost changed
                            if (password_needs_rehash($stored_password, PASSWORD_DEFAULT)) {
                                $new_hash = password_hash($password, PASSWORD_DEFAULT);
                                $update_stmt = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
                                $update_stmt->bind_param("si", $new_hash, $user['id']);
                                $update_stmt->execute();
                                $update_stmt->close();
                            }
                        }
                        // Backward compatibility — legacy plain text passwords
                        elseif ($stored_password === $password) {
                            $login_successful = true;

                            // Immediately upgrade to secure hash
                            $new_hash = password_hash($password, PASSWORD_DEFAULT);
                            $update_stmt = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
                            $update_stmt->bind_param("si", $new_hash, $user['id']);
                            $update_stmt->execute();
                            $update_stmt->close();
                        }

                        if ($login_successful) {
                            // Successful login - regenerate session completely
                            session_regenerate_id(true);

                            $_SESSION = [];
                            $_SESSION["user_id"]    = $user['id'];
                            $_SESSION["username"]   = $user['username'];
                            $_SESSION["role"]       = $user['role'];
                            $_SESSION["last_login"] = time();
                            $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); // rotate token

                            $conn->close();

                            // Redirect based on role
                            $redirect = ($user['role'] === 'admin') ? "admin.php" : "userpanel.php";
                            header("Location: $redirect");
                            exit();
                        } else {
                            $error = "Incorrect username or password.";
                        }
                    }
                } else {
                    $error = "Incorrect username or password.";
                }
            } catch (Exception $e) {
                $error = "An error occurred. Please try again later.";
                // In production: error_log($e->getMessage());
            }
        }
    }
}

// Clean up
if ($stmt) $stmt->close();
$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
  <title>Login - Photography Rental</title>
  <meta name="robots" content="noindex, nofollow">
  <style>
    :root {
      --primary-color: #2a6fdb;
      --primary-dark: #1e4eaa;
      --error-color: #d32f2f;
      --warning-color: #ff9800;
      --light-bg: #f0f8ff;
      --card-bg: #dbeeff;
      --text-dark: #1a1a2e;
      --text-light: #ffffff;
      --input-border: #a3c4ff;
    }
    * { box-sizing:border-box; margin:0; padding:0; }
    body {
      background:var(--light-bg);
      color:var(--text-dark);
      font-family:'Segoe UI',Tahoma,Geneva,Verdana,sans-serif;
      min-height:100vh;
      display:flex;
      justify-content:center;
      align-items:center;
      padding:20px;
    }
    .login-container {
      width:100%;
      max-width:420px;
      padding:2.5rem;
      background:var(--card-bg);
      border-radius:12px;
      box-shadow:0 8px 20px rgba(42,111,219,0.15);
    }
    .login-header { text-align:center; margin-bottom:2rem; }
    .login-header h2 { color:var(--primary-color); font-size:1.8rem; margin-bottom:0.5rem; }
    .error-msg {
      background:var(--error-color);
      color:var(--text-light);
      padding:12px;
      margin-bottom:1.5rem;
      border-radius:6px;
      text-align:center;
    }
    .blocked-msg {
      background:var(--warning-color);
      color:var(--text-dark);
      padding:12px;
      margin-bottom:1.5rem;
      border-radius:6px;
      text-align:center;
      border-left:4px solid var(--error-color);
    }
    .login-form { display:flex; flex-direction:column; gap:1.2rem; }
    .form-group { display:flex; flex-direction:column; gap:0.5rem; }
    .form-group label { font-weight:600; color:var(--primary-color); }
    .password-wrapper { position:relative; }
    .form-control {
      padding:12px 15px;
      border:1px solid var(--input-border);
      border-radius:6px;
      font-size:1rem;
    }
    .form-control:focus {
      outline:none;
      border-color:var(--primary-color);
      box-shadow:0 0 0 3px rgba(42,111,219,0.2);
    }
    .password-toggle {
      position:absolute;
      right:12px;
      top:50%;
      transform:translateY(-50%);
      background:none;
      border:none;
      cursor:pointer;
      color:var(--primary-color);
    }
    .btn {
      background:var(--primary-color);
      color:var(--text-light);
      border:none;
      padding:12px;
      border-radius:6px;
      font-weight:600;
      cursor:pointer;
    }
    .btn:hover { background:var(--primary-dark); }
    .btn:disabled { opacity:0.6; cursor:not-allowed; }
    .login-footer { text-align:center; margin-top:1.5rem; font-size:0.9rem; }
    .login-footer a { color:var(--primary-color); text-decoration:none; }
    .login-footer a:hover { text-decoration:underline; }
  </style>
</head>
<body>

  <div class="login-container">
    <div class="login-header">
      <h2>Welcome Back</h2>
      <p>Sign in to your account</p>
    </div>

    <?php if ($error): ?>
      <div class="error-msg" role="alert"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <form method="POST" action="" class="login-form" id="loginForm">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">

      <div class="form-group">
        <label for="username">Username</label>
        <input type="text" id="username" name="username" class="form-control"
               placeholder="Enter your username" required autofocus
               value="<?= htmlspecialchars($_POST['username'] ?? '') ?>">
      </div>

      <div class="form-group">
        <label for="password">Password</label>
        <div class="password-wrapper">
          <input type="password" id="password" name="password" class="form-control"
                 placeholder="Enter your password" required>
          <button type="button" class="password-toggle" id="passwordToggle" aria-label="Show password">👁</button>
        </div>
      </div>

      <button type="submit" class="btn" id="loginBtn">Login</button>
    </form>

    <div class="login-footer">
      <p>Don't have an account? <a href="register.php">Register here</a></p>
    </div>
  </div>

  <script>
    // Password visibility toggle
    const toggle = document.getElementById('passwordToggle');
    const pass = document.getElementById('password');

    toggle.addEventListener('click', () => {
      if (pass.type === 'password') {
        pass.type = 'text';
        toggle.textContent = '🙈';
        toggle.setAttribute('aria-label', 'Hide password');
      } else {
        pass.type = 'password';
        toggle.textContent = '👁';
        toggle.setAttribute('aria-label', 'Show password');
      }
    });

    // Optional: disable button after click (prevent double submit)
    document.getElementById('loginForm').addEventListener('submit', function() {
      const btn = document.getElementById('loginBtn');
      btn.disabled = true;
      btn.textContent = 'Logging in...';
    });
  </script>
</body>
</html>