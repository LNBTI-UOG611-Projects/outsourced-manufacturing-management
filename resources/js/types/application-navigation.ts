import type { LucideIcon } from 'lucide-react';
export type ApplicationNavigationGroup = {
    label: string;
    items: { title: string; href?: string; icon: LucideIcon }[];
};
