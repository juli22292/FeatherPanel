-- Panels that report to the panel their activation keys are issued from (empty on every other panel).
CREATE TABLE IF NOT EXISTS featherpanel_license_panels (
    installation_id CHAR(22) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    kid VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    label VARCHAR(80) NULL,
    expires_at BIGINT NULL COMMENT 'Unix time from the reported key',
    version VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'running' COMMENT 'running, failed or official',
    first_seen_at BIGINT NOT NULL,
    last_seen_at BIGINT NOT NULL,
    notice_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
    notice_reason VARCHAR(500) NULL,
    notice_at BIGINT NULL,
    notice_seen_at BIGINT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS featherpanel_license_panel_ips (
    installation_id CHAR(22) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    ip VARCHAR(45) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    first_seen_at BIGINT NOT NULL,
    last_seen_at BIGINT NOT NULL,
    PRIMARY KEY (installation_id, ip),
    KEY license_panel_ips_last_seen (last_seen_at),
    CONSTRAINT license_panel_ips_panel_fk FOREIGN KEY (installation_id)
        REFERENCES featherpanel_license_panels (installation_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Issued keys, so that a renewed key reaches its panel with the next report.
CREATE TABLE IF NOT EXISTS featherpanel_license_keys (
    kid CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    token TEXT NULL COMMENT 'Encrypted; missing for keys issued before v1.6.2.2',
    note VARCHAR(500) NOT NULL DEFAULT ''
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
