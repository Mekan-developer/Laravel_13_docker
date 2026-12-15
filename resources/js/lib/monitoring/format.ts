import { locale, metricUnavailableLabels } from '@/lib/monitoring/messages';
import type { ISODateTime, Metric, MetricData } from '@/types/monitoring';

const number = new Intl.NumberFormat(locale, { maximumFractionDigits: 1 });

const relativeTime = new Intl.RelativeTimeFormat(locale, { numeric: 'always' });

function formatUnit(value: number, unit: string): string {
    return new Intl.NumberFormat(locale, {
        style: 'unit',
        unit,
        unitDisplay: 'short',
        maximumFractionDigits: 1,
    }).format(value);
}

/** Uses steps of 1024, like PostgreSQL and Redis do. */
export function formatBytes(bytes: number): string {
    const units = ['byte', 'kilobyte', 'megabyte', 'gigabyte', 'terabyte'];
    let value = bytes;
    let unit = 0;

    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit++;
    }

    return formatUnit(value, units[unit]);
}

export function formatDuration(ms: number): string {
    if (ms < 1000) {
        return formatUnit(ms, 'millisecond');
    }

    if (ms < 60_000) {
        return formatUnit(ms / 1000, 'second');
    }

    return formatUnit(ms / 60_000, 'minute');
}

/** For example "40 seconds ago" or "in 12 days", relative to the given moment. */
export function formatRelativeTime(at: ISODateTime, now: Date): string {
    const seconds = Math.trunc((Date.parse(at) - now.getTime()) / 1000);
    const distance = Math.abs(seconds);

    if (distance < 60) {
        // Negative zero reads "0 seconds ago" instead of "in 0 seconds".
        return relativeTime.format(seconds === 0 ? -0 : seconds, 'second');
    }

    if (distance < 3600) {
        return relativeTime.format(Math.trunc(seconds / 60), 'minute');
    }

    if (distance < 86_400) {
        return relativeTime.format(Math.trunc(seconds / 3600), 'hour');
    }

    return relativeTime.format(Math.trunc(seconds / 86_400), 'day');
}

export function formatMetricData(data: MetricData, now: Date): string {
    switch (data.type) {
        case 'number':
            return number.format(data.value);
        case 'percent':
            return formatUnit(data.value, 'percent');
        case 'duration':
            return formatDuration(data.ms);
        case 'bytes':
            return formatBytes(data.value);
        case 'usage':
            return data.unit === 'bytes'
                ? `${formatBytes(data.used)} / ${formatBytes(data.limit)}`
                : `${number.format(data.used)} / ${number.format(data.limit)}`;
        case 'timestamp':
            return formatRelativeTime(data.at, now);
        case 'text':
            return data.value;
    }
}

/** An unavailable metric is always described in words. */
export function formatMetric(metric: Metric, now: Date): string {
    return metric.state === 'available'
        ? formatMetricData(metric.data, now)
        : metricUnavailableLabels[metric.reason];
}
