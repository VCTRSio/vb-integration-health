// Presentation vocabulary for the health board. Kept out of entry.tsx so it is
// unit-testable without a DOM (and without the host-injected React).
//
// target_ref is an opaque UUID in every known writer (an OAuth connection id, a
// syndication destination id, a feed source id) and no sanctioned core seam
// resolves it to a human name. So we make the TYPE readable and leave the ref
// short + copyable rather than inventing a name we cannot verify.
export const INTEGRATION_LABELS: Record<string, string> = {
  oauth_token_refresh: 'OAuth token refresh',
  context_syndication: 'Context syndication',
  inventory_feed_poll: 'Inventory feed poll',
};

export function labelFor(type: string): string {
  return INTEGRATION_LABELS[type] ?? type;
}

// "No cadence" deliberately does NOT read as healthy: the integration reported
// but declared no schedule, so nothing is watching it.
export const STATE_LABELS: Record<string, string> = {
  healthy: 'Healthy',
  running: 'Running',
  failing: 'Last run failed',
  overdue: 'Overdue',
  stuck: 'Stuck',
  no_cadence: 'No schedule declared',
};

// The API sends overdueSeconds = null for every state except `overdue`, and null
// is the COMMON case (a row inside its grace window reads healthy with no
// duration). An empty string is the honest rendering — "0m" or a dash would read
// as a measurement that was never taken.
export function formatOverdue(seconds: number | null): string {
  if (seconds === null || seconds <= 0) return '';
  if (seconds < 3600) return `${Math.floor(seconds / 60)}m`;
  if (seconds < 86400) return `${Math.floor(seconds / 3600)}h`;
  return `${Math.floor(seconds / 86400)}d`;
}
