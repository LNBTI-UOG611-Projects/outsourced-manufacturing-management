export const sectionKeys = ['top', 'left', 'back', 'right', 'bottom'] as const;
export type SectionKey = (typeof sectionKeys)[number];
export type NetSections = Record<SectionKey, number>;
export const sectionNames: Record<SectionKey, string> = {
    top: 'Top',
    left: 'Left side',
    back: 'Back',
    right: 'Right side',
    bottom: 'Bottom',
};
export const manufacturingFilters = {
    all: 'All NETs',
    not_started: 'Not Started',
    in_progress: 'In Progress',
    completed: 'Completed',
    partially_completed: 'Partially Completed',
    verified: 'Verified',
    problem_reported: 'Problem Reported',
    not_manufactured: 'Not Manufactured',
    cancelled: 'Cancelled',
};
export type ManufacturingStatus =
    | 'planned'
    | 'in_progress'
    | 'completed'
    | 'partially_completed'
    | 'verified'
    | 'not_manufactured'
    | 'cancelled';
export type ManufacturingNet = {
    item_id: string;
    net_number: string;
    type_name: string;
    status: ManufacturingStatus;
    progress_percent: number;
    completed_at: string | null;
    sections: NetSections | null;
    revision: number;
    legacy_breakdown: boolean;
    can_update: boolean;
    can_complete: boolean;
    can_report: boolean;
    next_step?: string;
    problems: {
        id: string;
        description: string;
        reported_at: string;
        status?: string;
        reporter_name?: string;
        reporter_role?: string;
    }[];
};
export type ManufacturingSummary = {
    type_names: string[];
    planned: number;
    received: number;
    in_progress: number;
    completed: number;
    verified: number;
    blocked: number;
    average_progress: number;
    awaiting_collection?: number;
};
export function manufacturingNextStep(net: ManufacturingNet): string {
    return net.next_step ?? 'Collection/Return Confirmation Requires Review';
}
export function manufacturingMessage(net: ManufacturingNet): string {
    if (net.problems.length && net.status !== 'cancelled')
        return 'Manufacturing Problem Reported — Awaiting Supervisor Inspection';
    return net.status === 'completed'
        ? `Manufacturing Completed — ${manufacturingNextStep(net)}`
        : manufacturingNextStep(net);
}
export function emptySections(): NetSections {
    return { top: 0, left: 0, back: 0, right: 0, bottom: 0 };
}
export function sectionOverall(sections: NetSections): number {
    let incomplete = false;
    let completed = 0;
    for (const key of sectionKeys) {
        const value = sections[key];
        if (value !== 0 && value !== 100)
            throw new RangeError('Stages must be not completed or completed.');
        if (incomplete && value === 100)
            throw new RangeError('Manufacturing stages must be consecutive.');
        incomplete ||= value === 0;
        completed += value === 100 ? 1 : 0;
    }
    return completed * 20;
}
export function stageTarget(saved: NetSections, target: number): NetSections {
    if (!Number.isInteger(target) || target < 0 || target > 5)
        throw new RangeError('Choose between zero and five completed stages.');
    const count = Math.max(sectionOverall(saved) / 20, target);
    return Object.fromEntries(
        sectionKeys.map((key, index) => [key, index < count ? 100 : 0]),
    ) as NetSections;
}
export function stageState(
    saved: NetSections,
    draft: NetSections,
    key: SectionKey,
) {
    return saved[key] === 100
        ? 'saved'
        : draft[key] === 100
          ? 'selected'
          : 'not_completed';
}
export function manufacturingState(net: ManufacturingNet): string {
    if (net.status === 'cancelled') return 'Cancelled';
    if (net.status === 'not_manufactured') return 'Not Manufactured';
    if (net.problems.length > 0) return 'Problem Reported';
    if (
        (net.status === 'planned' || net.status === 'in_progress') &&
        net.progress_percent === 0
    )
        return 'Not Started';
    return manufacturingFilters[
        net.status === 'planned' ? 'not_started' : net.status
    ];
}

/** Earlier nonzero aggregates have no trustworthy per-section breakdown. */
export function initialSections(net: ManufacturingNet): NetSections | null {
    if (net.sections) {
        try {
            return sectionOverall(net.sections) === net.progress_percent
                ? { ...net.sections }
                : null;
        } catch {
            return null;
        }
    }
    return net.progress_percent === 0 ? emptySections() : null;
}
