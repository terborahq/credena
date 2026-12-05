CREATE TABLE IF NOT EXISTS monitored_domain_details (
    source VARCHAR(16) NOT NULL,
    domain VARCHAR(253) NOT NULL,
    tld VARCHAR(63),
    registrar_iana_id BIGINT,
    status VARCHAR(255),
    PRIMARY KEY (source, domain),
    FOREIGN KEY (source, domain) REFERENCES monitored_domains(source, domain) ON DELETE CASCADE,
    CHECK (registrar_iana_id IS NULL OR registrar_iana_id > 0)
) /*! ENGINE=InnoDB */;
