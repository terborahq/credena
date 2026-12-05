CREATE TABLE IF NOT EXISTS case_authority_reviews (
    case_id BIGINT /*! UNSIGNED */ PRIMARY KEY,
    received_at BIGINT NOT NULL,
    FOREIGN KEY (case_id) REFERENCES abuse_cases(id)
) /*! ENGINE=InnoDB */;
