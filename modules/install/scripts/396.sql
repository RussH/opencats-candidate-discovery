CREATE TABLE IF NOT EXISTS candidate_match_profile (
    candidate_id INT NOT NULL,
    fingerprint CHAR(64) CHARACTER SET ascii NOT NULL,
    primary_attachment_id INT NOT NULL,
    primary_text_hash BINARY(32) NOT NULL,
    secondary_attachment_id INT DEFAULT NULL,
    secondary_text_hash BINARY(32) DEFAULT NULL,
    recent_title VARCHAR(180) NOT NULL DEFAULT '',
    previous_titles TEXT NOT NULL,
    skills TEXT NOT NULL,
    qualifications TEXT NOT NULL,
    sectors TEXT NOT NULL,
    employment TEXT NOT NULL,
    cv_text MEDIUMTEXT NOT NULL,
    evidence MEDIUMTEXT NOT NULL,
    refreshed_at DATETIME NOT NULL,
    PRIMARY KEY (candidate_id),
    KEY idx_candidate_match_primary (primary_attachment_id),
    KEY idx_candidate_match_secondary (secondary_attachment_id),
    CONSTRAINT fk_candidate_match_candidate FOREIGN KEY (candidate_id) REFERENCES candidate (candidate_id) ON DELETE CASCADE,
    CONSTRAINT fk_candidate_match_primary FOREIGN KEY (primary_attachment_id) REFERENCES attachment (attachment_id) ON DELETE CASCADE,
    CONSTRAINT fk_candidate_match_secondary FOREIGN KEY (secondary_attachment_id) REFERENCES attachment (attachment_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS postcode_coordinates (
    country_code CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    postcode VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    latitude DECIMAL(9,6) NOT NULL,
    longitude DECIMAL(9,6) NOT NULL,
    PRIMARY KEY (country_code, postcode)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
