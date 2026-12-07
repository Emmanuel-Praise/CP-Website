<?php
require_once 'includes/db.php';
require_once 'includes/auth.php';

// Search and Sort logic
$search = trim($_GET['search'] ?? '');
$sort = $_GET['sort'] ?? 'newest';
$category_filter = $_GET['category'] ?? '';
$publisher_filter = $_GET['publisher'] ?? '';

$query = "SELECT * FROM apps WHERE is_published = 1 AND approval_status = 'approved'";
$params = [];

if ($search) {
    $query .= " AND (name LIKE ? OR publisher LIKE ? OR description LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
}

if ($category_filter) {
    $query .= " AND category = ?";
    $params[] = $category_filter;
}

if ($publisher_filter) {
    $query .= " AND publisher = ?";
    $params[] = $publisher_filter;
}

switch ($sort) {
    case 'oldest': $query .= " ORDER BY created_at ASC"; break;
    case 'rating': $query .= " ORDER BY rating DESC"; break;
    case 'size': $query .= " ORDER BY CAST(REPLACE(REPLACE(file_size, ' MB', ''), ' KB', '') AS DECIMAL) DESC"; break;
    case 'name': $query .= " ORDER BY name ASC"; break;
    case 'downloads': $query .= " ORDER BY downloads_count DESC"; break;
    default: $query .= " ORDER BY created_at DESC"; break; // newest
}

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$apps = $stmt->fetchAll();

// Get unique categories for filter
$categories = $pdo->query("SELECT DISTINCT category FROM apps WHERE is_published = 1 AND category != ''")->fetchAll(PDO::FETCH_COLUMN);

// Check if user is a developer
$isDeveloper = false;
if (isLoggedIn()) {
    $stmtUser = $pdo->prepare("SELECT is_developer FROM users WHERE user_id = ?");
    $stmtUser->execute([$_SESSION['user_id']]);
    $isDeveloper = (bool)$stmtUser->fetchColumn();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Our Apps - CATUC University</title>
    <link rel="icon" type="image/webp" href="assets/images/CATUC_LOGO.webp">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/css/index.css?v=<?= time() ?>">
    <link rel="stylesheet" href="assets/css/apps.css?v=<?= time() ?>">
</head>
<body style="background: #ffffff;">
    <div class="container">
        <!-- Header -->
        <header>
            <div class="logo">
                <a href="index.php" style="text-decoration:none; display:flex; align-items:center; color:inherit;">
                    <img src="assets/images/CATUC_LOGO.webp" alt="CATUC Logo" class="logo-img" style="height: 50px; width: auto; margin-right: 15px;">
                    <div>
                        <div class="logo-text">CATUC Apps</div>
                        <div class="logo-subtext">Official University Applications</div>
                    </div>
                </a>
            </div>
            <nav>
                <a href="index.php" class="nav-btn" style="background:#718096;">
                    <i class="fas fa-arrow-left"></i> Back to Portal
                </a>
                <div class="menu-dropdown-wrapper" id="userMenuWrapper">
                    <button class="menu-dots-btn" id="menuDotsBtn">
                        <i class="fas fa-ellipsis-v"></i>
                    </button>
                    <div class="menu-dropdown" id="userMenuDropdown">
                        <?php if (isLoggedIn()): ?>
                            <?php if ($isDeveloper): ?>
                                <a href="developer/dashboard.php"><i class="fas fa-tachometer-alt"></i> Developer Dashboard</a>
                            <?php else: ?>
                                <a href="apply_developer.php"><i class="fas fa-code"></i> Become a developer</a>
                            <?php endif; ?>
                        <?php else: ?>
                            <a href="apply_developer.php"><i class="fas fa-code"></i> Become a developer</a>
                        <?php endif; ?>
                    </div>
                </div>
            </nav>
        </header>

        <main class="apps-container">
            <div class="apps-header">
                <h1>Our Applications</h1>
                <p class="text-muted">Explore high-quality tools designed to enhance your academic experience.</p>
                
                <!-- Search & Sort Bar -->
                <div class="filter-bar">
                    <form method="GET" class="filter-form">
                        <div class="search-input-wrapper">
                            <i class="fas fa-search"></i>
                            <input type="text" name="search" placeholder="Search by name, publisher..." value="<?= htmlspecialchars($search) ?>">
                        </div>

                        <div class="filter-group">
                            <select name="category">
                                <option value="">All Categories</option>
                                <?php foreach($categories as $cat): ?>
                                    <option value="<?= htmlspecialchars($cat) ?>" <?= $category_filter == $cat ? 'selected' : '' ?>><?= htmlspecialchars($cat) ?></option>
                                <?php endforeach; ?>
                            </select>

                            <select name="sort">
                                <option value="newest" <?= $sort == 'newest' ? 'selected' : '' ?>>Newest First</option>
                                <option value="oldest" <?= $sort == 'oldest' ? 'selected' : '' ?>>Oldest First</option>
                                <option value="rating" <?= $sort == 'rating' ? 'selected' : '' ?>>Top Rated</option>
                                <option value="size" <?= $sort == 'size' ? 'selected' : '' ?>>Largest Size</option>
                                <option value="name" <?= $sort == 'name' ? 'selected' : '' ?>>Name A-Z</option>
                                <option value="downloads" <?= $sort == 'downloads' ? 'selected' : '' ?>>Most Downloads</option>
                            </select>

                            <button type="submit" class="btn-apply">
                                <i class="fas fa-search"></i> Search
                            </button>
                            
                            <?php if($search || $category_filter || $publisher_filter || $sort != 'newest'): ?>
                                <a href="apps.php" class="clear-link"><i class="fas fa-times"></i> Clear</a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>

                <?php if ($publisher_filter): ?>
                    <div style="margin-top:20px; padding:15px; background: #ebf8ff; border-radius:12px; display:flex; align-items:center; color:#2b6cb0; border: 1px solid #bee3f8;">
                        <i class="fas fa-user-circle" style="font-size:1.5rem; margin-right:12px;"></i>
                        <div style="flex-grow:1;">
                            <span style="font-weight:700;">Publisher: <?= htmlspecialchars($publisher_filter) ?></span>
                            <div style="font-size:0.8rem; color:#4299e1;">Showing all applications developed by this publisher</div>
                        </div>
                        <a href="apps.php" style="color:#2b6cb0; text-decoration:none;"><i class="fas fa-times"></i></a>
                    </div>
                <?php endif; ?>
            </div>

            <div class="app-list">
                <?php foreach ($apps as $app): ?>
                    <a href="app_details?id=<?= $app['app_id'] ?>" class="app-list-item">
                        <div class="app-list-icon" style="background: <?= htmlspecialchars($app['color_code']) ?>15;">
                            <?php if ($app['icon_path']): ?>
                                <img src="<?= htmlspecialchars($app['icon_path']) ?>" alt="<?= htmlspecialchars($app['name']) ?>">
                            <?php else: ?>
                                <i class="<?= htmlspecialchars($app['font_awesome_icon']) ?>" style="color: <?= htmlspecialchars($app['color_code']) ?>;"></i>
                            <?php endif; ?>
                        </div>
                        <div class="app-list-info">
                            <div class="app-name"><?= htmlspecialchars($app['name']) ?></div>
                            <div class="app-publisher-cat">
                                <span class="publisher-link" data-publisher="<?= htmlspecialchars($app['publisher']) ?>" onclick="event.preventDefault(); window.location.href='apps?publisher=' + encodeURIComponent(this.dataset.publisher)"><?= htmlspecialchars($app['publisher']) ?></span> • <?= htmlspecialchars($app['category']) ?>
                            </div>
                            <div class="app-stats-row">
                                <div class="app-list-rating">
                                    <?= number_format($app['rating'] ?: 0, 1) ?> <i class="fas fa-star"></i>
                                </div>
                                <?php if ($app['file_size']): ?>
                                    <div class="app-list-size"><?= htmlspecialchars($app['file_size']) ?></div>
                                <?php endif; ?>
                                <?php if (intval($app['downloads_count']) > 0): ?>
                                    <div><i class="fas fa-download" style="font-size:10px; margin-right:3px;"></i><?= number_format(intval($app['downloads_count'])) ?><?= intval($app['downloads_count']) > 1000 ? '+' : '' ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </a>
                <?php endforeach; ?>
                <?php if (empty($apps)): ?>
                    <div style="grid-column: 1/-1; text-align: center; padding: 100px 20px;">
                        <i class="fas fa-box-open" style="font-size: 4rem; color: #cbd5e0; margin-bottom: 20px;"></i>
                        <h2 style="color: #718096;">No apps available yet.</h2>
                        <p style="color: #a0aec0;">Check back soon for official university tools.</p>
                    </div>
                <?php endif; ?>
            </div>
        </main>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const menuBtn = document.getElementById('menuDotsBtn');
            const dropdown = document.getElementById('userMenuDropdown');
            
            if (menuBtn && dropdown) {
                menuBtn.addEventListener('click', function(e) {
                    e.stopPropagation();
                    dropdown.classList.toggle('active');
                });

                document.addEventListener('click', function(e) {
                    if (!dropdown.contains(e.target) && !menuBtn.contains(e.target)) {
                        dropdown.classList.remove('active');
                    }
                });
            }
        });
    </script>
</body>
</html>
