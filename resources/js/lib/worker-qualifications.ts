export type QualificationStatus = 'qualified' | 'disqualified';
export type Qualification = {
    qualification_id: string;
    net_type_id: string;
    type_name: string;
    weekly_capacity: number;
    status: QualificationStatus;
    net_type_status: string;
};
export type QualificationDraft = {
    qualification_id: string;
    weekly_capacity: string;
    status: QualificationStatus;
    expected_weekly_capacity: number;
    expected_status: QualificationStatus;
};

export function qualificationDrafts(
    qualifications: Qualification[],
): QualificationDraft[] {
    return qualifications.map((qualification) => ({
        qualification_id: qualification.qualification_id,
        weekly_capacity: String(qualification.weekly_capacity),
        status: qualification.status,
        expected_weekly_capacity: qualification.weekly_capacity,
        expected_status: qualification.status,
    }));
}

export function editQualificationDrafts(
    qualifications: Qualification[],
    selectedId: string,
    changes: Pick<QualificationDraft, 'weekly_capacity' | 'status'>,
): QualificationDraft[] {
    if (
        !qualifications.some((skill) => skill.qualification_id === selectedId)
    ) {
        throw new Error('The selected qualification is no longer available.');
    }
    return qualificationDrafts(qualifications).map((draft) =>
        draft.qualification_id === selectedId
            ? { ...draft, ...changes }
            : draft,
    );
}

export function availableQualificationTypes(
    types: { net_type_id: string; type_name: string }[],
    qualifications: Qualification[],
) {
    const existing = new Set(qualifications.map((skill) => skill.net_type_id));
    return types.filter((type) => !existing.has(type.net_type_id));
}
