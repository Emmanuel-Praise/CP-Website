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

$message = '';
$user = currentUser();
$developerId = $user['id'];
$publisher = $user['first_name'] . ' ' . $user['last_name'];

function formatBytes($bytes, $precision = 2) {
    $units = array('B', 'KB', 'MB', 'GB', 'TB');
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= pow(1024, $pow);
    return round($bytes, $precision) . ' ' . $units[$pow];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['publish'])) {
    $name = trim($_POST['name'] ?? '');
    $category = $_POST['category'] ?? 'Productivity';
    $description = trim($_POST['description'] ?? '');
    $version = trim($_POST['version'] ?? '1.0.0');
    $color_code = $_POST['color_code'] ?? '#667eea';
    $icon_type = $_POST['icon_type'] ?? 'font_awesome';
    $fa_icon = $_POST['fa_icon'] ?? 'fas fa-cube';
    $download_url = trim($_POST['download_url'] ?? '#');
    
    try {
        $pdo->beginTransaction();

        // 1. Handle Icon
        $icon_path = null;
        if ($icon_type === 'image' && isset($_FILES['icon_image']) && $_FILES['icon_image']['error'] === UPLOAD_ERR_OK) {
            $upDir = '../uploads/apps/';
            if (!is_dir($upDir)) mkdir($upDir, 0777, true);
            $ext = pathinfo($_FILES['icon_image']['name'], PATHINFO_EXTENSION);
            $icon_path = 'uploads/apps/icon_' . time() . '.' . $ext;
            move_uploaded_file($_FILES['icon_image']['tmp_name'], '../' . $icon_path);
        }

        // 2. Handle APK
        $apk_path = null;
        if (isset($_FILES['app_apk']) && $_FILES['app_apk']['error'] === UPLOAD_ERR_OK) {
            $upDir = '../uploads/apps/apks/';
            if (!is_dir($upDir)) mkdir($upDir, 0777, true);
            $ext = pathinfo($_FILES['app_apk']['name'], PATHINFO_EXTENSION);
            if (strtolower($ext) === 'apk') {
                $apk_path = 'uploads/apps/apks/app_' . time() . '.' . $ext;
                move_uploaded_file($_FILES['app_apk']['tmp_name'], '../' . $apk_path);
            }
        }

        // 3. Handle IPA
        $ipa_path = null;
        if (isset($_FILES['app_ipa']) && $_FILES['app_ipa']['error'] === UPLOAD_ERR_OK) {
            $upDir = '../uploads/apps/ipas/';
            if (!is_dir($upDir)) mkdir($upDir, 0777, true);
            $ext = pathinfo($_FILES['app_ipa']['name'], PATHINFO_EXTENSION);
            if (strtolower($ext) === 'ipa') {
                $ipa_path = 'uploads/apps/ipas/app_' . time() . '.' . $ext;
                move_uploaded_file($_FILES['app_ipa']['tmp_name'], '../' . $ipa_path);
            }
        }

        // Calculate sizes using tmp names since files are just about to be moved or have been moved
        $apk_size = ($apk_path) ? formatBytes($_FILES['app_apk']['size']) : null;
        $ipa_size = ($ipa_path) ? formatBytes($_FILES['app_ipa']['size']) : null;
        
        $total_bytes = 0;
        if ($apk_path) $total_bytes = max($total_bytes, $_FILES['app_apk']['size']);
        if ($ipa_path) $total_bytes = max($total_bytes, $_FILES['app_ipa']['size']);
        $file_size = $total_bytes > 0 ? formatBytes($total_bytes) : null;

        // 4. Insert App (Defaults to 'pending' for review)
        $stmt = $pdo->prepare("INSERT INTO apps (name, publisher, category, description, rating, color_code, font_awesome_icon, download_url, icon_path, apk_path, ipa_path, file_size, apk_size, ipa_size, developer_id, is_published, approval_status, created_at) VALUES (?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 'pending', NOW())");
        $stmt->execute([$name, $publisher, $category, $description, $color_code, $fa_icon, $download_url, $icon_path, $apk_path, $ipa_path, $file_size, $apk_size, $ipa_size, $developerId]);
        $app_id_db = $pdo->lastInsertId();

        // 5. Handle Screenshots
        if (isset($_FILES['screenshots'])) {
            $upDir = '../uploads/apps/';
            if (!is_dir($upDir)) mkdir($upDir, 0777, true);
            foreach ($_FILES['screenshots']['tmp_name'] as $key => $tmpName) {
                if ($_FILES['screenshots']['error'][$key] === UPLOAD_ERR_OK) {
                    $ext = pathinfo($_FILES['screenshots']['name'][$key], PATHINFO_EXTENSION);
                    $scrPath = 'uploads/apps/scr_' . $app_id_db . '_' . $key . '_' . time() . '.' . $ext;
                    move_uploaded_file($tmpName, '../' . $scrPath);
                    $pdo->prepare("INSERT INTO app_screenshots (app_id, file_path, display_order) VALUES (?, ?, ?)")->execute([$app_id_db, $scrPath, $key]);
                }
            }
        }

        $pdo->commit();
        
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
            echo json_encode(['success' => true, 'message' => 'Application published successfully!', 'redirect' => 'dashboard.php?published=1']);
            exit();
        }

        // Redirect to dashboard with success message
        header("Location: dashboard.php?published=1");
        exit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
            echo json_encode(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
            exit();
        }
        $message = '<div class="alert error" style="display:block;"><i class="fas fa-exclamation-triangle"></i> Error publishing app: ' . $e->getMessage() . '</div>';
    }
}

$title = 'Publish New App - Developer Portal';
$css_file = 'admin-dashboard.css';
include '../templates/header.php';
include '../templates/sidebar_developer.php';
?>

<div class="main-content">
    <div class="dashboard-content active">
        <div class="welcome-section">
            <h1 class="welcome-title">
                <i class="fas fa-plus-circle"></i> Publish New Application
            </h1>
            <p class="welcome-subtitle">List your application on the CATUC App Store.</p>
        </div>

        <div class="form-container" id="publish_form_container">
            <div id="ajax_message_container"></div>
            <form id="publish_app_form" method="POST" enctype="multipart/form-data">
                <!-- Basic Information -->
                <div class="form-section">
                    <div class="form-section-title"><i class="fas fa-info-circle"></i> Basic Information</div>
                    <div class="form-group">
                        <label>Application Name</label>
                        <input type="text" name="name" class="form-control" placeholder="Name of your app" required>
                    </div>
                    <div class="grid-2">
                        <div class="form-group">
                            <label>Category</label>
                            <select name="category" class="form-control">
                                <option value="Productivity">Productivity</option>
                                <option value="Education">Education</option>
                                <option value="Communication">Communication</option>
                                <option value="Lifestyle">Lifestyle</option>
                                <option value="Utilities">Utilities</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Version</label>
                            <input type="text" name="version" class="form-control" value="1.0.0">
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Short Description</label>
                        <textarea name="description" class="form-control" placeholder="A brief overview of what your app does..." required></textarea>
                    </div>
                </div>

                <!-- Visuals -->
                <div class="form-section" style="box-shadow: none; padding: 0; background: transparent; border-radius: 0; border-bottom: 1px solid #edf2f7;">
                    <div class="form-section-title"><i class="fas fa-paint-brush"></i> Visuals & Branding</div>
                    <div class="grid-2">
                        <div class="form-group">
                            <label>Theme Color</label>
                            <input type="color" name="color_code" class="form-control" value="#667eea">
                        </div>
                        <div class="form-group">
                            <label>Icon Type</label>
                            <div class="icon-picker">
                                <div class="icon-option active" onclick="setIconType('font_awesome')">
                                    <i class="fas fa-icons"></i> Icon
                                </div>
                                <div class="icon-option" onclick="setIconType('image')">
                                    <i class="fas fa-image"></i> Image
                                </div>
                            </div>
                            <input type="hidden" name="icon_type" id="icon_type" value="font_awesome">
                        </div>
                    </div>

                    <div id="fa_picker" class="form-group">
                        <label>Font Awesome Icon Class</label>
                        <input type="text" name="fa_icon" class="form-control" value="fas fa-cube" placeholder="fas fa-graduation-cap">
                        <small style="color: #718096;">Refer to <a href="https://fontawesome.com/v5/search?m=free" target="_blank">FontAwesome 5</a></small>
                    </div>

                    <div id="image_picker" class="form-group" style="display:none;">
                        <label>Upload Icon Image (Square PNG/JPG recommended)</label>
                        <input type="file" name="icon_image" id="icon_image_input" class="form-control" accept="image/*">
                        <div id="icon_preview_container" class="preview-item hidden">
                            <img id="icon_preview_img" src="" alt="Icon Preview">
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Screenshots (Upload multiple images)</label>
                        <div class="file-input-wrapper" id="screenshots_wrapper">
                            <i class="fas fa-images"></i>
                            <p>Select multiple images to upload</p>
                            <input type="file" name="screenshots[]" id="screenshots_input" multiple accept="image/*">
                        </div>
                        <div id="screenshots_preview_container" class="preview-grid"></div>
                    </div>
                </div>

                <!-- Files & Distribution -->
                <div class="form-section" style="box-shadow: none; padding: 0; background: transparent; border-radius: 0;">
                    <div class="form-section-title"><i class="fas fa-download"></i> Distribution Files</div>
                    <div class="grid-2">
                        <div class="form-group">
                            <label>Android APK (Optional)</label>
                            <div class="file-input-wrapper">
                                <i class="fab fa-android" style="color: #38a169;"></i>
                                <p id="apk_status">Upload .apk file</p>
                                <input type="file" name="app_apk" id="apk_input" accept=".apk">
                            </div>
                        </div>
                        <div class="form-group">
                            <label>iOS IPA (Optional)</label>
                            <div class="file-input-wrapper">
                                <i class="fab fa-apple" style="color: #2d3748;"></i>
                                <p id="ipa_status">Upload .ipa file</p>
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
                        <label>Alternative Download URL (Optional)</label>
                        <input type="url" name="download_url" class="form-control" placeholder="https://example.com/download">
                    </div>
                </div>

                <div style="margin-top: 50px; text-align: center;">
                    <button type="submit" name="publish" class="btn" style="min-width: 300px; padding: 18px 40px; font-size: 1.2rem; border-radius: 50px; background: linear-gradient(135deg, #805ad5 0%, #6b46c1 100%); border: none;">
                        <i class="fas fa-rocket"></i> Publish Application
                    </button>
                    <p style="margin-top: 15px; color: #718096; font-size: 0.9rem;">By publishing, you agree to our developer terms.</p>
                </div>
            </form>
        </div>
</div>

<!-- Status Overlay -->
<div class="upload-status-overlay" id="status_overlay">
    <div class="status-card">
        <div id="status_icon" class="status-icon loading">
            <i class="fas fa-spinner"></i>
        </div>
        <h2 id="status_title" style="margin-bottom: 10px;">Uploading...</h2>
        <p id="status_message" style="color: #718096; line-height: 1.5;">Please wait while we process your application files.</p>
        <div style="margin-top: 25px; display: none;" id="status_actions">
            <button onclick="closeStatus()" class="btn btn-secondary" style="width: 100%; justify-content: center;">Close</button>
        </div>
    </div>
</div>

<script>
function setIconType(type) {
    document.getElementById('icon_type').value = type;
    const options = document.querySelectorAll('.icon-option');
    options.forEach(opt => opt.classList.remove('active'));
    
    // Fallback UI update
    if (type === 'font_awesome') {
        document.getElementById('fa_picker').style.display = 'block';
        document.getElementById('image_picker').style.display = 'none';
        options[0].classList.add('active');
    } else {
        document.getElementById('fa_picker').style.display = 'none';
        document.getElementById('image_picker').style.display = 'block';
        options[1].classList.add('active');
    }
}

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
const form = document.getElementById('publish_app_form');
const overlay = document.getElementById('status_overlay');
const progressBar = document.getElementById('upload_progress_bar');
const progressContainer = document.getElementById('upload_progress_container');
const progressInfo = document.getElementById('progress_info');
const progressPercent = document.getElementById('progress_percent');
const progressBytes = document.getElementById('progress_bytes');

form.addEventListener('submit', function(e) {
    e.preventDefault();
    
    const formData = new FormData(this);
    formData.append('publish', '1');
    
    const xhr = new XMLHttpRequest();
    
    // UI Initial State
    overlay.style.display = 'flex';
    document.getElementById('status_icon').className = 'status-icon loading';
    document.getElementById('status_icon').innerHTML = '<i class="fas fa-spinner"></i>';
    document.getElementById('status_title').innerText = 'Uploading...';
    document.getElementById('status_message').innerText = 'Please wait while we process your application files.';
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
                document.getElementById('status_message').innerText = 'Almost there! Finalizing your application listing.';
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
                            window.location.href = response.redirect;
                        }, 1500);
                    } else {
                        showStatus('error', 'Error', response.message);
                    }
                } catch (err) {
                    showStatus('error', 'Error', 'An unexpected response was received from the server.');
                    console.error('Server response:', xhr.responseText);
                }
            } else {
                showStatus('error', 'Upload Failed', 'There was a connection error while uploading your application.');
            }
        }
    };
    
    xhr.open('POST', 'publish_app', true);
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
