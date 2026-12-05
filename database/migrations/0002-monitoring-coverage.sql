CREATE TABLE IF NOT EXISTS monitoring_inventory_snapshots (
    revision BIGINT NOT NULL,
    tld VARCHAR(63) NOT NULL,
    domains {{evidence_text}} NOT NULL,
    PRIMARY KEY (revision, tld)
) /*! ENGINE=InnoDB */;

CREATE TABLE IF NOT EXISTS monitoring_run_coverage (
    run_id BIGINT /*! UNSIGNED */ NOT NULL,
    tld VARCHAR(63) NOT NULL,
    revision BIGINT NOT NULL,
    inventory_size BIGINT NOT NULL,
    reviewed BIGINT NOT NULL,
    failed BIGINT NOT NULL,
    partial_checks {{evidence_text}},
    PRIMARY KEY (run_id, tld),
    FOREIGN KEY (run_id) REFERENCES monitoring_runs(id),
    FOREIGN KEY (revision, tld) REFERENCES monitoring_inventory_snapshots(revision, tld),
    CHECK (reviewed >= 0 AND failed >= 0 AND reviewed + failed <= inventory_size)
) /*! ENGINE=InnoDB */;
