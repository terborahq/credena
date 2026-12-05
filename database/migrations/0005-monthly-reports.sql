CREATE TABLE IF NOT EXISTS monthly_report_deliveries (
    period_from BIGINT NOT NULL,
    user_id INTEGER /*! UNSIGNED */ NOT NULL,
    scope VARCHAR(12) NOT NULL CHECK (scope IN ('workspace', 'assigned')),
    sent_at BIGINT NOT NULL,
    archive_id CHAR(32),
    PRIMARY KEY (period_from, user_id, scope),
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (archive_id) REFERENCES report_archive(id)
) /*! ENGINE=InnoDB */;
