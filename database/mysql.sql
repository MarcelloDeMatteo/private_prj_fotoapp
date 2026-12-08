CREATE TABLE IF NOT EXISTS users (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(191) COLLATE utf8mb4_bin NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role VARCHAR(16) NOT NULL DEFAULT 'user',
    active TINYINT NOT NULL DEFAULT 1,
    created_at VARCHAR(40) NOT NULL,
    updated_at VARCHAR(40) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS manifests (
    manifest_id VARCHAR(191) NOT NULL PRIMARY KEY,
    order_number VARCHAR(255) NOT NULL,
    category_code VARCHAR(191) NOT NULL,
    category_label VARCHAR(255) NOT NULL,
    username VARCHAR(191) NOT NULL,
    user_id BIGINT NOT NULL,
    created_at VARCHAR(40) NOT NULL,
    updated_at VARCHAR(40) NOT NULL,
    sort_timestamp VARCHAR(40) NOT NULL,
    search_blob TEXT NOT NULL,
    photos_count INT UNSIGNED NOT NULL,
    payload LONGTEXT NOT NULL,
    INDEX idx_manifest_group (order_number(100), category_code, user_id),
    INDEX idx_manifest_user_time (user_id, sort_timestamp),
    INDEX idx_manifest_time (sort_timestamp)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
