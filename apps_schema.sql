-- Database schema for dynamic App Store management

CREATE TABLE IF NOT EXISTS apps (
    app_id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    publisher VARCHAR(255) DEFAULT 'CATUC IT Solutions',
    category VARCHAR(100) NOT NULL,
    description TEXT,
    rating DECIMAL(3, 1) DEFAULT 0.0,
    reviews_count INT DEFAULT 0,
    downloads_count VARCHAR(50) DEFAULT '0+',
    icon_path VARCHAR(255),
    color_code VARCHAR(7) DEFAULT '#667eea',
    font_awesome_icon VARCHAR(50) DEFAULT 'fas fa-app-store',
    download_url VARCHAR(555),
    is_published TINYINT(1) DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS app_screenshots (
    screenshot_id INT AUTO_INCREMENT PRIMARY KEY,
    app_id INT NOT NULL,
    file_path VARCHAR(255) NOT NULL,
    display_order INT DEFAULT 0,
    FOREIGN KEY (app_id) REFERENCES apps(app_id) ON DELETE CASCADE
);
