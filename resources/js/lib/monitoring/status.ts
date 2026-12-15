import { CircleCheck, CircleHelp, OctagonX, TriangleAlert } from '@lucide/vue';
import type { LucideIcon } from '@lucide/vue';
import type { MonitoringStatus } from '@/types/monitoring';

export type StatusAppearance = {
    icon: LucideIcon;
    /** Dots, bars and other marks. Always pair them with an icon and a label. */
    mark: string;
    text: string;
    badge: string;
};

/**
 * How a status looks. The class names live here instead of app.css, so the
 * module can be moved to another project without changing its theme.
 */
export const statusAppearance: Record<MonitoringStatus, StatusAppearance> = {
    healthy: {
        icon: CircleCheck,
        mark: 'bg-emerald-600 dark:bg-emerald-500',
        text: 'text-emerald-700 dark:text-emerald-400',
        badge: 'border-transparent',
    },
    warning: {
        icon: TriangleAlert,
        mark: 'bg-amber-500 dark:bg-amber-400',
        text: 'text-amber-700 dark:text-amber-400',
        badge: 'border-transparent bg-amber-50 dark:bg-amber-400/10',
    },
    critical: {
        icon: OctagonX,
        mark: 'bg-red-600 dark:bg-red-500',
        text: 'text-red-700 dark:text-red-400',
        badge: 'border-transparent bg-red-50 dark:bg-red-400/10',
    },
    unknown: {
        icon: CircleHelp,
        mark: 'bg-neutral-400 dark:bg-neutral-500',
        text: 'text-muted-foreground',
        badge: 'border-dashed',
    },
};
