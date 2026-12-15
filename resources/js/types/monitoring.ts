/**
 * Data the server sends to the monitoring pages. Statuses are resolved on the
 * server (App\Monitoring\Domain\StatusResolver) and are never derived here.
 */

export type MonitoringStatus = 'healthy' | 'warning' | 'critical' | 'unknown';

export type ISODateTime = string;

// Metrics

export type MetricData =
    | { type: 'number'; value: number }
    | { type: 'percent'; value: number }
    | { type: 'duration'; ms: number }
    | { type: 'bytes'; value: number }
    | { type: 'usage'; used: number; limit: number; unit: 'bytes' | 'count' }
    | { type: 'timestamp'; at: ISODateTime; display: 'since' | 'until' }
    | { type: 'text'; value: string };

export type MetricUnavailableReason =
    | 'not_collected'
    | 'not_supported'
    | 'failed';

/** An unavailable metric has no value, so it cannot be rendered as zero. */
export type Metric = { key: string; label: string } & (
    | {
          state: 'available';
          data: MetricData;
          status: MonitoringStatus | null;
      }
    | { state: 'unavailable'; reason: MetricUnavailableReason }
);

// Targets

export type MonitoringGroup = {
    key: string;
    label: string;
    display: 'cards' | 'rows';
};

export type CheckExecution =
    | { state: 'pending' }
    | {
          state: 'completed';
          checkedAt: ISODateTime;
          responseTimeMs: number | null;
      }
    | {
          state: 'failed';
          attemptedAt: ISODateTime;
          reason: 'timeout' | 'invalid_data' | 'internal_error';
      };

export type StatusBucket = {
    from: ISODateTime;
    to: ISODateTime;
    /** The worst status within the bucket. */
    status: MonitoringStatus;
};

export type MonitoringTarget = {
    id: string;
    name: string;
    typeLabel: string;
    /** See `resolveIcon`: an unfamiliar key falls back to a generic icon. */
    icon: string;
    /** The `key` of a `MonitoringGroup`. */
    group: string;
    required: boolean;
    configuration: 'configured' | 'not_configured';
    execution: CheckExecution;
    /** Null until the first check has been attempted. */
    freshness: 'fresh' | 'stale' | null;
    status: MonitoringStatus;
    lastKnownStatus: MonitoringStatus | null;
    lastHealthyAt: ISODateTime | null;
    statusMessage: string | null;
    intervalSeconds: number;
    primaryMetric: Metric | null;
    metrics: Metric[];
    statusHistory: StatusBucket[];
};

export type MonitoringTargetReference = { id: string; name: string };

// Incidents and activity

export type MonitoringIncident = {
    id: string;
    /** Null when the collector itself is affected. */
    target: MonitoringTargetReference | null;
    severity: 'warning' | 'critical';
    title: string;
    description: string | null;
    startedAt: ISODateTime;
    /** Null while the incident is active. */
    resolvedAt: ISODateTime | null;
};

export type ActivityEvent = {
    id: string;
    at: ISODateTime;
    target: MonitoringTargetReference | null;
    message: string;
} & (
    | { type: 'status_changed'; from: MonitoringStatus; to: MonitoringStatus }
    | { type: 'incident_opened' | 'incident_resolved'; incidentId: string }
    | { type: 'backup_succeeded' | 'backup_failed' }
);

// Overview page

export type MonitoringSnapshot = {
    /** Ages are measured from this moment, not from the browser's clock. */
    generatedAt: ISODateTime;
    collector: {
        state: 'running' | 'stopped' | 'never';
        cause: 'scheduler_stopped' | 'collector_failing' | null;
        lastCompletedAt: ISODateTime | null;
    };
    overall: {
        status: MonitoringStatus;
        counts: Record<MonitoringStatus, number>;
        /** Optional targets that are not configured. Not part of `counts`. */
        notConfigured: number;
    };
    groups: MonitoringGroup[];
    targets: MonitoringTarget[];
    incidents: MonitoringIncident[];
};

export type MonitoringOverviewProps = {
    snapshot: MonitoringSnapshot;
    activity: ActivityEvent[];
};

// Target page

export type MetricSeries = {
    key: string;
    label: string;
    unit: 'ms' | 'bytes' | 'percent' | 'count';
    thresholds: { warning: number | null; critical: number | null };
    /** A null value is a gap in the data, not zero. */
    points: { at: ISODateTime; value: number | null }[];
};

export type CheckRecord = {
    id: string;
    at: ISODateTime;
    status: MonitoringStatus;
    responseTimeMs: number | null;
    message: string | null;
};

export type MonitoringRange = '1h' | '24h' | '7d' | '30d';

export type MonitoringTargetProps = {
    generatedAt: ISODateTime;
    target: MonitoringTarget;
    range: MonitoringRange;
    series: MetricSeries[];
    incidents: MonitoringIncident[];
    recentChecks: CheckRecord[];
    metadata: { label: string; value: string }[];
};
