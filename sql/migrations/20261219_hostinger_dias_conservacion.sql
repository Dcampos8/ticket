-- Conserva la regla anterior (hoy y los dos días previos) para los buzones existentes.
SET @sql_dias_conservacion = IF(
    EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'hostinger_limpieza_automatica'
          AND COLUMN_NAME = 'dias_conservacion'
    ),
    'SELECT 1',
    'ALTER TABLE hostinger_limpieza_automatica ADD COLUMN dias_conservacion SMALLINT UNSIGNED NOT NULL DEFAULT 3'
);
PREPARE dias_conservacion FROM @sql_dias_conservacion;
EXECUTE dias_conservacion;
DEALLOCATE PREPARE dias_conservacion;
