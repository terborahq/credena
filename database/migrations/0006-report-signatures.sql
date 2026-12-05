CREATE TABLE IF NOT EXISTS user_report_profiles (
    user_id INTEGER /*! UNSIGNED */ PRIMARY KEY,
    registrar_iana_id BIGINT CHECK (registrar_iana_id > 0),
    signature_name VARCHAR(80),
    signature_role VARCHAR(100),
    signature_contact VARCHAR(120),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) /*! ENGINE=InnoDB */;

CREATE TABLE IF NOT EXISTS report_archive_annotations (
    archive_id CHAR(32) PRIMARY KEY,
    registrar_iana_id BIGINT,
    signature_name VARCHAR(80),
    signature_role VARCHAR(100),
    signature_contact VARCHAR(120),
    period_note VARCHAR(500),
    FOREIGN KEY (archive_id) REFERENCES report_archive(id)
) /*! ENGINE=InnoDB */;
