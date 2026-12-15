import type {
    MetricUnavailableReason,
    MonitoringStatus,
} from '@/types/monitoring';

/**
 * Static interface text of the monitoring module. Everything else is sent
 * translated by the server. Keep text here so that it can be localized without
 * touching the components.
 */
export const locale = 'en';

export const statusLabels: Record<MonitoringStatus, string> = {
    healthy: 'Healthy',
    warning: 'Warning',
    critical: 'Critical',
    unknown: 'Unknown',
};

export const metricUnavailableLabels: Record<MetricUnavailableReason, string> =
    {
        not_collected: 'No data',
        not_supported: 'Not supported',
        failed: 'Could not be read',
    };
