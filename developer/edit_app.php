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

$appId = $_GET['id'] ?? '';
$user = currentUser();
$developerId = $user['id'];

// Fetch app details and verify ownership
$stmt = $pdo->prepare("SELECT * FROM apps WHERE app_id = ? AND developer_id = ?");
$stmt->execute([$appId, $developerId]);
$app = $stmt->fetch();

if (!$app) {
        header("Location: dashboard.php");
    exit();
}

// Fetch screenshots
$stmtScreenshots = $pdo->prepare("SELECT * FROM app_screenshots WHERE app_id = ? ORDER BY display_order ASC");
$stmtScreenshots->execute([$appId]);
$screenshots = $stmtScreenshots->fetchAll();

$message = '';

function formatBytes($bytes, $precision = 2) {
    $units = array('B', 'KB', 'MB', 'GB', 'TB');
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= pow(1024, $pow);
    return round($bytes, $precision) . ' ' . $units[$pow];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update'])) {
    $name = trim($_POST['name'] ?? '');
    $category = $_POST['category'] ?? 'Productivity';
    $description = trim($_POST['description'] ?? '');
    $version = trim($_POST['version'] ?? '1.0.0');
    $color_code = $_POST['color_code'] ?? '#667eea';
    $is_published = isset($_POST['is_published']) ? 1 : 0;
    $download_url = trim($_POST['download_url'] ?? '#');
    
    try {
        $pdo->beginTransaction();

        // 1. Update basic info (Reset status to pending for review)
        $stmt = $pdo->prepare("UPDATE apps SET name=?, category=?, description=?, version=?, color_code=?, is_published=?, download_url=?, approval_status='pending' WHERE app_id=? AND developer_id=?");
        $stmt->execute([$name, $category, $description, $version, $color_code, $is_published, $download_url, $appId, $developerId]);

        // 2. Handle Icon Update
        if (isset($_FILES['icon_image']) && $_FILES['icon_image']['error'] === UPLOAD_ERR_OK) {
            $upDir = '../uploads/apps/';
            $ext = pathinfo($_FILES['icon_image']['name'], PATHINFO_EXTENSION);
            $icon_path = 'uploads/apps/icon_' . time() . '.' . $ext;
            move_uploaded_file($_FILES['icon_image']['tmp_name'], '../' . $icon_path);
            $pdo->prepare("UPDATE apps SET icon_path=? WHERE app_id=?")->execute([$icon_path, $appId]);
        }

        // 3. Handle APK Update
        if (isset($_FILES['app_apk']) && $_FILES['app_apk']['error'] === UPLOAD_ERR_OK) {
            $upDir = '../uploads/apps/apks/';
            if (!is_dir($upDir)) mkdir($upDir, 0777, true);
            $ext = pathinfo($_FILES['app_apk']['name'], PATHINFO_EXTENSION);
            if (strtolower($ext) === 'apk') {
                $apk_path = 'uploads/apps/apks/app_' . time() . '.' . $ext;
                move_uploaded_file($_FILES['app_apk']['tmp_name'], '../' . $apk_path);
                $apk_size = formatBytes(filesize('../' . $apk_path));
                $pdo->prepare("UPDATE apps SET apk_path=?, apk_size=? WHERE app_id=?")->execute([$apk_path, $apk_size, $appId]);
            }
        }

        // 4. Handle IPA Update
        if (isset($_FILES['app_ipa']) && $_FILES['app_ipa']['error'] === UPLOAD_ERR_OK) {
            $upDir = '../uploads/apps/ipas/';
            if (!is_dir($upDir)) mkdir($upDir, 0777, true);
            $ext = pathinfo($_FILES['app_ipa']['name'], PATHINFO_EXTENSION);
            if (strtolower($ext) === 'ipa') {
                $ipa_path = 'uploads/apps/ipas/app_' . time() . '.' . $ext;
                move_uploaded_file($_FILES['app_ipa']['tmp_name'], '../' . $ipa_path);
                $ipa_size = formatBytes(filesize('../' . $ipa_path));
                $pdo->prepare("UPDATE apps SET ipa_path=?, ipa_size=? WHERE app_id=?")->execute([$ipa_path, $ipa_size, $appId]);
            }
        }

        // 5. Handle New Screenshots
        if (isset($_FILES['screenshots'])) {
            $upDir = '../uploads/apps/';
            if (!is_dir($upDir)) mkdir($upDir, 0777, true);
            foreach ($_FILES['screenshots']['tmp_name'] as $key => $tmpName) {
                if ($_FILES['screenshots']['error'][$key] === UPLOAD_ERR_OK) {
                    $ext = pathinfo($_FILES['screenshots']['name'][$key], PATHINFO_EXTENSION);
                    $scrPath = 'uploads/apps/scr_' . $appId . '_' . $key . '_' . time() . '.' . $ext;
                    move_uploaded_file($tmpName, '../' . $scrPath);
                    $pdo->prepare("INSERT INTO app_screenshots (app_id, file_path, display_order) VALUES (?, ?, ?)")->execute([$appId, $scrPath, $key]);
                }
            }
        }

        // 6. Handle Screenshot Deletion
        if (isset($_POST['delete_screenshots']) && is_array($_POST['delete_screenshots'])) {
            foreach ($_POST['delete_screenshots'] as $scrId) {
                // Get path to delete file
                $stmtScr = $pdo->prepare("SELECT file_path FROM app_screenshots WHERE screenshot_id = ? AND app_id = ?");
                $stmtScr->execute([$scrId, $appId]);
                $scr = $stmtScr->fetch();
                if ($scr) {
                    if (file_exists('../' . $scr['file_path'])) unlink('../' . $scr['file_path']);
                    $pdo->prepare("DELETE FROM app_screenshots WHERE screenshot_id = ?")->execute([$scrId]);
                }
            }
        }

        $pdo->commit();
        
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
            echo json_encode(['success' => true, 'message' => 'Application updated successfully!']);
            exit();
        }

        $message = '<div class="alert success"><i class="fas fa-check-circle"></i> Application updated successfully! Your changes are now <strong>under review</strong>.</div>';
        
        // Refresh app data and screenshots
        $stmt = $pdo->prepare("SELECT * FROM apps WHERE app_id = ?");
        $stmt->execute([$appId]);
        $app = $stmt->fetch();

        $stmtScreenshots = $pdo->prepare("SELECT * FROM app_screenshots WHERE app_id = ? ORDER BY display_order ASC");
        $stmtScreenshots->execute([$appId]);
        $screenshots = $stmtScreenshots->fetchAll();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
            echo json_encode(['success' => false, 'message' => 'Update Error: ' . $e->getMessage()]);
            exit();
        }
        $message = '<div class="alert error"><i class="fas fa-exclamation-triangle"></i> Update Error: ' . $e->getMessage() . '</div>';
    }
}

$title = 'Edit App - Developer Portal';
$css_file = 'admin-dashboard.css';
include '../templates/header.php';
include '../templates/sidebar_developer.php';
?>

<div class="main-content">
    <div class="dashboard-content active">
        <div class="welcome-section">
            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 20px;">
                <div>
                    <h1 class="welcome-title">
                        <i class="fas fa-edit"></i> Edit Application: <?= htmlspecialchars($app['name']) ?>
                    </h1>
                    <p class="welcome-subtitle">Update your application details and files.</p>
                </div>
                <a href="dashboard.php" class="btn" style="background: rgba(255,255,255,0.2);"><i class="fas fa-arrow-left"></i> Back</a>
            </div>
        </div>

        <?= $message ?>

        <?php if ($app['approval_status'] === 'pending'): ?>
            <div class="alert" style="background: #fffaf0; border: 1px solid #feebc8; color: #9c4221; margin-bottom: 30px;">
                <i class="fas fa-clock"></i> <strong>Under Review:</strong> This application or its recent updates are currently being reviewed by the administration.
            </div>
        <?php elseif ($app['approval_status'] === 'rejected'): ?>
            <div class="alert" style="background: #fff5f5; border: 1px solid #fed7d7; color: #c53030; margin-bottom: 30px;">
                <i class="fas fa-times-circle"></i> <strong>Rejected:</strong> This application was not approved for the following reason:
                <p style="margin-top: 10px; font-weight: normal;"><?= htmlspecialchars($app['admin_remarks'] ?: 'No specific reason provided.') ?></p>
            </div>
        <?php endif; ?>

        <div class="form-container">
            <div id="ajax_message_container"></div>
            <form id="edit_app_form" method="POST" enctype="multipart/form-data">
                <div class="form-section" style="box-shadow: none; padding: 0; background: transparent; border-radius: 0; border-bottom: 1px solid #edf2f7; margin-bottom: 30px; padding-bottom: 20px;">
                    <div class="form-section-title"><i class="fas fa-info-circle"></i> Basic Information</div>
                    <div class="form-group">
                        <label>Application Name</label>
                        <input type="text" name="name" class="form-control" value="<?= htmlspecialchars($app['name']) ?>" required>
                    </div>
                    <div class="grid-2">
                        <div class="form-group">
                            <label>Category</label>
                            <select name="category" class="form-control">
                                <?php 
                                $cats = ['Productivity', 'Education', 'Communication', 'Lifestyle', 'Utilities'];
                                foreach ($cats as $c): ?>
                                    <option value="<?= $c ?>" <?= $app['category'] === $c ? 'selected' : '' ?>><?= $c ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Version</label>
                            <input type="text" name="version" class="form-control" value="<?= htmlspecialchars($app['version']) ?>">
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Description</label>
                        <textarea name="description" class="form-control" required><?= htmlspecialchars($app['description']) ?></textarea>
                    </div>
                    <div class="form-group">
                        <label style="display: flex; align-items: center; gap: 10px; cursor: pointer;">
                            <input type="checkbox" name="is_published" value="1" <?= $app['is_published'] ? 'checked' : '' ?> style="width: auto;">
                            Published (Visible in store)
                        </label>
                    </div>
                </div>

                <div class="form-section" style="box-shadow: none; padding: 0; background: transparent; border-radius: 0; border-bottom: 1px solid #edf2f7; margin-bottom: 30px; padding-bottom: 20px;">
                    <div class="form-section-title"><i class="fas fa-paint-brush"></i> Visuals</div>
                    <div class="grid-2">
                        <div class="form-group">
                            <label>Theme Color</label>
                            <input type="color" name="color_code" class="form-control" value="<?= $app['color_code'] ?>">
                        </div>
                        <div class="form-group">
                            <label>Update Icon Image (Optional)</label>
                            <input type="file" name="icon_image" id="icon_image_input" class="form-control" accept="image/*">
                            <div id="icon_preview_container" class="preview-item hidden" style="width: 100px; height: 100px; margin-top: 10px;">
                                <img id="icon_preview_img" src="" alt="Icon Preview">
                            </div>
                            <?php if($app['icon_path']): ?>
                                <small style="color: #718096;"><i class="fas fa-check-circle"></i> Current icon exists.</small>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="form-section" style="box-shadow: none; padding: 0; background: transparent; border-radius: 0; border-bottom: 1px solid #edf2f7; margin-bottom: 30px; padding-bottom: 20px;">
                    <div class="form-section-title"><i class="fas fa-images"></i> Screenshot Gallery</div>
                    
                    <?php if ($screenshots): ?>
                        <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 15px; margin-bottom: 20px;">
                            <?php foreach ($screenshots as $scr): ?>
                                <div style="position: relative; border-radius: 10px; overflow: hidden; border: 1px solid #e2e8f0; background: #f7fafc;">
                                    <img src="../<?= htmlspecialchars($scr['file_path']) ?>" alt="" style="width: 100%; height: 100px; object-fit: contain; background: #fff;">
                                    <label style="position: absolute; top: 5px; right: 5px; background: rgba(229, 62, 62, 0.9); color: white; width: 25px; height: 25px; display: flex; align-items: center; justify-content: center; border-radius: 50%; cursor: pointer; font-size: 12px; box-shadow: 0 2px 4px rgba(0,0,0,0.2);" title="Delete screenshot">
                                        <input type="checkbox" name="delete_screenshots[]" value="<?= $scr['screenshot_id'] ?>" style="display: none;">
                                        <i class="fas fa-trash"></i>
                                    </label>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <p style="font-size: 0.85rem; color: #718096; margin-bottom: 20px;"><i class="fas fa-info-circle"></i> Click the trash icon on images you want to remove, then save changes.</p>
                    <?php endif; ?>

                    <div class="form-group">
                        <label>Upload New Screenshots</label>
                        <div class="file-input-wrapper">
                            <i class="fas fa-plus-circle"></i>
                            <p>Add more images to your gallery</p>
                            <input type="file" name="screenshots[]" id="screenshots_input" multiple accept="image/*">
                        </div>
                        <div id="screenshots_preview_container" class="preview-grid"></div>
                    </div>
                </div>

                <div class="form-section" style="box-shadow: none; padding: 0; background: transparent; border-radius: 0;">
                    <div class="form-section-title"><i class="fas fa-download"></i> Files</div>
                    <div class="grid-2">
                        <div class="form-group">
                            <label>Update Android APK</label>
                            <div class="file-input-wrapper">
                                <i class="fab fa-android" style="color: #38a169;"></i>
                                <p id="apk_status"><?= $app['apk_path'] ? 'Current: ' . basename($app['apk_path']) : 'No APK uploaded' ?></p>
                                <input type="file" name="app_apk" id="apk_input" accept=".apk">
                            </div>
                        </div>
                        <div class="form-group">
                            <label>Update iOS IPA</label>
                            <div class="file-input-wrapper">
                                <i class="fab fa-apple" style="color: #2d3748;"></i>
                                <p id="ipa_status"><?= $app['ipa_path'] ? 'Current: ' . basename($app['ipa_path']) : 'No IPA uploaded' ?></p>
                                <input type="file" name="app_ipa" id="ipa_input" accept=".ipa">
                            </div>
                        </div>
                    </div>

                    <!-- Progress Bar -->
                    <div class="upload-progress-container" id="upload_progress_container">
                        <div class="upload-progress-bar" id="upload_progress_bar"></div>
                    </div>
                    <div class="progress-info" id="progress_info">
                        <span id="progress_percent">0%</span>
                        <span id="progress_bytes">0 B / 0 B</span>
                    </div>
                    <div class="form-group">
                        <label>Download URL</label>
                        <input type="url" name="download_url" class="form-control" value="<?= htmlspecialchars($app['download_url']) ?>">
                    </div>
                </div>

                <div style="margin-top: 50px;">
                    <button type="submit" name="update" class="btn" style="width: 100%; padding: 18px; font-size: 1.1rem; border-radius: 12px; background: linear-gradient(135deg, #805ad5 0%, #6b46c1 100%); border: none;">
                        <i class="fas fa-save"></i> Save Changes
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Status Overlay -->
<div class="upload-status-overlay" id="status_overlay">
    <div class="status-card">
        <div id="status_icon" class="status-icon loading">
            <i class="fas fa-spinner"></i>
        </div>
        <h2 id="status_title" style="margin-bottom: 10px;">Updating...</h2>
        <p id="status_message" style="color: #718096; line-height: 1.5;">Please wait while we update your application.</p>
        <div style="margin-top: 25px; display: none;" id="status_actions">
            <button onclick="closeStatus()" class="btn btn-secondary" style="width: 100%; justify-content: center;">Close</button>
        </div>
    </div>
</div>

<script>
// Image Previews
document.getElementById('icon_image_input').addEventListener('change', function(e) {
    const preview = document.getElementById('icon_preview_img');
    const container = document.getElementById('icon_preview_container');
    const file = e.target.files[0];
    if (file) {
        const reader = new FileReader();
        reader.onload = function(event) {
            preview.src = event.target.result;
            container.classList.remove('hidden');
        }
        reader.readAsDataURL(file);
    }
});

document.getElementById('screenshots_input').addEventListener('change', function(e) {
    const container = document.getElementById('screenshots_preview_container');
    container.innerHTML = '';
    const files = e.target.files;
    if (files) {
        Array.from(files).forEach(file => {
            const reader = new FileReader();
            reader.onload = function(event) {
                const item = document.createElement('div');
                item.className = 'preview-item';
                item.innerHTML = `<img src="${event.target.result}" alt="Screenshot Preview">`;
                container.appendChild(item);
            }
            reader.readAsDataURL(file);
        });
    }
});

// File status updates
document.getElementById('apk_input').addEventListener('change', function(e) {
    if(this.files[0]) document.getElementById('apk_status').innerText = 'Selected: ' + this.files[0].name;
});
document.getElementById('ipa_input').addEventListener('change', function(e) {
    if(this.files[0]) document.getElementById('ipa_status').innerText = 'Selected: ' + this.files[0].name;
});

// Form Submission with AJAX
const form = document.getElementById('edit_app_form');
const overlay = document.getElementById('status_overlay');
const progressBar = document.getElementById('upload_progress_bar');
const progressContainer = document.getElementById('upload_progress_container');
const progressInfo = document.getElementById('progress_info');
const progressPercent = document.getElementById('progress_percent');
const progressBytes = document.getElementById('progress_bytes');

form.addEventListener('submit', function(e) {
    e.preventDefault();
    
    const formData = new FormData(this);
    formData.append('update', '1');
    
    const xhr = new XMLHttpRequest();
    
    // UI Initial State
    overlay.style.display = 'flex';
    document.getElementById('status_icon').className = 'status-icon loading';
    document.getElementById('status_icon').innerHTML = '<i class="fas fa-spinner"></i>';
    document.getElementById('status_title').innerText = 'Updating...';
    document.getElementById('status_message').innerText = 'Please wait while we update your application.';
    document.getElementById('status_actions').style.display = 'none';
    
    progressContainer.style.display = 'block';
    progressInfo.style.display = 'flex';
    
    xhr.upload.addEventListener('progress', function(e) {
        if (e.lengthComputable) {
            const percent = (e.loaded / e.total) * 100;
            progressBar.style.width = percent + '%';
            progressPercent.innerText = Math.round(percent) + '%';
            
            const loaded = formatBytes(e.loaded);
            const total = formatBytes(e.total);
            progressBytes.innerText = `${loaded} / ${total}`;
            
            if (percent === 100) {
                document.getElementById('status_title').innerText = 'Processing...';
                document.getElementById('status_message').innerText = 'Almost there! Finalizing your changes.';
            }
        }
    });
    
    xhr.onreadystatechange = function() {
        if (xhr.readyState === 4) {
            if (xhr.status === 200) {
                try {
                    const response = JSON.parse(xhr.responseText);
                    if (response.success) {
                        showStatus('success', 'Success!', response.message);
                        setTimeout(() => {
                            window.location.reload();
                        }, 1500);
                    } else {
                        showStatus('error', 'Update Error', response.message);
                    }
                } catch (err) {
                    showStatus('error', 'Error', 'An unexpected response was received from the server.');
                    console.error('Server response:', xhr.responseText);
                }
            } else {
                showStatus('error', 'Update Failed', 'There was a connection error while updating your application.');
            }
        }
    };
    
    xhr.open('POST', 'edit_app?id=<?= $appId ?>', true);
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.send(formData);
});

function showStatus(type, title, message) {
    const icon = document.getElementById('status_icon');
    const titleEl = document.getElementById('status_title');
    const msgEl = document.getElementById('status_message');
    const actions = document.getElementById('status_actions');
    
    icon.className = 'status-icon ' + type;
    icon.innerHTML = type === 'success' ? '<i class="fas fa-check-circle"></i>' : '<i class="fas fa-times-circle"></i>';
    titleEl.innerText = title;
    msgEl.innerText = message;
    
    if (type === 'error') {
        actions.style.display = 'block';
    }
}

function closeStatus() {
    overlay.style.display = 'none';
}

function formatBytes(bytes, precision = 2) {
    if (bytes === 0) return '0 B';
    const k = 1024;
    const sizes = ['B', 'KB', 'MB', 'GB', 'TB'];
    const i = Math.floor(Math.log(bytes) / Math.log(k));
    return parseFloat((bytes / Math.pow(k, i)).toFixed(precision)) + ' ' + sizes[i];
}
</script>

<?php include '../templates/footer.php'; ?>

