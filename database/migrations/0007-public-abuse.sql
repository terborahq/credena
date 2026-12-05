CREATE TABLE IF NOT EXISTS public_abuse_reports (
    case_id BIGINT /*! UNSIGNED */ PRIMARY KEY,
    reporter_email VARCHAR(249) NOT NULL,
    operator_name VARCHAR(190) NOT NULL,
    submitted_at BIGINT NOT NULL,
    reported_domains TEXT NOT NULL,
    reported_category VARCHAR(32) NOT NULL,
    evidence TEXT NOT NULL,
    FOREIGN KEY (case_id) REFERENCES abuse_cases(id)
) /*! ENGINE=InnoDB */;

CREATE TABLE IF NOT EXISTS public_abuse_limits (
    expires_at BIGINT NOT NULL,
    bucket CHAR(64) NOT NULL,
    attempts INTEGER NOT NULL,
    PRIMARY KEY (expires_at, bucket)
) /*! ENGINE=InnoDB */;
