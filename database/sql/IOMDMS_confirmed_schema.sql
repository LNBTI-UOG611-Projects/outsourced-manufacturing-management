-- Integrated Outsourced Manufacturing and Distribution Management System
-- Readable full-install reference: all 16 versioned migrations, 23 December 2026.
-- REFERENCE ONLY: do not import into existing databases or before migrations.
-- Initialize through iomdms:database using the immutable historical bootstrap.
-- Contains schema only; no rows, credentials, migration records or sequence positions.

BEGIN;

CREATE SCHEMA IF NOT EXISTS iomdms;
CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public;
SET LOCAL search_path TO iomdms, public;

-- SEQUENCES
CREATE SEQUENCE iomdms.driver_employee_code_seq AS BIGINT START WITH 1 INCREMENT BY 1 MINVALUE 1 MAXVALUE 9223372036854775807 NO CYCLE CACHE 1;

CREATE SEQUENCE iomdms.manager_employee_code_seq AS BIGINT START WITH 1 INCREMENT BY 1 MINVALUE 1 MAXVALUE 9223372036854775807 NO CYCLE CACHE 1;

CREATE SEQUENCE iomdms.stock_item_net_no_seq AS BIGINT START WITH 1 INCREMENT BY 1 MINVALUE 1 MAXVALUE 9223372036854775807 NO CYCLE CACHE 1;

CREATE SEQUENCE iomdms.supervisor_employee_code_seq AS BIGINT START WITH 1 INCREMENT BY 1 MINVALUE 1 MAXVALUE 9223372036854775807 NO CYCLE CACHE 1;

CREATE SEQUENCE iomdms.worker_employee_code_seq AS BIGINT START WITH 1 INCREMENT BY 1 MINVALUE 1 MAXVALUE 9223372036854775807 NO CYCLE CACHE 1;

CREATE SEQUENCE public.migrations_id_seq AS INTEGER START WITH 1 INCREMENT BY 1 MINVALUE 1 MAXVALUE 2147483647 NO CYCLE CACHE 1;

-- IOMDMS :: SYSTEM_USERS
CREATE TABLE iomdms.system_users (
    user_id UUID NOT NULL,
    name VARCHAR(160) NOT NULL,
    profile_pic TEXT,
    role VARCHAR(40) NOT NULL,
    email VARCHAR(254) NOT NULL,
    password_hash TEXT NOT NULL,
    account_status VARCHAR(40) DEFAULT 'active'::character varying NOT NULL,
    email_verified_at TIMESTAMPTZ,
    remember_token VARCHAR(100),
    two_factor_secret TEXT,
    two_factor_recovery_codes TEXT,
    two_factor_confirmed_at TIMESTAMP(0) WITHOUT TIME ZONE,
    password_set_at TIMESTAMPTZ,
    CONSTRAINT ck_system_users_account_status
        CHECK (((account_status)::text = ANY ((ARRAY['active'::character varying, 'deactivated'::character varying])::text[]))),
    CONSTRAINT ck_system_users_role
        CHECK (((role)::text = ANY ((ARRAY['admin'::character varying, 'manager'::character varying, 'supervisor'::character varying, 'outside_worker'::character varying, 'delivery_staff'::character varying])::text[]))),
    CONSTRAINT system_users_pkey
        PRIMARY KEY (user_id)
);

-- IOMDMS :: ZONES
CREATE TABLE iomdms.zones (
    zone_id UUID DEFAULT gen_random_uuid() NOT NULL,
    zone_name VARCHAR(160) NOT NULL,
    delivery_day SMALLINT NOT NULL,
    CONSTRAINT ck_zones_1
        CHECK (((delivery_day >= 1) AND (delivery_day <= 7))),
    CONSTRAINT zones_pkey
        PRIMARY KEY (zone_id)
);

-- IOMDMS :: NET_TYPES
CREATE TABLE iomdms.net_types (
    net_type_id UUID DEFAULT gen_random_uuid() NOT NULL,
    type_name VARCHAR(150) NOT NULL,
    unit_mfg_price NUMERIC(12,2) NOT NULL,
    status VARCHAR(20) DEFAULT 'active'::character varying NOT NULL,
    CONSTRAINT ck_net_types_status
        CHECK (((status)::text = ANY ((ARRAY['active'::character varying, 'inactive'::character varying, 'discontinued'::character varying])::text[]))),
    CONSTRAINT ck_net_types_unit_mfg_price
        CHECK ((unit_mfg_price >= (0)::numeric)),
    CONSTRAINT net_types_pkey
        PRIMARY KEY (net_type_id)
);

-- IOMDMS :: EQUIPMENT
CREATE TABLE iomdms.equipment (
    equipment_id UUID DEFAULT gen_random_uuid() NOT NULL,
    equipment_name VARCHAR(160) NOT NULL,
    category VARCHAR(50) NOT NULL,
    available_quantity INTEGER DEFAULT 0 NOT NULL,
    CONSTRAINT ck_equipment_1
        CHECK ((available_quantity >= 0)),
    CONSTRAINT equipment_pkey
        PRIMARY KEY (equipment_id)
);

-- IOMDMS :: NOTIFICATIONS
CREATE TABLE iomdms.notifications (
    notification_id UUID DEFAULT gen_random_uuid() NOT NULL,
    title VARCHAR(200) NOT NULL,
    message TEXT NOT NULL,
    type VARCHAR(50) NOT NULL,
    sender_type VARCHAR(10) NOT NULL,
    sender_user_id UUID,
    reference_type VARCHAR(80),
    reference_id UUID,
    created_at TIMESTAMPTZ DEFAULT now() NOT NULL,
    CONSTRAINT ck_notifications_sender
        CHECK (((((sender_type)::text = 'system'::text) AND (sender_user_id IS NULL)) OR (((sender_type)::text = 'user'::text) AND (sender_user_id IS NOT NULL)))),
    CONSTRAINT fk_notifications_sender
        FOREIGN KEY (sender_user_id) REFERENCES iomdms.system_users(user_id) ON DELETE RESTRICT,
    CONSTRAINT notifications_pkey
        PRIMARY KEY (notification_id)
);

-- IOMDMS :: ADMINS
CREATE TABLE iomdms.admins (
    user_id UUID NOT NULL,
    CONSTRAINT admins_pkey
        PRIMARY KEY (user_id),
    CONSTRAINT fk_admins_1
        FOREIGN KEY (user_id) REFERENCES iomdms.system_users(user_id) ON DELETE CASCADE
);

-- IOMDMS :: COMPANY_STAFF
CREATE TABLE iomdms.company_staff (
    user_id UUID NOT NULL,
    employee_code VARCHAR(40) NOT NULL,
    contact_no VARCHAR(40),
    nic VARCHAR(40),
    description TEXT,
    onboarding_status VARCHAR(40) DEFAULT 'pending'::character varying NOT NULL,
    onboarding_completed_at TIMESTAMPTZ,
    CONSTRAINT ck_company_staff_onboarding_completion
        CHECK (((((onboarding_status)::text = 'pending'::text) AND (onboarding_completed_at IS NULL)) OR (((onboarding_status)::text = 'completed'::text) AND (onboarding_completed_at IS NOT NULL)))),
    CONSTRAINT ck_company_staff_onboarding_status
        CHECK (((onboarding_status)::text = ANY ((ARRAY['pending'::character varying, 'completed'::character varying])::text[]))),
    CONSTRAINT company_staff_nic_key
        UNIQUE (nic),
    CONSTRAINT company_staff_pkey
        PRIMARY KEY (user_id),
    CONSTRAINT fk_company_staff_user
        FOREIGN KEY (user_id) REFERENCES iomdms.system_users(user_id) ON DELETE CASCADE,
    CONSTRAINT uq_company_staff_employee_code
        UNIQUE (employee_code)
);

-- IOMDMS :: ROUTES
CREATE TABLE iomdms.routes (
    route_id UUID DEFAULT gen_random_uuid() NOT NULL,
    zone_id UUID NOT NULL,
    route_name VARCHAR(180) NOT NULL,
    status VARCHAR(40) NOT NULL,
    generated_at TIMESTAMPTZ,
    optimization_status VARCHAR(60) DEFAULT 'not_optimized'::character varying NOT NULL,
    estimated_duration_min INTEGER,
    CONSTRAINT ck_routes_1
        CHECK (((estimated_duration_min IS NULL) OR (estimated_duration_min >= 0))),
    CONSTRAINT ck_routes_optimization_status
        CHECK (((optimization_status)::text = ANY ((ARRAY['optimized'::character varying, 'not_optimized'::character varying])::text[]))),
    CONSTRAINT ck_routes_status
        CHECK (((status)::text = ANY ((ARRAY['proposed'::character varying, 'approved'::character varying, 'cancelled'::character varying])::text[]))),
    CONSTRAINT fk_routes_1
        FOREIGN KEY (zone_id) REFERENCES iomdms.zones(zone_id) ON DELETE RESTRICT,
    CONSTRAINT routes_pkey
        PRIMARY KEY (route_id)
);

-- IOMDMS :: USER_NOTIFICATIONS
CREATE TABLE iomdms.user_notifications (
    user_notification_id UUID DEFAULT gen_random_uuid() NOT NULL,
    notification_id UUID NOT NULL,
    user_id UUID NOT NULL,
    is_read BOOLEAN DEFAULT false NOT NULL,
    read_at TIMESTAMPTZ,
    CONSTRAINT fk_user_notifications_1
        FOREIGN KEY (notification_id) REFERENCES iomdms.notifications(notification_id) ON DELETE CASCADE,
    CONSTRAINT fk_user_notifications_2
        FOREIGN KEY (user_id) REFERENCES iomdms.system_users(user_id) ON DELETE CASCADE,
    CONSTRAINT uq_user_notifications_1
        UNIQUE (notification_id, user_id),
    CONSTRAINT user_notifications_pkey
        PRIMARY KEY (user_notification_id)
);

-- IOMDMS :: AUDIT_LOGS
CREATE TABLE iomdms.audit_logs (
    audit_id UUID DEFAULT gen_random_uuid() NOT NULL,
    actor_user_id UUID,
    action VARCHAR(100) NOT NULL,
    entity_type VARCHAR(80) NOT NULL,
    entity_id UUID,
    old_values JSONB,
    new_values JSONB,
    timestamp TIMESTAMPTZ DEFAULT now() NOT NULL,
    CONSTRAINT audit_logs_pkey
        PRIMARY KEY (audit_id),
    CONSTRAINT fk_audit_logs_1
        FOREIGN KEY (actor_user_id) REFERENCES iomdms.system_users(user_id) ON DELETE RESTRICT
);

-- IOMDMS :: MANAGERS
CREATE TABLE iomdms.managers (
    user_id UUID NOT NULL,
    CONSTRAINT fk_managers_1
        FOREIGN KEY (user_id) REFERENCES iomdms.company_staff(user_id) ON DELETE CASCADE,
    CONSTRAINT managers_pkey
        PRIMARY KEY (user_id)
);

-- IOMDMS :: SUPERVISORS
CREATE TABLE iomdms.supervisors (
    user_id UUID NOT NULL,
    CONSTRAINT fk_supervisors_1
        FOREIGN KEY (user_id) REFERENCES iomdms.company_staff(user_id) ON DELETE CASCADE,
    CONSTRAINT supervisors_pkey
        PRIMARY KEY (user_id)
);

-- IOMDMS :: OUTSIDE_WORKERS
CREATE TABLE iomdms.outside_workers (
    user_id UUID NOT NULL,
    zone_id UUID NOT NULL,
    address TEXT NOT NULL,
    latitude NUMERIC(9,6),
    longitude NUMERIC(9,6),
    CONSTRAINT ck_outside_workers_1
        CHECK (((latitude IS NULL) OR ((latitude >= ('-90'::integer)::numeric) AND (latitude <= (90)::numeric)))),
    CONSTRAINT ck_outside_workers_2
        CHECK (((longitude IS NULL) OR ((longitude >= ('-180'::integer)::numeric) AND (longitude <= (180)::numeric)))),
    CONSTRAINT ck_outside_workers_coordinate_pair
        CHECK (((latitude IS NULL) = (longitude IS NULL))),
    CONSTRAINT fk_outside_workers_1
        FOREIGN KEY (user_id) REFERENCES iomdms.company_staff(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_outside_workers_2
        FOREIGN KEY (zone_id) REFERENCES iomdms.zones(zone_id) ON DELETE RESTRICT,
    CONSTRAINT outside_workers_pkey
        PRIMARY KEY (user_id)
);

-- IOMDMS :: SUPERVISOR_ZONE_ASSIGNMENTS
CREATE TABLE iomdms.supervisor_zone_assignments (
    assignment_id UUID DEFAULT gen_random_uuid() NOT NULL,
    manager_id UUID NOT NULL,
    supervisor_id UUID NOT NULL,
    zone_id UUID NOT NULL,
    effective_from DATE NOT NULL,
    effective_to DATE NOT NULL,
    status VARCHAR(40) NOT NULL,
    assigned_at TIMESTAMPTZ DEFAULT now() NOT NULL,
    description TEXT,
    cancelled_at TIMESTAMPTZ,
    cancelled_by UUID,
    cancellation_reason TEXT,
    renewed_from_assignment_id UUID,
    occupancy_period DATERANGE GENERATED ALWAYS AS (daterange(effective_from,
CASE
    WHEN ((status)::text = 'cancelled'::text) THEN ((cancelled_at AT TIME ZONE 'Asia/Colombo'::text))::date
    ELSE (effective_to + 1)
END, '[)'::text)) STORED,
    CONSTRAINT ck_supervisor_zone_assignments_1
        CHECK (((effective_to IS NULL) OR (effective_to >= effective_from))),
    CONSTRAINT ck_supervisor_zone_assignments_cancel
        CHECK (((((status)::text = 'cancelled'::text) AND (cancelled_at IS NOT NULL) AND (cancelled_by IS NOT NULL) AND (cancellation_reason IS NOT NULL) AND (length(btrim(cancellation_reason)) >= 10) AND ((((cancelled_at AT TIME ZONE 'Asia/Colombo'::text))::date >= effective_from) AND (((cancelled_at AT TIME ZONE 'Asia/Colombo'::text))::date <= effective_to))) OR (((status)::text <> 'cancelled'::text) AND (cancelled_at IS NULL) AND (cancelled_by IS NULL) AND (cancellation_reason IS NULL)))),
    CONSTRAINT ck_supervisor_zone_assignments_renewal
        CHECK (((renewed_from_assignment_id IS NULL) OR (renewed_from_assignment_id <> assignment_id))),
    CONSTRAINT ck_supervisor_zone_assignments_scheduled_renewal
        CHECK ((((status)::text <> 'scheduled'::text) OR (renewed_from_assignment_id IS NOT NULL))),
    CONSTRAINT ck_supervisor_zone_assignments_status
        CHECK (((status)::text = ANY ((ARRAY['active'::character varying, 'scheduled'::character varying, 'ended'::character varying, 'cancelled'::character varying])::text[]))),
    CONSTRAINT ex_supervisor_zone_assignments_supervisor
        EXCLUDE USING gist (supervisor_id WITH =, occupancy_period WITH &&),
    CONSTRAINT ex_supervisor_zone_assignments_zone
        EXCLUDE USING gist (zone_id WITH =, occupancy_period WITH &&),
    CONSTRAINT fk_supervisor_zone_assignments_1
        FOREIGN KEY (manager_id) REFERENCES iomdms.managers(user_id) ON DELETE RESTRICT,
    CONSTRAINT fk_supervisor_zone_assignments_2
        FOREIGN KEY (supervisor_id) REFERENCES iomdms.supervisors(user_id) ON DELETE RESTRICT,
    CONSTRAINT fk_supervisor_zone_assignments_3
        FOREIGN KEY (zone_id) REFERENCES iomdms.zones(zone_id) ON DELETE RESTRICT,
    CONSTRAINT fk_supervisor_zone_assignments_cancelled_by
        FOREIGN KEY (cancelled_by) REFERENCES iomdms.managers(user_id) ON DELETE RESTRICT,
    CONSTRAINT fk_supervisor_zone_assignments_renewal
        FOREIGN KEY (renewed_from_assignment_id) REFERENCES iomdms.supervisor_zone_assignments(assignment_id) ON DELETE RESTRICT,
    CONSTRAINT supervisor_zone_assignments_pkey
        PRIMARY KEY (assignment_id)
);

-- IOMDMS :: ROUTE_STOPS
CREATE TABLE iomdms.route_stops (
    stop_id UUID DEFAULT gen_random_uuid() NOT NULL,
    route_id UUID NOT NULL,
    outside_worker_id UUID NOT NULL,
    stop_sequence INTEGER,
    CONSTRAINT ck_route_stops_1
        CHECK (((stop_sequence IS NULL) OR (stop_sequence > 0))),
    CONSTRAINT fk_route_stops_1
        FOREIGN KEY (route_id) REFERENCES iomdms.routes(route_id) ON DELETE CASCADE,
    CONSTRAINT fk_route_stops_2
        FOREIGN KEY (outside_worker_id) REFERENCES iomdms.outside_workers(user_id) ON DELETE RESTRICT,
    CONSTRAINT route_stops_pkey
        PRIMARY KEY (stop_id),
    CONSTRAINT uq_route_stops_1
        UNIQUE (route_id, stop_sequence),
    CONSTRAINT uq_route_stops_2
        UNIQUE (route_id, outside_worker_id),
    CONSTRAINT uq_route_stops_3
        UNIQUE (route_id, stop_id)
);

-- IOMDMS :: DELIVERY_STAFF
CREATE TABLE iomdms.delivery_staff (
    user_id UUID NOT NULL,
    licence_no VARCHAR(100),
    zone_id UUID NOT NULL,
    CONSTRAINT delivery_staff_pkey
        PRIMARY KEY (user_id),
    CONSTRAINT fk_delivery_staff_1
        FOREIGN KEY (user_id) REFERENCES iomdms.company_staff(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_delivery_staff_zone
        FOREIGN KEY (zone_id) REFERENCES iomdms.zones(zone_id) ON DELETE RESTRICT
);

-- IOMDMS :: VEHICLES
CREATE TABLE iomdms.vehicles (
    vehicle_id UUID DEFAULT gen_random_uuid() NOT NULL,
    number VARCHAR(40) NOT NULL,
    status VARCHAR(40) NOT NULL,
    owner_delivery_staff_id UUID NOT NULL,
    CONSTRAINT ck_vehicles_status
        CHECK (((status)::text = ANY ((ARRAY['available'::character varying, 'unavailable'::character varying])::text[]))),
    CONSTRAINT fk_vehicles_owner
        FOREIGN KEY (owner_delivery_staff_id) REFERENCES iomdms.delivery_staff(user_id) ON DELETE RESTRICT,
    CONSTRAINT vehicles_number_key
        UNIQUE (number),
    CONSTRAINT vehicles_owner_delivery_staff_id_key
        UNIQUE (owner_delivery_staff_id),
    CONSTRAINT vehicles_pkey
        PRIMARY KEY (vehicle_id)
);

-- IOMDMS :: DRIVER_AGREEMENTS
CREATE TABLE iomdms.driver_agreements (
    agreement_id UUID DEFAULT gen_random_uuid() NOT NULL,
    delivery_staff_id UUID NOT NULL,
    daily_payment NUMERIC(12,2) NOT NULL,
    petrol_rate_per_km NUMERIC(12,2) NOT NULL,
    effective_from DATE NOT NULL,
    effective_to DATE,
    status VARCHAR(40) NOT NULL,
    CONSTRAINT ck_driver_agreements_1
        CHECK ((daily_payment >= (0)::numeric)),
    CONSTRAINT ck_driver_agreements_2
        CHECK ((petrol_rate_per_km >= (0)::numeric)),
    CONSTRAINT ck_driver_agreements_3
        CHECK (((effective_to IS NULL) OR (effective_to >= effective_from))),
    CONSTRAINT ck_driver_agreements_status
        CHECK (((status)::text = ANY ((ARRAY['draft'::character varying, 'scheduled'::character varying, 'active'::character varying, 'ended'::character varying, 'cancelled'::character varying])::text[]))),
    CONSTRAINT driver_agreements_pkey
        PRIMARY KEY (agreement_id),
    CONSTRAINT fk_driver_agreements_1
        FOREIGN KEY (delivery_staff_id) REFERENCES iomdms.delivery_staff(user_id) ON DELETE RESTRICT
);

-- IOMDMS :: WORKER_QUALIFICATIONS
CREATE TABLE iomdms.worker_qualifications (
    qualification_id UUID DEFAULT gen_random_uuid() NOT NULL,
    outside_worker_id UUID NOT NULL,
    net_type_id UUID NOT NULL,
    weekly_capacity INTEGER NOT NULL,
    status VARCHAR(20) DEFAULT 'qualified'::character varying NOT NULL,
    CONSTRAINT ck_worker_qualifications_capacity
        CHECK ((weekly_capacity >= 0)),
    CONSTRAINT ck_worker_qualifications_status
        CHECK (((status)::text = ANY ((ARRAY['qualified'::character varying, 'disqualified'::character varying])::text[]))),
    CONSTRAINT fk_worker_qualifications_1
        FOREIGN KEY (outside_worker_id) REFERENCES iomdms.outside_workers(user_id) ON DELETE RESTRICT,
    CONSTRAINT fk_worker_qualifications_2
        FOREIGN KEY (net_type_id) REFERENCES iomdms.net_types(net_type_id) ON DELETE RESTRICT,
    CONSTRAINT uq_worker_qualifications_1
        UNIQUE (outside_worker_id, net_type_id),
    CONSTRAINT worker_qualifications_pkey
        PRIMARY KEY (qualification_id)
);

-- IOMDMS :: STOCKS
CREATE TABLE iomdms.stocks (
    stock_id UUID DEFAULT gen_random_uuid() NOT NULL,
    outside_worker_id UUID NOT NULL,
    week_start_date DATE NOT NULL,
    planned_quantity INTEGER NOT NULL,
    status VARCHAR(40) NOT NULL,
    net_type_id UUID,
    CONSTRAINT ck_stocks_1
        CHECK ((planned_quantity > 0)),
    CONSTRAINT ck_stocks_status
        CHECK (((status)::text = ANY ((ARRAY['planned'::character varying, 'nets_assigned'::character varying, 'in_progress'::character varying, 'completed'::character varying, 'cancelled'::character varying])::text[]))),
    CONSTRAINT fk_stocks_1
        FOREIGN KEY (outside_worker_id) REFERENCES iomdms.outside_workers(user_id) ON DELETE RESTRICT,
    CONSTRAINT fk_stocks_planned_net_type
        FOREIGN KEY (net_type_id) REFERENCES iomdms.net_types(net_type_id) ON DELETE RESTRICT,
    CONSTRAINT stocks_pkey
        PRIMARY KEY (stock_id)
);

-- IOMDMS :: MONTHLY_EARNINGS
CREATE TABLE iomdms.monthly_earnings (
    earning_id UUID DEFAULT gen_random_uuid() NOT NULL,
    outside_worker_id UUID NOT NULL,
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    total_nets INTEGER NOT NULL,
    gross_amount NUMERIC(12,2) NOT NULL,
    adjustment_amount NUMERIC(12,2) DEFAULT 0 NOT NULL,
    net_amount NUMERIC(12,2) NOT NULL,
    status VARCHAR(40) NOT NULL,
    calculated_at TIMESTAMPTZ,
    approved_at TIMESTAMPTZ,
    CONSTRAINT ck_monthly_earnings_1
        CHECK ((period_end >= period_start)),
    CONSTRAINT ck_monthly_earnings_2
        CHECK ((total_nets >= 0)),
    CONSTRAINT ck_monthly_earnings_3
        CHECK ((gross_amount >= (0)::numeric)),
    CONSTRAINT ck_monthly_earnings_4
        CHECK ((net_amount >= (0)::numeric)),
    CONSTRAINT ck_monthly_earnings_status
        CHECK (((status)::text = ANY ((ARRAY['draft'::character varying, 'approved'::character varying])::text[]))),
    CONSTRAINT fk_monthly_earnings_1
        FOREIGN KEY (outside_worker_id) REFERENCES iomdms.outside_workers(user_id) ON DELETE RESTRICT,
    CONSTRAINT monthly_earnings_pkey
        PRIMARY KEY (earning_id)
);

-- IOMDMS :: AVAILABILITY_REQUESTS
CREATE TABLE iomdms.availability_requests (
    request_id UUID DEFAULT gen_random_uuid() NOT NULL,
    outside_worker_id UUID NOT NULL,
    week_start_date DATE NOT NULL,
    request_type VARCHAR(40) NOT NULL,
    requested_qty INTEGER,
    reason TEXT,
    status VARCHAR(40) DEFAULT 'pending'::character varying NOT NULL,
    CONSTRAINT availability_requests_pkey
        PRIMARY KEY (request_id),
    CONSTRAINT ck_availability_requests_status
        CHECK (((status)::text = ANY ((ARRAY['pending'::character varying, 'approved'::character varying, 'rejected'::character varying])::text[]))),
    CONSTRAINT ck_availability_requests_type_qty
        CHECK (((((request_type)::text = 'quantity_change'::text) AND (requested_qty IS NOT NULL) AND (requested_qty > 0)) OR (((request_type)::text = 'unavailable'::text) AND (requested_qty IS NULL)))),
    CONSTRAINT fk_availability_requests_1
        FOREIGN KEY (outside_worker_id) REFERENCES iomdms.outside_workers(user_id) ON DELETE RESTRICT
);

-- IOMDMS :: DRIVER_LEAVE_REQUESTS
CREATE TABLE iomdms.driver_leave_requests (
    leave_request_id UUID DEFAULT gen_random_uuid() NOT NULL,
    delivery_staff_id UUID NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    reason TEXT,
    status VARCHAR(40) DEFAULT 'pending'::character varying NOT NULL,
    CONSTRAINT ck_driver_leave_requests_dates
        CHECK ((end_date >= start_date)),
    CONSTRAINT ck_driver_leave_requests_status
        CHECK (((status)::text = ANY ((ARRAY['pending'::character varying, 'approved'::character varying, 'rejected'::character varying])::text[]))),
    CONSTRAINT driver_leave_requests_pkey
        PRIMARY KEY (leave_request_id),
    CONSTRAINT fk_driver_leave_requests_1
        FOREIGN KEY (delivery_staff_id) REFERENCES iomdms.delivery_staff(user_id) ON DELETE RESTRICT
);

-- IOMDMS :: EQUIPMENT_REQUESTS
CREATE TABLE iomdms.equipment_requests (
    request_id UUID DEFAULT gen_random_uuid() NOT NULL,
    outside_worker_id UUID NOT NULL,
    requested_at TIMESTAMPTZ DEFAULT now() NOT NULL,
    status VARCHAR(40) DEFAULT 'pending'::character varying NOT NULL,
    CONSTRAINT ck_equipment_requests_status
        CHECK (((status)::text = ANY ((ARRAY['pending'::character varying, 'approved'::character varying, 'rejected'::character varying])::text[]))),
    CONSTRAINT equipment_requests_pkey
        PRIMARY KEY (request_id),
    CONSTRAINT fk_equipment_requests_1
        FOREIGN KEY (outside_worker_id) REFERENCES iomdms.outside_workers(user_id) ON DELETE RESTRICT
);

-- IOMDMS :: ROUTE_ASSIGNMENTS
CREATE TABLE iomdms.route_assignments (
    assign_id UUID DEFAULT gen_random_uuid() NOT NULL,
    route_id UUID NOT NULL,
    delivery_staff_id UUID NOT NULL,
    vehicle_id UUID NOT NULL,
    driver_agreement_id UUID,
    schedule_date DATE NOT NULL,
    started_at TIMESTAMPTZ,
    finished_at TIMESTAMPTZ,
    status VARCHAR(40) DEFAULT 'scheduled'::character varying NOT NULL,
    planned_dist_km NUMERIC(10,2),
    actual_dist_km NUMERIC(10,2),
    payable_dist_km NUMERIC(10,2),
    dist_confirmed_at TIMESTAMPTZ,
    dist_confirmed_by UUID,
    CONSTRAINT ck_route_assignments_2
        CHECK (((planned_dist_km IS NULL) OR (planned_dist_km >= (0)::numeric))),
    CONSTRAINT ck_route_assignments_3
        CHECK (((actual_dist_km IS NULL) OR (actual_dist_km >= (0)::numeric))),
    CONSTRAINT ck_route_assignments_4
        CHECK (((payable_dist_km IS NULL) OR (payable_dist_km >= (0)::numeric))),
    CONSTRAINT ck_route_assignments_distance_confirmation
        CHECK ((((payable_dist_km IS NULL) AND (dist_confirmed_at IS NULL) AND (dist_confirmed_by IS NULL)) OR ((payable_dist_km IS NOT NULL) AND (dist_confirmed_at IS NOT NULL) AND (dist_confirmed_by IS NOT NULL)))),
    CONSTRAINT ck_route_assignments_status
        CHECK (((status)::text = ANY ((ARRAY['scheduled'::character varying, 'in_progress'::character varying, 'completed'::character varying, 'cancelled'::character varying])::text[]))),
    CONSTRAINT ck_route_assignments_status_times
        CHECK (((((status)::text <> 'in_progress'::text) OR (started_at IS NOT NULL)) AND (((status)::text <> 'completed'::text) OR ((started_at IS NOT NULL) AND (finished_at IS NOT NULL))))),
    CONSTRAINT ck_route_assignments_times
        CHECK (((finished_at IS NULL) OR ((started_at IS NOT NULL) AND (finished_at >= started_at)))),
    CONSTRAINT fk_route_assignments_1
        FOREIGN KEY (route_id) REFERENCES iomdms.routes(route_id) ON DELETE RESTRICT,
    CONSTRAINT fk_route_assignments_2
        FOREIGN KEY (delivery_staff_id) REFERENCES iomdms.delivery_staff(user_id) ON DELETE RESTRICT,
    CONSTRAINT fk_route_assignments_3
        FOREIGN KEY (vehicle_id) REFERENCES iomdms.vehicles(vehicle_id) ON DELETE RESTRICT,
    CONSTRAINT fk_route_assignments_4
        FOREIGN KEY (driver_agreement_id) REFERENCES iomdms.driver_agreements(agreement_id) ON DELETE RESTRICT,
    CONSTRAINT fk_route_assignments_5
        FOREIGN KEY (dist_confirmed_by) REFERENCES iomdms.system_users(user_id) ON DELETE RESTRICT,
    CONSTRAINT route_assignments_pkey
        PRIMARY KEY (assign_id),
    CONSTRAINT uq_route_assignments_1
        UNIQUE (assign_id, route_id)
);

-- IOMDMS :: STOCK_ITEMS
CREATE TABLE iomdms.stock_items (
    item_id UUID DEFAULT gen_random_uuid() NOT NULL,
    stock_id UUID NOT NULL,
    net_type_id UUID NOT NULL,
    monthly_earning_id UUID,
    unique_net_no VARCHAR(120) NOT NULL,
    status VARCHAR(40) DEFAULT 'planned'::character varying NOT NULL,
    progress_percent INTEGER DEFAULT 0 NOT NULL,
    completed_at TIMESTAMPTZ,
    verified_at TIMESTAMPTZ,
    verified_by UUID,
    applied_unit_price NUMERIC(12,2) NOT NULL,
    CONSTRAINT ck_stock_items_1
        CHECK (((progress_percent >= 0) AND (progress_percent <= 100))),
    CONSTRAINT ck_stock_items_2
        CHECK ((applied_unit_price >= (0)::numeric)),
    CONSTRAINT ck_stock_items_earnings_requires_verification
        CHECK (((monthly_earning_id IS NULL) OR ((status)::text = 'verified'::text))),
    CONSTRAINT ck_stock_items_workflow
        CHECK (((((status)::text = 'planned'::text) AND (progress_percent = 0) AND (completed_at IS NULL) AND (verified_at IS NULL) AND (verified_by IS NULL)) OR (((status)::text = 'in_progress'::text) AND (progress_percent < 100) AND (completed_at IS NULL) AND (verified_at IS NULL) AND (verified_by IS NULL)) OR (((status)::text = 'completed'::text) AND (progress_percent = 100) AND (completed_at IS NOT NULL) AND (verified_at IS NULL) AND (verified_by IS NULL)) OR (((status)::text = 'verified'::text) AND (progress_percent = 100) AND (completed_at IS NOT NULL) AND (verified_at IS NOT NULL) AND (verified_by IS NOT NULL) AND (verified_at >= completed_at)))),
    CONSTRAINT fk_stock_items_1
        FOREIGN KEY (stock_id) REFERENCES iomdms.stocks(stock_id) ON DELETE RESTRICT,
    CONSTRAINT fk_stock_items_2
        FOREIGN KEY (net_type_id) REFERENCES iomdms.net_types(net_type_id) ON DELETE RESTRICT,
    CONSTRAINT fk_stock_items_3
        FOREIGN KEY (monthly_earning_id) REFERENCES iomdms.monthly_earnings(earning_id) ON DELETE RESTRICT,
    CONSTRAINT fk_stock_items_4
        FOREIGN KEY (verified_by) REFERENCES iomdms.supervisors(user_id) ON DELETE RESTRICT,
    CONSTRAINT stock_items_pkey
        PRIMARY KEY (item_id),
    CONSTRAINT stock_items_unique_net_no_key
        UNIQUE (unique_net_no)
);

-- IOMDMS :: EQUIPMENT_REQUEST_ITEMS
CREATE TABLE iomdms.equipment_request_items (
    request_item_id UUID DEFAULT gen_random_uuid() NOT NULL,
    equipment_request_id UUID NOT NULL,
    equipment_id UUID NOT NULL,
    qty_requested INTEGER NOT NULL,
    qty_approved INTEGER,
    qty_delivered INTEGER,
    CONSTRAINT ck_equipment_request_items_approved
        CHECK (((qty_approved IS NULL) OR ((qty_approved >= 0) AND (qty_approved <= qty_requested)))),
    CONSTRAINT ck_equipment_request_items_delivered
        CHECK (((qty_delivered IS NULL) OR ((qty_approved IS NOT NULL) AND ((qty_delivered >= 0) AND (qty_delivered <= qty_approved))))),
    CONSTRAINT ck_equipment_request_items_requested
        CHECK ((qty_requested > 0)),
    CONSTRAINT equipment_request_items_pkey
        PRIMARY KEY (request_item_id),
    CONSTRAINT fk_equipment_request_items_1
        FOREIGN KEY (equipment_request_id) REFERENCES iomdms.equipment_requests(request_id) ON DELETE CASCADE,
    CONSTRAINT fk_equipment_request_items_2
        FOREIGN KEY (equipment_id) REFERENCES iomdms.equipment(equipment_id) ON DELETE RESTRICT,
    CONSTRAINT uq_equipment_request_items_request_equipment
        UNIQUE (equipment_request_id, equipment_id)
);

-- IOMDMS :: PAYMENTS
CREATE TABLE iomdms.payments (
    payment_id UUID DEFAULT gen_random_uuid() NOT NULL,
    monthly_earning_id UUID NOT NULL,
    amount NUMERIC(12,2) NOT NULL,
    payment_date DATE NOT NULL,
    payment_method VARCHAR(40) NOT NULL,
    reference_no VARCHAR(120),
    status VARCHAR(40) DEFAULT 'recorded'::character varying NOT NULL,
    recorded_at TIMESTAMPTZ DEFAULT now() NOT NULL,
    CONSTRAINT ck_payments_amount
        CHECK ((amount > (0)::numeric)),
    CONSTRAINT ck_payments_status
        CHECK (((status)::text = ANY ((ARRAY['recorded'::character varying, 'voided'::character varying])::text[]))),
    CONSTRAINT fk_payments_1
        FOREIGN KEY (monthly_earning_id) REFERENCES iomdms.monthly_earnings(earning_id) ON DELETE RESTRICT,
    CONSTRAINT payments_pkey
        PRIMARY KEY (payment_id)
);

-- IOMDMS :: ROUTE_STOP_VISITS
CREATE TABLE iomdms.route_stop_visits (
    visit_id UUID DEFAULT gen_random_uuid() NOT NULL,
    route_assignment_id UUID NOT NULL,
    route_id UUID NOT NULL,
    route_stop_id UUID NOT NULL,
    arrived_at TIMESTAMPTZ,
    departed_at TIMESTAMPTZ,
    status VARCHAR(40) DEFAULT 'pending'::character varying NOT NULL,
    CONSTRAINT ck_route_stop_visits_status_times
        CHECK (((((status)::text = ANY ((ARRAY['pending'::character varying, 'skipped'::character varying])::text[])) AND (arrived_at IS NULL) AND (departed_at IS NULL)) OR (((status)::text = 'arrived'::text) AND (arrived_at IS NOT NULL) AND (departed_at IS NULL)) OR (((status)::text = 'completed'::text) AND (arrived_at IS NOT NULL) AND (departed_at IS NOT NULL) AND (departed_at >= arrived_at)))),
    CONSTRAINT fk_route_stop_visits_1
        FOREIGN KEY (route_assignment_id, route_id) REFERENCES iomdms.route_assignments(assign_id, route_id) ON DELETE RESTRICT,
    CONSTRAINT fk_route_stop_visits_2
        FOREIGN KEY (route_id, route_stop_id) REFERENCES iomdms.route_stops(route_id, stop_id) ON DELETE RESTRICT,
    CONSTRAINT route_stop_visits_pkey
        PRIMARY KEY (visit_id),
    CONSTRAINT uq_route_stop_visits_1
        UNIQUE (route_assignment_id, route_stop_id)
);

-- IOMDMS :: LOCATION_UPDATES
CREATE TABLE iomdms.location_updates (
    location_id UUID DEFAULT gen_random_uuid() NOT NULL,
    route_assignment_id UUID NOT NULL,
    latitude NUMERIC(9,6) NOT NULL,
    longitude NUMERIC(9,6) NOT NULL,
    recorded_at TIMESTAMPTZ NOT NULL,
    accuracy_meters NUMERIC(10,2),
    speed_kmh NUMERIC(10,2),
    CONSTRAINT ck_location_updates_1
        CHECK (((latitude >= ('-90'::integer)::numeric) AND (latitude <= (90)::numeric))),
    CONSTRAINT ck_location_updates_2
        CHECK (((longitude >= ('-180'::integer)::numeric) AND (longitude <= (180)::numeric))),
    CONSTRAINT ck_location_updates_3
        CHECK (((accuracy_meters IS NULL) OR (accuracy_meters >= (0)::numeric))),
    CONSTRAINT ck_location_updates_4
        CHECK (((speed_kmh IS NULL) OR (speed_kmh >= (0)::numeric))),
    CONSTRAINT fk_location_updates_1
        FOREIGN KEY (route_assignment_id) REFERENCES iomdms.route_assignments(assign_id) ON DELETE CASCADE,
    CONSTRAINT location_updates_pkey
        PRIMARY KEY (location_id)
);

-- IOMDMS :: DRIVER_EARNINGS
CREATE TABLE iomdms.driver_earnings (
    driver_earning_id UUID DEFAULT gen_random_uuid() NOT NULL,
    route_assignment_id UUID NOT NULL,
    daily_payment_applied NUMERIC(12,2) NOT NULL,
    petrol_rate_applied NUMERIC(12,2) NOT NULL,
    distance_km NUMERIC(10,2) NOT NULL,
    daily_amount NUMERIC(12,2) NOT NULL,
    petrol_amount NUMERIC(12,2) NOT NULL,
    total_amount NUMERIC(12,2) NOT NULL,
    status VARCHAR(40) DEFAULT 'draft'::character varying NOT NULL,
    calculated_at TIMESTAMPTZ,
    approved_at TIMESTAMPTZ,
    CONSTRAINT ck_driver_earnings_1
        CHECK ((daily_payment_applied >= (0)::numeric)),
    CONSTRAINT ck_driver_earnings_2
        CHECK ((petrol_rate_applied >= (0)::numeric)),
    CONSTRAINT ck_driver_earnings_3
        CHECK ((distance_km >= (0)::numeric)),
    CONSTRAINT ck_driver_earnings_4
        CHECK ((daily_amount >= (0)::numeric)),
    CONSTRAINT ck_driver_earnings_5
        CHECK ((petrol_amount >= (0)::numeric)),
    CONSTRAINT ck_driver_earnings_6
        CHECK ((total_amount >= (0)::numeric)),
    CONSTRAINT ck_driver_earnings_petrol_calculation
        CHECK ((petrol_amount = round((distance_km * petrol_rate_applied), 2))),
    CONSTRAINT ck_driver_earnings_status_times
        CHECK (((((status)::text = 'draft'::text) AND (approved_at IS NULL)) OR (((status)::text = 'approved'::text) AND (calculated_at IS NOT NULL) AND (approved_at IS NOT NULL) AND (approved_at >= calculated_at)))),
    CONSTRAINT ck_driver_earnings_total_calculation
        CHECK ((total_amount = (daily_amount + petrol_amount))),
    CONSTRAINT driver_earnings_pkey
        PRIMARY KEY (driver_earning_id),
    CONSTRAINT driver_earnings_route_assignment_id_key
        UNIQUE (route_assignment_id),
    CONSTRAINT fk_driver_earnings_1
        FOREIGN KEY (route_assignment_id) REFERENCES iomdms.route_assignments(assign_id) ON DELETE RESTRICT
);

-- IOMDMS :: STOCK_HANDOVERS
CREATE TABLE iomdms.stock_handovers (
    handover_id UUID DEFAULT gen_random_uuid() NOT NULL,
    stock_id UUID NOT NULL,
    route_assignment_id UUID NOT NULL,
    route_stop_visit_id UUID,
    from_user_id UUID NOT NULL,
    to_user_id UUID NOT NULL,
    type VARCHAR(40) NOT NULL,
    handover_date TIMESTAMPTZ NOT NULL,
    status VARCHAR(40) NOT NULL,
    protocol_version SMALLINT DEFAULT 1 NOT NULL,
    offered_at TIMESTAMPTZ DEFAULT now() NOT NULL,
    receiver_confirmed_by UUID,
    receiver_confirmed_at TIMESTAMPTZ,
    CONSTRAINT ck_stock_handovers_distinct_users
        CHECK ((from_user_id <> to_user_id)),
    CONSTRAINT ck_stock_handovers_protocol
        CHECK ((protocol_version = ANY (ARRAY[0, 1]))),
    CONSTRAINT ck_stock_handovers_receiver
        CHECK (((protocol_version = 0) OR ((type)::text <> ALL ((ARRAY['company_to_driver'::character varying, 'driver_to_worker'::character varying])::text[])) OR (((status)::text = 'pending'::text) AND (receiver_confirmed_by IS NULL) AND (receiver_confirmed_at IS NULL) AND (handover_date = offered_at)) OR (((status)::text = ANY ((ARRAY['completed'::character varying, 'partial'::character varying, 'failed'::character varying])::text[])) AND (receiver_confirmed_by = to_user_id) AND (receiver_confirmed_by IS NOT NULL) AND (receiver_confirmed_at IS NOT NULL) AND (receiver_confirmed_at >= offered_at) AND (handover_date = receiver_confirmed_at)))),
    CONSTRAINT ck_stock_handovers_status
        CHECK (((status)::text = ANY ((ARRAY['pending'::character varying, 'completed'::character varying, 'partial'::character varying, 'failed'::character varying])::text[]))),
    CONSTRAINT ck_stock_handovers_type_visit
        CHECK (((((type)::text = ANY ((ARRAY['company_to_driver'::character varying, 'driver_to_company'::character varying])::text[])) AND (route_stop_visit_id IS NULL)) OR (((type)::text = ANY ((ARRAY['driver_to_worker'::character varying, 'worker_to_driver'::character varying])::text[])) AND (route_stop_visit_id IS NOT NULL)))),
    CONSTRAINT fk_stock_handovers_assignment
        FOREIGN KEY (route_assignment_id) REFERENCES iomdms.route_assignments(assign_id) ON DELETE RESTRICT,
    CONSTRAINT fk_stock_handovers_from_user
        FOREIGN KEY (from_user_id) REFERENCES iomdms.system_users(user_id) ON DELETE RESTRICT,
    CONSTRAINT fk_stock_handovers_stock
        FOREIGN KEY (stock_id) REFERENCES iomdms.stocks(stock_id) ON DELETE RESTRICT,
    CONSTRAINT fk_stock_handovers_to_user
        FOREIGN KEY (to_user_id) REFERENCES iomdms.system_users(user_id) ON DELETE RESTRICT,
    CONSTRAINT fk_stock_handovers_visit
        FOREIGN KEY (route_stop_visit_id) REFERENCES iomdms.route_stop_visits(visit_id) ON DELETE RESTRICT,
    CONSTRAINT stock_handovers_pkey
        PRIMARY KEY (handover_id),
    CONSTRAINT stock_handovers_receiver_confirmed_by_fkey
        FOREIGN KEY (receiver_confirmed_by) REFERENCES iomdms.system_users(user_id) ON DELETE RESTRICT
);

-- IOMDMS :: STOCK_HANDOVER_ITEMS
CREATE TABLE iomdms.stock_handover_items (
    handover_id UUID NOT NULL,
    stock_item_id UUID NOT NULL,
    outcome VARCHAR(20) NOT NULL,
    verification_required BOOLEAN DEFAULT false NOT NULL,
    verified_by UUID,
    verified_at TIMESTAMPTZ,
    missing BOOLEAN DEFAULT false NOT NULL,
    CONSTRAINT ck_stock_handover_items_outcome
        CHECK (((outcome)::text = ANY ((ARRAY['pending'::character varying, 'transferred'::character varying, 'not_transferred'::character varying])::text[]))),
    CONSTRAINT ck_stock_handover_items_verification
        CHECK (((NOT verification_required) OR (((outcome)::text = 'pending'::text) AND (verified_by IS NULL) AND (verified_at IS NULL) AND (NOT missing)) OR (((outcome)::text = 'transferred'::text) AND (verified_by IS NOT NULL) AND (verified_at IS NOT NULL) AND (NOT missing)) OR (((outcome)::text = 'not_transferred'::text) AND (verified_by IS NOT NULL) AND (verified_at IS NOT NULL) AND missing))),
    CONSTRAINT fk_stock_handover_items_handover
        FOREIGN KEY (handover_id) REFERENCES iomdms.stock_handovers(handover_id) ON DELETE RESTRICT,
    CONSTRAINT fk_stock_handover_items_stock_item
        FOREIGN KEY (stock_item_id) REFERENCES iomdms.stock_items(item_id) ON DELETE RESTRICT,
    CONSTRAINT stock_handover_items_pkey
        PRIMARY KEY (handover_id, stock_item_id),
    CONSTRAINT stock_handover_items_verified_by_fkey
        FOREIGN KEY (verified_by) REFERENCES iomdms.system_users(user_id) ON DELETE RESTRICT
);

-- IOMDMS :: STOCK_ITEM_DISCREPANCIES
CREATE TABLE iomdms.stock_item_discrepancies (
    discrepancy_id UUID DEFAULT gen_random_uuid() NOT NULL,
    stock_item_id UUID NOT NULL,
    reported_by UUID NOT NULL,
    category VARCHAR(40) NOT NULL,
    description VARCHAR(2000) NOT NULL,
    status VARCHAR(20) DEFAULT 'open'::character varying NOT NULL,
    reported_at TIMESTAMPTZ NOT NULL,
    resolved_by UUID,
    resolution_note VARCHAR(2000),
    resolved_at TIMESTAMPTZ,
    CONSTRAINT ck_item_discrepancies_category
        CHECK (((category)::text = ANY ((ARRAY['missing_item'::character varying, 'manufacturing_defect'::character varying, 'incorrect_item'::character varying, 'handover_inconsistency'::character varying, 'other'::character varying])::text[]))),
    CONSTRAINT ck_item_discrepancies_description
        CHECK (((description)::text ~ '[^[:space:]]'::text)),
    CONSTRAINT ck_item_discrepancies_resolution
        CHECK (((((status)::text = 'open'::text) AND (resolved_by IS NULL) AND (resolution_note IS NULL) AND (resolved_at IS NULL)) OR (((status)::text = 'resolved'::text) AND (resolved_by IS NOT NULL) AND (resolution_note IS NOT NULL) AND ((resolution_note)::text ~ '[^[:space:]]'::text) AND (resolved_at IS NOT NULL) AND (resolved_at >= reported_at)))),
    CONSTRAINT fk_item_discrepancies_item
        FOREIGN KEY (stock_item_id) REFERENCES iomdms.stock_items(item_id) ON DELETE RESTRICT,
    CONSTRAINT fk_item_discrepancies_reporter
        FOREIGN KEY (reported_by) REFERENCES iomdms.supervisors(user_id) ON DELETE RESTRICT,
    CONSTRAINT fk_item_discrepancies_resolver
        FOREIGN KEY (resolved_by) REFERENCES iomdms.supervisors(user_id) ON DELETE RESTRICT,
    CONSTRAINT stock_item_discrepancies_pkey
        PRIMARY KEY (discrepancy_id)
);

-- IOMDMS :: DRIVER_PAYMENTS
CREATE TABLE iomdms.driver_payments (
    driver_payment_id UUID DEFAULT gen_random_uuid() NOT NULL,
    driver_earning_id UUID NOT NULL,
    amount NUMERIC(12,2) NOT NULL,
    payment_date DATE NOT NULL,
    payment_method VARCHAR(40) NOT NULL,
    reference_no VARCHAR(120),
    status VARCHAR(40) DEFAULT 'recorded'::character varying NOT NULL,
    recorded_at TIMESTAMPTZ DEFAULT now() NOT NULL,
    CONSTRAINT ck_driver_payments_amount
        CHECK ((amount > (0)::numeric)),
    CONSTRAINT ck_driver_payments_status
        CHECK (((status)::text = ANY ((ARRAY['recorded'::character varying, 'voided'::character varying])::text[]))),
    CONSTRAINT driver_payments_pkey
        PRIMARY KEY (driver_payment_id),
    CONSTRAINT fk_driver_payments_1
        FOREIGN KEY (driver_earning_id) REFERENCES iomdms.driver_earnings(driver_earning_id) ON DELETE RESTRICT
);

-- PUBLIC :: PASSWORD_RESET_TOKENS
CREATE TABLE public.password_reset_tokens (
    email VARCHAR(255) NOT NULL,
    token VARCHAR(255) NOT NULL,
    created_at TIMESTAMP(0) WITHOUT TIME ZONE,
    CONSTRAINT password_reset_tokens_pkey
        PRIMARY KEY (email)
);

-- PUBLIC :: MIGRATIONS
CREATE TABLE public.migrations (
    id INTEGER DEFAULT nextval('public.migrations_id_seq'::regclass) NOT NULL,
    migration VARCHAR(255) NOT NULL,
    batch INTEGER NOT NULL,
    CONSTRAINT migrations_pkey
        PRIMARY KEY (id)
);

-- Framework serial sequence ownership
ALTER SEQUENCE public.migrations_id_seq OWNED BY public.migrations.id;

-- INDEXES (constraint-backed indexes are created by their table constraints)
CREATE INDEX idx_audit_logs_actor ON iomdms.audit_logs USING btree (actor_user_id);
CREATE INDEX idx_availability_requests_worker_week ON iomdms.availability_requests USING btree (outside_worker_id, week_start_date);
CREATE INDEX idx_delivery_staff_zone_id ON iomdms.delivery_staff USING btree (zone_id);
CREATE INDEX idx_driver_agreements_driver ON iomdms.driver_agreements USING btree (delivery_staff_id);
CREATE INDEX idx_driver_leave_requests_driver ON iomdms.driver_leave_requests USING btree (delivery_staff_id);
CREATE INDEX idx_driver_payments_earning ON iomdms.driver_payments USING btree (driver_earning_id);
CREATE INDEX idx_equipment_request_items_equipment ON iomdms.equipment_request_items USING btree (equipment_id);
CREATE INDEX idx_equipment_requests_worker ON iomdms.equipment_requests USING btree (outside_worker_id);
CREATE INDEX idx_handover_pending_receiver ON iomdms.stock_handovers USING btree (to_user_id, offered_at) WHERE ((status)::text = 'pending'::text);
CREATE INDEX idx_item_discrepancies_history ON iomdms.stock_item_discrepancies USING btree (stock_item_id, reported_at DESC);
CREATE INDEX idx_item_discrepancies_open ON iomdms.stock_item_discrepancies USING btree (stock_item_id) WHERE ((status)::text = 'open'::text);
CREATE INDEX idx_location_updates_assignment_recorded_at ON iomdms.location_updates USING btree (route_assignment_id, recorded_at DESC);
CREATE INDEX idx_monthly_earnings_worker ON iomdms.monthly_earnings USING btree (outside_worker_id);
CREATE INDEX idx_notifications_sender ON iomdms.notifications USING btree (sender_user_id);
CREATE INDEX idx_outside_workers_zone ON iomdms.outside_workers USING btree (zone_id);
CREATE INDEX idx_payments_monthly_earning ON iomdms.payments USING btree (monthly_earning_id);
CREATE INDEX idx_route_assignments_agreement ON iomdms.route_assignments USING btree (driver_agreement_id);
CREATE INDEX idx_route_assignments_distance_confirmer ON iomdms.route_assignments USING btree (dist_confirmed_by);
CREATE INDEX idx_route_assignments_driver ON iomdms.route_assignments USING btree (delivery_staff_id);
CREATE INDEX idx_route_assignments_route ON iomdms.route_assignments USING btree (route_id);
CREATE INDEX idx_route_assignments_vehicle ON iomdms.route_assignments USING btree (vehicle_id);
CREATE INDEX idx_route_stop_visits_assignment_route ON iomdms.route_stop_visits USING btree (route_assignment_id, route_id);
CREATE INDEX idx_route_stop_visits_route_stop ON iomdms.route_stop_visits USING btree (route_id, route_stop_id);
CREATE INDEX idx_route_stops_worker ON iomdms.route_stops USING btree (outside_worker_id);
CREATE INDEX idx_routes_zone ON iomdms.routes USING btree (zone_id);
CREATE INDEX idx_stock_handover_items_stock_item ON iomdms.stock_handover_items USING btree (stock_item_id);
CREATE INDEX idx_stock_handovers_assignment ON iomdms.stock_handovers USING btree (route_assignment_id);
CREATE INDEX idx_stock_handovers_from_user ON iomdms.stock_handovers USING btree (from_user_id);
CREATE INDEX idx_stock_handovers_stock ON iomdms.stock_handovers USING btree (stock_id);
CREATE INDEX idx_stock_handovers_to_user ON iomdms.stock_handovers USING btree (to_user_id);
CREATE INDEX idx_stock_handovers_visit ON iomdms.stock_handovers USING btree (route_stop_visit_id);
CREATE INDEX idx_stock_items_monthly_earning ON iomdms.stock_items USING btree (monthly_earning_id);
CREATE INDEX idx_stock_items_net_type ON iomdms.stock_items USING btree (net_type_id);
CREATE INDEX idx_stock_items_stock ON iomdms.stock_items USING btree (stock_id);
CREATE INDEX idx_stock_items_verifier ON iomdms.stock_items USING btree (verified_by);
CREATE INDEX idx_stocks_net_type ON iomdms.stocks USING btree (net_type_id);
CREATE INDEX idx_stocks_worker_week ON iomdms.stocks USING btree (outside_worker_id, week_start_date);
CREATE INDEX idx_supervisor_zone_assignments_manager ON iomdms.supervisor_zone_assignments USING btree (manager_id);
CREATE INDEX idx_supervisor_zone_assignments_supervisor ON iomdms.supervisor_zone_assignments USING btree (supervisor_id);
CREATE INDEX idx_supervisor_zone_assignments_zone ON iomdms.supervisor_zone_assignments USING btree (zone_id);
CREATE INDEX idx_user_notifications_user ON iomdms.user_notifications USING btree (user_id);
CREATE INDEX idx_worker_qualifications_net_type ON iomdms.worker_qualifications USING btree (net_type_id);
CREATE INDEX ix_supervisor_zone_assignments_cancelled_by ON iomdms.supervisor_zone_assignments USING btree (cancelled_by) WHERE (cancelled_by IS NOT NULL);
CREATE INDEX ix_supervisor_zone_assignments_supervisor_dates ON iomdms.supervisor_zone_assignments USING btree (supervisor_id, effective_from, effective_to);
CREATE INDEX ix_supervisor_zone_assignments_zone_dates ON iomdms.supervisor_zone_assignments USING btree (zone_id, effective_from, effective_to);
CREATE UNIQUE INDEX uq_net_types_name_ci ON iomdms.net_types USING btree (lower((type_name)::text));
CREATE UNIQUE INDEX uq_pending_net_receipt ON iomdms.stock_handover_items USING btree (stock_item_id) WHERE (verification_required AND ((outcome)::text = 'pending'::text));
CREATE UNIQUE INDEX uq_stocks_worker_week_active ON iomdms.stocks USING btree (outside_worker_id, week_start_date) WHERE ((status)::text <> 'cancelled'::text);
CREATE UNIQUE INDEX uq_supervisor_zone_assignments_renewal ON iomdms.supervisor_zone_assignments USING btree (renewed_from_assignment_id) WHERE (renewed_from_assignment_id IS NOT NULL);
CREATE UNIQUE INDEX uq_system_users_email_ci ON iomdms.system_users USING btree (lower((email)::text));

-- RECEIVER VERIFICATION HISTORY GUARDS
CREATE FUNCTION iomdms.guard_receiver_handover()
 RETURNS trigger
 LANGUAGE plpgsql
AS $function$
DECLARE offered_count BIGINT; received_count BIGINT;
BEGIN
    IF TG_OP = 'INSERT' THEN
        IF NEW.protocol_version = 1 AND NEW.type IN ('company_to_driver', 'driver_to_worker') AND NEW.status <> 'pending' THEN
            RAISE EXCEPTION 'New issuance requires independent receiver verification' USING ERRCODE = '23514';
        END IF;
        RETURN NEW;
    END IF;
    IF OLD.protocol_version = 1 AND OLD.type IN ('company_to_driver', 'driver_to_worker') THEN
        IF TG_OP = 'DELETE' OR OLD.status <> 'pending' THEN
            RAISE EXCEPTION 'Receiver handover history is immutable' USING ERRCODE = '23514';
        END IF;
        IF (to_jsonb(NEW) - ARRAY['status','handover_date','receiver_confirmed_by','receiver_confirmed_at'])
            IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['status','handover_date','receiver_confirmed_by','receiver_confirmed_at']) THEN
            RAISE EXCEPTION 'Offered identities and NET context are immutable' USING ERRCODE = '23514';
        END IF;
        IF NEW.status <> 'pending' THEN
            SELECT count(*), count(*) FILTER (WHERE outcome = 'transferred') INTO offered_count, received_count
                FROM iomdms.stock_handover_items WHERE handover_id = OLD.handover_id;
            IF offered_count = 0 OR EXISTS (SELECT 1 FROM iomdms.stock_handover_items
                WHERE handover_id = OLD.handover_id AND (NOT verification_required OR outcome = 'pending'
                    OR verified_by IS DISTINCT FROM NEW.receiver_confirmed_by OR verified_at IS DISTINCT FROM NEW.receiver_confirmed_at))
                OR NEW.status <> (CASE WHEN received_count = offered_count THEN 'completed' WHEN received_count = 0 THEN 'failed' ELSE 'partial' END) THEN
                RAISE EXCEPTION 'Every offered NET requires a matching receiver result' USING ERRCODE = '23514';
            END IF;
        END IF;
    END IF;
    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
    RETURN NEW;
END;
$function$

CREATE FUNCTION iomdms.guard_receiver_handover_item()
 RETURNS trigger
 LANGUAGE plpgsql
AS $function$
DECLARE parent iomdms.stock_handovers%ROWTYPE; line_id UUID;
BEGIN
    IF TG_OP = 'DELETE' THEN line_id := OLD.handover_id; ELSE line_id := NEW.handover_id; END IF;
    SELECT * INTO parent FROM iomdms.stock_handovers WHERE handover_id = line_id;
    IF parent.protocol_version = 1 AND parent.type IN ('company_to_driver', 'driver_to_worker') THEN
        IF TG_OP = 'DELETE' OR parent.status <> 'pending' THEN
            RAISE EXCEPTION 'Offered NET history is immutable' USING ERRCODE = '23514';
        END IF;
        IF NOT NEW.verification_required OR NOT EXISTS (SELECT 1 FROM iomdms.stock_items
            WHERE item_id = NEW.stock_item_id AND stock_id = parent.stock_id) THEN
            RAISE EXCEPTION 'Receiver verification and matching stock are required' USING ERRCODE = '23514';
        END IF;
        IF TG_OP = 'INSERT' AND NEW.outcome <> 'pending' THEN
            RAISE EXCEPTION 'NETs must first be offered without transferring custody' USING ERRCODE = '23514';
        END IF;
        IF TG_OP = 'UPDATE' THEN
            IF OLD.outcome <> 'pending' OR (to_jsonb(NEW) - ARRAY['outcome','verified_by','verified_at','missing'])
                IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['outcome','verified_by','verified_at','missing'])
                OR NEW.verified_by IS DISTINCT FROM parent.to_user_id OR NEW.verified_at < parent.offered_at THEN
                RAISE EXCEPTION 'Only one immutable receiver result is permitted' USING ERRCODE = '23514';
            END IF;
        END IF;
    END IF;
    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
    RETURN NEW;
END;
$function$

CREATE TRIGGER guard_receiver_handover BEFORE INSERT OR DELETE OR UPDATE ON iomdms.stock_handovers FOR EACH ROW EXECUTE FUNCTION iomdms.guard_receiver_handover();
CREATE TRIGGER guard_receiver_handover_item BEFORE INSERT OR DELETE OR UPDATE ON iomdms.stock_handover_items FOR EACH ROW EXECUTE FUNCTION iomdms.guard_receiver_handover_item();

COMMIT;
