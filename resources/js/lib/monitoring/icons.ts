import {
    Archive,
    Box,
    CalendarClock,
    Database,
    Globe,
    HardDrive,
    ListTodo,
    Server,
    ShieldCheck,
    Zap,
} from '@lucide/vue';
import type { LucideIcon } from '@lucide/vue';

const icons = new Map<string, LucideIcon>([
    ['archive', Archive],
    ['box', Box],
    ['calendar-clock', CalendarClock],
    ['database', Database],
    ['globe', Globe],
    ['hard-drive', HardDrive],
    ['list-todo', ListTodo],
    ['server', Server],
    ['shield-check', ShieldCheck],
    ['zap', Zap],
]);

/**
 * The icon for a key from config/monitoring.php. Keys that are not listed get a
 * generic icon, so a new target never breaks the page.
 */
export function resolveIcon(key: string): LucideIcon {
    return icons.get(key) ?? Server;
}
