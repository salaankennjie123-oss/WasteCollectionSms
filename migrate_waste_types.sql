-- Run ONCE on an existing talusan_waste database. Your residents and schedules are kept.
USE talusan_waste;

-- Waste types for each schedule (existing schedules show as "General waste" until you edit them).
ALTER TABLE schedules ADD COLUMN waste_types VARCHAR(255) NOT NULL DEFAULT '' AFTER notes;

-- Area filtering is gone: SMS goes to every resident.
ALTER TABLE schedules DROP COLUMN coverage_area;
