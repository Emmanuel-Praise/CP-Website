<?php
/**
 * Router for PHP built-in development server.
 * Mimics the .htaccess rewrite rules so extensionless URLs work locally.
 *
 * Usage: php -S localhost:8000 router.php
 */

$uri  = $_SERVER['REQUEST_URI'];
$path = parse_url($uri, PHP_URL_PATH);

// Match production's canonical extensionless URLs for safe page requests.
if (preg_match('/\.php$/i', $path) && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    $query = parse_url($uri, PHP_URL_QUERY);
    header('Location: ' . substr($path, 0, -4) . ($query !== null && $query !== '' ? '?' . $query : ''), true, 301);
    return true;
}

/**
 * Require a PHP file with correct CWD so relative paths (../, ./) resolve properly.
 */
function load($file) {
    chdir(dirname($file));
    require $file;
}

$DOCROOT = __DIR__;

// 1. Serve existing static files (CSS, JS, images, etc.) directly
if ($path !== '/' && file_exists($DOCROOT . $path)) {
    return false;
}

// 2. Map / → index.php (if no index file exists)
if ($path === '/' || $path === '/index') {
    load($DOCROOT . '/index.php');
    return true;
}

// 3. Map /login — POST → login.php (handler), GET → index.php (login page)
if ($path === '/login') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        load($DOCROOT . '/login.php');
    } else {
        load($DOCROOT . '/index.php');
    }
    return true;
}

// 4. Map /logout → logout.php
if ($path === '/logout') {
    load($DOCROOT . '/logout.php');
    return true;
}

// 5. Map /developer/login → developer/login.php
if ($path === '/developer/login') {
    load($DOCROOT . '/developer/login.php');
    return true;
}

// 6. For any extensionless path, try appending .php
$phpFile = $DOCROOT . $path . '.php';
if (file_exists($phpFile)) {
    load($phpFile);
    return true;
}

// 7. Nothing matched — let PHP built-in server handle 404
return false;
