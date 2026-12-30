import type { CustodyCounts, CustodyReceipt } from '@/lib/custody-history';

export type RoutePoint = { latitude: number; longitude: number };

export type RouteWorker = {
    user_id: string;
    name: string;
    employee_code: string;
    latitude: string | number | null;
    longitude: string | number | null;
    net_count?: number;
    stop_sequence?: number | null;
    visit_status?: 'pending' | 'arrived' | 'completed' | 'skipped' | null;
    arrived_at?: string | null;
    departed_at?: string | null;
    delivery?: {
        custody_status: string;
        counts: CustodyCounts;
        receipts: CustodyReceipt[];
    };
};

export type RouteAssignment = {
    assign_id: string;
    route_id: string;
    route_name: string;
    schedule_date: string;
    driver_name: string;
    driver_photo_url?: string | null;
    vehicle_number: string;
    stop_count: number;
    needs_handover: boolean;
    journey_progress: {
        completed: number;
        total: number;
        current_number: number | null;
        current_worker: string | null;
    };
    status: string;
    route_status: string;
    optimization_status: 'optimized' | 'not_optimized';
    stop_names: string[];
    protected_count: number;
    planned_dist_km: string | number | null;
    estimated_duration_min: number | null;
};

export type RoutePreview = {
    assignment: Omit<RouteAssignment, 'journey_progress' | 'needs_handover'> & {
        journey_progress?: RouteAssignment['journey_progress'];
    };
    workers: RouteWorker[];
    company: RoutePoint;
};
