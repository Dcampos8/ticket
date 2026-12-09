CREATE TABLE IF NOT EXISTS hostinger_limpieza_automatica (
    buzon_id VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    activa TINYINT(1) NOT NULL DEFAULT 0,
    modo ENUM('intervalo', 'ocupacion') NOT NULL,
    valor SMALLINT UNSIGNED NOT NULL,
    configurada_en BIGINT UNSIGNED NOT NULL,
    ultima_revision BIGINT UNSIGNED DEFAULT NULL,
    PRIMARY KEY (buzon_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
