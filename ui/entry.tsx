// ESM single-bundle UI for the extracted vb-integration-health plugin.
//
// Runtime model: React / ReactDOM / the host UI kit are injected via `host` at
// mount — this file NEVER imports react. The only things bundled into
// dist/entry.js are this code, the vendored @vctrs/plugin-ui client kit, and
// axios (pulled in by the kit). All chrome (layout / page container / head) is
// dropped; the host provides it.
//
// Data layer: the vendored kit at ./plugin-ui/client.ts. apiGet unwraps the
// canonical {traceId, data, status} envelope.
import { apiGet, createApiClient } from './plugin-ui/client';
import { formatOverdue, labelFor, STATE_LABELS } from './labels';

type Host = {
  React: typeof import('react');
  ReactDOM: typeof import('react-dom/client');
  ui: Record<string, any>;
};

type PluginModule = {
  mount(el: HTMLElement, host: Host, props: any): (() => void) | void;
};

// One session-cookie-authed client for the whole plugin surface.
const api = createApiClient('/api/v1/vb-integration-health');

type BoardRow = {
  integrationType: string;
  targetRef: string;
  state: string;
  needsAttention: boolean;
  lastStatus: string;
  startedAt: string | null;
  finishedAt: string | null;
  expectedNextAt: string | null;
  overdueSeconds: number | null;
};

type Coverage = { monitoredCount: number; requiresRecordedRun: boolean };

type Board = { rows: BoardRow[]; coverage: Coverage | null };

// React reconciliation key for one row. A bare `type|ref` join is NOT injective
// — ('a|b','c') and ('a','b|c') collide — and a duplicate key makes React reuse
// the wrong row's DOM. Percent-encoding both halves escapes the separator (| →
// %7C), so the join can only be produced by one pair. UI-local: this does not
// have to match the server's identity key.
function rowKey(row: BoardRow): string {
  return `${encodeURIComponent(row.integrationType)}|${encodeURIComponent(row.targetRef ?? '')}`;
}

const plugin: PluginModule = {
  mount(el, host) {
    const { React, ReactDOM } = host;
    // Elements are built with createElement rather than JSX on purpose: JSX would
    // compile to an import of react/jsx-runtime, which the bundle must not carry
    // (React arrives via `host`, and dist/entry.js ships zero bare imports).
    const h = React.createElement;

    function App() {
      const [rows, setRows] = React.useState<BoardRow[]>([]);
      const [coverage, setCoverage] = React.useState<Coverage | null>(null);
      const [error, setError] = React.useState<string | null>(null);
      const [loading, setLoading] = React.useState(true);

      React.useEffect(() => {
        apiGet<Board>('/board', api)
          .then((data) => {
            setRows(data?.rows ?? []);
            setCoverage(data?.coverage ?? null);
          })
          .catch(() => setError('Could not load the integration health board.'))
          .finally(() => setLoading(false));
      }, []);

      if (loading) return h('p', null, 'Loading integration health…');
      if (error) return h('p', { role: 'alert' }, error);

      const header = h(
        'thead',
        null,
        h(
          'tr',
          null,
          h('th', null, 'Integration'),
          h('th', null, 'Reference'),
          h('th', null, 'Status'),
          h('th', null, 'Last run'),
          h('th', null, 'Next due'),
          h('th', null, 'Overdue by'),
        ),
      );

      const body = h(
        'tbody',
        null,
        rows.map((row) =>
          h(
            'tr',
            { key: rowKey(row) },
            h('td', null, labelFor(row.integrationType)),
            h(
              'td',
              null,
              row.targetRef
                ? h(
                    'button',
                    {
                      type: 'button',
                      title: row.targetRef,
                      // writeText() REJECTS on a denied clipboard permission (and
                      // on a non-secure origin). Unhandled, that is an uncaught
                      // rejection in a dealer's console for a copy they simply are
                      // not allowed to make. The full ref is already in `title`,
                      // so failing quietly costs the user nothing.
                      onClick: () => {
                        navigator.clipboard?.writeText(row.targetRef).catch(() => {});
                      },
                    },
                    row.targetRef.slice(0, 8),
                  )
                : '—',
            ),
            h('td', null, STATE_LABELS[row.state] ?? row.state),
            h('td', null, row.startedAt ? new Date(row.startedAt).toLocaleString() : '—'),
            h('td', null, row.expectedNextAt ? new Date(row.expectedNextAt).toLocaleString() : '—'),
            // Empty, not '—' and not '0m': overdueSeconds is null for every state
            // but `overdue`, so there is no duration to report rather than a
            // duration of zero.
            h('td', null, formatOverdue(row.overdueSeconds ?? null)),
          ),
        ),
      );

      return h(
        'div',
        { className: 'p-6' },
        h('h1', { className: 'text-xl font-semibold' }, 'Integration Health'),
        rows.length === 0
          ? // NOT "all healthy" — an empty board means nothing has reported yet,
            // which is a very different fact.
            h('p', null, 'No integrations have reported yet.')
          : h('table', null, header, body),
        coverage?.requiresRecordedRun
          ? h(
              'p',
              null,
              'Only integrations that have reported at least once and declared a schedule can ' +
                'appear here. An integration that has never run is not visible to this board.',
            )
          : null,
      );
    }

    const root = ReactDOM.createRoot(el);
    root.render(React.createElement(App));

    return () => root.unmount();
  },
};

export default plugin;
