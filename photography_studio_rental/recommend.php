<?php
function getRecommendations($conn, $product_id) {
    $recommendations = [];
    
    // Fetch the category and price of the rented product
    $stmt = $conn->prepare("SELECT category, price FROM products WHERE id = ?");
    if (!$stmt) {
        error_log('Prepare failed for category and price fetch in recommend.php: ' . $conn->error);
        return $recommendations;
    }
    $stmt->bind_param("i", $product_id);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($result->num_rows === 0) {
        error_log("Product not found in recommend.php: product_id=$product_id");
        $stmt->close();
        return $recommendations;
    }
    $product = $result->fetch_assoc();
    $category = $product['category'];
    $rented_price = $product['price'];
    $stmt->close();

    // Fetch up to 5 products from the same category, excluding the rented product, ordered by price similarity
    $stmt = $conn->prepare("
        SELECT id, name, price, image_url 
        FROM products 
        WHERE category = ? AND id != ? AND stock_quantity > 0
        ORDER BY ABS(price - ?) ASC
        LIMIT 5
    ");
    if (!$stmt) {
        error_log('Prepare failed for same category recommendations fetch in recommend.php: ' . $conn->error);
        return $recommendations;
    }
    $stmt->bind_param("sid", $category, $product_id, $rented_price);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $recommendations[] = $row;
    }
    $stmt->close();
    
    return $recommendations;
}

function getPackageRecommendations($conn, $package_id) {
    $recommendations = [];
    
    // Fetch the price of the booked package
    $stmt = $conn->prepare("SELECT price FROM packages WHERE id = ?");
    if (!$stmt) {
        error_log('Prepare failed for price fetch in getPackageRecommendations: ' . $conn->error);
        return $recommendations;
    }
    $stmt->bind_param("i", $package_id);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($result->num_rows === 0) {
        error_log("Package not found in getPackageRecommendations: package_id=$package_id");
        $stmt->close();
        return $recommendations;
    }
    $package = $result->fetch_assoc();
    $booked_price = $package['price'];
    $stmt->close();

    // Fetch up to 5 packages, excluding the booked package, ordered by price similarity
    $stmt = $conn->prepare("
        SELECT id, name, price, image_url 
        FROM packages 
        WHERE id != ?
        ORDER BY ABS(price - ?) ASC
        LIMIT 5
    ");
    if (!$stmt) {
        error_log('Prepare failed for package recommendations fetch in getPackageRecommendations: ' . $conn->error);
        return $recommendations;
    }
    $stmt->bind_param("id", $package_id, $booked_price);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $recommendations[] = $row;
    }
    $stmt->close();
    
    return $recommendations;
}
?>