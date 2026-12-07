<?php
require_once 'includes/auth.php';
require_once 'includes/db.php';

$regError = '';
$regSuccess = '';
$resetError = '';
$resetSuccess = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['do_reset'])) {
    $rmatricule = trim($_POST['reset_matricule'] ?? '');
    $remail     = trim($_POST['reset_email'] ?? '');
    $rpassword  = $_POST['reset_password'] ?? '';
    $rconfirm   = $_POST['reset_confirm'] ?? '';

    if (!$rmatricule || !$rpassword || !$rconfirm) {
        $resetError = 'All fields are required.';
    } elseif ($rpassword !== $rconfirm) {
        $resetError = 'Passwords do not match.';
    } elseif (strlen($rpassword) < 6) {
        $resetError = 'Password must be at least 6 characters.';
    } else {
        try {
            // Match by username or student matricule (admin-created accounts
            // may have a firstname.lastname username), + email if email is provided,
            // or by matricule alone if the user has no email stored
            $stmt = $pdo->prepare("
                SELECT u.user_id, u.email, u.is_active
                FROM users u
                LEFT JOIN students s ON u.user_id = s.student_id
                WHERE u.username = ? OR s.student_number = ?
                LIMIT 1
            ");
            $stmt->execute([$rmatricule, $rmatricule]);
            $user = $stmt->fetch();

            if ($user) {
                // Inactive users must register first — not use forgot password
                if (!$user['is_active']) {
                    $resetError = 'Account not yet activated. Please complete registration instead.';
                } elseif (!empty($user['email']) && strtolower($user['email']) !== strtolower($remail)) {
                    $resetError = 'Email does not match our records for this Matricule.';
                } else {
                    $hash = password_hash($rpassword, PASSWORD_DEFAULT);
                    $stmt = $pdo->prepare("UPDATE users SET password_hash = ? WHERE user_id = ?");
                    $stmt->execute([$hash, $user['user_id']]);
                    $resetSuccess = 'Password reset successfully! You can now sign in.';
                }
            } else {
                $resetError = 'No account found with that Matricule.';
            }
        } catch (Exception $e) {
            $resetError = 'Reset failed. Please try again.';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['register'])) {
    $email      = trim($_POST['reg_email'] ?? '');
    $matricule  = trim($_POST['reg_matricule'] ?? '');
    $password   = $_POST['reg_password'] ?? '';
    $confirm    = $_POST['reg_confirm'] ?? '';

    if (!$email || !$matricule || !$password || !$confirm) {
        $regError = 'All fields are required.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $regError = 'Please enter a valid email address.';
    } elseif ($password !== $confirm) {
        $regError = 'Passwords do not match.';
    } elseif (strlen($password) < 6) {
        $regError = 'Password must be at least 6 characters.';
    } else {
        try {
            // Check email uniqueness — prevent collisions with active users
            $emailCheck = $pdo->prepare("SELECT COUNT(*) FROM users WHERE email = ? AND username != ? AND is_active = 1");
            $emailCheck->execute([$email, $matricule]);
            if ($emailCheck->fetchColumn() > 0) {
                $regError = 'This email is already in use by another account.';
            } else {
            // Confirm against the database: only students pre-added by the
            // administration (students.student_number) are allowed to register.
            $check = $pdo->prepare("
                SELECT u.user_id, u.is_active, u.username
                FROM users u
                JOIN students s ON u.user_id = s.student_id
                WHERE s.student_number = ? AND u.role = 'student'
                LIMIT 1
            ");
            $check->execute([$matricule]);
            $existingUser = $check->fetch();

            if (!$existingUser) {
                $regError = 'No student record found for that Matricule. Registration is only for students already added by the administration — please contact the admin office.';
            } elseif ($existingUser['is_active'] == 1) {
                $regError = 'This Matricule is already registered. Please sign in or use Forgot Password if needed.';
            } else {
                    // Pre-provisioned inactive student — first-time registration / account claim
                    $pdo->beginTransaction();
                    $hash = password_hash($password, PASSWORD_DEFAULT);
                    $stmt = $pdo->prepare("UPDATE users SET email = ?, password_hash = ?, is_active = 1 WHERE user_id = ?");
                    $stmt->execute([$email, $hash, $existingUser['user_id']]);

                    // Align username with matricule so login / forgot-password match by Matricule
                    if ($existingUser['username'] !== $matricule) {
                        $dupe = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = ? AND user_id != ?");
                        $dupe->execute([$matricule, $existingUser['user_id']]);
                        if ((int)$dupe->fetchColumn() === 0) {
                            $pdo->prepare("UPDATE users SET username = ? WHERE user_id = ?")
                                ->execute([$matricule, $existingUser['user_id']]);
                        }
                    }

                    $pdo->commit();

                    // Fetch and set first_name/last_name from the existing record
                    $nameStmt = $pdo->prepare("SELECT first_name, last_name FROM users WHERE user_id = ?");
                    $nameStmt->execute([$existingUser['user_id']]);
                    $nameData = $nameStmt->fetch();

                    $_SESSION['user_id']  = $existingUser['user_id'];
                    $_SESSION['username'] = $matricule;
                    $_SESSION['role']     = 'student';
                    $_SESSION['email']    = $email;
                    $_SESSION['first_name'] = $nameData['first_name'] ?? '';
                    $_SESSION['last_name']  = $nameData['last_name'] ?? '';

                    header("Location: student/dashboard.php");
                    exit;
            }
            }
        } catch (Exception $e) {
            $pdo->rollBack();
            $regError = 'Registration failed. Please try again.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CATUC Bamenda – University Management Portal</title>
    <link rel="icon" href="images/catuc_logo.png" type="image/png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <link rel="stylesheet" href="assets/css/index.css">
</head>
<body>

<!-- ===== NAVBAR ===== -->
<nav class="navbar" id="navbar">
    <a href="/" class="nav-brand">
        <img src="images/catuc_logo.png" alt="CATUC" loading="lazy">
        <div class="nav-brand-text">
            <span class="nav-brand-name">CATUC</span>
            <span class="nav-brand-sub">Bamenda Campus</span>
        </div>
    </a>
    <div class="nav-links" id="navLinks">
        <a href="#home" class="nav-link active"><i class="fas fa-home"></i> Home</a>
        <a href="#features" class="nav-link"><i class="fas fa-star"></i> Features</a>
        <a href="#about" class="nav-link"><i class="fas fa-university"></i> About</a>
        <a href="#login" class="nav-link nav-link-cta"><i class="fas fa-sign-in-alt"></i> Portal Login</a>
    </div>
    <button class="mobile-toggle" id="mobileToggle" aria-label="Toggle menu">
        <i class="fas fa-bars"></i>
    </button>
</nav>
<div class="mobile-overlay" id="mobileOverlay"></div>

<!-- ===== HERO ===== -->
<section class="hero" id="home">
    <div class="hero-bg">
        <img src="images/Campus2.png" alt="CATUC Bamenda Campus">
    </div>
    <div class="hero-glow"></div>
    <div class="hero-wave">
        <svg viewBox="0 0 1440 100" preserveAspectRatio="none">
            <path fill="#ffffff" d="M0,40 C360,100 1080,0 1440,60 L1440,100 L0,100 Z"></path>
        </svg>
    </div>
    <div class="hero-content">
        <div class="hero-text">
            <div class="hero-badge">
                <i class="fas fa-graduation-cap"></i>
                Catholic University of Cameroon, Bamenda
            </div>
            <h1 class="hero-title">
                Your Academic Journey<br>Starts <em>Here</em>
            </h1>
            <p class="hero-desc">
                Access your courses, stay informed with announcements, manage your profile, and connect with the CATUC community — all from one unified portal.
            </p>
            <div class="hero-actions">
                <a href="#login" class="hero-btn hero-btn--primary">
                    <i class="fas fa-sign-in-alt"></i> Student Portal
                </a>
                <a href="#about" class="hero-btn hero-btn--outline">
                    <i class="fas fa-university"></i> Explore CATUC
                </a>
            </div>
            <div class="hero-indicator">
                <span class="line"></span>
                <span>Scroll to explore</span>
            </div>
        </div>
        <div class="hero-panel" id="login">
                <div class="hero-card">
                <div class="hero-card-header" id="loginHeader">
                    <h3>Welcome Back</h3>
                    <p>Sign in to your account</p>
                </div>
                <div class="form-tabs" role="tablist">
                    <button class="form-tab active" data-tab="login" onclick="switchTab('login')">
                        <i class="fas fa-sign-in-alt"></i> Login
                    </button>
                    <button class="form-tab" data-tab="register" onclick="switchTab('register')">
                        <i class="fas fa-user-plus"></i> Register
                    </button>
                    <button class="form-tab" data-tab="forgot" onclick="switchTab('forgot')" style="display:none;">
                        <i class="fas fa-key"></i> Forgot
                    </button>
                </div>
                <div class="form-alert" id="formAlert"></div>

                <!-- Unified Login (students + staff) -->
                <form class="portal-form" id="loginForm" method="POST" action="login.php">
                    <div class="input-group">
                        <label><i class="fas fa-id-card"></i> Matricule / Staff ID</label>
                        <input type="text" class="input-field" name="username" placeholder="e.g. 464224 or drnchuforr3052" required autocomplete="username">
                    </div>
                    <div class="input-group">
                        <label><i class="fas fa-lock"></i> Password</label>
                        <div class="password-wrap">
                            <input type="password" class="input-field" name="password" id="loginPass" placeholder="Enter your password" required autocomplete="current-password">
                            <button type="button" class="toggle-pwd" onclick="togglePass('loginPass', this)" aria-label="Toggle password visibility">
                                <i class="fas fa-eye"></i>
                            </button>
                        </div>
                    </div>
                    <button type="submit" class="submit-btn">
                        <i class="fas fa-arrow-right-to-bracket"></i> Sign In
                    </button>
                    <div style="text-align:center;margin-top:12px;">
                        <a href="#" onclick="event.preventDefault();switchTab('forgot')" style="font-size:13px;color:#6b7280;text-decoration:none;">
                            <i class="fas fa-key"></i> Forgot Password?
                        </a>
                    </div>
                    <div class="form-divider">or</div>
                    <button type="button" class="form-alt-link" onclick="switchTab('register')">
                        <i class="fas fa-user-plus"></i> Create an Account
                    </button>
                </form>

                <!-- Register (students only) -->
                <form class="portal-form" id="registerForm" method="POST" action="index.php#login" style="display:none;">
                    <div class="input-group">
                        <label><i class="fas fa-envelope"></i> Email Address</label>
                        <input type="email" class="input-field" name="reg_email" placeholder="you@example.com" required value="<?php echo htmlspecialchars($_POST['reg_email'] ?? ''); ?>">
                    </div>
                    <div class="input-group">
                        <label><i class="fas fa-id-card"></i> Matricule / Student ID</label>
                        <input type="text" class="input-field" name="reg_matricule" placeholder="e.g. CATUC2024001" required value="<?php echo htmlspecialchars($_POST['reg_matricule'] ?? ''); ?>">
                    </div>
                    <div class="input-group">
                        <label><i class="fas fa-lock"></i> Password</label>
                        <div class="password-wrap">
                            <input type="password" class="input-field" name="reg_password" id="regPass" placeholder="Min. 6 characters" required>
                            <button type="button" class="toggle-pwd" onclick="togglePass('regPass', this)" aria-label="Toggle password visibility">
                                <i class="fas fa-eye"></i>
                            </button>
                        </div>
                    </div>
                    <div class="input-group">
                        <label><i class="fas fa-check-circle"></i> Confirm Password</label>
                        <input type="password" class="input-field" name="reg_confirm" placeholder="Repeat password" required>
                    </div>
                    <?php if ($regError): ?>
                    <div style="padding:10px 14px;border-radius:8px;margin-bottom:14px;font-size:13px;font-weight:500;background:#fef2f2;border:1px solid #fecaca;color:#dc2626;">
                        <i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($regError); ?>
                    </div>
                    <?php endif; ?>
                    <button type="submit" name="register" value="1" class="submit-btn">
                        <i class="fas fa-user-plus"></i> Create Account
                    </button>
                    <div class="form-divider">or</div>
                    <button type="button" class="form-alt-link" onclick="switchTab('login')">
                        <i class="fas fa-sign-in-alt"></i> Already have an account? Sign in
                    </button>
                </form>

                <!-- Forgot Password / Reset -->
                <form class="portal-form" id="forgotForm" method="POST" action="index.php#login" style="display:none;">
                    <div style="text-align:center;margin-bottom:20px;">
                        <div style="font-size:40px;color:#6b7280;margin-bottom:10px;"><i class="fas fa-key"></i></div>
                        <p style="font-size:14px;color:#6b7280;">Enter your matricule and email to reset your password.</p>
                    </div>
                    <div class="input-group">
                        <label><i class="fas fa-id-card"></i> Matricule / Student ID</label>
                        <input type="text" class="input-field" name="reset_matricule" placeholder="e.g. 464224" required>
                    </div>
                    <div class="input-group">
                        <label><i class="fas fa-envelope"></i> Email Address</label>
                        <input type="email" class="input-field" name="reset_email" placeholder="you@example.com (optional if you registered without one)">
                    </div>
                    <div class="input-group">
                        <label><i class="fas fa-lock"></i> New Password</label>
                        <div class="password-wrap">
                            <input type="password" class="input-field" name="reset_password" id="resetPass" placeholder="Min. 6 characters" required>
                            <button type="button" class="toggle-pwd" onclick="togglePass('resetPass', this)" aria-label="Toggle password visibility">
                                <i class="fas fa-eye"></i>
                            </button>
                        </div>
                    </div>
                    <div class="input-group">
                        <label><i class="fas fa-check-circle"></i> Confirm New Password</label>
                        <input type="password" class="input-field" name="reset_confirm" placeholder="Repeat password" required>
                    </div>
                    <?php if ($resetError): ?>
                    <div style="padding:10px 14px;border-radius:8px;margin-bottom:14px;font-size:13px;font-weight:500;background:#fef2f2;border:1px solid #fecaca;color:#dc2626;">
                        <i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($resetError); ?>
                    </div>
                    <?php elseif ($resetSuccess): ?>
                    <div style="padding:10px 14px;border-radius:8px;margin-bottom:14px;font-size:13px;font-weight:500;background:#f0fdf4;border:1px solid #bbf7d0;color:#16a34a;">
                        <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($resetSuccess); ?>
                    </div>
                    <?php endif; ?>
                    <button type="submit" name="do_reset" value="1" class="submit-btn">
                        <i class="fas fa-save"></i> Reset Password
                    </button>
                    <div class="form-divider">or</div>
                    <button type="button" class="form-alt-link" onclick="switchTab('login')">
                        <i class="fas fa-sign-in-alt"></i> Back to Sign In
                    </button>
                </form>
        </div>
    </div>
</section>

<!-- ===== FEATURES ===== -->
<section class="section section--blue" id="features">
    <div class="section-inner">
        <div class="section-header">
            <div class="section-tag"><i class="fas fa-star"></i> Features</div>
            <h2 class="section-title">Everything You Need, <em>One Portal</em></h2>
            <p class="section-sub">A unified digital experience for students and staff — stay connected, stay informed, stay ahead.</p>
        </div>
        <div class="features-grid">
            <div class="feature-card reveal">
                <div class="feature-icon feature-icon--1"><i class="fas fa-book"></i></div>
                <h4>Course Registration</h4>
                <p>Register for courses each semester, view your class timetable, and track your academic progress with ease.</p>
            </div>
            <div class="feature-card reveal">
                <div class="feature-icon feature-icon--2"><i class="fas fa-check-double"></i></div>
                <h4>Assignments &amp; Attendance</h4>
                <p>Submit assignments online, track your grades, and monitor your attendance records throughout the semester.</p>
            </div>
            <div class="feature-card reveal">
                <div class="feature-icon feature-icon--3"><i class="fas fa-bullhorn"></i></div>
                <h4>Announcements &amp; Updates</h4>
                <p>Stay informed with official university notices, important deadlines, and campus news — all in real time.</p>
            </div>
            <div class="feature-card reveal">
                <div class="feature-icon feature-icon--4"><i class="fas fa-comments"></i></div>
                <h4>Communication Hub</h4>
                <p>Connect with classmates and faculty through integrated messaging, group chats, and social feeds.</p>
            </div>
            <div class="feature-card reveal">
                <div class="feature-icon feature-icon--5"><i class="fas fa-calendar"></i></div>
                <h4>Events &amp; Calendar</h4>
                <p>Browse campus events, academic calendar dates, and never miss an important university activity.</p>
            </div>
            <div class="feature-card reveal">
                <div class="feature-icon feature-icon--6"><i class="fas fa-user-gear"></i></div>
                <h4>Profile &amp; Resources</h4>
                <p>Manage your personal profile, upload documents, access course materials, and connect with support services.</p>
            </div>
        </div>
    </div>
</section>

<!-- ===== STATS ===== -->
<section class="stats-section">
    <div class="section-header">
        <div class="section-tag"><i class="fas fa-chart-simple"></i> By the Numbers</div>
        <h2 class="section-title">CATUC in <em>Statistics</em></h2>
        <p class="section-sub">A growing community dedicated to academic excellence and holistic development.</p>
    </div>
    <div class="stats-grid">
        <div class="stat-card reveal">
            <div class="stat-card-icon"><i class="fas fa-user-graduate"></i></div>
            <div class="stat-card-num">5,000+</div>
            <div class="stat-card-label">Students Enrolled</div>
        </div>
        <div class="stat-card reveal">
            <div class="stat-card-icon"><i class="fas fa-chalkboard-user"></i></div>
            <div class="stat-card-num">300+</div>
            <div class="stat-card-label">Faculty &amp; Staff</div>
        </div>
        <div class="stat-card reveal">
            <div class="stat-card-icon"><i class="fas fa-book-open"></i></div>
            <div class="stat-card-num">40+</div>
            <div class="stat-card-label">Academic Programmes</div>
        </div>
        <div class="stat-card reveal">
            <div class="stat-card-icon"><i class="fas fa-handshake"></i></div>
            <div class="stat-card-num">15+</div>
            <div class="stat-card-label">International Partners</div>
        </div>
    </div>
</section>

<!-- ===== ABOUT ===== -->
<section class="section" id="about">
    <div class="section-inner about-grid">
        <div class="about-visual reveal">
            <div class="about-image-wrap">
                <img src="images/Campus2.png" alt="CATUC Bamenda Campus">
                <div class="about-image-overlay">
                    <h4>CATUC Main Campus</h4>
                    <p>Bamenda, North West Region, Cameroon</p>
                </div>
            </div>
            <div class="about-accent"></div>
        </div>
        <div class="about-text reveal">
            <div class="section-tag"><i class="fas fa-university"></i> About CATUC</div>
            <h2>Where <span>Excellence</span> Meets Values</h2>
            <p>
                The Catholic University of Cameroon, Bamenda (CATUC) is a private Catholic university located in Bamenda, North West Region of Cameroon. Established in 2012, it is committed to providing holistic education rooted in strong moral values and academic rigor.
            </p>
            <p>
                With state-of-the-art facilities, a dedicated faculty, and a vibrant student community, CATUC prepares students to become competent, ethical leaders ready to make a positive impact in society.
            </p>
            <div class="about-list">
                <div class="about-item">
                    <i class="fas fa-check"></i> Accredited by MINESUP
                </div>
                <div class="about-item">
                    <i class="fas fa-check"></i> Modern Library &amp; Labs
                </div>
                <div class="about-item">
                    <i class="fas fa-check"></i> Hostel Accommodation
                </div>
                <div class="about-item">
                    <i class="fas fa-check"></i> Scholarship Opportunities
                </div>
                <div class="about-item">
                    <i class="fas fa-check"></i> Chaplaincy Services
                </div>
                <div class="about-item">
                    <i class="fas fa-check"></i> Sports &amp; Culture
                </div>
            </div>
        </div>
    </div>
</section>

<!-- ===== FOOTER ===== -->
<footer class="footer">
    <div class="footer-top"></div>
    <div class="footer-main">
        <div class="footer-brand">
            <img src="images/catuc_logo.png" alt="CATUC" class="footer-brand-img">
            <p>Empowering minds, transforming lives — the Catholic University of Cameroon, Bamenda.</p>
            <div class="footer-social-wrap">
                <a href="#" class="footer-social-icon" aria-label="Facebook"><i class="fab fa-facebook-f"></i></a>
                <a href="#" class="footer-social-icon" aria-label="Twitter"><i class="fab fa-twitter"></i></a>
                <a href="#" class="footer-social-icon" aria-label="Instagram"><i class="fab fa-instagram"></i></a>
                <a href="#" class="footer-social-icon" aria-label="YouTube"><i class="fab fa-youtube"></i></a>
            </div>
        </div>
        <div>
            <h4>Quick Links</h4>
            <a href="#home">Home</a>
            <a href="#features">Features</a>
            <a href="#about">About CATUC</a>
            <a href="#login">Portal Login</a>
        </div>
        <div>
            <h4>Programmes</h4>
            <a href="#">Faculty of Arts</a>
            <a href="#">Faculty of Science</a>
            <a href="#">Faculty of Social Sciences</a>
            <a href="#">Faculty of Law</a>
        </div>
        <div>
            <h4>Get in Touch</h4>
            <div class="footer-contact-item"><i class="fas fa-map-marker-alt"></i> Bamenda, Cameroon</div>
            <div class="footer-contact-item"><i class="fas fa-phone"></i> +237 233 321 456</div>
            <div class="footer-contact-item"><i class="fas fa-envelope"></i> info@catuc.org</div>
            <div class="footer-contact-item"><i class="fas fa-globe"></i> www.catuc.org</div>
        </div>
    </div>
    <div class="footer-bottom">
        <span>&copy; 2026 <strong>CATUC</strong> — All rights reserved</span>
        <div class="footer-bottom-links">
            <a href="#">Privacy Policy</a>
            <a href="#">Terms of Service</a>
        </div>
    </div>
</footer>

<!-- ===== SCRIPTS ===== -->
<script>
const mobileToggle = document.getElementById('mobileToggle');
const mobileOverlay = document.getElementById('mobileOverlay');
const navLinks = document.getElementById('navLinks');

mobileToggle.addEventListener('click', () => {
    navLinks.classList.toggle('open');
    mobileOverlay.classList.toggle('active');
});

mobileOverlay.addEventListener('click', () => {
    navLinks.classList.remove('open');
    mobileOverlay.classList.remove('active');
});

document.querySelectorAll('.nav-link').forEach(link => {
    link.addEventListener('click', () => {
        if (window.innerWidth <= 768) {
            navLinks.classList.remove('open');
            mobileOverlay.classList.remove('active');
        }
    });
});

window.addEventListener('scroll', function() {
    document.getElementById('navbar').classList.toggle('scrolled', window.scrollY > 30);
});

function switchTab(tab) {
    document.querySelectorAll('.form-tab').forEach(t => t.classList.remove('active'));
    document.querySelector('.form-tab[data-tab="' + tab + '"]')?.classList.add('active');
    document.getElementById('loginForm').style.display = tab === 'login' ? 'block' : 'none';
    document.getElementById('registerForm').style.display = tab === 'register' ? 'block' : 'none';
    document.getElementById('forgotForm').style.display = tab === 'forgot' ? 'block' : 'none';
    document.getElementById('formAlert').style.display = 'none';

    const h3 = document.querySelector('.hero-card-header h3');
    const p = document.querySelector('.hero-card-header p');
    if (tab === 'login') { h3.textContent = 'Welcome Back'; p.textContent = 'Sign in to your account'; }
    else if (tab === 'register') { h3.textContent = 'Create Account'; p.textContent = 'Join the CATUC community today'; }
    else { h3.textContent = 'Forgot Password'; p.textContent = 'Reset your password to regain access'; }
}

if (window.location.hash === '#register') switchTab('register');
<?php if ($regError): ?>switchTab('register');<?php endif; ?>
<?php if ($resetError || $resetSuccess): ?>switchTab('forgot');<?php endif; ?>

function togglePass(id, btn) {
    const inp = document.getElementById(id);
    const icon = btn.querySelector('i');
    inp.type = inp.type === 'password' ? 'text' : 'password';
    icon.className = inp.type === 'password' ? 'fas fa-eye' : 'fas fa-eye-slash';
}

const revealObserver = new IntersectionObserver((entries) => {
    entries.forEach(e => { if (e.isIntersecting) e.target.classList.add('visible'); });
}, { threshold: 0.1 });

document.querySelectorAll('.reveal').forEach(el => revealObserver.observe(el));

<?php if (isset($_SESSION['error'])): ?>
document.getElementById('formAlert').className = 'form-alert error';
document.getElementById('formAlert').textContent = '<?php echo addslashes($_SESSION['error']); ?>';
<?php if (strpos($_SESSION['error'], 'activated') !== false): ?>
switchTab('register');
<?php endif; ?>
<?php unset($_SESSION['error']); ?>
<?php endif; ?>
<?php if (isset($_SESSION['success'])): ?>
document.getElementById('formAlert').className = 'form-alert success';
document.getElementById('formAlert').textContent = '<?php echo addslashes($_SESSION['success']); ?>';
<?php unset($_SESSION['success']); ?>
<?php endif; ?>
</script>
<?php if (($_SESSION['role'] ?? '') === 'student'): ?>
<script src="assets/js/android-app-handoff.js"></script>
<?php endif; ?>

</body>
</html>
