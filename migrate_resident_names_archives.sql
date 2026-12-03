USE talusan_waste;

ALTER TABLE residents
  ADD COLUMN IF NOT EXISTS first_name VARCHAR(50) NULL AFTER name,
  ADD COLUMN IF NOT EXISTS middle_name VARCHAR(50) NULL AFTER first_name,
  ADD COLUMN IF NOT EXISTS last_name VARCHAR(50) NULL AFTER middle_name;

UPDATE residents
SET
  first_name = CASE WHEN NULLIF(TRIM(first_name),'') IS NULL THEN TRIM(SUBSTRING_INDEX(name, ' ', 1)) ELSE first_name END,
  last_name = CASE WHEN NULLIF(TRIM(last_name),'') IS NULL THEN TRIM(SUBSTRING_INDEX(name, ' ', -1)) ELSE last_name END,
  middle_name = CASE
    WHEN NULLIF(TRIM(middle_name),'') IS NULL AND CHAR_LENGTH(TRIM(name)) - CHAR_LENGTH(REPLACE(TRIM(name), ' ', '')) >= 2
      THEN TRIM(SUBSTRING(name, LOCATE(' ', name) + 1, CHAR_LENGTH(name) - LOCATE(' ', name) - LOCATE(' ', REVERSE(name))))
    ELSE middle_name
  END
WHERE first_name IS NULL OR middle_name IS NULL OR last_name IS NULL;

UPDATE residents
SET first_name = 'Resident', last_name = 'Unverified'
WHERE NULLIF(TRIM(first_name),'') IS NULL OR NULLIF(TRIM(last_name),'') IS NULL;

ALTER TABLE residents
  MODIFY first_name VARCHAR(50) NOT NULL,
  MODIFY middle_name VARCHAR(50) NOT NULL DEFAULT '',
  MODIFY last_name VARCHAR(50) NOT NULL,
  ADD INDEX IF NOT EXISTS idx_resident_first_name (first_name),
  ADD INDEX IF NOT EXISTS idx_resident_last_name (last_name);
