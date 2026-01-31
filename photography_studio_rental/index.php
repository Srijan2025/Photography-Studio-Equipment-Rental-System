<?php
// Set session cookie to expire when browser closes
session_set_cookie_params([
    'lifetime' => 0, // Session cookie expires when browser closes
    'path' => '/',
    'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on', // Use secure cookies if HTTPS
    'httponly' => true, // Prevent JavaScript access to session cookie
    'samesite' => 'Strict' // Prevent CSRF attacks
]);

session_start();

// Validate session (optional but recommended)
if (isset($_SESSION['username'])) {
    // Regenerate session ID to prevent fixation
    if (!isset($_SESSION['regenerated'])) {
        session_regenerate_id(true);
        $_SESSION['regenerated'] = true;
    }
} else {
    // Clear any stale session data if not logged in
    $_SESSION = [];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
  <title>Photography Studio Equipment Rental System</title>
  <link rel="stylesheet" href="photographyrental.css" />
</head>
<body>

  <!-- Navigation Bar -->
  <header class="navbar">
    <div class="container nav-container">
      <h1 class="logo">Photography Studio Equipment Rental</h1>
      <nav class="nav-links">
        <a href="index.php">Home</a>
        <a href="#accessories">Accessories</a>
        <a href="#cameras">Cameras & Lenses</a>
        <a href="#packages">Packages</a>
        <a href="#contact">Contact</a>

        <?php if (isset($_SESSION['username'])): ?>
          <span style="margin-left: 15px;">Welcome, <?= htmlspecialchars($_SESSION['username']) ?></span>
          <a href="logout.php" class="btn">Logout</a>

          <?php if ($_SESSION['role'] === 'admin'): ?>
            <a href="admin.php" class="btn">Admin Panel</a>
          <?php elseif ($_SESSION['role'] === 'user'): ?>
            <a href="userpanel.php" class="btn">User Panel</a>
          <?php endif; ?>

        <?php else: ?>
          <a href="login.php" class="btn">Login</a>
        <?php endif; ?>
      </nav>
    </div>
  </header>

  <!-- Hero Section -->
  <section class="hero">
    <div class="hero-overlay"></div>
    <div class="hero-content">
      <h2>Rent Equipment. Book Photographers.</h2>
      <p>Streamlining photography gear rental and event bookings.</p>
      <a href="#equipment" class="btn">Get Started</a>
    </div>
  </section>

  <!-- Accessories Section -->
  <section id="accessories" class="category-section dark-section">
    <h3 class="section-title">Accessories</h3>
    <div class="category-grid">
      <div class="category-card dark-card">
        <a href="tripods-and-stands.html" class="category-link">
          <img src="tripodsphotos/tripod2.jpeg" alt="Tripods & Stands" class="category-img">
          <h3>Tripods & Stands</h3>
          <p>Lightweight, heavy-duty, adjustable, and compact options available.</p>
        </a>
      </div>

      <div class="category-card dark-card">
        <a href="camera-bags.html" class="category-link">
          <img src="bagpacks/bagpack-1.jpg" alt="Camera Bags" class="category-img">
          <h3>Camera Bags</h3>
          <p>Durable and padded bags for protecting and organizing your gear.</p>
        </a>
      </div>

      <div class="category-card dark-card">
        <a href="memory-cards.html" class="category-link">
          <img src="memory-cards photos/memorycard1.jpeg" alt="Memory Cards" class="category-img">
          <h3>Memory Cards</h3>
          <p>Fast, high-capacity SD & CF cards up to 1TB for video and photography.</p>
        </a>
      </div>
    </div>
  </section>

  <!-- Cameras Section -->
  <section id="cameras" class="category-section dark-section">
    <h3 class="section-title">Cameras & Lenses</h3>
    <div class="category-grid">
      <div class="category-card dark-card">
        <a href="digital-cameras.html" class="category-link">
          <img src="digitalcameras photos/digital-camera2.jpeg" alt="Digital Cameras" class="category-img">
          <h3>Digital Cameras</h3>
          <p>Mirrorless, DSLR, Point & Shoot, and Full-Frame Digital Cameras</p>
        </a>
      </div>

      <div class="category-card dark-card">
        <a href="lenses.html" class="category-link">
          <img src="Lens photos/lens2.jpg" alt="Lenses" class="category-img">
          <h3>Lenses</h3>
          <p>Prime, Zoom, Wide Angle, Telephoto, Cine, and More</p>
        </a>
      </div>

      <div class="category-card dark-card">
        <a href="film-cameras.html" class="category-link">
          <img src="Film-cameras photos/filmcamera2.jpeg" alt="Film Cameras" class="category-img">
          <h3>Film Cameras</h3>
          <p>35mm, Point & Shoot, Instant, Disposable, and More</p>
        </a>
      </div>
    </div>
  </section>

  <!-- Photographer Packages -->
  <section id="packages" class="section dark-section">
    <h3 class="section-title">Photographer Packages</h3>
    <div class="card-grid">
      <div class="card dark-card">
        <h4>Most Popular Photography Packages</h4>
        <p>Ideal for birthdays, conferences, and school events</p>
        <button class="btn" onclick="window.location.href='photographer-packages.html'">View Packages</button>
      </div>
    </div>
  </section>

  <!-- Footer -->
  <footer id="contact" class="footer">
    <div class="footer-content">
      <div class="footer-about">
        <h3>About</h3>
        <p>This platform lets users rent professional photography packages tailored to events like weddings, birthdays, and more.</p>
      </div>

      <div class="footer-contact">
        <h3>Contact</h3>
        <p>📞 +977-9801234567 (Nepal)</p>
        <p>📞 9849756474, 9806293843</p>
        <p>📧 <a href="mailto:888srijanacharya@gmail.com">888srijanacharya@gmail.com</a></p>
      </div>

      <div class="footer-developer">
        <h3>Developer</h3>
        <p>👨‍💻 Srijan Acharya</p>
        <p>Passionate about clean, functional UI and web systems.</p>
      </div>
    </div>

    <div class="footer-bottom">
      <p>&copy; 2025 All rights reserved. Photography Studio Equipment Rental System.</p>
    </div>
  </footer>

</body>
</html>