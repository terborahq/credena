CREATE TABLE IF NOT EXISTS case_action_details (
    event_id BIGINT /*! UNSIGNED */ PRIMARY KEY,
    evidence_status VARCHAR(20),
    actionable_at BIGINT,
    decision VARCHAR(24),
    collateral TEXT,
    evidence TEXT,
    registrar VARCHAR(190),
    delivery_status VARCHAR(20),
    follow_up_at BIGINT,
    related_event_id BIGINT /*! UNSIGNED */,
    verification VARCHAR(20),
    FOREIGN KEY (event_id) REFERENCES case_events(id),
    FOREIGN KEY (related_event_id) REFERENCES case_events(id)
) /*! ENGINE=InnoDB */;
