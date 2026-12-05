CREATE TABLE IF NOT EXISTS monitoring_axfr (
    id INTEGER PRIMARY KEY CHECK (id = 1),
    server_ip VARCHAR(45) NOT NULL,
    zones TEXT NOT NULL,
    fingerprint CHAR(64) NOT NULL,
    refreshed_at BIGINT NOT NULL
) /*! ENGINE=InnoDB */;

CREATE TABLE IF NOT EXISTS monitoring_axfr_domains (
    domain VARCHAR(253) PRIMARY KEY,
    tld VARCHAR(63) NOT NULL
) /*! ENGINE=InnoDB */;
