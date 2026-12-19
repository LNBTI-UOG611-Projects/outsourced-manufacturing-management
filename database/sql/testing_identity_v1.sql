-- Historical local testing overlay. Retained for provenance only.
-- Fresh installations and upgrades now use the versioned shared identity migration
-- through php artisan iomdms:database. Do not apply this file to shared databases.

DO $$
BEGIN
    IF current_database() NOT IN ('iomdms_test', 'iomdms_vismal_demo') THEN
        RAISE EXCEPTION 'Testing identity schema requires an authorized testing database';
    END IF;
END
$$;

ALTER TABLE iomdms.system_users
    ALTER COLUMN email_verified_at TYPE TIMESTAMPTZ USING email_verified_at AT TIME ZONE 'UTC',
    ADD COLUMN password_set_at TIMESTAMPTZ,
    ALTER COLUMN account_status SET DEFAULT 'active';

ALTER TABLE iomdms.company_staff
    DROP COLUMN status RESTRICT,
    ADD COLUMN onboarding_status VARCHAR(40) NOT NULL DEFAULT 'pending',
    ADD COLUMN onboarding_completed_at TIMESTAMPTZ,
    ADD CONSTRAINT ck_company_staff_onboarding_status
        CHECK (onboarding_status IN ('pending', 'completed')),
    ADD CONSTRAINT ck_company_staff_onboarding_completion
        CHECK ((onboarding_status = 'pending' AND onboarding_completed_at IS NULL)
            OR (onboarding_status = 'completed' AND onboarding_completed_at IS NOT NULL));

ALTER TABLE iomdms.delivery_staff
    ADD COLUMN zone_id UUID NOT NULL,
    ADD CONSTRAINT fk_delivery_staff_zone
        FOREIGN KEY (zone_id) REFERENCES iomdms.zones (zone_id) ON DELETE RESTRICT;

CREATE INDEX idx_delivery_staff_zone_id ON iomdms.delivery_staff (zone_id);

CREATE SEQUENCE iomdms.manager_employee_code_seq START WITH 1;
CREATE SEQUENCE iomdms.supervisor_employee_code_seq START WITH 1;
CREATE SEQUENCE iomdms.worker_employee_code_seq START WITH 1;
CREATE SEQUENCE iomdms.driver_employee_code_seq START WITH 1;
