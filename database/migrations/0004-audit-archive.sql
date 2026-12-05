CREATE TABLE IF NOT EXISTS monitoring_observations (
    run_id BIGINT /*! UNSIGNED */ NOT NULL,
    detection_id BIGINT /*! UNSIGNED */ NOT NULL,
    observed_at BIGINT NOT NULL,
    PRIMARY KEY (detection_id, observed_at, run_id),
    UNIQUE (run_id, detection_id),
    FOREIGN KEY (run_id) REFERENCES monitoring_runs(id),
    FOREIGN KEY (detection_id) REFERENCES domain_detections(id)
) /*! ENGINE=InnoDB */;

CREATE TABLE IF NOT EXISTS report_archive (
    id CHAR(32) PRIMARY KEY,
    tld VARCHAR(63) NOT NULL,
    period_from BIGINT NOT NULL,
    period_until BIGINT NOT NULL,
    version INTEGER NOT NULL,
    issued_at BIGINT NOT NULL,
    issuer VARCHAR(190) NOT NULL,
    supersedes_id CHAR(32),
    correction_reason VARCHAR(500),
    finding_count BIGINT NOT NULL,
    sighting_count BIGINT NOT NULL,
    observation_count BIGINT NOT NULL,
    pdf_sha256 CHAR(64) NOT NULL,
    csv_sha256 CHAR(64) NOT NULL,
    UNIQUE (tld, period_from, period_until, version),
    UNIQUE (supersedes_id),
    FOREIGN KEY (supersedes_id) REFERENCES report_archive(id),
    CHECK (period_until > period_from AND version > 0)
) /*! ENGINE=InnoDB */;

CREATE TABLE IF NOT EXISTS report_archive_artifacts (
    archive_id CHAR(32) NOT NULL,
    format VARCHAR(3) NOT NULL,
    part INTEGER NOT NULL,
    payload {{evidence_text}} NOT NULL,
    PRIMARY KEY (archive_id, format, part),
    FOREIGN KEY (archive_id) REFERENCES report_archive(id),
    CHECK (format IN ('pdf', 'csv'))
) /*! ENGINE=InnoDB */;
