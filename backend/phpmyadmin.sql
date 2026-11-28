CREATE DATABASE IF NOT EXISTS layerai_studio CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE layerai_studio;

CREATE TABLE IF NOT EXISTS projects (
    id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    data_json JSON NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    KEY projects_updated_at_idx (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
