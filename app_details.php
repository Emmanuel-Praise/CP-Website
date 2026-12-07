<?php
require_once 'includes/db.php';
require_once 'includes/auth.php';

$appId = $_GET['id'] ?? '';

// Fetch app details
$stmt = $pdo->prepare("SELECT * FROM apps WHERE app_id = ? AND is_published = 1 AND approval_status = 'approved'");
$stmt->execute([$appId]);
$app = $stmt->fetch();

if (!$app) {
    header("Location: apps.php");
    exit();
}

// Handle Review Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_review'])) {
    $rating = (int)$_POST['rating'];
    $comment = trim($_POST['comment']);
    $userId = isLoggedIn() ? currentUser()['id'] : null;

    try {
        $pdo->beginTransaction();
        
        // Insert review (Guests are always new reviews, users UPDATE their previous)
        if ($userId) {
            $stmt = $pdo->prepare("INSERT INTO app_reviews (app_id, user_id, rating, comment) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE rating = VALUES(rating), comment = VALUES(comment), created_at = CURRENT_TIMESTAMP");
            $stmt->execute([$appId, $userId, $rating, $comment]);
        } else {
            // Guest review
            $stmt = $pdo->prepare("INSERT INTO app_reviews (app_id, user_id, rating, comment) VALUES (?, NULL, ?, ?)");
            $stmt->execute([$appId, $rating, $comment]);
        }

        // Recalculate App Rating
        $stmt = $pdo->prepare("SELECT COUNT(*) as count, AVG(rating) as avg_rating FROM app_reviews WHERE app_id = ?");
        $stmt->execute([$appId]);
        $stats = $stmt->fetch();
        
        $pdo->prepare("UPDATE apps SET rating = ?, reviews_count = ? WHERE app_id = ?")->execute([$stats['avg_rating'] ?: 0, $stats['count'], $appId]);

        $pdo->commit();
        header("Location: app_details.php?id=$appId&review_success=1");
        exit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error_msg = "Error submitting review: " . $e->getMessage();
    }
}

// Fetch screenshots
$stmt = $pdo->prepare("SELECT * FROM app_screenshots WHERE app_id = ? ORDER BY display_order ASC");
$stmt->execute([$appId]);
$screenshots = $stmt->fetchAll();

// Fetch reviews
$stmt = $pdo->prepare("SELECT r.*, u.first_name, u.last_name FROM app_reviews r LEFT JOIN users u ON r.user_id = u.user_id WHERE r.app_id = ? ORDER BY r.created_at DESC");
$stmt->execute([$appId]);
$reviews = $stmt->fetchAll();

// Check if current user has already reviewed
$myReview = null;
if (isset($_SESSION['user_id'])) {
    foreach ($reviews as $rev) {
        if ($rev['user_id'] === $_SESSION['user_id']) {
            $myReview = $rev;
            break;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($app['name']) ?> - CATUC Apps</title>
    <link rel="icon" type="image/webp" href="assets/images/CATUC_LOGO.webp">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/css/index.css?v=<?= time() ?>">
    <link rel="stylesheet" href="assets/css/apps.css?v=<?= time() ?>">
</head>
<body style="background: #ffffff;">
    <div class="container">
        <header>
            <div class="logo">
                <a href="apps.php" style="text-decoration:none; display:flex; align-items:center; color:inherit;">
                    <img src="assets/images/CATUC_LOGO.webp" alt="CATUC Logo" class="logo-img" style="height: 50px; width: auto; margin-right: 15px;">
                    <div>
                        <div class="logo-text">CATUC Apps</div>
                    </div>
                </a>
            </div>
            <nav>
                <a href="apps.php" class="nav-btn" style="background:#718096;">
                    <i class="fas fa-th"></i> All Apps
                </a>
            </nav>
        </header>

        <main class="app-detail-container">
            <div class="play-store-header">
                <!-- Title Row -->
                <div class="ps-title-row">
                    <h1><?= htmlspecialchars($app['name']) ?></h1>
                    <a href="apps?publisher=<?= urlencode($app['publisher']) ?>" class="ps-publisher"><?= htmlspecialchars($app['publisher']) ?></a>
                </div>

                <!-- Icon and Stats Row -->
                <div class="ps-main-info">
                    <div class="ps-detail-icon" style="background: <?= htmlspecialchars($app['color_code']) ?>15;">
                        <?php if ($app['icon_path']): ?>
                            <img src="<?= htmlspecialchars($app['icon_path']) ?>" alt="App Icon">
                        <?php else: ?>
                            <i class="<?= htmlspecialchars($app['font_awesome_icon']) ?>" style="color: <?= htmlspecialchars($app['color_code']) ?>;"></i>
                        <?php endif; ?>
                    </div>

                    <div class="ps-stats-bar">
                        <div class="ps-stat-item">
                            <span class="ps-stat-value"><?= number_format($app['rating'] ?: 0, 1) ?> <i class="fas fa-star" style="margin-left:2px;"></i></span>
                            <span class="ps-stat-label"><?= number_format($app['reviews_count']) ?> reviews</span>
                        </div>
                        <div class="ps-divider"></div>
                        <div class="ps-stat-item">
                            <span class="ps-stat-value"><?= number_format(intval($app['downloads_count'])) ?><?= intval($app['downloads_count']) > 1000 ? '+' : '' ?></span>
                            <span class="ps-stat-label">Downloads</span>
                        </div>
                        <?php if ($app['file_size']): ?>
                        <div class="ps-divider"></div>
                        <div class="ps-stat-item">
                            <span class="ps-stat-value"><?= htmlspecialchars($app['file_size']) ?></span>
                            <span class="ps-stat-label">Size</span>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Action Buttons -->
                <div class="action-buttons">
                    <?php if ($app['apk_path']): ?>
                        <a href="download_app?id=<?= $app['app_id'] ?>&type=apk" class="btn-install">
                            Install APK <?= ($app['apk_size'] ?? '') ? "(".htmlspecialchars($app['apk_size']).")" : "" ?>
                        </a>
                    <?php endif; ?>
                    
                    <?php if ($app['ipa_path']): ?>
                        <a href="download_app?id=<?= $app['app_id'] ?>&type=ipa" class="btn-install" style="background: #1a202c;">
                            Install IPA <?= ($app['ipa_size'] ?? '') ? "(".htmlspecialchars($app['ipa_size']).")" : "" ?>
                        </a>
                    <?php endif; ?>

                    <?php if (!$app['apk_path'] && !$app['ipa_path']): ?>
                        <?php if ($app['download_url']): ?>
                            <a href="download_app?id=<?= $app['app_id'] ?>&type=external" class="btn-install" target="_blank">
                                Install <i class="fas fa-external-link-alt" style="font-size:0.8rem;"></i>
                            </a>
                        <?php else: ?>
                            <span class="btn-install" style="background:#a0aec0; cursor:not-allowed;">Coming Soon</span>
                        <?php endif; ?>
                    <?php endif; ?>

                    <button onclick="shareApp()" class="btn-install" style="background:transparent; border:1px solid #e2e8f0; color:#4a5568;">
                        <i class="fas fa-share-alt"></i> Share
                    </button>
                </div>
                
                <script>
                function shareApp() {
                    const url = window.location.href;
                    if (navigator.share) {
                        navigator.share({
                            title: '<?= addslashes($app['name']) ?>',
                            text: 'Check out this app on CATUC Apps!',
                            url: url
                        }).catch(console.error);
                    } else {
                        prompt("Copy this link to share this app:", url);
                    }
                }
                </script>
            </div>

            <?php if (!empty($screenshots)): ?>
                <div class="screenshot-carousel">
                    <?php foreach ($screenshots as $scr): ?>
                        <img src="<?= htmlspecialchars($scr['file_path']) ?>" class="screenshot" alt="Screenshot">
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div class="app-about">
                <h3 style="margin-bottom:15px; font-size:1.3rem;">About this app</h3>
                <p class="app-description" style="margin-bottom:40px;"><?= nl2br(htmlspecialchars($app['description'])) ?></p>

                <!-- Reviews Section -->
                <div class="reviews-section" style="border-top: 1px solid #e2e8f0; padding-top: 30px; margin-top: 40px;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:25px;">
                        <h3 style="font-size:1.3rem;">User Reviews</h3>
                        <div style="display:flex; align-items:center; gap:8px;">
                            <span style="font-size:1.5rem; font-weight:800; color:#1a202c;"><?= number_format($app['rating'] ?: 0, 1) ?></span>
                            <div style="color:#f6ad55; font-size:1rem;">
                                <?php 
                                $fullStars = floor($app['rating']);
                                for($i=0; $i<5; $i++) echo '<i class="'.($i < $fullStars ? 'fas' : 'far').' fa-star"></i>';
                                ?>
                            </div>
                            <span style="color:#718096; font-size:0.85rem; margin-left:5px;"><?= $app['reviews_count'] ?> ratings</span>
                        </div>
                    </div>

                    <?php if (isset($_GET['review_success'])): ?>
                        <div style="background:#f0fff4; border:1px solid #c6f6d5; color:#2f855a; padding:12px; border-radius:8px; margin-bottom:20px; font-size:0.9rem;">
                            <i class="fas fa-check-circle"></i> Thank you! Your review has been submitted successfully.
                        </div>
                    <?php endif; ?>

                    <?php if (isset($error_msg)): ?>
                        <div style="background:#fff5f5; border:1px solid #fed7d7; color:#c53030; padding:12px; border-radius:8px; margin-bottom:20px; font-size:0.9rem;">
                            <i class="fas fa-exclamation-circle"></i> <?= $error_msg ?>
                        </div>
                    <?php endif; ?>

                    <!-- Review Form -->
                    <div style="background:white; padding:0; margin-bottom:40px;">
                        <h4 style="margin-bottom:15px; color:#2d3748;"><?= (isLoggedIn() && $myReview) ? 'Update your review' : 'Write a review' ?></h4>
                        <form method="POST">
                            <div style="margin-bottom:15px;">
                                <label style="display:block; margin-bottom:5px; font-size:0.85rem; font-weight:700; color:#4a5568;">Rating</label>
                                <div class="star-rating" style="display:flex; gap:8px; flex-direction:row-reverse; justify-content:flex-end;">
                                    <?php for($i=5; $i>=1; $i--): ?>
                                        <input type="radio" name="rating" value="<?= $i ?>" id="star<?= $i ?>" style="display:none;" <?= ((isLoggedIn() && $myReview) && $myReview['rating'] == $i) ? 'checked' : ($i==5?'checked':'') ?>>
                                        <label for="star<?= $i ?>" style="cursor:pointer; font-size:1.5rem; color:#cbd5e0; transition:color 0.2s;"><i class="fas fa-star"></i></label>
                                    <?php endfor; ?>
                                </div>
                                <style>
                                    .star-rating input:checked ~ label,
                                    .star-rating label:hover,
                                    .star-rating label:hover ~ label { color: #f6ad55 !important; }
                                </style>
                            </div>
                            <div style="margin-bottom:15px;">
                                <label style="display:block; margin-bottom:5px; font-size:0.85rem; font-weight:700; color:#4a5568;">Your Comment</label>
                                <textarea name="comment" class="form-control" style="width:100%; min-height:80px; padding:15px; border-radius:12px; border:none; background:#f7fafc; font-family:inherit; color:#2d3748; resize:vertical;" placeholder="What do you think of this app?"><?= (isLoggedIn() && $myReview) ? htmlspecialchars($myReview['comment']) : '' ?></textarea>
                            </div>
                            <div style="display: flex; flex-direction: column; gap: 10px; align-items: flex-start;">
                                <button type="submit" name="submit_review" class="btn-install" style="width: auto; padding: 10px 24px; border-radius: 20px; font-size: 0.9rem; background: #01875f; border: none; font-weight: 600;">
                                    <i class="fas fa-paper-plane" style="margin-right: 5px;"></i> <?= (isLoggedIn() && $myReview) ? 'Update Review' : 'Submit Review' ?>
                                </button>
                                <?php if(!isLoggedIn()): ?>
                                    <p style="font-size:0.75rem; color:#718096; margin:0;"><i class="fas fa-user-secret" style="margin-right:4px;"></i> You are reviewing as an anonymous guest.</p>
                                <?php endif; ?>
                            </div>
                        </form>
                    </div>

                    <!-- Reviews List -->
                    <div class="reviews-list">
                        <?php if (empty($reviews)): ?>
                            <div style="text-align:center; padding:40px; color:#a0aec0;">
                                <i class="far fa-comments" style="font-size:3rem; margin-bottom:15px; display:block;"></i>
                                No reviews yet. Be the first to rate this app!
                            </div>
                        <?php else: ?>
                            <?php foreach ($reviews as $rev): ?>
                                <div style="padding:20px 0; border-bottom:1px solid #edf2f7;">
                                    <div style="display:flex; justify-content:space-between; margin-bottom:8px;">
                                        <div style="font-weight:700; color:#2d3748;">
                                            <?php if ($rev['user_id']): ?>
                                                <?= htmlspecialchars($rev['first_name'] . ' ' . $rev['last_name']) ?>
                                                <?php if (isLoggedIn() && $rev['user_id'] === $_SESSION['user_id']): ?>
                                                    <span style="font-size:0.75rem; background:#ebf8ff; color:#3182ce; padding:2px 8px; border-radius:10px; margin-left:8px;">You</span>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <i class="fas fa-user-secret" style="color:#718096; margin-right:5px;"></i> Anonymous Guest
                                            <?php endif; ?>
                                        </div>
                                        <div style="color:#718096; font-size:0.8rem;"><?= date('M d, Y', strtotime($rev['created_at'])) ?></div>
                                    </div>
                                    <div style="color:#f6ad55; font-size:0.8rem; margin-bottom:8px;">
                                        <?php for($i=0; $i<5; $i++) echo '<i class="'.($i < $rev['rating'] ? 'fas' : 'far').' fa-star"></i>'; ?>
                                    </div>
                                    <p style="color:#4a5568; line-height:1.5; font-size:0.95rem;"><?= nl2br(htmlspecialchars($rev['comment'])) ?></p>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </main>
    </div>
</body>
</html>
