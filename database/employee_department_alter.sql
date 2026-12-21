-- Add optional employee department data to the existing job information table.
-- Run against the configured database after confirming the column is not already present.
ALTER TABLE `rise_team_member_job_info`
    ADD COLUMN `department` varchar(100) COLLATE utf8_unicode_ci DEFAULT NULL AFTER `salary_term`;