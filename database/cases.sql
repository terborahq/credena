CREATE TABLE abuse_cases (
    id {{id}},
    reference VARCHAR(15) NOT NULL UNIQUE,
    category VARCHAR(32) NOT NULL CHECK (category IN ('phishing','malware','botnet','pharming','spam_vector','other')),
    priority VARCHAR(12) NOT NULL CHECK (priority IN ('low','normal','high','critical')),
    status VARCHAR(12) NOT NULL CHECK (status IN ('open','pending','closed')),
    source VARCHAR(12) NOT NULL CHECK (source IN ('manual','monitoring')),
    intake_key VARCHAR(190) UNIQUE,
    opened_by {{user_id}} NULL REFERENCES users(id),
    assigned_to {{user_id}} NULL REFERENCES users(id),
    note TEXT NOT NULL,
    shared_summary TEXT,
    discovered_at BIGINT NOT NULL,
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    edit_version BIGINT NOT NULL DEFAULT 1,
    closed_at BIGINT
);
CREATE INDEX idx_cases_queue ON abuse_cases (status, priority, updated_at);
CREATE INDEX idx_cases_discovered ON abuse_cases (discovered_at);
CREATE INDEX idx_cases_assignee ON abuse_cases (assigned_to);

CREATE TABLE case_domains (
    id {{id}},
    case_id {{foreign_id}} NOT NULL REFERENCES abuse_cases(id),
    domain VARCHAR(253) NOT NULL,
    tld VARCHAR(63) NOT NULL,
    disposition VARCHAR(16) NOT NULL DEFAULT 'suspected'
        CHECK (disposition IN ('suspected','confirmed','mitigated','false_positive')),
    UNIQUE (case_id, domain),
    UNIQUE (case_id, id)
);
CREATE INDEX idx_case_domains_tld ON case_domains (tld, case_id);
CREATE INDEX idx_case_domains_domain ON case_domains (domain);

CREATE TABLE domain_snapshots (
    id {{id}},
    case_domain_id {{foreign_id}} NOT NULL REFERENCES case_domains(id),
    captured_at BIGINT NOT NULL,
    registrar VARCHAR(255),
    contact_email VARCHAR(254),
    hosting_provider VARCHAR(255),
    dns_records {{evidence_text}},
    ip_details {{evidence_text}},
    domain_statuses {{evidence_text}},
    registration_dates {{evidence_text}},
    registration_source VARCHAR(12) CHECK (registration_source IN ('whois','rdap','other')),
    captured_by {{user_id}} NULL REFERENCES users(id)
);
CREATE INDEX idx_snapshots_capture ON domain_snapshots (case_domain_id, captured_at);

CREATE TABLE monitoring_runs (
    id {{id}},
    run_key VARCHAR(190) NOT NULL UNIQUE,
    source_name VARCHAR(190) NOT NULL,
    scope_name VARCHAR(190) NOT NULL,
    status VARCHAR(12) NOT NULL CHECK (status IN ('running','completed','partial','failed')),
    started_at BIGINT NOT NULL,
    finished_at BIGINT,
    domains_reviewed BIGINT NOT NULL DEFAULT 0 CHECK (domains_reviewed >= 0),
    domains_failed BIGINT NOT NULL DEFAULT 0 CHECK (domains_failed >= 0),
    details TEXT
);
CREATE INDEX idx_monitoring_runs_finished ON monitoring_runs (finished_at, status);

CREATE TABLE domain_detections (
    id {{id}},
    case_domain_id {{foreign_id}} NOT NULL REFERENCES case_domains(id),
    run_id {{foreign_id}} NULL REFERENCES monitoring_runs(id),
    source_name VARCHAR(190) NOT NULL,
    source_reference VARCHAR(255),
    first_seen_at BIGINT NOT NULL,
    last_seen_at BIGINT NOT NULL,
    cleared_at BIGINT,
    note TEXT,
    CHECK (last_seen_at >= first_seen_at),
    CHECK (cleared_at IS NULL OR cleared_at >= last_seen_at)
);
CREATE INDEX idx_domain_detections_seen ON domain_detections (case_domain_id, first_seen_at);
CREATE INDEX idx_domain_detections_run ON domain_detections (run_id);

CREATE TABLE case_shares (
    id {{id}},
    case_id {{foreign_id}} NOT NULL REFERENCES abuse_cases(id),
    label VARCHAR(120) NOT NULL,
    token_hash CHAR(64) NOT NULL UNIQUE,
    created_by {{user_id}} NOT NULL REFERENCES users(id),
    created_at BIGINT NOT NULL,
    expires_at BIGINT NOT NULL,
    revoked_at BIGINT,
    last_reply_at BIGINT,
    UNIQUE (case_id, id)
);
CREATE INDEX idx_case_shares_case ON case_shares (case_id, created_at);

CREATE TABLE case_messages (
    id {{id}},
    case_id {{foreign_id}} NOT NULL REFERENCES abuse_cases(id),
    share_id {{foreign_id}},
    author_id {{user_id}} NULL REFERENCES users(id),
    guest_name VARCHAR(120),
    body TEXT NOT NULL,
    created_at BIGINT NOT NULL,
    FOREIGN KEY (case_id, share_id) REFERENCES case_shares(case_id, id),
    CHECK ((author_id IS NOT NULL AND guest_name IS NULL)
        OR (author_id IS NULL AND guest_name IS NOT NULL AND share_id IS NOT NULL))
);
CREATE INDEX idx_messages_thread ON case_messages (case_id, share_id, id);

CREATE TABLE case_events (
    id {{id}},
    case_id {{foreign_id}} NOT NULL REFERENCES abuse_cases(id),
    domain_id {{foreign_id}},
    actor_id {{user_id}} NULL REFERENCES users(id),
    event_type VARCHAR(32) NOT NULL,
    action_type VARCHAR(40),
    outcome VARCHAR(20),
    detail TEXT NOT NULL,
    occurred_at BIGINT NOT NULL,
    recorded_at BIGINT NOT NULL,
    FOREIGN KEY (case_id, domain_id) REFERENCES case_domains(case_id, id),
    CHECK (event_type <> 'action' OR (action_type IS NOT NULL AND outcome IS NOT NULL))
);
CREATE INDEX idx_events_timeline ON case_events (case_id, occurred_at, id);
CREATE INDEX idx_events_actions ON case_events (event_type, occurred_at, action_type);
