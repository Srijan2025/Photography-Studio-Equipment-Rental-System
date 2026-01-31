<?php
session_start();
if (!isset($_SESSION['username']) || $_SESSION['role'] !== 'user') {
    header("Location: login.php");
    exit();
}

$packages = [
    [
        'id' => 1,
        'name' => 'Wedding Coverage',
        'price' => 1200,
        'desc' => 'Full-day wedding photography with 2 professional photographers, high-res edited photos, and a highlight video.',
        'image' => 'photography packages/weedingceromony.jpg',
    ],
    [
        'id' => 2,
        'name' => 'Event Photography',
        'price' => 600,
        'desc' => 'Coverage for birthdays, corporate events, and school functions, including 1 photographer and edited photos.',
        'image' => 'photography packages/event photography.jpg',
    ],
    [
        'id' => 3,
        'name' => 'Bachelors Party',
        'price' => 350,
        'desc' => '1-hour studio or outdoor session with 1 photographer, includes 15 edited high-res photos.',
        'image' => 'photography packages/bachelors party.jpg',
    ],
    [
        'id' => 4,
        'name' => 'Haldi Ceremony Package',
        'price' => 800,
        'desc' => 'Specialized coverage for Haldi ceremony including candid shots and edited photos.',
        'image' => 'photography packages/haldi ceromony.jpg',
    ],
    [
        'id' => 5,
        'name' => 'Engagement Shoot',
        'price' => 500,
        'desc' => 'Pre-wedding outdoor shoot with romantic and candid moments captured. Includes 20 edited images.',
        'image' => 'photography packages/engagement ceromony.jpg',
    ],
    [
        'id' => 6,
        'name' => 'Maternity Session',
        'price' => 400,
        'desc' => 'Comfortable studio or outdoor maternity shoot with personalized styling and 15 high-res edits.',
        'image' => 'photography packages/maternity session.jpg',
    ],
    [
        'id' => 7,
        'name' => 'Product Photography',
        'price' => 300,
        'desc' => 'High-quality photos for up to 15 products. Studio lighting, background options, and retouching included.',
        'image' => 'photography packages/product photography.jpg',
    ],
    [
        'id' => 8,
        'name' => 'Graduation Day Package',
        'price' => 450,
        'desc' => 'On-campus graduation shoot with individual and group portraits, includes 20 edited images.',
        'image' => 'photography packages/birthday package.gif',
    ],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <title>Photographer Packages - Photography Studio Equipment Rental</title>
  <link rel="stylesheet" href="photographyrental.css" />
  <style>
   /* Base and layout */
/* ======= GLOBAL ======= */
body {
  background-color: #fff;
  color: #1a1a2e;
  font-family: 'Segoe UI', sans-serif;
  margin: 0;
  padding: 0;
}

/* ======= NAVBAR ======= */
.navbar {
  background: #f0f4ff;
  padding: 1rem 2rem;
  border-bottom: 3px solid #2a6fdb;
}

.nav-container {
  max-width: 1200px;
  margin: 0 auto;
  display: flex;
  align-items: center;
}

.logo {
  color: #2a6fdb;
  font-weight: 700;
  font-size: 1.5rem;
  margin: 0;
}

.nav-links {
  margin-left: auto;
  display: flex;
  gap: 1.5rem;
}

.nav-links a {
  color: #555;
  text-decoration: none;
  font-weight: 600;
  padding: 0.3rem 0.7rem;
  border-radius: 6px;
  transition: background-color 0.3s ease, color 0.3s ease;
}

.nav-links a.active,
.nav-links a:hover {
  background-color: #2a6fdb;
  color: #fff;
}

/* ======= SECTION TITLE ======= */
.section-title {
  text-align: center;
  color: #2a6fdb;
  font-size: 2rem;
  margin: 2rem 0 1rem 0;
}

/* ======= PACKAGE GRID ======= */
.package-grid {
  max-width: 1200px;
  margin: 0 auto 3rem auto;
  display: flex;
  flex-wrap: wrap;
  gap: 1.5rem;
  justify-content: center;
  padding: 0 1rem;
}

/* ======= PACKAGE CARD ======= */
.package-card {
  background: linear-gradient(145deg, #dbeeff, #aacfff);
  border-radius: 10px;
  box-shadow: 0 0 12px rgba(42, 111, 219, 0.3);
  cursor: pointer;
  width: 260px;
  color: #1a1a2e;
  transition: transform 0.3s ease, box-shadow 0.3s ease;
  display: flex;
  flex-direction: column;
  align-items: center;
  text-align: center;
  padding-bottom: 1rem;
  border: 1px solid #a3c4ff;
}

.package-card:hover {
  transform: translateY(-5px);
  box-shadow: 0 0 20px rgba(42, 111, 219, 0.5);
}

.package-img {
  width: 100%;
  height: 150px;
  object-fit: cover;
  border-radius: 10px 10px 0 0;
  background: #ddd;
  box-shadow: 0 0 12px rgba(42, 111, 219, 0.3); /* Blue edge shadow */
}

.package-card h3 {
  margin: 1rem 0 0.5rem 0;
  color: #2a6fdb;
  font-size: 1.3rem;
}

.package-card p {
  margin: 0 1rem;
  flex-grow: 1;
  color: #555;
}

/* ======= POPUP MODAL ======= */
.popup-overlay {
  position: fixed;
  top: 0; left: 0; right: 0; bottom: 0;
  background: rgba(0, 0, 0, 0.5);
  display: none;
  justify-content: center;
  align-items: center;
  z-index: 1000;
}

.popup-content {
  background: #ffffff;
  color: #1a1a2e;
  padding: 25px 30px;
  border-radius: 12px;
  max-width: 450px;
  width: 90%;
  text-align: center;
  position: relative;
  box-shadow: 0 0 15px rgba(42, 111, 219, 0.25);
}

.popup-content p {
  margin-bottom: 15px;
}

.popup-close {
  position: absolute;
  top: 10px;
  right: 15px;
  font-size: 22px;
  cursor: pointer;
  color: #888;
  transition: color 0.2s ease;
  user-select: none;
}

.popup-close:hover {
  color: #2a6fdb;
}

/* ======= BOOK NOW BUTTON ======= */
.book-now-btn {
  display: inline-block;
  margin-top: 20px;
  padding: 12px 24px;
  background-color: #2a6fdb;
  color: #fff;
  text-decoration: none;
  border-radius: 6px;
  font-weight: bold;
  transition: background-color 0.3s, transform 0.2s;
}

.book-now-btn:hover {
  background-color: #1e4eaa;
  transform: scale(1.05);
}

  </style>
</head>
<body>

  <header class="navbar">
    <div class="nav-container">
      <h1 class="logo">Photographer Packages</h1>
      <nav class="nav-links">
        <a href="userpanel.php">Home</a>
        <a href="photographer-packages.php" class="active">Packages</a>
        <a href="logout.php">Logout</a>
      </nav>
    </div>
  </header>

  <section id="packages" class="section">
    <h3 class="section-title">Photographer Packages</h3>
    <div class="package-grid">
      <?php foreach ($packages as $p): ?>
        <div class="package-card" 
             data-id="<?= $p['id'] ?>" 
             data-name="<?= htmlspecialchars($p['name']) ?>" 
             data-price="<?= $p['price'] ?>" 
             data-desc="<?= htmlspecialchars($p['desc']) ?>">
          <img src="<?= htmlspecialchars($p['image']) ?>" alt="<?= htmlspecialchars($p['name']) ?>" class="package-img" />
          <h3><?= htmlspecialchars($p['name']) ?></h3>
          <p>Click for bookings</p>
        </div>
      <?php endforeach; ?>
    </div>
  </section>

  <div id="popup" class="popup-overlay" role="dialog" aria-modal="true" aria-labelledby="popup-name">
    <div class="popup-content">
      <span class="popup-close" aria-label="Close popup">&times;</span>
      <h2 id="popup-name"></h2>
      <p id="popup-desc"></p>
      <p><strong>Price: </strong><span id="popup-price"></span></p>
      <a id="book-now-btn" href="package_booking_form.php" class="btn">Book Now</a>
    </div>
  </div>

  <script>
    const packages = document.querySelectorAll('.package-card');
    const popup = document.getElementById('popup');
    const popupName = document.getElementById('popup-name');
    const popupDesc = document.getElementById('popup-desc');
    const popupPrice = document.getElementById('popup-price');
    const popupClose = document.querySelector('.popup-close');
    const bookNowBtn = document.getElementById('book-now-btn');

    packages.forEach(pkg => {
      pkg.addEventListener('click', () => {
        const id = pkg.getAttribute('data-id');
        const name = pkg.getAttribute('data-name');
        const desc = pkg.getAttribute('data-desc');
        const priceRaw = pkg.getAttribute('data-price');
        const price = `Rs ${parseFloat(priceRaw).toFixed(2)}`;

        popupName.textContent = name;
        popupDesc.textContent = desc;
        popupPrice.textContent = price;
        popup.style.display = 'flex';

        const params = new URLSearchParams({
          package_id: id,
          name: name,
          price: priceRaw,
          desc: desc
        }).toString();

        bookNowBtn.setAttribute('href', `package_booking_form.php?${params}`);
      });
    });

    popupClose.addEventListener('click', () => {
      popup.style.display = 'none';
    });

    popup.addEventListener('click', e => {
      if (e.target === popup) popup.style.display = 'none';
    });
  </script>

</body>
</html>
