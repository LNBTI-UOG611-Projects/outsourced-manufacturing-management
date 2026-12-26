export type DriverJourneyFilters = {
    week: string;
    week_start: string;
    assignment: string;
};
export type JourneyPeriod = { start: string; end: string };
export type DriverJourneyRoute = {
    assign_id: string;
    route_name: string;
    schedule_date: string;
    vehicle_number: string;
    status: 'scheduled' | 'in_progress' | 'completed';
    started_at?: string | null;
    finished_at?: string | null;
    can_start?: boolean;
    can_finish?: boolean;
    lock_reason?: string | null;
    completed_stops?: number;
    current_stop?: string | null;
    collected_quantity?: number;
};
export type DriverJourneyStop = {
    stop_id: string;
    stop_sequence: number;
    outside_worker_id: string;
    worker_name: string;
    latitude: string | number | null;
    longitude: string | number | null;
    status: 'pending' | 'arrived' | 'completed' | 'skipped';
    receipt_status: string;
    stock_id: string | null;
};
export type DriverJourneyProps = {
    companyReturn:
        | import('@/components/application/company-return-panel').CompanyReturnData
        | null;
    filters: DriverJourneyFilters;
    routes: DriverJourneyRoute[];
    selectedRoute: DriverJourneyRoute | null;
    stops: DriverJourneyStop[];
    periods: Record<
        string,
        { current: JourneyPeriod; upcoming: JourneyPeriod }
    >;
    previousWeeks: JourneyPeriod[];
    today: string;
    company: { latitude: number; longitude: number };
    simulationAllowed: boolean;
};
