-- IOMDMS - Confirmed PostgreSQL schema reference
-- Verified: 2026-12-31 against existing Neon iomdms_shared using TLS verify-full.
-- Source: actual post-upgrade PostgreSQL schema-only export; 26 authoritative Laravel migrations.
-- Domain structure: 36 tables, 256 columns, 212 non-NOT-NULL constraints, 105 indexes, 6 functions, 7 triggers, 5 sequences.
-- Monday-only deliveries; percentage-based capacity requests with review tracking and cancellation history.
-- No review note or cancelled stock-name feature. No local-only schema delta remains.
-- REFERENCE ONLY: never execute as an upgrade or restore script for populated databases.
-- Fresh installs use immutable IOMDMS_bootstrap_schema_v1.sql and versioned migrations.
-- Contains no business rows, credentials, ledger rows, privileges or runtime sequence values.
-- Existing required extension is verified in the public schema:
CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public;
-- Authoritative migration order:
-- 01. 2026_11_17_135029_add_fortify_columns_to_system_users_table.php
-- 02. 2026_11_17_164143_create_password_reset_tokens_table.php
-- 03. 2026_12_04_000000_add_status_to_net_types_table.php
-- 04. 2026_12_04_000001_add_unique_name_index_to_net_types_table.php
-- 05. 2026_12_06_000000_add_unique_worker_week_index_to_stocks_table.php
-- 06. 2026_12_06_000001_create_stock_item_net_no_sequence.php
-- 07. 2026_12_07_000000_create_stock_item_discrepancies_table.php
-- 08. 2026_12_19_050618_upgrade_identity_to_shared_foundation.php
-- 09. 2026_12_19_220000_finalize_supervisor_zone_assignment_lifecycle.php
-- 10. 2026_12_20_070000_restore_scheduled_supervisor_renewals.php
-- 11. 2026_12_20_080000_add_status_to_worker_qualifications_table.php
-- 12. 2026_12_20_090000_add_planned_net_type_to_stocks_table.php
-- 13. 2026_12_20_105451_enforce_stock_assignment_lifecycle.php
-- 14. 2026_12_21_064745_replace_rejected_route_status_with_cancelled.php
-- 15. 2026_12_21_091306_simplify_route_optimization_status.php
-- 16. 2026_12_23_034059_add_receiver_verification_to_stock_handovers.php
-- 17. 2026_12_25_000000_extend_net_manufacturing_workflow.php
-- 18. 2026_12_25_000001_extend_net_discrepancy_provenance.php
-- 19. 2026_12_25_000002_create_stock_item_sections.php
-- 20. 2026_12_25_000003_enforce_sequential_net_stages.php
-- 21. 2026_12_26_000000_protect_receiver_verified_worker_collections.php
-- 22. 2026_12_26_000001_protect_receiver_verified_company_returns.php
-- 23. 2026_12_28_142728_remove_zone_delivery_day_for_monday_deliveries.php
-- 24. 2026_12_28_153203_convert_availability_requests_to_capacity_percentages.php
-- 25. 2026_12_30_000000_add_review_tracking_to_availability_requests.php
-- 26. 2026_12_30_000001_allow_cancelled_capacity_requests.php

--
-- PostgreSQL database dump
--


-- Dumped from database version 18.7 (70668ff2)
-- Dumped by pg_dump version 18.3

SET statement_timeout = 0;
SET lock_timeout = 0;
SET idle_in_transaction_session_timeout = 0;
SET transaction_timeout = 0;
SET client_encoding = 'UTF8';
SET standard_conforming_strings = on;
SELECT pg_catalog.set_config('search_path', '', false);
SET check_function_bodies = false;
SET xmloption = content;
SET client_min_messages = warning;
SET row_security = off;

--
-- Name: iomdms; Type: SCHEMA; Schema: -; Owner: -
--

CREATE SCHEMA iomdms;


--
-- Name: check_stock_item_section_aggregate(); Type: FUNCTION; Schema: iomdms; Owner: -
--

CREATE FUNCTION iomdms.check_stock_item_section_aggregate() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
DECLARE item UUID; section_sum INTEGER; overall INTEGER; saved INTEGER; state TEXT;
BEGIN
    IF TG_TABLE_NAME = 'stock_items' THEN item := NEW.item_id; ELSE item := NEW.stock_item_id; END IF;
    SELECT top_percent + left_percent + back_percent + right_percent + bottom_percent INTO section_sum
        FROM iomdms.stock_item_sections WHERE stock_item_id = item;
    IF section_sum IS NULL THEN RETURN NULL; END IF;
    overall := CASE WHEN section_sum = 500 THEN 100 ELSE LEAST(99, (section_sum + 2) / 5) END;
    SELECT progress_percent, status INTO saved, state FROM iomdms.stock_items WHERE item_id = item;
    IF saved IS DISTINCT FROM overall OR (section_sum = 500 AND state NOT IN ('completed','verified','cancelled'))
        OR (section_sum < 500 AND state IN ('completed','verified')) THEN
        RAISE EXCEPTION 'NET aggregate must match its five saved section percentages';
    END IF;
    RETURN NULL;
END $$;


--
-- Name: guard_net_discrepancy_history(); Type: FUNCTION; Schema: iomdms; Owner: -
--

CREATE FUNCTION iomdms.guard_net_discrepancy_history() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'Discrepancy history cannot be deleted'; END IF;
    IF TG_OP = 'UPDATE' THEN
        IF OLD.status = 'resolved' OR (to_jsonb(NEW) - ARRAY['status','resolved_by','resolution_note','resolved_at','resolution_outcome'])
            IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['status','resolved_by','resolution_note','resolved_at','resolution_outcome']) THEN
            RAISE EXCEPTION 'Discrepancy history is immutable except for its initial resolution';
        END IF;
    END IF;
    IF NEW.originating_handover_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM iomdms.stock_handovers h JOIN iomdms.stock_handover_items line USING(handover_id)
        WHERE h.handover_id = NEW.originating_handover_id AND line.stock_item_id = NEW.stock_item_id
          AND ((h.protocol_version = 1 AND h.type IN ('company_to_driver','driver_to_worker')) OR (((h.protocol_version = 2 AND h.type = 'worker_to_driver') OR (h.protocol_version = 3 AND h.type = 'driver_to_company'))))
          AND h.status IN ('partial','failed') AND h.receiver_confirmed_by = NEW.reported_by
          AND h.to_user_id = NEW.reported_by AND h.receiver_confirmed_at = NEW.reported_at
          AND line.outcome = 'not_transferred' AND line.missing AND line.verified_by = NEW.reported_by
          AND line.verified_at = h.receiver_confirmed_at
    ) THEN RAISE EXCEPTION 'Missing NET report requires exact finalized receiver evidence'; END IF;
    RETURN NEW;
END $$;


--
-- Name: guard_net_terminal_status(); Type: FUNCTION; Schema: iomdms; Owner: -
--

CREATE FUNCTION iomdms.guard_net_terminal_status() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    IF NEW.status IS DISTINCT FROM OLD.status THEN
        IF NEW.status IN ('cancelled','not_manufactured') AND NOT EXISTS (
            SELECT 1 FROM iomdms.stock_item_discrepancies d WHERE d.stock_item_id = NEW.item_id AND d.status = 'resolved'
              AND d.resolution_outcome = NEW.status
              AND (NEW.status <> 'not_manufactured' OR d.category = 'manufacturing_defect')
        ) THEN RAISE EXCEPTION 'Terminal NET status requires a resolved inspected discrepancy'; END IF;
        IF NEW.status = 'partially_completed' THEN
            IF OLD.status NOT IN ('planned','in_progress') OR NEW.progress_percent IS DISTINCT FROM OLD.progress_percent
   OR NOT EXISTS (
        SELECT 1 FROM iomdms.stock_handovers h
        JOIN iomdms.stock_handover_items l ON l.handover_id = h.handover_id
        WHERE h.stock_id = NEW.stock_id AND l.stock_item_id = NEW.item_id
          AND h.type = 'worker_to_driver' AND h.protocol_version = 2 AND h.status IN ('completed','partial')
          AND h.receiver_confirmed_by = h.to_user_id AND l.verified_by = h.to_user_id
          AND l.verification_required AND l.outcome = 'transferred' AND NOT l.missing
          AND l.verified_at = h.receiver_confirmed_at
    ) THEN RAISE EXCEPTION 'Partial finalization requires independently confirmed collection preserving actual progress'; END IF;
        END IF;
        IF OLD.status IN ('cancelled','not_manufactured','partially_completed','verified') THEN
            RAISE EXCEPTION 'Finalized NET manufacturing status cannot be reopened';
        END IF;
    END IF;
    RETURN NEW;
END $$;


--
-- Name: guard_receiver_handover(); Type: FUNCTION; Schema: iomdms; Owner: -
--

CREATE FUNCTION iomdms.guard_receiver_handover() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
DECLARE offered_count BIGINT; received_count BIGINT;
BEGIN
    IF TG_OP = 'INSERT' THEN
        IF ((NEW.protocol_version = 1 AND NEW.type IN ('company_to_driver', 'driver_to_worker')) OR (((NEW.protocol_version = 2 AND NEW.type = 'worker_to_driver') OR (NEW.protocol_version = 3 AND NEW.type = 'driver_to_company')))) AND NEW.status <> 'pending' THEN
            RAISE EXCEPTION 'New issuance requires independent receiver verification' USING ERRCODE = '23514';
        END IF;
        RETURN NEW;
    END IF;
    IF ((OLD.protocol_version = 1 AND OLD.type IN ('company_to_driver', 'driver_to_worker')) OR (((OLD.protocol_version = 2 AND OLD.type = 'worker_to_driver') OR (OLD.protocol_version = 3 AND OLD.type = 'driver_to_company')))) THEN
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
$$;


--
-- Name: guard_receiver_handover_item(); Type: FUNCTION; Schema: iomdms; Owner: -
--

CREATE FUNCTION iomdms.guard_receiver_handover_item() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
DECLARE parent iomdms.stock_handovers%ROWTYPE; line_id UUID;
BEGIN
    IF TG_OP = 'DELETE' THEN line_id := OLD.handover_id; ELSE line_id := NEW.handover_id; END IF;
    SELECT * INTO parent FROM iomdms.stock_handovers WHERE handover_id = line_id;
    IF ((parent.protocol_version = 1 AND parent.type IN ('company_to_driver', 'driver_to_worker')) OR (((parent.protocol_version = 2 AND parent.type = 'worker_to_driver') OR (parent.protocol_version = 3 AND parent.type = 'driver_to_company')))) THEN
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
$$;


--
-- Name: guard_stock_item_sections(); Type: FUNCTION; Schema: iomdms; Owner: -
--

CREATE FUNCTION iomdms.guard_stock_item_sections() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
DECLARE parent_status TEXT; current_progress INTEGER; owner UUID;
BEGIN
    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'Manufacturing section history cannot be deleted'; END IF;
    SELECT i.status, i.progress_percent, s.outside_worker_id INTO parent_status, current_progress, owner
        FROM iomdms.stock_items i JOIN iomdms.stocks s USING(stock_id) WHERE i.item_id = NEW.stock_item_id;
    IF NEW.updated_by IS DISTINCT FROM owner THEN RAISE EXCEPTION 'Section actor must own the NET stock'; END IF;
    IF parent_status NOT IN ('planned','in_progress') THEN RAISE EXCEPTION 'Finalized manufacturing sections are read-only'; END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.revision <> 1 THEN RAISE EXCEPTION 'Section revisions start at one'; END IF;
        IF current_progress > 0 AND NEW.top_percent + NEW.left_percent + NEW.back_percent + NEW.right_percent + NEW.bottom_percent <> 500 THEN
            RAISE EXCEPTION 'Legacy section breakdown is unknown; only explicit full completion may initialize it';
        END IF;
    ELSE
        IF NEW.stock_item_id <> OLD.stock_item_id OR NEW.revision <> OLD.revision + 1
            OR NEW.updated_at < OLD.updated_at OR NEW.last_submission_id = OLD.last_submission_id
            OR NEW.top_percent < OLD.top_percent OR NEW.left_percent < OLD.left_percent
            OR NEW.back_percent < OLD.back_percent OR NEW.right_percent < OLD.right_percent OR NEW.bottom_percent < OLD.bottom_percent THEN
            RAISE EXCEPTION 'Section revisions must advance without decreasing recorded progress';
        END IF;
    END IF;
    RETURN NEW;
END $$;


SET default_table_access_method = heap;

--
-- Name: admins; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.admins (
    user_id uuid NOT NULL
);
ALTER TABLE ONLY iomdms.admins ALTER COLUMN user_id SET (pg_attver=29077696);


--
-- Name: audit_logs; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.audit_logs (
    audit_id uuid DEFAULT gen_random_uuid() NOT NULL,
    actor_user_id uuid,
    action character varying(100) NOT NULL,
    entity_type character varying(80) NOT NULL,
    entity_id uuid,
    old_values jsonb,
    new_values jsonb,
    "timestamp" timestamp with time zone DEFAULT now() NOT NULL
);
ALTER TABLE ONLY iomdms.audit_logs ALTER COLUMN audit_id SET (pg_attver=29170720);
ALTER TABLE ONLY iomdms.audit_logs ALTER COLUMN actor_user_id SET (pg_attver=29170720);
ALTER TABLE ONLY iomdms.audit_logs ALTER COLUMN action SET (pg_attver=29170720);
ALTER TABLE ONLY iomdms.audit_logs ALTER COLUMN entity_type SET (pg_attver=29170720);
ALTER TABLE ONLY iomdms.audit_logs ALTER COLUMN entity_id SET (pg_attver=29170720);
ALTER TABLE ONLY iomdms.audit_logs ALTER COLUMN old_values SET (pg_attver=29170720);
ALTER TABLE ONLY iomdms.audit_logs ALTER COLUMN new_values SET (pg_attver=29170720);
ALTER TABLE ONLY iomdms.audit_logs ALTER COLUMN "timestamp" SET (pg_attver=29170720);


--
-- Name: availability_requests; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.availability_requests (
    request_id uuid DEFAULT gen_random_uuid() NOT NULL,
    outside_worker_id uuid NOT NULL,
    week_start_date date NOT NULL,
    reason text,
    status character varying(40) DEFAULT 'pending'::character varying NOT NULL,
    requested_capacity_percent numeric(5,2) NOT NULL,
    requested_at timestamp with time zone DEFAULT now() NOT NULL,
    reviewed_by uuid,
    reviewed_at timestamp with time zone,
    CONSTRAINT ck_availability_capacity_percent CHECK (((requested_capacity_percent >= (0)::numeric) AND (requested_capacity_percent <= (100)::numeric))),
    CONSTRAINT ck_availability_requests_status CHECK (((status)::text = ANY ((ARRAY['pending'::character varying, 'approved'::character varying, 'rejected'::character varying, 'cancelled'::character varying])::text[])))
);
ALTER TABLE ONLY iomdms.availability_requests ALTER COLUMN request_id SET (pg_attver=29482176);
ALTER TABLE ONLY iomdms.availability_requests ALTER COLUMN outside_worker_id SET (pg_attver=29482176);
ALTER TABLE ONLY iomdms.availability_requests ALTER COLUMN week_start_date SET (pg_attver=29482176);
ALTER TABLE ONLY iomdms.availability_requests ALTER COLUMN reason SET (pg_attver=29482176);
ALTER TABLE ONLY iomdms.availability_requests ALTER COLUMN status SET (pg_attver=29482176);
ALTER TABLE ONLY iomdms.availability_requests ALTER COLUMN requested_capacity_percent SET (pg_attver=39490120);
ALTER TABLE ONLY iomdms.availability_requests ALTER COLUMN requested_at SET (pg_attver=40421680);
ALTER TABLE ONLY iomdms.availability_requests ALTER COLUMN reviewed_by SET (pg_attver=40423024);
ALTER TABLE ONLY iomdms.availability_requests ALTER COLUMN reviewed_at SET (pg_attver=40423472);


--
-- Name: company_staff; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.company_staff (
    user_id uuid NOT NULL,
    employee_code character varying(40) NOT NULL,
    contact_no character varying(40),
    nic character varying(40),
    description text,
    onboarding_status character varying(40) DEFAULT 'pending'::character varying NOT NULL,
    onboarding_completed_at timestamp with time zone,
    CONSTRAINT ck_company_staff_onboarding_completion CHECK (((((onboarding_status)::text = 'pending'::text) AND (onboarding_completed_at IS NULL)) OR (((onboarding_status)::text = 'completed'::text) AND (onboarding_completed_at IS NOT NULL)))),
    CONSTRAINT ck_company_staff_onboarding_status CHECK (((onboarding_status)::text = ANY ((ARRAY['pending'::character varying, 'completed'::character varying])::text[])))
);
ALTER TABLE ONLY iomdms.company_staff ALTER COLUMN user_id SET (pg_attver=29089624);
ALTER TABLE ONLY iomdms.company_staff ALTER COLUMN employee_code SET (pg_attver=29089624);
ALTER TABLE ONLY iomdms.company_staff ALTER COLUMN contact_no SET (pg_attver=29089624);
ALTER TABLE ONLY iomdms.company_staff ALTER COLUMN nic SET (pg_attver=29089624);
ALTER TABLE ONLY iomdms.company_staff ALTER COLUMN description SET (pg_attver=29089624);
ALTER TABLE ONLY iomdms.company_staff ALTER COLUMN onboarding_status SET (pg_attver=30210488);
ALTER TABLE ONLY iomdms.company_staff ALTER COLUMN onboarding_completed_at SET (pg_attver=30212304);


--
-- Name: delivery_staff; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.delivery_staff (
    user_id uuid NOT NULL,
    licence_no character varying(100),
    zone_id uuid NOT NULL
);
ALTER TABLE ONLY iomdms.delivery_staff ALTER COLUMN user_id SET (pg_attver=29325056);
ALTER TABLE ONLY iomdms.delivery_staff ALTER COLUMN licence_no SET (pg_attver=29325056);
ALTER TABLE ONLY iomdms.delivery_staff ALTER COLUMN zone_id SET (pg_attver=30213616);


--
-- Name: driver_agreements; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.driver_agreements (
    agreement_id uuid DEFAULT gen_random_uuid() NOT NULL,
    delivery_staff_id uuid NOT NULL,
    daily_payment numeric(12,2) NOT NULL,
    petrol_rate_per_km numeric(12,2) NOT NULL,
    effective_from date NOT NULL,
    effective_to date,
    status character varying(40) NOT NULL,
    CONSTRAINT ck_driver_agreements_1 CHECK ((daily_payment >= (0)::numeric)),
    CONSTRAINT ck_driver_agreements_2 CHECK ((petrol_rate_per_km >= (0)::numeric)),
    CONSTRAINT ck_driver_agreements_3 CHECK (((effective_to IS NULL) OR (effective_to >= effective_from))),
    CONSTRAINT ck_driver_agreements_status CHECK (((status)::text = ANY ((ARRAY['draft'::character varying, 'scheduled'::character varying, 'active'::character varying, 'ended'::character varying, 'cancelled'::character varying])::text[])))
);
ALTER TABLE ONLY iomdms.driver_agreements ALTER COLUMN agreement_id SET (pg_attver=29362416);
ALTER TABLE ONLY iomdms.driver_agreements ALTER COLUMN delivery_staff_id SET (pg_attver=29362416);
ALTER TABLE ONLY iomdms.driver_agreements ALTER COLUMN daily_payment SET (pg_attver=29362416);
ALTER TABLE ONLY iomdms.driver_agreements ALTER COLUMN petrol_rate_per_km SET (pg_attver=29362416);
ALTER TABLE ONLY iomdms.driver_agreements ALTER COLUMN effective_from SET (pg_attver=29362416);
ALTER TABLE ONLY iomdms.driver_agreements ALTER COLUMN effective_to SET (pg_attver=29362416);
ALTER TABLE ONLY iomdms.driver_agreements ALTER COLUMN status SET (pg_attver=29362416);


--
-- Name: driver_earnings; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.driver_earnings (
    driver_earning_id uuid DEFAULT gen_random_uuid() NOT NULL,
    route_assignment_id uuid NOT NULL,
    daily_payment_applied numeric(12,2) NOT NULL,
    petrol_rate_applied numeric(12,2) NOT NULL,
    distance_km numeric(10,2) NOT NULL,
    daily_amount numeric(12,2) NOT NULL,
    petrol_amount numeric(12,2) NOT NULL,
    total_amount numeric(12,2) NOT NULL,
    status character varying(40) DEFAULT 'draft'::character varying NOT NULL,
    calculated_at timestamp with time zone,
    approved_at timestamp with time zone,
    CONSTRAINT ck_driver_earnings_1 CHECK ((daily_payment_applied >= (0)::numeric)),
    CONSTRAINT ck_driver_earnings_2 CHECK ((petrol_rate_applied >= (0)::numeric)),
    CONSTRAINT ck_driver_earnings_3 CHECK ((distance_km >= (0)::numeric)),
    CONSTRAINT ck_driver_earnings_4 CHECK ((daily_amount >= (0)::numeric)),
    CONSTRAINT ck_driver_earnings_5 CHECK ((petrol_amount >= (0)::numeric)),
    CONSTRAINT ck_driver_earnings_6 CHECK ((total_amount >= (0)::numeric)),
    CONSTRAINT ck_driver_earnings_petrol_calculation CHECK ((petrol_amount = round((distance_km * petrol_rate_applied), 2))),
    CONSTRAINT ck_driver_earnings_status_times CHECK (((((status)::text = 'draft'::text) AND (approved_at IS NULL)) OR (((status)::text = 'approved'::text) AND (calculated_at IS NOT NULL) AND (approved_at IS NOT NULL) AND (approved_at >= calculated_at)))),
    CONSTRAINT ck_driver_earnings_total_calculation CHECK ((total_amount = (daily_amount + petrol_amount)))
);
ALTER TABLE ONLY iomdms.driver_earnings ALTER COLUMN driver_earning_id SET (pg_attver=29805704);
ALTER TABLE ONLY iomdms.driver_earnings ALTER COLUMN route_assignment_id SET (pg_attver=29805704);
ALTER TABLE ONLY iomdms.driver_earnings ALTER COLUMN daily_payment_applied SET (pg_attver=29805704);
ALTER TABLE ONLY iomdms.driver_earnings ALTER COLUMN petrol_rate_applied SET (pg_attver=29805704);
ALTER TABLE ONLY iomdms.driver_earnings ALTER COLUMN distance_km SET (pg_attver=29805704);
ALTER TABLE ONLY iomdms.driver_earnings ALTER COLUMN daily_amount SET (pg_attver=29805704);
ALTER TABLE ONLY iomdms.driver_earnings ALTER COLUMN petrol_amount SET (pg_attver=29805704);
ALTER TABLE ONLY iomdms.driver_earnings ALTER COLUMN total_amount SET (pg_attver=29805704);
ALTER TABLE ONLY iomdms.driver_earnings ALTER COLUMN status SET (pg_attver=29805704);
ALTER TABLE ONLY iomdms.driver_earnings ALTER COLUMN calculated_at SET (pg_attver=29805704);
ALTER TABLE ONLY iomdms.driver_earnings ALTER COLUMN approved_at SET (pg_attver=29805704);


--
-- Name: driver_employee_code_seq; Type: SEQUENCE; Schema: iomdms; Owner: -
--

CREATE SEQUENCE iomdms.driver_employee_code_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: driver_leave_requests; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.driver_leave_requests (
    leave_request_id uuid DEFAULT gen_random_uuid() NOT NULL,
    delivery_staff_id uuid NOT NULL,
    start_date date NOT NULL,
    end_date date NOT NULL,
    reason text,
    status character varying(40) DEFAULT 'pending'::character varying NOT NULL,
    CONSTRAINT ck_driver_leave_requests_dates CHECK ((end_date >= start_date)),
    CONSTRAINT ck_driver_leave_requests_status CHECK (((status)::text = ANY ((ARRAY['pending'::character varying, 'approved'::character varying, 'rejected'::character varying])::text[])))
);
ALTER TABLE ONLY iomdms.driver_leave_requests ALTER COLUMN leave_request_id SET (pg_attver=29512496);
ALTER TABLE ONLY iomdms.driver_leave_requests ALTER COLUMN delivery_staff_id SET (pg_attver=29512496);
ALTER TABLE ONLY iomdms.driver_leave_requests ALTER COLUMN start_date SET (pg_attver=29512496);
ALTER TABLE ONLY iomdms.driver_leave_requests ALTER COLUMN end_date SET (pg_attver=29512496);
ALTER TABLE ONLY iomdms.driver_leave_requests ALTER COLUMN reason SET (pg_attver=29512496);
ALTER TABLE ONLY iomdms.driver_leave_requests ALTER COLUMN status SET (pg_attver=29512496);


--
-- Name: driver_payments; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.driver_payments (
    driver_payment_id uuid DEFAULT gen_random_uuid() NOT NULL,
    driver_earning_id uuid NOT NULL,
    amount numeric(12,2) NOT NULL,
    payment_date date NOT NULL,
    payment_method character varying(40) NOT NULL,
    reference_no character varying(120),
    status character varying(40) DEFAULT 'recorded'::character varying NOT NULL,
    recorded_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT ck_driver_payments_amount CHECK ((amount > (0)::numeric)),
    CONSTRAINT ck_driver_payments_status CHECK (((status)::text = ANY ((ARRAY['recorded'::character varying, 'voided'::character varying])::text[])))
);
ALTER TABLE ONLY iomdms.driver_payments ALTER COLUMN driver_payment_id SET (pg_attver=29971840);
ALTER TABLE ONLY iomdms.driver_payments ALTER COLUMN driver_earning_id SET (pg_attver=29971840);
ALTER TABLE ONLY iomdms.driver_payments ALTER COLUMN amount SET (pg_attver=29971840);
ALTER TABLE ONLY iomdms.driver_payments ALTER COLUMN payment_date SET (pg_attver=29971840);
ALTER TABLE ONLY iomdms.driver_payments ALTER COLUMN payment_method SET (pg_attver=29971840);
ALTER TABLE ONLY iomdms.driver_payments ALTER COLUMN reference_no SET (pg_attver=29971840);
ALTER TABLE ONLY iomdms.driver_payments ALTER COLUMN status SET (pg_attver=29971840);
ALTER TABLE ONLY iomdms.driver_payments ALTER COLUMN recorded_at SET (pg_attver=29971840);


--
-- Name: equipment; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.equipment (
    equipment_id uuid DEFAULT gen_random_uuid() NOT NULL,
    equipment_name character varying(160) NOT NULL,
    category character varying(50) NOT NULL,
    available_quantity integer DEFAULT 0 NOT NULL,
    CONSTRAINT ck_equipment_1 CHECK ((available_quantity >= 0))
);
ALTER TABLE ONLY iomdms.equipment ALTER COLUMN equipment_id SET (pg_attver=29033592);
ALTER TABLE ONLY iomdms.equipment ALTER COLUMN equipment_name SET (pg_attver=29033592);
ALTER TABLE ONLY iomdms.equipment ALTER COLUMN category SET (pg_attver=29033592);
ALTER TABLE ONLY iomdms.equipment ALTER COLUMN available_quantity SET (pg_attver=29033592);


--
-- Name: equipment_request_items; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.equipment_request_items (
    request_item_id uuid DEFAULT gen_random_uuid() NOT NULL,
    equipment_request_id uuid NOT NULL,
    equipment_id uuid NOT NULL,
    qty_requested integer NOT NULL,
    qty_approved integer,
    qty_delivered integer,
    CONSTRAINT ck_equipment_request_items_approved CHECK (((qty_approved IS NULL) OR ((qty_approved >= 0) AND (qty_approved <= qty_requested)))),
    CONSTRAINT ck_equipment_request_items_delivered CHECK (((qty_delivered IS NULL) OR ((qty_approved IS NOT NULL) AND ((qty_delivered >= 0) AND (qty_delivered <= qty_approved))))),
    CONSTRAINT ck_equipment_request_items_requested CHECK ((qty_requested > 0))
);
ALTER TABLE ONLY iomdms.equipment_request_items ALTER COLUMN request_item_id SET (pg_attver=29676576);
ALTER TABLE ONLY iomdms.equipment_request_items ALTER COLUMN equipment_request_id SET (pg_attver=29676576);
ALTER TABLE ONLY iomdms.equipment_request_items ALTER COLUMN equipment_id SET (pg_attver=29676576);
ALTER TABLE ONLY iomdms.equipment_request_items ALTER COLUMN qty_requested SET (pg_attver=29676576);
ALTER TABLE ONLY iomdms.equipment_request_items ALTER COLUMN qty_approved SET (pg_attver=29676576);
ALTER TABLE ONLY iomdms.equipment_request_items ALTER COLUMN qty_delivered SET (pg_attver=29676576);


--
-- Name: equipment_requests; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.equipment_requests (
    request_id uuid DEFAULT gen_random_uuid() NOT NULL,
    outside_worker_id uuid NOT NULL,
    requested_at timestamp with time zone DEFAULT now() NOT NULL,
    status character varying(40) DEFAULT 'pending'::character varying NOT NULL,
    CONSTRAINT ck_equipment_requests_status CHECK (((status)::text = ANY ((ARRAY['pending'::character varying, 'approved'::character varying, 'rejected'::character varying])::text[])))
);
ALTER TABLE ONLY iomdms.equipment_requests ALTER COLUMN request_id SET (pg_attver=29545600);
ALTER TABLE ONLY iomdms.equipment_requests ALTER COLUMN outside_worker_id SET (pg_attver=29545600);
ALTER TABLE ONLY iomdms.equipment_requests ALTER COLUMN requested_at SET (pg_attver=29545600);
ALTER TABLE ONLY iomdms.equipment_requests ALTER COLUMN status SET (pg_attver=29545600);


--
-- Name: location_updates; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.location_updates (
    location_id uuid DEFAULT gen_random_uuid() NOT NULL,
    route_assignment_id uuid NOT NULL,
    latitude numeric(9,6) NOT NULL,
    longitude numeric(9,6) NOT NULL,
    recorded_at timestamp with time zone NOT NULL,
    accuracy_meters numeric(10,2),
    speed_kmh numeric(10,2),
    CONSTRAINT ck_location_updates_1 CHECK (((latitude >= ('-90'::integer)::numeric) AND (latitude <= (90)::numeric))),
    CONSTRAINT ck_location_updates_2 CHECK (((longitude >= ('-180'::integer)::numeric) AND (longitude <= (180)::numeric))),
    CONSTRAINT ck_location_updates_3 CHECK (((accuracy_meters IS NULL) OR (accuracy_meters >= (0)::numeric))),
    CONSTRAINT ck_location_updates_4 CHECK (((speed_kmh IS NULL) OR (speed_kmh >= (0)::numeric)))
);
ALTER TABLE ONLY iomdms.location_updates ALTER COLUMN location_id SET (pg_attver=29778952);
ALTER TABLE ONLY iomdms.location_updates ALTER COLUMN route_assignment_id SET (pg_attver=29778952);
ALTER TABLE ONLY iomdms.location_updates ALTER COLUMN latitude SET (pg_attver=29778952);
ALTER TABLE ONLY iomdms.location_updates ALTER COLUMN longitude SET (pg_attver=29778952);
ALTER TABLE ONLY iomdms.location_updates ALTER COLUMN recorded_at SET (pg_attver=29778952);
ALTER TABLE ONLY iomdms.location_updates ALTER COLUMN accuracy_meters SET (pg_attver=29778952);
ALTER TABLE ONLY iomdms.location_updates ALTER COLUMN speed_kmh SET (pg_attver=29778952);


--
-- Name: manager_employee_code_seq; Type: SEQUENCE; Schema: iomdms; Owner: -
--

CREATE SEQUENCE iomdms.manager_employee_code_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: managers; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.managers (
    user_id uuid NOT NULL
);
ALTER TABLE ONLY iomdms.managers ALTER COLUMN user_id SET (pg_attver=29200032);


--
-- Name: monthly_earnings; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.monthly_earnings (
    earning_id uuid DEFAULT gen_random_uuid() NOT NULL,
    outside_worker_id uuid NOT NULL,
    period_start date NOT NULL,
    period_end date NOT NULL,
    total_nets integer NOT NULL,
    gross_amount numeric(12,2) NOT NULL,
    adjustment_amount numeric(12,2) DEFAULT 0 NOT NULL,
    net_amount numeric(12,2) NOT NULL,
    status character varying(40) NOT NULL,
    calculated_at timestamp with time zone,
    approved_at timestamp with time zone,
    CONSTRAINT ck_monthly_earnings_1 CHECK ((period_end >= period_start)),
    CONSTRAINT ck_monthly_earnings_2 CHECK ((total_nets >= 0)),
    CONSTRAINT ck_monthly_earnings_3 CHECK ((gross_amount >= (0)::numeric)),
    CONSTRAINT ck_monthly_earnings_4 CHECK ((net_amount >= (0)::numeric)),
    CONSTRAINT ck_monthly_earnings_status CHECK (((status)::text = ANY ((ARRAY['draft'::character varying, 'approved'::character varying])::text[])))
);
ALTER TABLE ONLY iomdms.monthly_earnings ALTER COLUMN earning_id SET (pg_attver=29449136);
ALTER TABLE ONLY iomdms.monthly_earnings ALTER COLUMN outside_worker_id SET (pg_attver=29449136);
ALTER TABLE ONLY iomdms.monthly_earnings ALTER COLUMN period_start SET (pg_attver=29449136);
ALTER TABLE ONLY iomdms.monthly_earnings ALTER COLUMN period_end SET (pg_attver=29449136);
ALTER TABLE ONLY iomdms.monthly_earnings ALTER COLUMN total_nets SET (pg_attver=29449136);
ALTER TABLE ONLY iomdms.monthly_earnings ALTER COLUMN gross_amount SET (pg_attver=29449136);
ALTER TABLE ONLY iomdms.monthly_earnings ALTER COLUMN adjustment_amount SET (pg_attver=29449136);
ALTER TABLE ONLY iomdms.monthly_earnings ALTER COLUMN net_amount SET (pg_attver=29449136);
ALTER TABLE ONLY iomdms.monthly_earnings ALTER COLUMN status SET (pg_attver=29449136);
ALTER TABLE ONLY iomdms.monthly_earnings ALTER COLUMN calculated_at SET (pg_attver=29449136);
ALTER TABLE ONLY iomdms.monthly_earnings ALTER COLUMN approved_at SET (pg_attver=29449136);


--
-- Name: net_types; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.net_types (
    net_type_id uuid DEFAULT gen_random_uuid() NOT NULL,
    type_name character varying(150) NOT NULL,
    unit_mfg_price numeric(12,2) NOT NULL,
    status character varying(20) DEFAULT 'active'::character varying NOT NULL,
    CONSTRAINT ck_net_types_status CHECK (((status)::text = ANY ((ARRAY['active'::character varying, 'inactive'::character varying, 'discontinued'::character varying])::text[]))),
    CONSTRAINT ck_net_types_unit_mfg_price CHECK ((unit_mfg_price >= (0)::numeric))
);
ALTER TABLE ONLY iomdms.net_types ALTER COLUMN net_type_id SET (pg_attver=29013880);
ALTER TABLE ONLY iomdms.net_types ALTER COLUMN type_name SET (pg_attver=29013880);
ALTER TABLE ONLY iomdms.net_types ALTER COLUMN unit_mfg_price SET (pg_attver=29013880);
ALTER TABLE ONLY iomdms.net_types ALTER COLUMN status SET (pg_attver=29013880);


--
-- Name: notifications; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.notifications (
    notification_id uuid DEFAULT gen_random_uuid() NOT NULL,
    title character varying(200) NOT NULL,
    message text NOT NULL,
    type character varying(50) NOT NULL,
    sender_type character varying(10) NOT NULL,
    sender_user_id uuid,
    reference_type character varying(80),
    reference_id uuid,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT ck_notifications_sender CHECK (((((sender_type)::text = 'system'::text) AND (sender_user_id IS NULL)) OR (((sender_type)::text = 'user'::text) AND (sender_user_id IS NOT NULL))))
);
ALTER TABLE ONLY iomdms.notifications ALTER COLUMN notification_id SET (pg_attver=29047768);
ALTER TABLE ONLY iomdms.notifications ALTER COLUMN title SET (pg_attver=29047768);
ALTER TABLE ONLY iomdms.notifications ALTER COLUMN message SET (pg_attver=29047768);
ALTER TABLE ONLY iomdms.notifications ALTER COLUMN type SET (pg_attver=29047768);
ALTER TABLE ONLY iomdms.notifications ALTER COLUMN sender_type SET (pg_attver=29047768);
ALTER TABLE ONLY iomdms.notifications ALTER COLUMN sender_user_id SET (pg_attver=29047768);
ALTER TABLE ONLY iomdms.notifications ALTER COLUMN reference_type SET (pg_attver=29047768);
ALTER TABLE ONLY iomdms.notifications ALTER COLUMN reference_id SET (pg_attver=29047768);
ALTER TABLE ONLY iomdms.notifications ALTER COLUMN created_at SET (pg_attver=29047768);


--
-- Name: outside_workers; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.outside_workers (
    user_id uuid NOT NULL,
    zone_id uuid NOT NULL,
    address text NOT NULL,
    latitude numeric(9,6),
    longitude numeric(9,6),
    CONSTRAINT ck_outside_workers_1 CHECK (((latitude IS NULL) OR ((latitude >= ('-90'::integer)::numeric) AND (latitude <= (90)::numeric)))),
    CONSTRAINT ck_outside_workers_2 CHECK (((longitude IS NULL) OR ((longitude >= ('-180'::integer)::numeric) AND (longitude <= (180)::numeric)))),
    CONSTRAINT ck_outside_workers_coordinate_pair CHECK (((latitude IS NULL) = (longitude IS NULL)))
);
ALTER TABLE ONLY iomdms.outside_workers ALTER COLUMN user_id SET (pg_attver=29223832);
ALTER TABLE ONLY iomdms.outside_workers ALTER COLUMN zone_id SET (pg_attver=29223832);
ALTER TABLE ONLY iomdms.outside_workers ALTER COLUMN address SET (pg_attver=29223832);
ALTER TABLE ONLY iomdms.outside_workers ALTER COLUMN latitude SET (pg_attver=29223832);
ALTER TABLE ONLY iomdms.outside_workers ALTER COLUMN longitude SET (pg_attver=29223832);


--
-- Name: payments; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.payments (
    payment_id uuid DEFAULT gen_random_uuid() NOT NULL,
    monthly_earning_id uuid NOT NULL,
    amount numeric(12,2) NOT NULL,
    payment_date date NOT NULL,
    payment_method character varying(40) NOT NULL,
    reference_no character varying(120),
    status character varying(40) DEFAULT 'recorded'::character varying NOT NULL,
    recorded_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT ck_payments_amount CHECK ((amount > (0)::numeric)),
    CONSTRAINT ck_payments_status CHECK (((status)::text = ANY ((ARRAY['recorded'::character varying, 'voided'::character varying])::text[])))
);
ALTER TABLE ONLY iomdms.payments ALTER COLUMN payment_id SET (pg_attver=29713936);
ALTER TABLE ONLY iomdms.payments ALTER COLUMN monthly_earning_id SET (pg_attver=29713936);
ALTER TABLE ONLY iomdms.payments ALTER COLUMN amount SET (pg_attver=29713936);
ALTER TABLE ONLY iomdms.payments ALTER COLUMN payment_date SET (pg_attver=29713936);
ALTER TABLE ONLY iomdms.payments ALTER COLUMN payment_method SET (pg_attver=29713936);
ALTER TABLE ONLY iomdms.payments ALTER COLUMN reference_no SET (pg_attver=29713936);
ALTER TABLE ONLY iomdms.payments ALTER COLUMN status SET (pg_attver=29713936);
ALTER TABLE ONLY iomdms.payments ALTER COLUMN recorded_at SET (pg_attver=29713936);


--
-- Name: route_assignments; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.route_assignments (
    assign_id uuid DEFAULT gen_random_uuid() NOT NULL,
    route_id uuid NOT NULL,
    delivery_staff_id uuid NOT NULL,
    vehicle_id uuid NOT NULL,
    driver_agreement_id uuid,
    schedule_date date NOT NULL,
    started_at timestamp with time zone,
    finished_at timestamp with time zone,
    status character varying(40) DEFAULT 'scheduled'::character varying NOT NULL,
    planned_dist_km numeric(10,2),
    actual_dist_km numeric(10,2),
    payable_dist_km numeric(10,2),
    dist_confirmed_at timestamp with time zone,
    dist_confirmed_by uuid,
    CONSTRAINT ck_route_assignments_2 CHECK (((planned_dist_km IS NULL) OR (planned_dist_km >= (0)::numeric))),
    CONSTRAINT ck_route_assignments_3 CHECK (((actual_dist_km IS NULL) OR (actual_dist_km >= (0)::numeric))),
    CONSTRAINT ck_route_assignments_4 CHECK (((payable_dist_km IS NULL) OR (payable_dist_km >= (0)::numeric))),
    CONSTRAINT ck_route_assignments_distance_confirmation CHECK ((((payable_dist_km IS NULL) AND (dist_confirmed_at IS NULL) AND (dist_confirmed_by IS NULL)) OR ((payable_dist_km IS NOT NULL) AND (dist_confirmed_at IS NOT NULL) AND (dist_confirmed_by IS NOT NULL)))),
    CONSTRAINT ck_route_assignments_status CHECK (((status)::text = ANY ((ARRAY['scheduled'::character varying, 'in_progress'::character varying, 'completed'::character varying, 'cancelled'::character varying])::text[]))),
    CONSTRAINT ck_route_assignments_status_times CHECK (((((status)::text <> 'in_progress'::text) OR (started_at IS NOT NULL)) AND (((status)::text <> 'completed'::text) OR ((started_at IS NOT NULL) AND (finished_at IS NOT NULL))))),
    CONSTRAINT ck_route_assignments_times CHECK (((finished_at IS NULL) OR ((started_at IS NOT NULL) AND (finished_at >= started_at))))
);
ALTER TABLE ONLY iomdms.route_assignments ALTER COLUMN assign_id SET (pg_attver=29566088);
ALTER TABLE ONLY iomdms.route_assignments ALTER COLUMN route_id SET (pg_attver=29566088);
ALTER TABLE ONLY iomdms.route_assignments ALTER COLUMN delivery_staff_id SET (pg_attver=29566088);
ALTER TABLE ONLY iomdms.route_assignments ALTER COLUMN vehicle_id SET (pg_attver=29566088);
ALTER TABLE ONLY iomdms.route_assignments ALTER COLUMN driver_agreement_id SET (pg_attver=29566088);
ALTER TABLE ONLY iomdms.route_assignments ALTER COLUMN schedule_date SET (pg_attver=29566088);
ALTER TABLE ONLY iomdms.route_assignments ALTER COLUMN started_at SET (pg_attver=29566088);
ALTER TABLE ONLY iomdms.route_assignments ALTER COLUMN finished_at SET (pg_attver=29566088);
ALTER TABLE ONLY iomdms.route_assignments ALTER COLUMN status SET (pg_attver=29566088);
ALTER TABLE ONLY iomdms.route_assignments ALTER COLUMN planned_dist_km SET (pg_attver=29566088);
ALTER TABLE ONLY iomdms.route_assignments ALTER COLUMN actual_dist_km SET (pg_attver=29566088);
ALTER TABLE ONLY iomdms.route_assignments ALTER COLUMN payable_dist_km SET (pg_attver=29566088);
ALTER TABLE ONLY iomdms.route_assignments ALTER COLUMN dist_confirmed_at SET (pg_attver=29566088);
ALTER TABLE ONLY iomdms.route_assignments ALTER COLUMN dist_confirmed_by SET (pg_attver=29566088);


--
-- Name: route_stop_visits; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.route_stop_visits (
    visit_id uuid DEFAULT gen_random_uuid() NOT NULL,
    route_assignment_id uuid NOT NULL,
    route_id uuid NOT NULL,
    route_stop_id uuid NOT NULL,
    arrived_at timestamp with time zone,
    departed_at timestamp with time zone,
    status character varying(40) DEFAULT 'pending'::character varying NOT NULL,
    CONSTRAINT ck_route_stop_visits_status_times CHECK (((((status)::text = ANY ((ARRAY['pending'::character varying, 'skipped'::character varying])::text[])) AND (arrived_at IS NULL) AND (departed_at IS NULL)) OR (((status)::text = 'arrived'::text) AND (arrived_at IS NOT NULL) AND (departed_at IS NULL)) OR (((status)::text = 'completed'::text) AND (arrived_at IS NOT NULL) AND (departed_at IS NOT NULL) AND (departed_at >= arrived_at))))
);
ALTER TABLE ONLY iomdms.route_stop_visits ALTER COLUMN visit_id SET (pg_attver=29743440);
ALTER TABLE ONLY iomdms.route_stop_visits ALTER COLUMN route_assignment_id SET (pg_attver=29743440);
ALTER TABLE ONLY iomdms.route_stop_visits ALTER COLUMN route_id SET (pg_attver=29743440);
ALTER TABLE ONLY iomdms.route_stop_visits ALTER COLUMN route_stop_id SET (pg_attver=29743440);
ALTER TABLE ONLY iomdms.route_stop_visits ALTER COLUMN arrived_at SET (pg_attver=29743440);
ALTER TABLE ONLY iomdms.route_stop_visits ALTER COLUMN departed_at SET (pg_attver=29743440);
ALTER TABLE ONLY iomdms.route_stop_visits ALTER COLUMN status SET (pg_attver=29743440);


--
-- Name: route_stops; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.route_stops (
    stop_id uuid DEFAULT gen_random_uuid() NOT NULL,
    route_id uuid NOT NULL,
    outside_worker_id uuid NOT NULL,
    stop_sequence integer,
    CONSTRAINT ck_route_stops_1 CHECK (((stop_sequence IS NULL) OR (stop_sequence > 0)))
);
ALTER TABLE ONLY iomdms.route_stops ALTER COLUMN stop_id SET (pg_attver=29291128);
ALTER TABLE ONLY iomdms.route_stops ALTER COLUMN route_id SET (pg_attver=29291128);
ALTER TABLE ONLY iomdms.route_stops ALTER COLUMN outside_worker_id SET (pg_attver=29291128);
ALTER TABLE ONLY iomdms.route_stops ALTER COLUMN stop_sequence SET (pg_attver=29291128);


--
-- Name: routes; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.routes (
    route_id uuid DEFAULT gen_random_uuid() NOT NULL,
    zone_id uuid NOT NULL,
    route_name character varying(180) NOT NULL,
    status character varying(40) NOT NULL,
    generated_at timestamp with time zone,
    optimization_status character varying(60) DEFAULT 'not_optimized'::character varying NOT NULL,
    estimated_duration_min integer,
    CONSTRAINT ck_routes_1 CHECK (((estimated_duration_min IS NULL) OR (estimated_duration_min >= 0))),
    CONSTRAINT ck_routes_optimization_status CHECK (((optimization_status)::text = ANY ((ARRAY['optimized'::character varying, 'not_optimized'::character varying])::text[]))),
    CONSTRAINT ck_routes_status CHECK (((status)::text = ANY ((ARRAY['proposed'::character varying, 'approved'::character varying, 'cancelled'::character varying])::text[])))
);
ALTER TABLE ONLY iomdms.routes ALTER COLUMN route_id SET (pg_attver=29122592);
ALTER TABLE ONLY iomdms.routes ALTER COLUMN zone_id SET (pg_attver=29122592);
ALTER TABLE ONLY iomdms.routes ALTER COLUMN route_name SET (pg_attver=29122592);
ALTER TABLE ONLY iomdms.routes ALTER COLUMN status SET (pg_attver=29122592);
ALTER TABLE ONLY iomdms.routes ALTER COLUMN generated_at SET (pg_attver=29122592);
ALTER TABLE ONLY iomdms.routes ALTER COLUMN optimization_status SET (pg_attver=29122592);
ALTER TABLE ONLY iomdms.routes ALTER COLUMN estimated_duration_min SET (pg_attver=29122592);


--
-- Name: stock_handover_items; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.stock_handover_items (
    handover_id uuid NOT NULL,
    stock_item_id uuid NOT NULL,
    outcome character varying(20) NOT NULL,
    verification_required boolean DEFAULT false NOT NULL,
    verified_by uuid,
    verified_at timestamp with time zone,
    missing boolean DEFAULT false NOT NULL,
    CONSTRAINT ck_stock_handover_items_outcome CHECK (((outcome)::text = ANY ((ARRAY['pending'::character varying, 'transferred'::character varying, 'not_transferred'::character varying])::text[]))),
    CONSTRAINT ck_stock_handover_items_verification CHECK (((NOT verification_required) OR (((outcome)::text = 'pending'::text) AND (verified_by IS NULL) AND (verified_at IS NULL) AND (NOT missing)) OR (((outcome)::text = 'transferred'::text) AND (verified_by IS NOT NULL) AND (verified_at IS NOT NULL) AND (NOT missing)) OR (((outcome)::text = 'not_transferred'::text) AND (verified_by IS NOT NULL) AND (verified_at IS NOT NULL) AND missing)))
);
ALTER TABLE ONLY iomdms.stock_handover_items ALTER COLUMN handover_id SET (pg_attver=29898288);
ALTER TABLE ONLY iomdms.stock_handover_items ALTER COLUMN stock_item_id SET (pg_attver=29898288);
ALTER TABLE ONLY iomdms.stock_handover_items ALTER COLUMN outcome SET (pg_attver=29898288);
ALTER TABLE ONLY iomdms.stock_handover_items ALTER COLUMN verification_required SET (pg_attver=33191136);
ALTER TABLE ONLY iomdms.stock_handover_items ALTER COLUMN verified_by SET (pg_attver=33192448);
ALTER TABLE ONLY iomdms.stock_handover_items ALTER COLUMN verified_at SET (pg_attver=33192896);
ALTER TABLE ONLY iomdms.stock_handover_items ALTER COLUMN missing SET (pg_attver=33193344);


--
-- Name: stock_handovers; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.stock_handovers (
    handover_id uuid DEFAULT gen_random_uuid() NOT NULL,
    stock_id uuid NOT NULL,
    route_assignment_id uuid NOT NULL,
    route_stop_visit_id uuid,
    from_user_id uuid NOT NULL,
    to_user_id uuid NOT NULL,
    type character varying(40) NOT NULL,
    handover_date timestamp with time zone NOT NULL,
    status character varying(40) NOT NULL,
    protocol_version smallint DEFAULT 1 NOT NULL,
    offered_at timestamp with time zone DEFAULT now() NOT NULL,
    receiver_confirmed_by uuid,
    receiver_confirmed_at timestamp with time zone,
    CONSTRAINT ck_company_return_receiver CHECK (((protocol_version <> 3) OR ((from_user_id <> to_user_id) AND (route_stop_visit_id IS NULL) AND ((((status)::text = 'pending'::text) AND (receiver_confirmed_by IS NULL) AND (receiver_confirmed_at IS NULL) AND (handover_date = offered_at)) OR (((status)::text = ANY ((ARRAY['completed'::character varying, 'partial'::character varying, 'failed'::character varying])::text[])) AND (receiver_confirmed_by IS NOT NULL) AND (receiver_confirmed_by = to_user_id) AND (receiver_confirmed_at IS NOT NULL) AND (receiver_confirmed_at >= offered_at) AND (handover_date = receiver_confirmed_at)))))),
    CONSTRAINT ck_stock_handovers_distinct_users CHECK ((from_user_id <> to_user_id)),
    CONSTRAINT ck_stock_handovers_protocol CHECK (((protocol_version = ANY (ARRAY[0, 1, 2, 3])) AND ((protocol_version <> 2) OR ((type)::text = 'worker_to_driver'::text)) AND ((protocol_version <> 3) OR ((type)::text = 'driver_to_company'::text)))),
    CONSTRAINT ck_stock_handovers_receiver CHECK (((protocol_version = 0) OR ((type)::text <> ALL ((ARRAY['company_to_driver'::character varying, 'driver_to_worker'::character varying])::text[])) OR (((status)::text = 'pending'::text) AND (receiver_confirmed_by IS NULL) AND (receiver_confirmed_at IS NULL) AND (handover_date = offered_at)) OR (((status)::text = ANY ((ARRAY['completed'::character varying, 'partial'::character varying, 'failed'::character varying])::text[])) AND (receiver_confirmed_by = to_user_id) AND (receiver_confirmed_by IS NOT NULL) AND (receiver_confirmed_at IS NOT NULL) AND (receiver_confirmed_at >= offered_at) AND (handover_date = receiver_confirmed_at)))),
    CONSTRAINT ck_stock_handovers_status CHECK (((status)::text = ANY ((ARRAY['pending'::character varying, 'completed'::character varying, 'partial'::character varying, 'failed'::character varying])::text[]))),
    CONSTRAINT ck_stock_handovers_type_visit CHECK (((((type)::text = ANY ((ARRAY['company_to_driver'::character varying, 'driver_to_company'::character varying])::text[])) AND (route_stop_visit_id IS NULL)) OR (((type)::text = ANY ((ARRAY['driver_to_worker'::character varying, 'worker_to_driver'::character varying])::text[])) AND (route_stop_visit_id IS NOT NULL)))),
    CONSTRAINT ck_worker_collection_receiver CHECK (((protocol_version <> 2) OR ((from_user_id <> to_user_id) AND (route_stop_visit_id IS NOT NULL) AND ((((status)::text = 'pending'::text) AND (receiver_confirmed_by IS NULL) AND (receiver_confirmed_at IS NULL) AND (handover_date = offered_at)) OR (((status)::text = ANY ((ARRAY['completed'::character varying, 'partial'::character varying, 'failed'::character varying])::text[])) AND (receiver_confirmed_by IS NOT NULL) AND (receiver_confirmed_by = to_user_id) AND (receiver_confirmed_at IS NOT NULL) AND (receiver_confirmed_at >= offered_at) AND (handover_date = receiver_confirmed_at))))))
);
ALTER TABLE ONLY iomdms.stock_handovers ALTER COLUMN handover_id SET (pg_attver=29849824);
ALTER TABLE ONLY iomdms.stock_handovers ALTER COLUMN stock_id SET (pg_attver=29849824);
ALTER TABLE ONLY iomdms.stock_handovers ALTER COLUMN route_assignment_id SET (pg_attver=29849824);
ALTER TABLE ONLY iomdms.stock_handovers ALTER COLUMN route_stop_visit_id SET (pg_attver=29849824);
ALTER TABLE ONLY iomdms.stock_handovers ALTER COLUMN from_user_id SET (pg_attver=29849824);
ALTER TABLE ONLY iomdms.stock_handovers ALTER COLUMN to_user_id SET (pg_attver=29849824);
ALTER TABLE ONLY iomdms.stock_handovers ALTER COLUMN type SET (pg_attver=29849824);
ALTER TABLE ONLY iomdms.stock_handovers ALTER COLUMN handover_date SET (pg_attver=29849824);
ALTER TABLE ONLY iomdms.stock_handovers ALTER COLUMN status SET (pg_attver=29849824);
ALTER TABLE ONLY iomdms.stock_handovers ALTER COLUMN protocol_version SET (pg_attver=33170264);
ALTER TABLE ONLY iomdms.stock_handovers ALTER COLUMN offered_at SET (pg_attver=33171712);
ALTER TABLE ONLY iomdms.stock_handovers ALTER COLUMN receiver_confirmed_by SET (pg_attver=33172160);
ALTER TABLE ONLY iomdms.stock_handovers ALTER COLUMN receiver_confirmed_at SET (pg_attver=33172624);


--
-- Name: stock_item_discrepancies; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.stock_item_discrepancies (
    discrepancy_id uuid DEFAULT gen_random_uuid() NOT NULL,
    stock_item_id uuid NOT NULL,
    reported_by uuid NOT NULL,
    category character varying(40) NOT NULL,
    description character varying(2000) NOT NULL,
    status character varying(20) DEFAULT 'open'::character varying NOT NULL,
    reported_at timestamp with time zone NOT NULL,
    resolved_by uuid,
    resolution_note character varying(2000),
    resolved_at timestamp with time zone,
    originating_handover_id uuid,
    report_source character varying(30) DEFAULT 'legacy_manual'::character varying NOT NULL,
    recorded_at timestamp with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    resolution_outcome character varying(30),
    CONSTRAINT ck_discrepancy_outcome CHECK (((((status)::text = 'open'::text) AND (resolution_outcome IS NULL)) OR (((status)::text = 'resolved'::text) AND (((resolution_outcome IS NULL) AND ((report_source)::text = 'legacy_manual'::text)) OR ((resolution_outcome IS NOT NULL) AND ((resolution_outcome)::text = ANY ((ARRAY['resolved_without_change'::character varying, 'usable'::character varying, 'cancelled'::character varying, 'not_manufactured'::character varying])::text[]))))))),
    CONSTRAINT ck_discrepancy_outcome_category CHECK (((resolution_outcome IS NULL) OR ((resolution_outcome)::text = ANY ((ARRAY['resolved_without_change'::character varying, 'cancelled'::character varying])::text[])) OR (((category)::text = 'manufacturing_defect'::text) AND ((resolution_outcome)::text = ANY ((ARRAY['usable'::character varying, 'not_manufactured'::character varying])::text[]))))),
    CONSTRAINT ck_discrepancy_source CHECK (((((report_source)::text = ANY ((ARRAY['receiver_confirmation'::character varying, 'legacy_reconciliation'::character varying])::text[])) AND ((category)::text = 'missing_item'::text) AND (originating_handover_id IS NOT NULL)) OR (((report_source)::text = ANY ((ARRAY['legacy_manual'::character varying, 'supervisor_report'::character varying, 'worker_report'::character varying])::text[])) AND (originating_handover_id IS NULL)))),
    CONSTRAINT ck_item_discrepancies_category CHECK (((category)::text = ANY ((ARRAY['missing_item'::character varying, 'manufacturing_defect'::character varying, 'incorrect_item'::character varying, 'handover_inconsistency'::character varying, 'other'::character varying])::text[]))),
    CONSTRAINT ck_item_discrepancies_description CHECK (((description)::text ~ '[^[:space:]]'::text)),
    CONSTRAINT ck_item_discrepancies_resolution CHECK (((((status)::text = 'open'::text) AND (resolved_by IS NULL) AND (resolution_note IS NULL) AND (resolved_at IS NULL)) OR (((status)::text = 'resolved'::text) AND (resolved_by IS NOT NULL) AND (resolution_note IS NOT NULL) AND ((resolution_note)::text ~ '[^[:space:]]'::text) AND (resolved_at IS NOT NULL) AND (resolved_at >= reported_at))))
);
ALTER TABLE ONLY iomdms.stock_item_discrepancies ALTER COLUMN discrepancy_id SET (pg_attver=29919672);
ALTER TABLE ONLY iomdms.stock_item_discrepancies ALTER COLUMN stock_item_id SET (pg_attver=29919672);
ALTER TABLE ONLY iomdms.stock_item_discrepancies ALTER COLUMN reported_by SET (pg_attver=29919672);
ALTER TABLE ONLY iomdms.stock_item_discrepancies ALTER COLUMN category SET (pg_attver=29919672);
ALTER TABLE ONLY iomdms.stock_item_discrepancies ALTER COLUMN description SET (pg_attver=29919672);
ALTER TABLE ONLY iomdms.stock_item_discrepancies ALTER COLUMN status SET (pg_attver=29919672);
ALTER TABLE ONLY iomdms.stock_item_discrepancies ALTER COLUMN reported_at SET (pg_attver=29919672);
ALTER TABLE ONLY iomdms.stock_item_discrepancies ALTER COLUMN resolved_by SET (pg_attver=29919672);
ALTER TABLE ONLY iomdms.stock_item_discrepancies ALTER COLUMN resolution_note SET (pg_attver=29919672);
ALTER TABLE ONLY iomdms.stock_item_discrepancies ALTER COLUMN resolved_at SET (pg_attver=29919672);
ALTER TABLE ONLY iomdms.stock_item_discrepancies ALTER COLUMN originating_handover_id SET (pg_attver=39363504);
ALTER TABLE ONLY iomdms.stock_item_discrepancies ALTER COLUMN report_source SET (pg_attver=39363968);
ALTER TABLE ONLY iomdms.stock_item_discrepancies ALTER COLUMN recorded_at SET (pg_attver=39365856);
ALTER TABLE ONLY iomdms.stock_item_discrepancies ALTER COLUMN resolution_outcome SET (pg_attver=39367072);


--
-- Name: stock_item_net_no_seq; Type: SEQUENCE; Schema: iomdms; Owner: -
--

CREATE SEQUENCE iomdms.stock_item_net_no_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: stock_item_sections; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.stock_item_sections (
    stock_item_id uuid NOT NULL,
    top_percent smallint NOT NULL,
    left_percent smallint NOT NULL,
    back_percent smallint NOT NULL,
    right_percent smallint NOT NULL,
    bottom_percent smallint NOT NULL,
    revision bigint NOT NULL,
    last_submission_id uuid NOT NULL,
    updated_by uuid NOT NULL,
    updated_at timestamp with time zone NOT NULL,
    CONSTRAINT ck_stock_item_sections_sequential CHECK (((top_percent = ANY (ARRAY[0, 100])) AND (left_percent = ANY (ARRAY[0, 100])) AND (back_percent = ANY (ARRAY[0, 100])) AND (right_percent = ANY (ARRAY[0, 100])) AND (bottom_percent = ANY (ARRAY[0, 100])) AND (top_percent >= left_percent) AND (left_percent >= back_percent) AND (back_percent >= right_percent) AND (right_percent >= bottom_percent))),
    CONSTRAINT stock_item_sections_back_percent_check CHECK (((back_percent >= 0) AND (back_percent <= 100))),
    CONSTRAINT stock_item_sections_bottom_percent_check CHECK (((bottom_percent >= 0) AND (bottom_percent <= 100))),
    CONSTRAINT stock_item_sections_left_percent_check CHECK (((left_percent >= 0) AND (left_percent <= 100))),
    CONSTRAINT stock_item_sections_revision_check CHECK ((revision > 0)),
    CONSTRAINT stock_item_sections_right_percent_check CHECK (((right_percent >= 0) AND (right_percent <= 100))),
    CONSTRAINT stock_item_sections_top_percent_check CHECK (((top_percent >= 0) AND (top_percent <= 100)))
);
ALTER TABLE ONLY iomdms.stock_item_sections ALTER COLUMN stock_item_id SET (pg_attver=39399560);
ALTER TABLE ONLY iomdms.stock_item_sections ALTER COLUMN top_percent SET (pg_attver=39399560);
ALTER TABLE ONLY iomdms.stock_item_sections ALTER COLUMN left_percent SET (pg_attver=39399560);
ALTER TABLE ONLY iomdms.stock_item_sections ALTER COLUMN back_percent SET (pg_attver=39399560);
ALTER TABLE ONLY iomdms.stock_item_sections ALTER COLUMN right_percent SET (pg_attver=39399560);
ALTER TABLE ONLY iomdms.stock_item_sections ALTER COLUMN bottom_percent SET (pg_attver=39399560);
ALTER TABLE ONLY iomdms.stock_item_sections ALTER COLUMN revision SET (pg_attver=39399560);
ALTER TABLE ONLY iomdms.stock_item_sections ALTER COLUMN last_submission_id SET (pg_attver=39399560);
ALTER TABLE ONLY iomdms.stock_item_sections ALTER COLUMN updated_by SET (pg_attver=39399560);
ALTER TABLE ONLY iomdms.stock_item_sections ALTER COLUMN updated_at SET (pg_attver=39399560);


--
-- Name: stock_items; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.stock_items (
    item_id uuid DEFAULT gen_random_uuid() NOT NULL,
    stock_id uuid NOT NULL,
    net_type_id uuid NOT NULL,
    monthly_earning_id uuid,
    unique_net_no character varying(120) NOT NULL,
    status character varying(40) DEFAULT 'planned'::character varying NOT NULL,
    progress_percent integer DEFAULT 0 NOT NULL,
    completed_at timestamp with time zone,
    verified_at timestamp with time zone,
    verified_by uuid,
    applied_unit_price numeric(12,2) NOT NULL,
    CONSTRAINT ck_stock_items_1 CHECK (((progress_percent >= 0) AND (progress_percent <= 100))),
    CONSTRAINT ck_stock_items_2 CHECK ((applied_unit_price >= (0)::numeric)),
    CONSTRAINT ck_stock_items_earnings_requires_verification CHECK (((monthly_earning_id IS NULL) OR ((status)::text = 'verified'::text))),
    CONSTRAINT ck_stock_items_payable CHECK (((monthly_earning_id IS NULL) OR ((status)::text = 'verified'::text))),
    CONSTRAINT ck_stock_items_workflow CHECK (((((status)::text = 'planned'::text) AND (progress_percent = 0) AND (completed_at IS NULL) AND (verified_at IS NULL) AND (verified_by IS NULL)) OR (((status)::text = ANY ((ARRAY['in_progress'::character varying, 'partially_completed'::character varying, 'not_manufactured'::character varying])::text[])) AND ((progress_percent >= 0) AND (progress_percent <= 99)) AND (completed_at IS NULL) AND (verified_at IS NULL) AND (verified_by IS NULL)) OR (((status)::text = 'completed'::text) AND (progress_percent = 100) AND (completed_at IS NOT NULL) AND (verified_at IS NULL) AND (verified_by IS NULL)) OR (((status)::text = 'cancelled'::text) AND (verified_at IS NULL) AND (verified_by IS NULL) AND (((progress_percent < 100) AND (completed_at IS NULL)) OR ((progress_percent = 100) AND (completed_at IS NOT NULL)))) OR (((status)::text = 'verified'::text) AND (progress_percent = 100) AND (completed_at IS NOT NULL) AND (verified_at IS NOT NULL) AND (verified_by IS NOT NULL) AND (verified_at >= completed_at))))
);
ALTER TABLE ONLY iomdms.stock_items ALTER COLUMN item_id SET (pg_attver=29628688);
ALTER TABLE ONLY iomdms.stock_items ALTER COLUMN stock_id SET (pg_attver=29628688);
ALTER TABLE ONLY iomdms.stock_items ALTER COLUMN net_type_id SET (pg_attver=29628688);
ALTER TABLE ONLY iomdms.stock_items ALTER COLUMN monthly_earning_id SET (pg_attver=29628688);
ALTER TABLE ONLY iomdms.stock_items ALTER COLUMN unique_net_no SET (pg_attver=29628688);
ALTER TABLE ONLY iomdms.stock_items ALTER COLUMN status SET (pg_attver=29628688);
ALTER TABLE ONLY iomdms.stock_items ALTER COLUMN progress_percent SET (pg_attver=29628688);
ALTER TABLE ONLY iomdms.stock_items ALTER COLUMN completed_at SET (pg_attver=29628688);
ALTER TABLE ONLY iomdms.stock_items ALTER COLUMN verified_at SET (pg_attver=29628688);
ALTER TABLE ONLY iomdms.stock_items ALTER COLUMN verified_by SET (pg_attver=29628688);
ALTER TABLE ONLY iomdms.stock_items ALTER COLUMN applied_unit_price SET (pg_attver=29628688);


--
-- Name: stocks; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.stocks (
    stock_id uuid DEFAULT gen_random_uuid() NOT NULL,
    outside_worker_id uuid NOT NULL,
    week_start_date date NOT NULL,
    planned_quantity integer NOT NULL,
    status character varying(40) NOT NULL,
    net_type_id uuid,
    CONSTRAINT ck_stocks_1 CHECK ((planned_quantity > 0)),
    CONSTRAINT ck_stocks_status CHECK (((status)::text = ANY ((ARRAY['planned'::character varying, 'nets_assigned'::character varying, 'in_progress'::character varying, 'completed'::character varying, 'cancelled'::character varying])::text[])))
);
ALTER TABLE ONLY iomdms.stocks ALTER COLUMN stock_id SET (pg_attver=29419888);
ALTER TABLE ONLY iomdms.stocks ALTER COLUMN outside_worker_id SET (pg_attver=29419888);
ALTER TABLE ONLY iomdms.stocks ALTER COLUMN week_start_date SET (pg_attver=29419888);
ALTER TABLE ONLY iomdms.stocks ALTER COLUMN planned_quantity SET (pg_attver=29419888);
ALTER TABLE ONLY iomdms.stocks ALTER COLUMN status SET (pg_attver=29419888);
ALTER TABLE ONLY iomdms.stocks ALTER COLUMN net_type_id SET (pg_attver=31117104);


--
-- Name: supervisor_employee_code_seq; Type: SEQUENCE; Schema: iomdms; Owner: -
--

CREATE SEQUENCE iomdms.supervisor_employee_code_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: supervisor_zone_assignments; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.supervisor_zone_assignments (
    assignment_id uuid DEFAULT gen_random_uuid() NOT NULL,
    manager_id uuid NOT NULL,
    supervisor_id uuid NOT NULL,
    zone_id uuid NOT NULL,
    effective_from date NOT NULL,
    effective_to date NOT NULL,
    status character varying(40) NOT NULL,
    assigned_at timestamp with time zone DEFAULT now() NOT NULL,
    description text,
    cancelled_at timestamp with time zone,
    cancelled_by uuid,
    cancellation_reason text,
    renewed_from_assignment_id uuid,
    occupancy_period daterange GENERATED ALWAYS AS (daterange(effective_from,
CASE
    WHEN ((status)::text = 'cancelled'::text) THEN ((cancelled_at AT TIME ZONE 'Asia/Colombo'::text))::date
    ELSE (effective_to + 1)
END, '[)'::text)) STORED,
    CONSTRAINT ck_supervisor_zone_assignments_1 CHECK (((effective_to IS NULL) OR (effective_to >= effective_from))),
    CONSTRAINT ck_supervisor_zone_assignments_cancel CHECK (((((status)::text = 'cancelled'::text) AND (cancelled_at IS NOT NULL) AND (cancelled_by IS NOT NULL) AND (cancellation_reason IS NOT NULL) AND (length(btrim(cancellation_reason)) >= 10) AND ((((cancelled_at AT TIME ZONE 'Asia/Colombo'::text))::date >= effective_from) AND (((cancelled_at AT TIME ZONE 'Asia/Colombo'::text))::date <= effective_to))) OR (((status)::text <> 'cancelled'::text) AND (cancelled_at IS NULL) AND (cancelled_by IS NULL) AND (cancellation_reason IS NULL)))),
    CONSTRAINT ck_supervisor_zone_assignments_renewal CHECK (((renewed_from_assignment_id IS NULL) OR (renewed_from_assignment_id <> assignment_id))),
    CONSTRAINT ck_supervisor_zone_assignments_scheduled_renewal CHECK ((((status)::text <> 'scheduled'::text) OR (renewed_from_assignment_id IS NOT NULL))),
    CONSTRAINT ck_supervisor_zone_assignments_status CHECK (((status)::text = ANY ((ARRAY['active'::character varying, 'scheduled'::character varying, 'ended'::character varying, 'cancelled'::character varying])::text[])))
);
ALTER TABLE ONLY iomdms.supervisor_zone_assignments ALTER COLUMN assignment_id SET (pg_attver=29257104);
ALTER TABLE ONLY iomdms.supervisor_zone_assignments ALTER COLUMN manager_id SET (pg_attver=29257104);
ALTER TABLE ONLY iomdms.supervisor_zone_assignments ALTER COLUMN supervisor_id SET (pg_attver=29257104);
ALTER TABLE ONLY iomdms.supervisor_zone_assignments ALTER COLUMN zone_id SET (pg_attver=29257104);
ALTER TABLE ONLY iomdms.supervisor_zone_assignments ALTER COLUMN effective_from SET (pg_attver=29257104);
ALTER TABLE ONLY iomdms.supervisor_zone_assignments ALTER COLUMN effective_to SET (pg_attver=29257104);
ALTER TABLE ONLY iomdms.supervisor_zone_assignments ALTER COLUMN status SET (pg_attver=29257104);
ALTER TABLE ONLY iomdms.supervisor_zone_assignments ALTER COLUMN assigned_at SET (pg_attver=29257104);
ALTER TABLE ONLY iomdms.supervisor_zone_assignments ALTER COLUMN description SET (pg_attver=30999440);
ALTER TABLE ONLY iomdms.supervisor_zone_assignments ALTER COLUMN cancelled_at SET (pg_attver=30999888);
ALTER TABLE ONLY iomdms.supervisor_zone_assignments ALTER COLUMN cancelled_by SET (pg_attver=31000344);
ALTER TABLE ONLY iomdms.supervisor_zone_assignments ALTER COLUMN cancellation_reason SET (pg_attver=31000800);
ALTER TABLE ONLY iomdms.supervisor_zone_assignments ALTER COLUMN renewed_from_assignment_id SET (pg_attver=31001256);
ALTER TABLE ONLY iomdms.supervisor_zone_assignments ALTER COLUMN occupancy_period SET (pg_attver=31001720);


--
-- Name: supervisors; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.supervisors (
    user_id uuid NOT NULL
);
ALTER TABLE ONLY iomdms.supervisors ALTER COLUMN user_id SET (pg_attver=29211872);


--
-- Name: system_users; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.system_users (
    user_id uuid NOT NULL,
    name character varying(160) NOT NULL,
    profile_pic text,
    role character varying(40) NOT NULL,
    email character varying(254) NOT NULL,
    password_hash text NOT NULL,
    account_status character varying(40) DEFAULT 'active'::character varying NOT NULL,
    email_verified_at timestamp with time zone,
    remember_token character varying(100),
    two_factor_secret text,
    two_factor_recovery_codes text,
    two_factor_confirmed_at timestamp(0) without time zone,
    password_set_at timestamp with time zone,
    CONSTRAINT ck_system_users_account_status CHECK (((account_status)::text = ANY ((ARRAY['active'::character varying, 'deactivated'::character varying])::text[]))),
    CONSTRAINT ck_system_users_role CHECK (((role)::text = ANY ((ARRAY['admin'::character varying, 'manager'::character varying, 'supervisor'::character varying, 'outside_worker'::character varying, 'delivery_staff'::character varying])::text[])))
);
ALTER TABLE ONLY iomdms.system_users ALTER COLUMN user_id SET (pg_attver=28973360);
ALTER TABLE ONLY iomdms.system_users ALTER COLUMN name SET (pg_attver=28973360);
ALTER TABLE ONLY iomdms.system_users ALTER COLUMN profile_pic SET (pg_attver=28973360);
ALTER TABLE ONLY iomdms.system_users ALTER COLUMN role SET (pg_attver=28973360);
ALTER TABLE ONLY iomdms.system_users ALTER COLUMN email SET (pg_attver=28973360);
ALTER TABLE ONLY iomdms.system_users ALTER COLUMN password_hash SET (pg_attver=28973360);
ALTER TABLE ONLY iomdms.system_users ALTER COLUMN account_status SET (pg_attver=28973360);
ALTER TABLE ONLY iomdms.system_users ALTER COLUMN email_verified_at SET (pg_attver=30187864);
ALTER TABLE ONLY iomdms.system_users ALTER COLUMN remember_token SET (pg_attver=30187864);
ALTER TABLE ONLY iomdms.system_users ALTER COLUMN two_factor_secret SET (pg_attver=30187864);
ALTER TABLE ONLY iomdms.system_users ALTER COLUMN two_factor_recovery_codes SET (pg_attver=30187864);
ALTER TABLE ONLY iomdms.system_users ALTER COLUMN two_factor_confirmed_at SET (pg_attver=30187864);
ALTER TABLE ONLY iomdms.system_users ALTER COLUMN password_set_at SET (pg_attver=30187864);


--
-- Name: user_notifications; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.user_notifications (
    user_notification_id uuid DEFAULT gen_random_uuid() NOT NULL,
    notification_id uuid NOT NULL,
    user_id uuid NOT NULL,
    is_read boolean DEFAULT false NOT NULL,
    read_at timestamp with time zone
);
ALTER TABLE ONLY iomdms.user_notifications ALTER COLUMN user_notification_id SET (pg_attver=29146384);
ALTER TABLE ONLY iomdms.user_notifications ALTER COLUMN notification_id SET (pg_attver=29146384);
ALTER TABLE ONLY iomdms.user_notifications ALTER COLUMN user_id SET (pg_attver=29146384);
ALTER TABLE ONLY iomdms.user_notifications ALTER COLUMN is_read SET (pg_attver=29146384);
ALTER TABLE ONLY iomdms.user_notifications ALTER COLUMN read_at SET (pg_attver=29146384);


--
-- Name: vehicles; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.vehicles (
    vehicle_id uuid DEFAULT gen_random_uuid() NOT NULL,
    number character varying(40) NOT NULL,
    status character varying(40) NOT NULL,
    owner_delivery_staff_id uuid NOT NULL,
    CONSTRAINT ck_vehicles_status CHECK (((status)::text = ANY ((ARRAY['available'::character varying, 'unavailable'::character varying])::text[])))
);
ALTER TABLE ONLY iomdms.vehicles ALTER COLUMN vehicle_id SET (pg_attver=29338368);
ALTER TABLE ONLY iomdms.vehicles ALTER COLUMN number SET (pg_attver=29338368);
ALTER TABLE ONLY iomdms.vehicles ALTER COLUMN status SET (pg_attver=29338368);
ALTER TABLE ONLY iomdms.vehicles ALTER COLUMN owner_delivery_staff_id SET (pg_attver=29338368);


--
-- Name: worker_employee_code_seq; Type: SEQUENCE; Schema: iomdms; Owner: -
--

CREATE SEQUENCE iomdms.worker_employee_code_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: worker_qualifications; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.worker_qualifications (
    qualification_id uuid DEFAULT gen_random_uuid() NOT NULL,
    outside_worker_id uuid NOT NULL,
    net_type_id uuid NOT NULL,
    weekly_capacity integer NOT NULL,
    status character varying(20) DEFAULT 'qualified'::character varying NOT NULL,
    CONSTRAINT ck_worker_qualifications_capacity CHECK ((weekly_capacity >= 0)),
    CONSTRAINT ck_worker_qualifications_status CHECK (((status)::text = ANY ((ARRAY['qualified'::character varying, 'disqualified'::character varying])::text[])))
);
ALTER TABLE ONLY iomdms.worker_qualifications ALTER COLUMN qualification_id SET (pg_attver=29390488);
ALTER TABLE ONLY iomdms.worker_qualifications ALTER COLUMN outside_worker_id SET (pg_attver=29390488);
ALTER TABLE ONLY iomdms.worker_qualifications ALTER COLUMN net_type_id SET (pg_attver=29390488);
ALTER TABLE ONLY iomdms.worker_qualifications ALTER COLUMN weekly_capacity SET (pg_attver=29390488);
ALTER TABLE ONLY iomdms.worker_qualifications ALTER COLUMN status SET (pg_attver=31111360);


--
-- Name: zones; Type: TABLE; Schema: iomdms; Owner: -
--

CREATE TABLE iomdms.zones (
    zone_id uuid DEFAULT gen_random_uuid() NOT NULL,
    zone_name character varying(160) NOT NULL
);
ALTER TABLE ONLY iomdms.zones ALTER COLUMN zone_id SET (pg_attver=29000744);
ALTER TABLE ONLY iomdms.zones ALTER COLUMN zone_name SET (pg_attver=29000744);


--
-- Name: admins admins_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.admins
    ADD CONSTRAINT admins_pkey PRIMARY KEY (user_id);


--
-- Name: audit_logs audit_logs_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.audit_logs
    ADD CONSTRAINT audit_logs_pkey PRIMARY KEY (audit_id);


--
-- Name: availability_requests availability_requests_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.availability_requests
    ADD CONSTRAINT availability_requests_pkey PRIMARY KEY (request_id);


--
-- Name: company_staff company_staff_nic_key; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.company_staff
    ADD CONSTRAINT company_staff_nic_key UNIQUE (nic);


--
-- Name: company_staff company_staff_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.company_staff
    ADD CONSTRAINT company_staff_pkey PRIMARY KEY (user_id);


--
-- Name: delivery_staff delivery_staff_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.delivery_staff
    ADD CONSTRAINT delivery_staff_pkey PRIMARY KEY (user_id);


--
-- Name: driver_agreements driver_agreements_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.driver_agreements
    ADD CONSTRAINT driver_agreements_pkey PRIMARY KEY (agreement_id);


--
-- Name: driver_earnings driver_earnings_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.driver_earnings
    ADD CONSTRAINT driver_earnings_pkey PRIMARY KEY (driver_earning_id);


--
-- Name: driver_earnings driver_earnings_route_assignment_id_key; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.driver_earnings
    ADD CONSTRAINT driver_earnings_route_assignment_id_key UNIQUE (route_assignment_id);


--
-- Name: driver_leave_requests driver_leave_requests_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.driver_leave_requests
    ADD CONSTRAINT driver_leave_requests_pkey PRIMARY KEY (leave_request_id);


--
-- Name: driver_payments driver_payments_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.driver_payments
    ADD CONSTRAINT driver_payments_pkey PRIMARY KEY (driver_payment_id);


--
-- Name: equipment equipment_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.equipment
    ADD CONSTRAINT equipment_pkey PRIMARY KEY (equipment_id);


--
-- Name: equipment_request_items equipment_request_items_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.equipment_request_items
    ADD CONSTRAINT equipment_request_items_pkey PRIMARY KEY (request_item_id);


--
-- Name: equipment_requests equipment_requests_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.equipment_requests
    ADD CONSTRAINT equipment_requests_pkey PRIMARY KEY (request_id);


--
-- Name: supervisor_zone_assignments ex_supervisor_zone_assignments_supervisor; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.supervisor_zone_assignments
    ADD CONSTRAINT ex_supervisor_zone_assignments_supervisor EXCLUDE USING gist (supervisor_id WITH =, occupancy_period WITH &&);


--
-- Name: supervisor_zone_assignments ex_supervisor_zone_assignments_zone; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.supervisor_zone_assignments
    ADD CONSTRAINT ex_supervisor_zone_assignments_zone EXCLUDE USING gist (zone_id WITH =, occupancy_period WITH &&);


--
-- Name: location_updates location_updates_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.location_updates
    ADD CONSTRAINT location_updates_pkey PRIMARY KEY (location_id);


--
-- Name: managers managers_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.managers
    ADD CONSTRAINT managers_pkey PRIMARY KEY (user_id);


--
-- Name: monthly_earnings monthly_earnings_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.monthly_earnings
    ADD CONSTRAINT monthly_earnings_pkey PRIMARY KEY (earning_id);


--
-- Name: net_types net_types_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.net_types
    ADD CONSTRAINT net_types_pkey PRIMARY KEY (net_type_id);


--
-- Name: notifications notifications_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.notifications
    ADD CONSTRAINT notifications_pkey PRIMARY KEY (notification_id);


--
-- Name: outside_workers outside_workers_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.outside_workers
    ADD CONSTRAINT outside_workers_pkey PRIMARY KEY (user_id);


--
-- Name: payments payments_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.payments
    ADD CONSTRAINT payments_pkey PRIMARY KEY (payment_id);


--
-- Name: route_assignments route_assignments_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.route_assignments
    ADD CONSTRAINT route_assignments_pkey PRIMARY KEY (assign_id);


--
-- Name: route_stop_visits route_stop_visits_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.route_stop_visits
    ADD CONSTRAINT route_stop_visits_pkey PRIMARY KEY (visit_id);


--
-- Name: route_stops route_stops_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.route_stops
    ADD CONSTRAINT route_stops_pkey PRIMARY KEY (stop_id);


--
-- Name: routes routes_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.routes
    ADD CONSTRAINT routes_pkey PRIMARY KEY (route_id);


--
-- Name: stock_handover_items stock_handover_items_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_handover_items
    ADD CONSTRAINT stock_handover_items_pkey PRIMARY KEY (handover_id, stock_item_id);


--
-- Name: stock_handovers stock_handovers_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_handovers
    ADD CONSTRAINT stock_handovers_pkey PRIMARY KEY (handover_id);


--
-- Name: stock_item_discrepancies stock_item_discrepancies_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_item_discrepancies
    ADD CONSTRAINT stock_item_discrepancies_pkey PRIMARY KEY (discrepancy_id);


--
-- Name: stock_item_sections stock_item_sections_last_submission_id_key; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_item_sections
    ADD CONSTRAINT stock_item_sections_last_submission_id_key UNIQUE (last_submission_id);


--
-- Name: stock_item_sections stock_item_sections_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_item_sections
    ADD CONSTRAINT stock_item_sections_pkey PRIMARY KEY (stock_item_id);


--
-- Name: stock_items stock_items_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_items
    ADD CONSTRAINT stock_items_pkey PRIMARY KEY (item_id);


--
-- Name: stock_items stock_items_unique_net_no_key; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_items
    ADD CONSTRAINT stock_items_unique_net_no_key UNIQUE (unique_net_no);


--
-- Name: stocks stocks_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stocks
    ADD CONSTRAINT stocks_pkey PRIMARY KEY (stock_id);


--
-- Name: supervisor_zone_assignments supervisor_zone_assignments_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.supervisor_zone_assignments
    ADD CONSTRAINT supervisor_zone_assignments_pkey PRIMARY KEY (assignment_id);


--
-- Name: supervisors supervisors_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.supervisors
    ADD CONSTRAINT supervisors_pkey PRIMARY KEY (user_id);


--
-- Name: system_users system_users_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.system_users
    ADD CONSTRAINT system_users_pkey PRIMARY KEY (user_id);


--
-- Name: company_staff uq_company_staff_employee_code; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.company_staff
    ADD CONSTRAINT uq_company_staff_employee_code UNIQUE (employee_code);


--
-- Name: equipment_request_items uq_equipment_request_items_request_equipment; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.equipment_request_items
    ADD CONSTRAINT uq_equipment_request_items_request_equipment UNIQUE (equipment_request_id, equipment_id);


--
-- Name: route_assignments uq_route_assignments_1; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.route_assignments
    ADD CONSTRAINT uq_route_assignments_1 UNIQUE (assign_id, route_id);


--
-- Name: route_stop_visits uq_route_stop_visits_1; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.route_stop_visits
    ADD CONSTRAINT uq_route_stop_visits_1 UNIQUE (route_assignment_id, route_stop_id);


--
-- Name: route_stops uq_route_stops_1; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.route_stops
    ADD CONSTRAINT uq_route_stops_1 UNIQUE (route_id, stop_sequence);


--
-- Name: route_stops uq_route_stops_2; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.route_stops
    ADD CONSTRAINT uq_route_stops_2 UNIQUE (route_id, outside_worker_id);


--
-- Name: route_stops uq_route_stops_3; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.route_stops
    ADD CONSTRAINT uq_route_stops_3 UNIQUE (route_id, stop_id);


--
-- Name: user_notifications uq_user_notifications_1; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.user_notifications
    ADD CONSTRAINT uq_user_notifications_1 UNIQUE (notification_id, user_id);


--
-- Name: worker_qualifications uq_worker_qualifications_1; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.worker_qualifications
    ADD CONSTRAINT uq_worker_qualifications_1 UNIQUE (outside_worker_id, net_type_id);


--
-- Name: user_notifications user_notifications_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.user_notifications
    ADD CONSTRAINT user_notifications_pkey PRIMARY KEY (user_notification_id);


--
-- Name: vehicles vehicles_number_key; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.vehicles
    ADD CONSTRAINT vehicles_number_key UNIQUE (number);


--
-- Name: vehicles vehicles_owner_delivery_staff_id_key; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.vehicles
    ADD CONSTRAINT vehicles_owner_delivery_staff_id_key UNIQUE (owner_delivery_staff_id);


--
-- Name: vehicles vehicles_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.vehicles
    ADD CONSTRAINT vehicles_pkey PRIMARY KEY (vehicle_id);


--
-- Name: worker_qualifications worker_qualifications_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.worker_qualifications
    ADD CONSTRAINT worker_qualifications_pkey PRIMARY KEY (qualification_id);


--
-- Name: zones zones_pkey; Type: CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.zones
    ADD CONSTRAINT zones_pkey PRIMARY KEY (zone_id);


--
-- Name: idx_audit_logs_actor; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_audit_logs_actor ON iomdms.audit_logs USING btree (actor_user_id);


--
-- Name: idx_availability_requests_worker_week; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_availability_requests_worker_week ON iomdms.availability_requests USING btree (outside_worker_id, week_start_date);


--
-- Name: idx_delivery_staff_zone_id; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_delivery_staff_zone_id ON iomdms.delivery_staff USING btree (zone_id);


--
-- Name: idx_driver_agreements_driver; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_driver_agreements_driver ON iomdms.driver_agreements USING btree (delivery_staff_id);


--
-- Name: idx_driver_leave_requests_driver; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_driver_leave_requests_driver ON iomdms.driver_leave_requests USING btree (delivery_staff_id);


--
-- Name: idx_driver_payments_earning; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_driver_payments_earning ON iomdms.driver_payments USING btree (driver_earning_id);


--
-- Name: idx_equipment_request_items_equipment; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_equipment_request_items_equipment ON iomdms.equipment_request_items USING btree (equipment_id);


--
-- Name: idx_equipment_requests_worker; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_equipment_requests_worker ON iomdms.equipment_requests USING btree (outside_worker_id);


--
-- Name: idx_handover_pending_receiver; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_handover_pending_receiver ON iomdms.stock_handovers USING btree (to_user_id, offered_at) WHERE ((status)::text = 'pending'::text);


--
-- Name: idx_item_discrepancies_history; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_item_discrepancies_history ON iomdms.stock_item_discrepancies USING btree (stock_item_id, reported_at DESC);


--
-- Name: idx_item_discrepancies_open; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_item_discrepancies_open ON iomdms.stock_item_discrepancies USING btree (stock_item_id) WHERE ((status)::text = 'open'::text);


--
-- Name: idx_location_updates_assignment_recorded_at; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_location_updates_assignment_recorded_at ON iomdms.location_updates USING btree (route_assignment_id, recorded_at DESC);


--
-- Name: idx_monthly_earnings_worker; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_monthly_earnings_worker ON iomdms.monthly_earnings USING btree (outside_worker_id);


--
-- Name: idx_notifications_sender; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_notifications_sender ON iomdms.notifications USING btree (sender_user_id);


--
-- Name: idx_outside_workers_zone; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_outside_workers_zone ON iomdms.outside_workers USING btree (zone_id);


--
-- Name: idx_payments_monthly_earning; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_payments_monthly_earning ON iomdms.payments USING btree (monthly_earning_id);


--
-- Name: idx_route_assignments_agreement; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_route_assignments_agreement ON iomdms.route_assignments USING btree (driver_agreement_id);


--
-- Name: idx_route_assignments_distance_confirmer; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_route_assignments_distance_confirmer ON iomdms.route_assignments USING btree (dist_confirmed_by);


--
-- Name: idx_route_assignments_driver; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_route_assignments_driver ON iomdms.route_assignments USING btree (delivery_staff_id);


--
-- Name: idx_route_assignments_route; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_route_assignments_route ON iomdms.route_assignments USING btree (route_id);


--
-- Name: idx_route_assignments_vehicle; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_route_assignments_vehicle ON iomdms.route_assignments USING btree (vehicle_id);


--
-- Name: idx_route_stop_visits_assignment_route; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_route_stop_visits_assignment_route ON iomdms.route_stop_visits USING btree (route_assignment_id, route_id);


--
-- Name: idx_route_stop_visits_route_stop; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_route_stop_visits_route_stop ON iomdms.route_stop_visits USING btree (route_id, route_stop_id);


--
-- Name: idx_route_stops_worker; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_route_stops_worker ON iomdms.route_stops USING btree (outside_worker_id);


--
-- Name: idx_routes_zone; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_routes_zone ON iomdms.routes USING btree (zone_id);


--
-- Name: idx_stock_handover_items_stock_item; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_stock_handover_items_stock_item ON iomdms.stock_handover_items USING btree (stock_item_id);


--
-- Name: idx_stock_handovers_assignment; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_stock_handovers_assignment ON iomdms.stock_handovers USING btree (route_assignment_id);


--
-- Name: idx_stock_handovers_from_user; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_stock_handovers_from_user ON iomdms.stock_handovers USING btree (from_user_id);


--
-- Name: idx_stock_handovers_stock; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_stock_handovers_stock ON iomdms.stock_handovers USING btree (stock_id);


--
-- Name: idx_stock_handovers_to_user; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_stock_handovers_to_user ON iomdms.stock_handovers USING btree (to_user_id);


--
-- Name: idx_stock_handovers_visit; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_stock_handovers_visit ON iomdms.stock_handovers USING btree (route_stop_visit_id);


--
-- Name: idx_stock_items_monthly_earning; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_stock_items_monthly_earning ON iomdms.stock_items USING btree (monthly_earning_id);


--
-- Name: idx_stock_items_net_type; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_stock_items_net_type ON iomdms.stock_items USING btree (net_type_id);


--
-- Name: idx_stock_items_stock; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_stock_items_stock ON iomdms.stock_items USING btree (stock_id);


--
-- Name: idx_stock_items_verifier; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_stock_items_verifier ON iomdms.stock_items USING btree (verified_by);


--
-- Name: idx_stocks_net_type; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_stocks_net_type ON iomdms.stocks USING btree (net_type_id);


--
-- Name: idx_stocks_worker_week; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_stocks_worker_week ON iomdms.stocks USING btree (outside_worker_id, week_start_date);


--
-- Name: idx_supervisor_zone_assignments_manager; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_supervisor_zone_assignments_manager ON iomdms.supervisor_zone_assignments USING btree (manager_id);


--
-- Name: idx_supervisor_zone_assignments_supervisor; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_supervisor_zone_assignments_supervisor ON iomdms.supervisor_zone_assignments USING btree (supervisor_id);


--
-- Name: idx_supervisor_zone_assignments_zone; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_supervisor_zone_assignments_zone ON iomdms.supervisor_zone_assignments USING btree (zone_id);


--
-- Name: idx_user_notifications_user; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_user_notifications_user ON iomdms.user_notifications USING btree (user_id);


--
-- Name: idx_worker_qualifications_net_type; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX idx_worker_qualifications_net_type ON iomdms.worker_qualifications USING btree (net_type_id);


--
-- Name: ix_supervisor_zone_assignments_cancelled_by; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX ix_supervisor_zone_assignments_cancelled_by ON iomdms.supervisor_zone_assignments USING btree (cancelled_by) WHERE (cancelled_by IS NOT NULL);


--
-- Name: ix_supervisor_zone_assignments_supervisor_dates; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX ix_supervisor_zone_assignments_supervisor_dates ON iomdms.supervisor_zone_assignments USING btree (supervisor_id, effective_from, effective_to);


--
-- Name: ix_supervisor_zone_assignments_zone_dates; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE INDEX ix_supervisor_zone_assignments_zone_dates ON iomdms.supervisor_zone_assignments USING btree (zone_id, effective_from, effective_to);


--
-- Name: uq_availability_worker_week_open; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE UNIQUE INDEX uq_availability_worker_week_open ON iomdms.availability_requests USING btree (outside_worker_id, week_start_date) WHERE ((status)::text = ANY ((ARRAY['pending'::character varying, 'approved'::character varying])::text[]));


--
-- Name: uq_discrepancy_missing_handover_item; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE UNIQUE INDEX uq_discrepancy_missing_handover_item ON iomdms.stock_item_discrepancies USING btree (originating_handover_id, stock_item_id) WHERE (((category)::text = 'missing_item'::text) AND (originating_handover_id IS NOT NULL));


--
-- Name: uq_net_types_name_ci; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE UNIQUE INDEX uq_net_types_name_ci ON iomdms.net_types USING btree (lower((type_name)::text));


--
-- Name: uq_pending_net_receipt; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE UNIQUE INDEX uq_pending_net_receipt ON iomdms.stock_handover_items USING btree (stock_item_id) WHERE (verification_required AND ((outcome)::text = 'pending'::text));


--
-- Name: uq_stocks_worker_week_active; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE UNIQUE INDEX uq_stocks_worker_week_active ON iomdms.stocks USING btree (outside_worker_id, week_start_date) WHERE ((status)::text <> 'cancelled'::text);


--
-- Name: uq_supervisor_zone_assignments_renewal; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE UNIQUE INDEX uq_supervisor_zone_assignments_renewal ON iomdms.supervisor_zone_assignments USING btree (renewed_from_assignment_id) WHERE (renewed_from_assignment_id IS NOT NULL);


--
-- Name: uq_system_users_email_ci; Type: INDEX; Schema: iomdms; Owner: -
--

CREATE UNIQUE INDEX uq_system_users_email_ci ON iomdms.system_users USING btree (lower((email)::text));


--
-- Name: stock_items ct_stock_item_progress_aggregate; Type: TRIGGER; Schema: iomdms; Owner: -
--

CREATE CONSTRAINT TRIGGER ct_stock_item_progress_aggregate AFTER UPDATE ON iomdms.stock_items DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION iomdms.check_stock_item_section_aggregate();


--
-- Name: stock_item_sections ct_stock_item_sections_aggregate; Type: TRIGGER; Schema: iomdms; Owner: -
--

CREATE CONSTRAINT TRIGGER ct_stock_item_sections_aggregate AFTER INSERT OR UPDATE ON iomdms.stock_item_sections DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION iomdms.check_stock_item_section_aggregate();


--
-- Name: stock_handovers guard_receiver_handover; Type: TRIGGER; Schema: iomdms; Owner: -
--

CREATE TRIGGER guard_receiver_handover BEFORE INSERT OR DELETE OR UPDATE ON iomdms.stock_handovers FOR EACH ROW EXECUTE FUNCTION iomdms.guard_receiver_handover();


--
-- Name: stock_handover_items guard_receiver_handover_item; Type: TRIGGER; Schema: iomdms; Owner: -
--

CREATE TRIGGER guard_receiver_handover_item BEFORE INSERT OR DELETE OR UPDATE ON iomdms.stock_handover_items FOR EACH ROW EXECUTE FUNCTION iomdms.guard_receiver_handover_item();


--
-- Name: stock_item_sections trg_guard_stock_item_sections; Type: TRIGGER; Schema: iomdms; Owner: -
--

CREATE TRIGGER trg_guard_stock_item_sections BEFORE INSERT OR DELETE OR UPDATE ON iomdms.stock_item_sections FOR EACH ROW EXECUTE FUNCTION iomdms.guard_stock_item_sections();


--
-- Name: stock_item_discrepancies trg_net_discrepancy_history; Type: TRIGGER; Schema: iomdms; Owner: -
--

CREATE TRIGGER trg_net_discrepancy_history BEFORE INSERT OR DELETE OR UPDATE ON iomdms.stock_item_discrepancies FOR EACH ROW EXECUTE FUNCTION iomdms.guard_net_discrepancy_history();


--
-- Name: stock_items trg_net_terminal_status; Type: TRIGGER; Schema: iomdms; Owner: -
--

CREATE TRIGGER trg_net_terminal_status BEFORE UPDATE OF status ON iomdms.stock_items FOR EACH ROW EXECUTE FUNCTION iomdms.guard_net_terminal_status();


--
-- Name: admins fk_admins_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.admins
    ADD CONSTRAINT fk_admins_1 FOREIGN KEY (user_id) REFERENCES iomdms.system_users(user_id) ON DELETE CASCADE;


--
-- Name: audit_logs fk_audit_logs_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.audit_logs
    ADD CONSTRAINT fk_audit_logs_1 FOREIGN KEY (actor_user_id) REFERENCES iomdms.system_users(user_id) ON DELETE RESTRICT;


--
-- Name: availability_requests fk_availability_requests_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.availability_requests
    ADD CONSTRAINT fk_availability_requests_1 FOREIGN KEY (outside_worker_id) REFERENCES iomdms.outside_workers(user_id) ON DELETE RESTRICT;


--
-- Name: availability_requests fk_availability_requests_reviewer; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.availability_requests
    ADD CONSTRAINT fk_availability_requests_reviewer FOREIGN KEY (reviewed_by) REFERENCES iomdms.supervisors(user_id) ON DELETE RESTRICT;


--
-- Name: company_staff fk_company_staff_user; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.company_staff
    ADD CONSTRAINT fk_company_staff_user FOREIGN KEY (user_id) REFERENCES iomdms.system_users(user_id) ON DELETE CASCADE;


--
-- Name: delivery_staff fk_delivery_staff_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.delivery_staff
    ADD CONSTRAINT fk_delivery_staff_1 FOREIGN KEY (user_id) REFERENCES iomdms.company_staff(user_id) ON DELETE CASCADE;


--
-- Name: delivery_staff fk_delivery_staff_zone; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.delivery_staff
    ADD CONSTRAINT fk_delivery_staff_zone FOREIGN KEY (zone_id) REFERENCES iomdms.zones(zone_id) ON DELETE RESTRICT;


--
-- Name: stock_item_discrepancies fk_discrepancy_handover_item; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_item_discrepancies
    ADD CONSTRAINT fk_discrepancy_handover_item FOREIGN KEY (originating_handover_id, stock_item_id) REFERENCES iomdms.stock_handover_items(handover_id, stock_item_id) ON DELETE RESTRICT;


--
-- Name: driver_agreements fk_driver_agreements_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.driver_agreements
    ADD CONSTRAINT fk_driver_agreements_1 FOREIGN KEY (delivery_staff_id) REFERENCES iomdms.delivery_staff(user_id) ON DELETE RESTRICT;


--
-- Name: driver_earnings fk_driver_earnings_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.driver_earnings
    ADD CONSTRAINT fk_driver_earnings_1 FOREIGN KEY (route_assignment_id) REFERENCES iomdms.route_assignments(assign_id) ON DELETE RESTRICT;


--
-- Name: driver_leave_requests fk_driver_leave_requests_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.driver_leave_requests
    ADD CONSTRAINT fk_driver_leave_requests_1 FOREIGN KEY (delivery_staff_id) REFERENCES iomdms.delivery_staff(user_id) ON DELETE RESTRICT;


--
-- Name: driver_payments fk_driver_payments_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.driver_payments
    ADD CONSTRAINT fk_driver_payments_1 FOREIGN KEY (driver_earning_id) REFERENCES iomdms.driver_earnings(driver_earning_id) ON DELETE RESTRICT;


--
-- Name: equipment_request_items fk_equipment_request_items_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.equipment_request_items
    ADD CONSTRAINT fk_equipment_request_items_1 FOREIGN KEY (equipment_request_id) REFERENCES iomdms.equipment_requests(request_id) ON DELETE CASCADE;


--
-- Name: equipment_request_items fk_equipment_request_items_2; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.equipment_request_items
    ADD CONSTRAINT fk_equipment_request_items_2 FOREIGN KEY (equipment_id) REFERENCES iomdms.equipment(equipment_id) ON DELETE RESTRICT;


--
-- Name: equipment_requests fk_equipment_requests_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.equipment_requests
    ADD CONSTRAINT fk_equipment_requests_1 FOREIGN KEY (outside_worker_id) REFERENCES iomdms.outside_workers(user_id) ON DELETE RESTRICT;


--
-- Name: stock_item_discrepancies fk_item_discrepancies_item; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_item_discrepancies
    ADD CONSTRAINT fk_item_discrepancies_item FOREIGN KEY (stock_item_id) REFERENCES iomdms.stock_items(item_id) ON DELETE RESTRICT;


--
-- Name: stock_item_discrepancies fk_item_discrepancies_reporter; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_item_discrepancies
    ADD CONSTRAINT fk_item_discrepancies_reporter FOREIGN KEY (reported_by) REFERENCES iomdms.system_users(user_id) ON DELETE RESTRICT;


--
-- Name: stock_item_discrepancies fk_item_discrepancies_resolver; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_item_discrepancies
    ADD CONSTRAINT fk_item_discrepancies_resolver FOREIGN KEY (resolved_by) REFERENCES iomdms.supervisors(user_id) ON DELETE RESTRICT;


--
-- Name: location_updates fk_location_updates_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.location_updates
    ADD CONSTRAINT fk_location_updates_1 FOREIGN KEY (route_assignment_id) REFERENCES iomdms.route_assignments(assign_id) ON DELETE CASCADE;


--
-- Name: managers fk_managers_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.managers
    ADD CONSTRAINT fk_managers_1 FOREIGN KEY (user_id) REFERENCES iomdms.company_staff(user_id) ON DELETE CASCADE;


--
-- Name: monthly_earnings fk_monthly_earnings_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.monthly_earnings
    ADD CONSTRAINT fk_monthly_earnings_1 FOREIGN KEY (outside_worker_id) REFERENCES iomdms.outside_workers(user_id) ON DELETE RESTRICT;


--
-- Name: notifications fk_notifications_sender; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.notifications
    ADD CONSTRAINT fk_notifications_sender FOREIGN KEY (sender_user_id) REFERENCES iomdms.system_users(user_id) ON DELETE RESTRICT;


--
-- Name: outside_workers fk_outside_workers_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.outside_workers
    ADD CONSTRAINT fk_outside_workers_1 FOREIGN KEY (user_id) REFERENCES iomdms.company_staff(user_id) ON DELETE CASCADE;


--
-- Name: outside_workers fk_outside_workers_2; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.outside_workers
    ADD CONSTRAINT fk_outside_workers_2 FOREIGN KEY (zone_id) REFERENCES iomdms.zones(zone_id) ON DELETE RESTRICT;


--
-- Name: payments fk_payments_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.payments
    ADD CONSTRAINT fk_payments_1 FOREIGN KEY (monthly_earning_id) REFERENCES iomdms.monthly_earnings(earning_id) ON DELETE RESTRICT;


--
-- Name: route_assignments fk_route_assignments_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.route_assignments
    ADD CONSTRAINT fk_route_assignments_1 FOREIGN KEY (route_id) REFERENCES iomdms.routes(route_id) ON DELETE RESTRICT;


--
-- Name: route_assignments fk_route_assignments_2; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.route_assignments
    ADD CONSTRAINT fk_route_assignments_2 FOREIGN KEY (delivery_staff_id) REFERENCES iomdms.delivery_staff(user_id) ON DELETE RESTRICT;


--
-- Name: route_assignments fk_route_assignments_3; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.route_assignments
    ADD CONSTRAINT fk_route_assignments_3 FOREIGN KEY (vehicle_id) REFERENCES iomdms.vehicles(vehicle_id) ON DELETE RESTRICT;


--
-- Name: route_assignments fk_route_assignments_4; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.route_assignments
    ADD CONSTRAINT fk_route_assignments_4 FOREIGN KEY (driver_agreement_id) REFERENCES iomdms.driver_agreements(agreement_id) ON DELETE RESTRICT;


--
-- Name: route_assignments fk_route_assignments_5; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.route_assignments
    ADD CONSTRAINT fk_route_assignments_5 FOREIGN KEY (dist_confirmed_by) REFERENCES iomdms.system_users(user_id) ON DELETE RESTRICT;


--
-- Name: route_stop_visits fk_route_stop_visits_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.route_stop_visits
    ADD CONSTRAINT fk_route_stop_visits_1 FOREIGN KEY (route_assignment_id, route_id) REFERENCES iomdms.route_assignments(assign_id, route_id) ON DELETE RESTRICT;


--
-- Name: route_stop_visits fk_route_stop_visits_2; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.route_stop_visits
    ADD CONSTRAINT fk_route_stop_visits_2 FOREIGN KEY (route_id, route_stop_id) REFERENCES iomdms.route_stops(route_id, stop_id) ON DELETE RESTRICT;


--
-- Name: route_stops fk_route_stops_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.route_stops
    ADD CONSTRAINT fk_route_stops_1 FOREIGN KEY (route_id) REFERENCES iomdms.routes(route_id) ON DELETE CASCADE;


--
-- Name: route_stops fk_route_stops_2; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.route_stops
    ADD CONSTRAINT fk_route_stops_2 FOREIGN KEY (outside_worker_id) REFERENCES iomdms.outside_workers(user_id) ON DELETE RESTRICT;


--
-- Name: routes fk_routes_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.routes
    ADD CONSTRAINT fk_routes_1 FOREIGN KEY (zone_id) REFERENCES iomdms.zones(zone_id) ON DELETE RESTRICT;


--
-- Name: stock_handover_items fk_stock_handover_items_handover; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_handover_items
    ADD CONSTRAINT fk_stock_handover_items_handover FOREIGN KEY (handover_id) REFERENCES iomdms.stock_handovers(handover_id) ON DELETE RESTRICT;


--
-- Name: stock_handover_items fk_stock_handover_items_stock_item; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_handover_items
    ADD CONSTRAINT fk_stock_handover_items_stock_item FOREIGN KEY (stock_item_id) REFERENCES iomdms.stock_items(item_id) ON DELETE RESTRICT;


--
-- Name: stock_handovers fk_stock_handovers_assignment; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_handovers
    ADD CONSTRAINT fk_stock_handovers_assignment FOREIGN KEY (route_assignment_id) REFERENCES iomdms.route_assignments(assign_id) ON DELETE RESTRICT;


--
-- Name: stock_handovers fk_stock_handovers_from_user; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_handovers
    ADD CONSTRAINT fk_stock_handovers_from_user FOREIGN KEY (from_user_id) REFERENCES iomdms.system_users(user_id) ON DELETE RESTRICT;


--
-- Name: stock_handovers fk_stock_handovers_stock; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_handovers
    ADD CONSTRAINT fk_stock_handovers_stock FOREIGN KEY (stock_id) REFERENCES iomdms.stocks(stock_id) ON DELETE RESTRICT;


--
-- Name: stock_handovers fk_stock_handovers_to_user; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_handovers
    ADD CONSTRAINT fk_stock_handovers_to_user FOREIGN KEY (to_user_id) REFERENCES iomdms.system_users(user_id) ON DELETE RESTRICT;


--
-- Name: stock_handovers fk_stock_handovers_visit; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_handovers
    ADD CONSTRAINT fk_stock_handovers_visit FOREIGN KEY (route_stop_visit_id) REFERENCES iomdms.route_stop_visits(visit_id) ON DELETE RESTRICT;


--
-- Name: stock_items fk_stock_items_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_items
    ADD CONSTRAINT fk_stock_items_1 FOREIGN KEY (stock_id) REFERENCES iomdms.stocks(stock_id) ON DELETE RESTRICT;


--
-- Name: stock_items fk_stock_items_2; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_items
    ADD CONSTRAINT fk_stock_items_2 FOREIGN KEY (net_type_id) REFERENCES iomdms.net_types(net_type_id) ON DELETE RESTRICT;


--
-- Name: stock_items fk_stock_items_3; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_items
    ADD CONSTRAINT fk_stock_items_3 FOREIGN KEY (monthly_earning_id) REFERENCES iomdms.monthly_earnings(earning_id) ON DELETE RESTRICT;


--
-- Name: stock_items fk_stock_items_4; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_items
    ADD CONSTRAINT fk_stock_items_4 FOREIGN KEY (verified_by) REFERENCES iomdms.supervisors(user_id) ON DELETE RESTRICT;


--
-- Name: stocks fk_stocks_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stocks
    ADD CONSTRAINT fk_stocks_1 FOREIGN KEY (outside_worker_id) REFERENCES iomdms.outside_workers(user_id) ON DELETE RESTRICT;


--
-- Name: stocks fk_stocks_planned_net_type; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stocks
    ADD CONSTRAINT fk_stocks_planned_net_type FOREIGN KEY (net_type_id) REFERENCES iomdms.net_types(net_type_id) ON DELETE RESTRICT;


--
-- Name: supervisor_zone_assignments fk_supervisor_zone_assignments_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.supervisor_zone_assignments
    ADD CONSTRAINT fk_supervisor_zone_assignments_1 FOREIGN KEY (manager_id) REFERENCES iomdms.managers(user_id) ON DELETE RESTRICT;


--
-- Name: supervisor_zone_assignments fk_supervisor_zone_assignments_2; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.supervisor_zone_assignments
    ADD CONSTRAINT fk_supervisor_zone_assignments_2 FOREIGN KEY (supervisor_id) REFERENCES iomdms.supervisors(user_id) ON DELETE RESTRICT;


--
-- Name: supervisor_zone_assignments fk_supervisor_zone_assignments_3; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.supervisor_zone_assignments
    ADD CONSTRAINT fk_supervisor_zone_assignments_3 FOREIGN KEY (zone_id) REFERENCES iomdms.zones(zone_id) ON DELETE RESTRICT;


--
-- Name: supervisor_zone_assignments fk_supervisor_zone_assignments_cancelled_by; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.supervisor_zone_assignments
    ADD CONSTRAINT fk_supervisor_zone_assignments_cancelled_by FOREIGN KEY (cancelled_by) REFERENCES iomdms.managers(user_id) ON DELETE RESTRICT;


--
-- Name: supervisor_zone_assignments fk_supervisor_zone_assignments_renewal; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.supervisor_zone_assignments
    ADD CONSTRAINT fk_supervisor_zone_assignments_renewal FOREIGN KEY (renewed_from_assignment_id) REFERENCES iomdms.supervisor_zone_assignments(assignment_id) ON DELETE RESTRICT;


--
-- Name: supervisors fk_supervisors_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.supervisors
    ADD CONSTRAINT fk_supervisors_1 FOREIGN KEY (user_id) REFERENCES iomdms.company_staff(user_id) ON DELETE CASCADE;


--
-- Name: user_notifications fk_user_notifications_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.user_notifications
    ADD CONSTRAINT fk_user_notifications_1 FOREIGN KEY (notification_id) REFERENCES iomdms.notifications(notification_id) ON DELETE CASCADE;


--
-- Name: user_notifications fk_user_notifications_2; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.user_notifications
    ADD CONSTRAINT fk_user_notifications_2 FOREIGN KEY (user_id) REFERENCES iomdms.system_users(user_id) ON DELETE CASCADE;


--
-- Name: vehicles fk_vehicles_owner; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.vehicles
    ADD CONSTRAINT fk_vehicles_owner FOREIGN KEY (owner_delivery_staff_id) REFERENCES iomdms.delivery_staff(user_id) ON DELETE RESTRICT;


--
-- Name: worker_qualifications fk_worker_qualifications_1; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.worker_qualifications
    ADD CONSTRAINT fk_worker_qualifications_1 FOREIGN KEY (outside_worker_id) REFERENCES iomdms.outside_workers(user_id) ON DELETE RESTRICT;


--
-- Name: worker_qualifications fk_worker_qualifications_2; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.worker_qualifications
    ADD CONSTRAINT fk_worker_qualifications_2 FOREIGN KEY (net_type_id) REFERENCES iomdms.net_types(net_type_id) ON DELETE RESTRICT;


--
-- Name: stock_handover_items stock_handover_items_verified_by_fkey; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_handover_items
    ADD CONSTRAINT stock_handover_items_verified_by_fkey FOREIGN KEY (verified_by) REFERENCES iomdms.system_users(user_id) ON DELETE RESTRICT;


--
-- Name: stock_handovers stock_handovers_receiver_confirmed_by_fkey; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_handovers
    ADD CONSTRAINT stock_handovers_receiver_confirmed_by_fkey FOREIGN KEY (receiver_confirmed_by) REFERENCES iomdms.system_users(user_id) ON DELETE RESTRICT;


--
-- Name: stock_item_sections stock_item_sections_stock_item_id_fkey; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_item_sections
    ADD CONSTRAINT stock_item_sections_stock_item_id_fkey FOREIGN KEY (stock_item_id) REFERENCES iomdms.stock_items(item_id) ON DELETE RESTRICT;


--
-- Name: stock_item_sections stock_item_sections_updated_by_fkey; Type: FK CONSTRAINT; Schema: iomdms; Owner: -
--

ALTER TABLE ONLY iomdms.stock_item_sections
    ADD CONSTRAINT stock_item_sections_updated_by_fkey FOREIGN KEY (updated_by) REFERENCES iomdms.outside_workers(user_id) ON DELETE RESTRICT;


--
-- PostgreSQL database dump complete
--
