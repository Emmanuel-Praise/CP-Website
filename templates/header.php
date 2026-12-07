<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $title ?? 'University Management System'; ?></title>
    <link rel="icon" type="image/webp" href="../assets/images/CATUC_LOGO.webp">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/<?php echo $css_file ?? 'index.css'; ?>?v=<?php echo time(); ?>">
    <?php echo $extra_css ?? ''; ?>
</head>
<body>
    <button class="menu-toggle" id="menuToggle" aria-label="Toggle menu">
        <i class="fas fa-bars"></i>
    </button>
    <script>
    function toggleSidebar() {
        var sb = document.getElementById('sidebar');
        var ov = document.getElementById('sidebarOverlay');
        var btn = document.getElementById('menuToggle');
        var open = sb ? sb.classList.toggle('active') : false;
        if (sb) sb.style.transform = open ? 'translateX(0)' : '';
        if (ov) ov.classList.toggle('active');
        if (btn) btn.innerHTML = open ? '<i class="fas fa-times"></i>' : '<i class="fas fa-bars"></i>';
    }
    document.addEventListener('DOMContentLoaded', function() {
        var toggleBtn = document.getElementById('menuToggle');
        if (toggleBtn) toggleBtn.addEventListener('click', toggleSidebar);

        var closeBtn = document.getElementById('sidebarClose');
        if (closeBtn) closeBtn.addEventListener('click', toggleSidebar);

        var overlay = document.getElementById('sidebarOverlay');
        if (overlay) overlay.addEventListener('click', toggleSidebar);

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                var sb = document.getElementById('sidebar');
                if (sb && sb.classList.contains('active')) toggleSidebar();
            }
        });
    });
    </script>
    <?php
    // One-time push opt-in popup flag, set at login and consumed here.
    if (!empty($_SESSION['push_prompt'])) {
        unset($_SESSION['push_prompt']);
        echo '<script>window.CATUC_PUSH_PROMPT = true;</script>';
    }
    ?>
    <script src="../assets/js/push.js?v=13"></script>
