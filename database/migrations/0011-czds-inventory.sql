CREATE TABLE IF NOT EXISTS monitoring_czds (
    id INTEGER PRIMARY KEY CHECK (id = 1),
    email VARCHAR(249) NOT NULL,
    password_ciphertext TEXT NOT NULL
) /*! ENGINE=InnoDB */;

CREATE TABLE IF NOT EXISTS monitoring_zone_cache (
    source_name VARCHAR(16) PRIMARY KEY,
    cache_id CHAR(32) NOT NULL,
    fingerprint CHAR(64) NOT NULL,
    refreshed_at BIGINT NOT NULL,
    refresh_pending INTEGER NOT NULL DEFAULT 0
) /*! ENGINE=InnoDB */;
