CREATE TABLE IF NOT EXISTS hostinger_buzones_responsables (
    buzon_id VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    usuarios_json LONGTEXT NOT NULL,
    PRIMARY KEY (buzon_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
