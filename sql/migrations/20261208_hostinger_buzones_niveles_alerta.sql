CREATE TABLE IF NOT EXISTS hostinger_buzones_alertas (
    buzon_id VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    nivel_notificado BIGINT UNSIGNED NOT NULL DEFAULT 70,
    PRIMARY KEY (buzon_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Actualiza las instalaciones que ya tenían la tabla de alertas original.
SET @sql_niveles_buzones = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'hostinger_buzones_alertas'
          AND COLUMN_NAME = 'nivel_notificado'
    ),
    'SELECT 1',
    'ALTER TABLE hostinger_buzones_alertas ADD COLUMN nivel_notificado BIGINT UNSIGNED NOT NULL DEFAULT 70'
);
PREPARE niveles_buzones FROM @sql_niveles_buzones;
EXECUTE niveles_buzones;
DEALLOCATE PREPARE niveles_buzones;
