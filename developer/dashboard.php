<?php
require_once '../includes/db.php';
require_once '../includes/auth.php';

requireLogin();

// Check if user is a developer
$stmtUser = $pdo->prepare("SELECT is_developer FROM users WHERE user_id = ?");
$stmtUser->execute([$_SESSION['user_id']]);
$isDeveloper = (bool)$stmtUser->fetchColumn();

if (!$isDeveloper) {
    header("Location: ../apply_developer.php");
    exit();
}

$user = currentUser();
$developerId = $user['id'];

// Get developer's apps
$stmtApps = $pdo->prepare("SELECT * FROM apps WHERE developer_id = ? ORDER BY created_at DESC");
$stmtApps->execute([$developerId]);
$apps = $stmtApps->fetchAll();

// Get stats
$totalDownloads = 0;
foreach ($apps as $app) {
    // Extract numeric part for calculation
    $count = preg_replace('/[^0-9]/', '', $app['downloads_count'] ?? '0');
    $totalDownloads += (int)$count;
}
$appCount = count($apps);

// Birthday feature
require_once '../includes/birthday_helper.php';
$todaysBirthdays = getTodaysBirthdays($pdo, $developerId);
$myBirthday = isBirthdayToday($pdo, $developerId);
$myBirthdayWishes = $myBirthday ? getBirthdayWishes($pdo, $developerId) : [];
$myBirthdayWishCount = count($myBirthdayWishes);
$hasAlreadyWishedMap = [];
foreach ($todaysBirthdays as $bp) {
    $hasAlreadyWishedMap[$bp['user_id']] = hasAlreadyWished($pdo, $developerId, $bp['user_id']);
}

$title = 'Developer Dashboard - CATUC Apps';
$css_file = 'admin-dashboard.css'; // Use standard admin dashboard CSS
include '../templates/header.php';
include '../templates/sidebar_developer.php';
?>

<div class="main-content">
    <link rel="stylesheet" href="../assets/css/birthday.css?v=<?php echo time(); ?>">
    <div class="dashboard-content active">
        <div class="welcome-section">
            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 20px;">
                <div>
                    <h1 class="welcome-title">
                        <i class="fas fa-laptop-code"></i> Developer Dashboard
                    </h1>
                    <p class="welcome-subtitle">Manage your applications and track their performance.</p>
                </div>
                <a href="publish_app.php" class="btn"><i class="fas fa-plus"></i> Publish New App</a>
            </div>

            <div class="quick-stats">
                <div class="stat-card">
                    <div class="stat-value"><?php echo $appCount; ?></div>
                    <div class="stat-label">Published Apps</div>
                </div>
                <div class="stat-card">
                    <div class="stat-value"><?php echo number_format($totalDownloads); ?></div>
                    <div class="stat-label">Total Downloads</div>
                </div>
            </div>
        </div>

        </div>

        <!-- My Birthday Banner -->
        <?php if ($myBirthday): ?>
        <div class="birthday-my-banner" onclick="toggleWishesViewer()" style="margin: 24px 0;">
            <div class="bmb-left">
                <div class="bmb-cake">🎂</div>
                <div class="bmb-text">
                    <h3>Happy Birthday, <?php echo htmlspecialchars($user['first_name']); ?>! 🎉</h3>
                    <p>Click here to see your birthday wishes</p>
                </div>
            </div>
            <div class="bmb-count">
                <?php echo $myBirthdayWishCount; ?>
                <small><?php echo $myBirthdayWishCount === 1 ? 'Wish' : 'Wishes'; ?></small>
            </div>
        </div>
        <?php endif; ?>

        <!-- Today's Birthdays Section -->
        <?php if (!empty($todaysBirthdays)): ?>
        <div class="birthday-section" style="margin: 24px 0;">
            <div class="section-divider">
                <span class="divider-title"><i class="fas fa-birthday-cake"></i> Today's Birthdays</span>
                <span class="divider-line"></span>
            </div>
            <div class="birthday-cards-grid">
                <?php foreach ($todaysBirthdays as $bp): ?>
                <div class="birthday-dash-card">
                    <div class="bdc-avatar">
                        <?php if (!empty($bp['profile_image_url'])): ?>
                            <img src="<?php echo htmlspecialchars($bp['profile_image_url']); ?>" alt="">
                        <?php else: ?>
                            <?php echo strtoupper(substr($bp['first_name'], 0, 1)); ?>
                        <?php endif; ?>
                    </div>
                    <div class="bdc-info">
                        <div class="bdc-name"><?php echo htmlspecialchars($bp['first_name'] . ' ' . $bp['last_name']); ?></div>
                        <div class="bdc-role"><?php echo ucfirst(htmlspecialchars($bp['role'])); ?></div>
                    </div>
                    <div class="bdc-actions">
                        <?php if (!empty($hasAlreadyWishedMap[$bp['user_id']])): ?>
                        <button class="bdc-wish-btn" disabled data-user-id="<?php echo $bp['user_id']; ?>"><i class="fas fa-check"></i> Wished</button>
                        <?php else: ?>
                        <button class="bdc-wish-btn" data-user-id="<?php echo $bp['user_id']; ?>" onclick="openWishModalFromCard('<?php echo $bp['user_id']; ?>', '<?php echo htmlspecialchars($bp['first_name'] . ' ' . $bp['last_name'], ENT_QUOTES); ?>')"><i class="fas fa-gift"></i> Wish</button>
                        <?php endif; ?>
                        <button class="bdc-share-btn" onclick="shareCardDirect('<?php echo $bp['user_id']; ?>', '<?php echo htmlspecialchars($bp['first_name'] . ' ' . $bp['last_name'], ENT_QUOTES); ?>')"><i class="fab fa-whatsapp"></i></button>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- My Birthday Wishes Viewer -->
        <?php if ($myBirthday && $myBirthdayWishCount > 0): ?>
        <div id="birthdayWishesViewer" class="birthday-wishes-viewer" style="display:none; margin: 24px 0;">
            <div class="section-divider">
                <span class="divider-title"><i class="fas fa-heart"></i> Your Birthday Wishes</span>
                <span class="divider-line"></span>
            </div>
            <?php foreach ($myBirthdayWishes as $wish): ?>
            <div class="wish-item">
                <div class="wish-header">
                    <div class="wish-avatar <?php echo $wish['is_anonymous'] ? 'anon' : ''; ?>">
                        <?php echo $wish['is_anonymous'] ? '?' : strtoupper(substr($wish['display_name'], 0, 1)); ?>
                    </div>
                    <div class="wish-sender <?php echo $wish['is_anonymous'] ? 'anon' : ''; ?>">
                        <?php echo htmlspecialchars($wish['display_name']); ?>
                    </div>
                    <div class="wish-time"><?php echo date('g:i A', strtotime($wish['created_at'])); ?></div>
                </div>
                <div class="wish-message"><?php echo htmlspecialchars($wish['message']); ?></div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        
        <?php if (isset($_GET['published'])): ?>
            <div class="alert success" style="display:block; margin-bottom: 30px;">
                <i class="fas fa-check-circle"></i> Application submitted successfully! It is now <strong>under review</strong> by the administration and will be visible in the store once approved.
            </div>
        <?php endif; ?>

        <div class="table-container">
            <div class="section-header">
                <h3 class="section-title"><i class="fas fa-th-list"></i> My Applications</h3>
            </div>
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Icon</th>
                        <th>Name</th>
                        <th>Category</th>
                        <th>Status</th>
                        <th>Downloads</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($apps): ?>
                        <?php foreach ($apps as $app): ?>
                            <tr>
                                <td>
                                    <?php if ($app['icon_path']): ?>
                                        <img src="../<?php echo htmlspecialchars($app['icon_path']); ?>" alt="" style="width:32px; height:32px; border-radius:8px; object-fit:cover;">
                                    <?php else: ?>
                                        <div style="width:32px; height:32px; border-radius:8px; background:<?php echo $app['color_code']; ?>; display:flex; align-items:center; justify-content:center; color:white;">
                                            <i class="<?php echo $app['font_awesome_icon']; ?>" style="font-size:0.9rem;"></i>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td><strong><?php echo htmlspecialchars($app['name']); ?></strong></td>
                                <td><?php echo htmlspecialchars($app['category']); ?></td>
                                <td>
                                    <?php 
                                    $status = $app['approval_status'] ?? 'pending';
                                    if ($status === 'approved'): ?>
                                        <span class="badge success" style="background:#38a169; color:white;">Approved</span>
                                    <?php elseif ($status === 'rejected'): ?>
                                        <span class="badge error" style="background:#e53e3e; color:white;">Rejected</span>
                                    <?php else: ?>
                                        <span class="badge warning" style="background:#ecc94b; color:white;">Pending Review</span>
                                    <?php endif; ?>
                                    
                                    <?php if (!$app['is_published']): ?>
                                        <span class="badge draft" style="background:#718096; color:white; margin-left:5px;">Draft</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php 
                                    $dc = $app['downloads_count'] ?? '0';
                                    echo is_numeric($dc) ? number_format((float)$dc) : htmlspecialchars($dc); 
                                    ?>
                                </td>
                                <td>
                                    <a href="edit_app?id=<?php echo $app['app_id']; ?>" class="action-btn edit-btn" title="Edit App"><i class="fas fa-edit"></i></a>
                                    <button class="action-btn delete-btn" onclick="confirmDelete(<?php echo $app['app_id']; ?>, '<?php echo addslashes(htmlspecialchars($app['name'])); ?>')" title="Delete App"><i class="fas fa-trash"></i></button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="6" style="text-align: center; padding: 40px; color: #718096;">
                                <i class="fas fa-info-circle"></i> You haven't published any apps yet. <a href="publish_app.php">Publish your first app!</a>
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Status Overlay -->
<div class="upload-status-overlay" id="status_overlay">
    <div class="status-card">
        <div id="status_icon" class="status-icon loading">
            <i class="fas fa-spinner"></i>
        </div>
        <h2 id="status_title" style="margin-bottom: 10px;">Processing...</h2>
        <p id="status_message" style="color: #718096; line-height: 1.5;">Please wait while we process your request.</p>
        <div style="margin-top: 25px; display: none; gap: 10px;" id="status_actions">
            <button id="cancel_btn" onclick="closeStatus()" class="btn btn-secondary" style="flex: 1; justify-content: center;">Cancel</button>
            <button id="confirm_btn" class="btn btn-danger" style="flex: 1; justify-content: center;">Delete</button>
        </div>
    </div>
</div>

<script>
const overlay = document.getElementById('status_overlay');
const statusIcon = document.getElementById('status_icon');
const statusTitle = document.getElementById('status_title');
const statusMessage = document.getElementById('status_message');
const statusActions = document.getElementById('status_actions');
const confirmBtn = document.getElementById('confirm_btn');
const cancelBtn = document.getElementById('cancel_btn');

function confirmDelete(id, name) {
    statusIcon.className = 'status-icon error';
    statusIcon.innerHTML = '<i class="fas fa-exclamation-triangle"></i>';
    statusTitle.innerText = 'Delete Application?';
    statusMessage.innerHTML = `Are you sure you want to delete <strong>${name}</strong>? This will permanently remove all files and records. This action cannot be undone.`;
    
    statusActions.style.display = 'flex';
    confirmBtn.style.display = 'flex';
    cancelBtn.innerText = 'Cancel';
    
    confirmBtn.onclick = function() {
        deleteApp(id);
    };
    
    overlay.style.display = 'flex';
}

function deleteApp(id) {
    statusIcon.className = 'status-icon loading';
    statusIcon.innerHTML = '<i class="fas fa-spinner"></i>';
    statusTitle.innerText = 'Deleting...';
    statusMessage.innerText = 'Please wait while we remove the application.';
    statusActions.style.display = 'none';
    
    const formData = new FormData();
    formData.append('app_id', id);
    
    const xhr = new XMLHttpRequest();
    xhr.onreadystatechange = function() {
        if (xhr.readyState === 4) {
            if (xhr.status === 200) {
                try {
                    const response = JSON.parse(xhr.responseText);
                    if (response.success) {
                        statusIcon.className = 'status-icon success';
                        statusIcon.innerHTML = '<i class="fas fa-check-circle"></i>';
                        statusTitle.innerText = 'Deleted!';
                        statusMessage.innerText = response.message;
                        
                        setTimeout(() => {
                            window.location.reload();
                        }, 1500);
                    } else {
                        showError(response.message);
                    }
                } catch (err) {
                    showError('An unexpected error occurred.');
                    console.error('Response:', xhr.responseText);
                }
            } else {
                showError('Failed to connect to the server.');
            }
        }
    };
    
    xhr.open('POST', 'delete_app', true);
    xhr.send(formData);
}

function showError(message) {
    statusIcon.className = 'status-icon error';
    statusIcon.innerHTML = '<i class="fas fa-times-circle"></i>';
    statusTitle.innerText = 'Action Failed';
    statusMessage.innerText = message;
    statusActions.style.display = 'flex';
    confirmBtn.style.display = 'none';
    cancelBtn.innerText = 'Close';
}

function closeStatus() {
    overlay.style.display = 'none';
}
</script>

<!-- Birthday Modal -->
<?php if (!empty($todaysBirthdays)): ?>
<div class="birthday-overlay" id="birthdayOverlay" onclick="if(event.target===this)closeBirthdayModal()">
    <div class="birthday-modal">
        <div class="birthday-modal-content">
            <button class="birthday-close" onclick="closeBirthdayModal()">&times;</button>
            <div class="birthday-cake-icon" id="birthdayCakeIcon"><i class="fas fa-birthday-cake"></i></div>
            <div class="birthday-happy-text">Happy Birthday!</div>
            <div class="birthday-person-name" id="birthdayPersonName"></div>
            <div class="birthday-subtitle">Wish them a wonderful day!</div>
            <div class="birthday-dots" id="birthdayDots"></div>
            <div class="birthday-wish-area" id="birthdayWishArea">
                <textarea id="birthdayMessage" placeholder="Write your birthday wish..."></textarea>
                <div class="birthday-anon-toggle">
                    <label><span class="birthday-toggle-switch"><input type="checkbox" id="birthdayAnonToggle"><span class="birthday-toggle-slider"></span></span> Send anonymously</label>
                </div>
            </div>
            <div class="birthday-wish-sent" id="birthdayWishSent" style="display:none;">
                <div class="check-icon"><i class="fas fa-check"></i></div>
                <h3>Wish Sent!</h3>
                <p>Your birthday wish has been delivered 🎉</p>
            </div>
            <div class="birthday-already-wished" id="birthdayAlreadyWished" style="display:none;">
                <i class="fas fa-heart"></i> You've already wished this person today!
            </div>
            <div class="birthday-actions" id="birthdayActions">
                <button class="birthday-btn-wish birthday-btn-send" id="birthdaySendBtn" onclick="sendBirthdayWish()"><i class="fas fa-paper-plane"></i> Send Wishes</button>
                <button class="birthday-btn-wish birthday-btn-whatsapp" onclick="var bp=birthdayState.birthdays[birthdayState.currentIndex]; if(bp) openShareCard(bp.user_id, bp.first_name);"><i class="fab fa-whatsapp"></i></button>
            </div>
            <button class="birthday-btn-skip" id="birthdaySkipBtn" onclick="nextBirthday()">Close</button>
        </div>
    </div>
</div>
<?php endif; ?>

<script src="../assets/js/birthday.js"></script>
<script>
var birthdayAlreadySent = <?php echo json_encode($hasAlreadyWishedMap); ?>;
initBirthday(
    <?php echo json_encode($todaysBirthdays); ?>,
    <?php echo $myBirthday ? 'true' : 'false'; ?>,
    <?php echo json_encode($myBirthdayWishes); ?>
);
</script>

<?php include '../templates/footer.php'; ?>

