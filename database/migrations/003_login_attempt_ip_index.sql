-- Add IP-wide throttle index for databases where 002 already ran.
SET @hogcare_idx_exists = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'login_attempts' AND INDEX_NAME = 'idx_login_attempt_ip');
SET @hogcare_idx_sql = IF(@hogcare_idx_exists = 0, 'ALTER TABLE login_attempts ADD INDEX idx_login_attempt_ip (ip_hash, success, created_at)', 'SELECT 1');
PREPARE hogcare_idx_stmt FROM @hogcare_idx_sql;
EXECUTE hogcare_idx_stmt;
DEALLOCATE PREPARE hogcare_idx_stmt;
