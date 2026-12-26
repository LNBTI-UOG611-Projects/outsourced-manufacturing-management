export type WorkerProfileTab = 'personal' | 'qualifications';
export type WorkerProfileState = {
    accountId: string | null;
    tab: WorkerProfileTab;
};

export function openWorkerProfile(
    accountId: string | null,
    entry: 'see-more' | 'manage-qualifications' = 'see-more',
): WorkerProfileState {
    return {
        accountId,
        tab:
            accountId && entry === 'manage-qualifications'
                ? 'qualifications'
                : 'personal',
    };
}

export function selectWorkerProfileTab(
    current: WorkerProfileState,
    tab: WorkerProfileTab,
): WorkerProfileState {
    return current.accountId ? { ...current, tab } : current;
}
