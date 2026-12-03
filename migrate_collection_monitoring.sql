USE talusan_waste;

ALTER TABLE schedules
  ADD COLUMN IF NOT EXISTS coverage_area VARCHAR(100) NOT NULL DEFAULT 'Barangay-wide' AFTER waste_types,
  ADD COLUMN IF NOT EXISTS operational_status ENUM('Scheduled','Completed','Postponed','Missed') NOT NULL DEFAULT 'Scheduled' AFTER coverage_area,
  ADD COLUMN IF NOT EXISTS postponed_reason VARCHAR(255) NOT NULL DEFAULT '' AFTER operational_status,
  ADD COLUMN IF NOT EXISTS rescheduled_date DATE NULL AFTER postponed_reason;

CREATE TABLE IF NOT EXISTS collection_feedback (
  feedback_id INT AUTO_INCREMENT PRIMARY KEY,
  schedule_id INT NOT NULL,
  resident_id INT NULL,
  sitio VARCHAR(100) NOT NULL,
  rating TINYINT UNSIGNED NOT NULL,
  satisfaction ENUM('Positive','Neutral','Negative') NOT NULL,
  concern_category VARCHAR(100) NOT NULL DEFAULT '',
  comments TEXT NOT NULL,
  submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (schedule_id) REFERENCES schedules(schedule_id) ON DELETE CASCADE,
  FOREIGN KEY (resident_id) REFERENCES residents(resident_id) ON DELETE SET NULL,
  INDEX idx_feedback_schedule (schedule_id),
  INDEX idx_feedback_submitted (submitted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

UPDATE schedules
SET operational_status = CASE WHEN status='Done' THEN 'Completed' ELSE 'Scheduled' END;
