-- Getrennte, bestätigte Alarmzustände. health_checks behält jede Rohmessung.
CREATE TABLE IF NOT EXISTS health_alert_states (
    customer_id INT NOT NULL,
    component ENUM('cms', 'frontend') NOT NULL,
    confirmed ENUM('healthy', 'problem') NULL,
    pending_since DATETIME NULL,
    incident_started_at DATETIME NULL,
    PRIMARY KEY (customer_id, component),
    CONSTRAINT fk_health_alert_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
