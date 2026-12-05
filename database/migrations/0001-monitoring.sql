CREATE TABLE IF NOT EXISTS monitored_domains (
    source VARCHAR(16) NOT NULL CHECK (source IN ('registrar_csv','registrar_api','registry_czds')),
    domain VARCHAR(253) NOT NULL,
    PRIMARY KEY (source, domain)
) /*! ENGINE=InnoDB */;

CREATE TABLE IF NOT EXISTS monitoring_settings (
    id INTEGER PRIMARY KEY CHECK (id = 1),
    source VARCHAR(16) CHECK (source IN ('registrar_csv','registrar_api','registry_czds')),
    registry_tlds TEXT,
    csv_imported_at BIGINT,
    revision BIGINT NOT NULL DEFAULT 0
) /*! ENGINE=InnoDB */;

INSERT INTO monitoring_settings (id)
    SELECT 1 WHERE NOT EXISTS (SELECT 1 FROM monitoring_settings WHERE id = 1);

CREATE TABLE IF NOT EXISTS monitoring_evidence (
    observation_key CHAR(64) PRIMARY KEY,
    detection_id BIGINT /*! UNSIGNED */ NOT NULL UNIQUE,
    observed_url TEXT,
    FOREIGN KEY (detection_id) REFERENCES domain_detections(id)
) /*! ENGINE=InnoDB */;
