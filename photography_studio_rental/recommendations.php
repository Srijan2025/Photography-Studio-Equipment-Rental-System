<?php
session_start();

// Prevent caching
header('Content-Type: application/json');
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    error_log('User not authenticated at ' . date('Y-m-d H:i:s T'));
    echo json_encode(['error' => 'User not authenticated']);
    exit;
}

// Validate CSRF token
if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
    error_log('Invalid CSRF token at ' . date('Y-m-d H:i:s T'));
    echo json_encode(['error' => 'Invalid CSRF token']);
    exit;
}

$user_id = $_SESSION['user_id'];

// DB connection
try {
    require 'config.php';
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    if ($conn->connect_error) {
        throw new Exception('Database connection failed: ' . $conn->connect_error);
    }
} catch (Exception $e) {
    error_log('Database connection error in recommendations.php: ' . $e->getMessage() . ' at ' . date('Y-m-d H:i:s T'));
    echo json_encode(['error' => 'Database connection failed']);
    exit;
}

// Fetch recommendations
$recommended_products = [];
$recommended_packages = [];

try {
    // Get user preferences based on rentals
    $user_preferences = getUserCategoryPreferences($conn, $user_id);
    
    // Log preferences
    error_log('User ' . $user_id . ' preferences: ' . json_encode($user_preferences) . ' at ' . date('Y-m-d H:i:s T'));
    
    // If rental history exists, recommend based on enhanced algorithm
    if (!empty($user_preferences['categories'])) {
        // Get the most recent rental
        $most_recent_rental = getMostRecentRental($conn, $user_id);
        
        // Get enhanced recommendations
        $recommended_products = getEnhancedProductRecommendations($conn, $user_preferences, $user_id, $most_recent_rental);
        $recommended_packages = getRecommendedPackagesByCategory($conn, $user_preferences, $user_id);
    } else {
        // For new users, recommend diverse products and packages
        $recommended_products = getPopularProducts($conn);
        $recommended_packages = getPopularPackages($conn);
    }
    
    // Ensure 3–4 products and 1–2 packages
    $recommended_products = array_slice($recommended_products, 0, 4);
    $recommended_packages = array_slice($recommended_packages, 0, 2);
    
    // Ensure minimum 3 products
    if (count($recommended_products) < 3 && !empty($user_preferences['categories'])) {
        $additional_products = getRecommendedProductsByCategory($conn, $user_preferences, $user_id, count($recommended_products));
        $recommended_products = array_merge($recommended_products, array_slice($additional_products, 0, 4 - count($recommended_products)));
    }
    if (empty($recommended_products)) {
        $recommended_products = getPopularProducts($conn);
        $recommended_products = array_slice($recommended_products, 0, 4);
    }
    if (empty($recommended_packages)) {
        $recommended_packages = getPopularPackages($conn);
        $recommended_packages = array_slice($recommended_packages, 0, 2);
    }

    // Return JSON response
    $response = [
        'products' => $recommended_products,
        'packages' => $recommended_packages
    ];
    
    error_log('Recommendations generated for user ' . $user_id . ' at ' . date('Y-m-d H:i:s T') . ': ' . 
              count($recommended_products) . ' products, ' . count($recommended_packages) . ' packages');
    
    echo json_encode($response);

} catch (Exception $e) {
    error_log('Error in recommendations.php: ' . $e->getMessage() . ' at ' . date('Y-m-d H:i:s T'));
    echo json_encode(['error' => 'Failed to generate recommendations']);
} finally {
    $conn->close();
}

/**
 * Get user category preferences from rentals table
 */
function getUserCategoryPreferences($conn, $user_id) {
    $preferences = [
        'categories' => [],
        'preferred_categories' => [],
        'all_categories' => []
    ];
    
    // Get distinct product categories from rentals, prioritizing recent rentals
    $stmt = $conn->prepare("
        SELECT DISTINCT p.category
        FROM rentals r
        JOIN products p ON r.product_id = p.id
        WHERE r.user_id = ? AND p.category IS NOT NULL
        ORDER BY r.start_date DESC
    ");
    
    if ($stmt) {
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $result = $stmt->get_result();
        
        while ($row = $result->fetch_assoc()) {
            $category = trim(strtolower($row['category'])); // Normalize category
            if ($category) {
                $preferences['categories'][$category] = ($preferences['categories'][$category] ?? 0) + 1;
                if (!in_array($category, $preferences['preferred_categories'])) {
                    $preferences['preferred_categories'][] = $category;
                }
                $preferences['all_categories'][] = $category;
            }
        }
        
        error_log('Fetched ' . $result->num_rows . ' categories for user ' . $user_id . ': ' . json_encode($preferences['preferred_categories']) . ' at ' . date('Y-m-d H:i:s T'));
        $stmt->close();
    } else {
        error_log('Failed to prepare statement for rentals categories: ' . $conn->error . ' at ' . date('Y-m-d H:i:s T'));
    }
    
    // Fallback: Check most recent rental
    if (empty($preferences['preferred_categories'])) {
        $stmt = $conn->prepare("
            SELECT p.category
            FROM rentals r
            JOIN products p ON r.product_id = p.id
            WHERE r.user_id = ? AND p.category IS NOT NULL
            ORDER BY r.start_date DESC
            LIMIT 1
        ");
        
        if ($stmt) {
            $stmt->bind_param("i", $user_id);
            $stmt->execute();
            $result = $stmt->get_result();
            
            if ($row = $result->fetch_assoc()) {
                $category = trim(strtolower($row['category']));
                if ($category) {
                    $preferences['categories'][$category] = 1;
                    $preferences['preferred_categories'][] = $category;
                    $preferences['all_categories'][] = $category;
                    error_log('Fallback category for user ' . $user_id . ': ' . $category . ' at ' . date('Y-m-d H:i:s T'));
                }
            }
            
            $stmt->close();
        } else {
            error_log('Failed to prepare fallback statement for rentals: ' . $conn->error . ' at ' . date('Y-m-d H:i:s T'));
        }
    }
    
    // Log if no categories found
    if (empty($preferences['preferred_categories'])) {
        error_log('No categories found for user ' . $user_id . ' in rentals at ' . date('Y-m-d H:i:s T'));
    }
    
    return $preferences;
}

/**
 * Get the most recent rental for a user
 */
function getMostRecentRental($conn, $user_id) {
    $stmt = $conn->prepare("
        SELECT r.product_id, p.name, p.category
        FROM rentals r
        JOIN products p ON r.product_id = p.id
        WHERE r.user_id = ?
        ORDER BY r.start_date DESC
        LIMIT 1
    ");
    
    $recent_rental = null;
    
    if ($stmt) {
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($row = $result->fetch_assoc()) {
            $recent_rental = $row;
        }
        
        $stmt->close();
    }
    
    return $recent_rental;
}

/**
 * Get enhanced product recommendations based on rental history
 */
function getEnhancedProductRecommendations($conn, $user_preferences, $user_id, $most_recent_rental) {
    $recommended = [];
    
    // If user has a recent rental, prioritize it
    if ($most_recent_rental) {
        error_log('Most recent rental for user ' . $user_id . ': ' . $most_recent_rental['name'] . ' in category ' . $most_recent_rental['category'] . ' at ' . date('Y-m-d H:i:s T'));
        
        // 1. Recommend the same product if available
        $same_product = getProductIfAvailable($conn, $most_recent_rental['product_id'], $user_id);
        if ($same_product) {
            $same_product['relevance'] = 5.0; // Highest relevance
            $recommended[] = $same_product;
            error_log('Added same product to recommendations: ' . $same_product['name'] . ' at ' . date('Y-m-d H:i:s T'));
        }
        
        // 2. Recommend similar products from the same category
        $same_category_products = getRecommendedProductsByCategory($conn, ['preferred_categories' => [$most_recent_rental['category']]], $user_id, count($recommended));
        foreach ($same_category_products as $product) {
            // Skip if it's the same product we already added
            if ($product['id'] != $most_recent_rental['product_id']) {
                $product['relevance'] = 4.0; // High relevance
                $recommended[] = $product;
            }
        }
        error_log('Added ' . count($same_category_products) . ' products from same category to recommendations at ' . date('Y-m-d H:i:s T'));
    }
    
    // 3. Add products from other categories the user has rented
    if (!empty($user_preferences['all_categories'])) {
        $other_categories = array_unique($user_preferences['all_categories']);
        
        // Remove the category of the most recent rental if it exists
        if ($most_recent_rental) {
            $other_categories = array_diff($other_categories, [$most_recent_rental['category']]);
        }
        
        // Get a few products from other categories
        $other_category_count = 0;
        foreach ($other_categories as $category) {
            if ($other_category_count >= 2) break; // Limit to 2 products from other categories
            
            $category_products = getRecommendedProductsByCategory($conn, ['preferred_categories' => [$category]], $user_id, 0);
            if (!empty($category_products)) {
                $product = $category_products[0];
                $product['relevance'] = 3.0; // Medium relevance
                $recommended[] = $product;
                $other_category_count++;
                error_log('Added product from other category ' . $category . ' to recommendations: ' . $product['name'] . ' at ' . date('Y-m-d H:i:s T'));
            }
        }
    }
    
    // Sort by relevance
    usort($recommended, function($a, $b) {
        return $b['relevance'] <=> $a['relevance'];
    });
    
    return array_slice($recommended, 0, 4);
}

/**
 * Check if a product is available and not currently rented by the user
 */
function getProductIfAvailable($conn, $product_id, $user_id) {
    $stmt = $conn->prepare("
        SELECT p.id, p.name, p.price, p.image_url, p.description, p.category 
        FROM products p
        WHERE p.id = ? 
        AND p.stock_quantity > 0
        AND p.id NOT IN (
            SELECT r.product_id 
            FROM rentals r 
            WHERE r.user_id = ? AND r.status IN ('pending', 'active')
        )
    ");
    
    $product = null;
    
    if ($stmt) {
        $stmt->bind_param("ii", $product_id, $user_id);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($row = $result->fetch_assoc()) {
            $product = $row;
        }
        
        $stmt->close();
    }
    
    return $product;
}

/**
 * Get recommended products based on rented categories
 */
function getRecommendedProductsByCategory($conn, $user_preferences, $user_id, $skip = 0) {
    $recommended = [];
    
    if (empty($user_preferences['preferred_categories'])) {
        error_log('No preferred categories for user ' . $user_id . ' in getRecommendedProductsByCategory at ' . date('Y-m-d H:i:s T'));
        return $recommended;
    }
    
    // Fetch up to 4 products per category, prioritizing recent categories
    foreach ($user_preferences['preferred_categories'] as $index => $category) {
        $sql = "SELECT p.id, p.name, p.price, p.image_url, p.description, p.category 
                FROM products p
                WHERE p.category = ? 
                AND p.stock_quantity > 0
                AND p.id NOT IN (
                    SELECT r.product_id 
                    FROM rentals r 
                    WHERE r.user_id = ? AND r.status IN ('pending', 'active')
                )
                ORDER BY RAND() 
                LIMIT 4";
        
        $stmt = $conn->prepare($sql);
        
        if ($stmt) {
            $stmt->bind_param("si", $category, $user_id);
            $stmt->execute();
            $result = $stmt->get_result();
            
            while ($row = $result->fetch_assoc()) {
                $relevance = 1.0;
                if (isset($user_preferences['categories'][$row['category']])) {
                    // Higher relevance for most recent category
                    $relevance += ($index === 0 ? 1.5 : 0.5) * $user_preferences['categories'][$row['category']];
                }
                $row['relevance'] = $relevance;
                $recommended[] = $row;
            }
            
            error_log('Fetched ' . $result->num_rows . ' products for category ' . $category . ' for user ' . $user_id . ' at ' . date('Y-m-d H:i:s T'));
            $stmt->close();
        } else {
            error_log('Failed to prepare statement for recommended products in category ' . $category . ': ' . $conn->error . ' at ' . date('Y-m-d H:i:s T'));
        }
    }
    
    // Sort by relevance and limit
    usort($recommended, function($a, $b) {
        return $b['relevance'] <=> $a['relevance'];
    });
    
    $recommended = array_slice($recommended, $skip, 4);
    
    return $recommended;
}

/**
 * Get recommended packages based on rented categories
 */
function getRecommendedPackagesByCategory($conn, $user_preferences, $user_id) {
    $recommended = [];
    
    // Map product categories to related package types
    $category_to_package_mapping = [
        'digital-cameras' => ['Event Photography', 'Wedding Ceremony', 'Engagement Ceremony', 'Haldi Ceremony Packages'],
        'lenses' => ['Event Photography', 'Product Session', 'Maternity Ceremony', 'Portrait Session'],
        'memory-cards' => ['Event Photography', 'Wedding Ceremony', 'Birthday Party', 'Haldi Ceremony Packages'],
        'camera-bags' => ['Event Photography', 'Wedding Ceremony', 'Engagement Ceremony'],
        'photography_package' => ['Event Photography', 'Wedding Ceremony', 'Engagement Ceremony', 'Haldi Ceremony Packages']
    ];
    
    // Get package types based on rented categories
    $package_types = [];
    foreach ($user_preferences['preferred_categories'] as $category) {
        if (isset($category_to_package_mapping[$category])) {
            $package_types = array_merge($package_types, $category_to_package_mapping[$category]);
        }
    }
    
    if (empty($package_types)) {
        $package_types = ['Event Photography', 'Wedding Ceremony', 'Engagement Ceremony', 'Haldi Ceremony Packages'];
    }
    
    $package_types = array_unique($package_types);
    
    // Get packages that the user hasn't booked
    $sql = "SELECT pk.id, pk.name, pk.price, pk.image_url, pk.description 
            FROM packages pk
            WHERE pk.name IN (" . implode(',', array_fill(0, count($package_types), '?')) . ")
            AND pk.id NOT IN (
                SELECT b.package_id 
                FROM bookings b 
                WHERE b.user_id = ?
            )
            ORDER BY 
                CASE 
                    WHEN pk.name = 'Wedding Ceremony' THEN 1
                    WHEN pk.name = 'Event Photography' THEN 2
                    ELSE 3 
                END,
                RAND() 
            LIMIT 2";
    
    $stmt = $conn->prepare($sql);
    
    if ($stmt) {
        $types = str_repeat('s', count($package_types)) . 'i';
        $params = array_merge($package_types, [$user_id]);
        
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();
        
        while ($row = $result->fetch_assoc()) {
            $relevance = 1.0;
            foreach ($user_preferences['preferred_categories'] as $category) {
                if (isset($category_to_package_mapping[$category]) && 
                    in_array($row['name'], $category_to_package_mapping[$category])) {
                    $relevance += 0.2;
                }
            }
            $row['relevance'] = $relevance;
            $recommended[] = $row;
        }
        
        error_log('Fetched ' . $result->num_rows . ' packages for user ' . $user_id . ' at ' . date('Y-m-d H:i:s T'));
        $stmt->close();
    } else {
        error_log('Failed to prepare statement for recommended packages: ' . $conn->error . ' at ' . date('Y-m-d H:i:s T'));
    }
    
    // Sort by relevance score
    usort($recommended, function($a, $b) {
        return $b['relevance'] <=> $a['relevance'];
    });
    
    return $recommended;
}

/**
 * Get popular products for new users (diverse categories)
 */
function getPopularProducts($conn) {
    $popular = [];
    
    $sql = "SELECT p.id, p.name, p.price, p.image_url, p.description, p.category,
                   COUNT(r.id) as rental_count
            FROM products p
            LEFT JOIN rentals r ON p.id = r.product_id
            WHERE p.stock_quantity > 0
            GROUP BY p.id, p.category
            ORDER BY 
                CASE 
                    WHEN p.category = 'digital-cameras' THEN 1
                    WHEN p.category = 'lenses' THEN 2
                    WHEN p.category = 'memory-cards' THEN 3
                    WHEN p.category = 'camera-bags' THEN 4
                    ELSE 5 
                END,
                rental_count DESC, 
                RAND()
            LIMIT 5";
    
    $stmt = $conn->prepare($sql);
    
    if ($stmt) {
        $stmt->execute();
        $result = $stmt->get_result();
        
        while ($row = $result->fetch_assoc()) {
            $popular[] = $row;
        }
        
        error_log('Fetched ' . $result->num_rows . ' popular products for new user at ' . date('Y-m-d H:i:s T'));
        $stmt->close();
    } else {
        error_log('Failed to prepare statement for popular products: ' . $conn->error . ' at ' . date('Y-m-d H:i:s T'));
    }
    
    return $popular;
}

/**
 * Get popular packages for new users
 */
function getPopularPackages($conn) {
    $popular = [];
    
    $sql = "SELECT pk.id, pk.name, pk.price, pk.image_url, pk.description,
                   COUNT(b.id) as booking_count
            FROM packages pk
            LEFT JOIN bookings b ON pk.id = b.package_id
            GROUP BY pk.id
            ORDER BY 
                CASE 
                    WHEN pk.name = 'Wedding Ceremony' THEN 1
                    WHEN pk.name = 'Event Photography' THEN 2
                    ELSE 3 
                END,
                booking_count DESC, 
                RAND()
            LIMIT 2";
    
    $stmt = $conn->prepare($sql);
    
    if ($stmt) {
        $stmt->execute();
        $result = $stmt->get_result();
        
        while ($row = $result->fetch_assoc()) {
            $popular[] = $row;
        }
        
        error_log('Fetched ' . $result->num_rows . ' popular packages for new user at ' . date('Y-m-d H:i:s T'));
        $stmt->close();
    } else {
        error_log('Failed to prepare statement for popular packages: ' . $conn->error . ' at ' . date('Y-m-d H:i:s T'));
    }
    
    return $popular;
}
?>