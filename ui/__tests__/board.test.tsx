// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import * as React from 'react';
import * as ReactDOMClient from 'react-dom/client';
import { formatOverdue, labelFor, STATE_LABELS } from '../labels';

// React's act() refuses to run (and warns) unless the environment opts in.
(globalThis as unknown as { IS_REACT_ACT_ENVIRONMENT: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

// The vendored kit builds its client with axios.create() and unwraps the
// {traceId,data,status} envelope off response.data. `board` is swapped per test.
let board: unknown = { rows: [], coverage: null };
let getResult: () => Promise<unknown> = () =>
  Promise.resolve({ data: { traceId: 't-1', status: 'success', data: board } });

vi.mock('axios', () => ({
  default: {
    create: () => ({
      get: (..._args: unknown[]) => getResult(),
      post: vi.fn(),
      put: vi.fn(),
      delete: vi.fn(),
    }),
  },
}));

const { default: plugin } = await import('../entry');

/** Mount the plugin with the host-injected React and flush the board fetch. */
async function mountBoard(): Promise<HTMLElement> {
  const el = document.createElement('div');
  document.body.appendChild(el);

  await React.act(async () => {
    plugin.mount(el, { React, ReactDOM: ReactDOMClient, ui: {} }, {});
  });

  return el;
}

function row(overrides: Record<string, unknown> = {}) {
  return {
    integrationType: 'oauth_token_refresh',
    targetRef: '0f8a1c2d-4e5f-6071-8293-a4b5c6d7e8f9',
    state: 'healthy',
    // needsAttention / lastStatus / finishedAt are unread by the render today —
    // they are a deliberate, stable part of the API payload, so the fixture keeps
    // them. lastStatus mirrors core's IntegrationRunStatus, whose only cases are
    // succeeded / failed / running; 'success' is a value the API can never emit.
    needsAttention: false,
    lastStatus: 'succeeded',
    startedAt: '2026-08-17T10:00:00+00:00',
    finishedAt: '2026-08-17T10:00:30+00:00',
    expectedNextAt: '2026-08-17T11:00:00+00:00',
    overdueSeconds: null,
    ...overrides,
  };
}

describe('labelFor', () => {
  it('maps every known writer to a friendly label', () => {
    expect(labelFor('oauth_token_refresh')).toBe('OAuth token refresh');
    expect(labelFor('context_syndication')).toBe('Context syndication');
    expect(labelFor('inventory_feed_poll')).toBe('Inventory feed poll');
  });

  it('falls back to the raw type for an unknown writer', () => {
    expect(labelFor('some_future_writer')).toBe('some_future_writer');
  });
});

describe('STATE_LABELS', () => {
  it('names every state the API can return', () => {
    for (const state of ['healthy', 'running', 'failing', 'overdue', 'stuck', 'no_cadence']) {
      expect(STATE_LABELS[state]).toBeTruthy();
    }
  });

  it('does not call an unmonitored integration healthy', () => {
    expect(STATE_LABELS.no_cadence.toLowerCase()).not.toContain('healthy');
  });
});

describe('formatOverdue', () => {
  it('returns an empty string when not overdue', () => {
    expect(formatOverdue(null)).toBe('');
  });

  it('formats minutes, hours and days', () => {
    expect(formatOverdue(120)).toBe('2m');
    expect(formatOverdue(7200)).toBe('2h');
    expect(formatOverdue(172800)).toBe('2d');
  });

  it('distinguishes a sub-minute overdue row from no duration at all', () => {
    // Math.floor(30 / 60) is 0, so a naive minute branch renders '0m' for a row
    // that IS overdue — indistinguishable from a measurement never taken. Grace
    // is configurable (and may be 0), so this is reachable, not theoretical.
    expect(formatOverdue(30)).toBe('<1m');
    expect(formatOverdue(1)).toBe('<1m');
    expect(formatOverdue(59)).toBe('<1m');

    // The boundary still reads as a real minute, and the null case stays empty.
    expect(formatOverdue(60)).toBe('1m');
    expect(formatOverdue(null)).toBe('');
  });
});

describe('the board render', () => {
  beforeEach(() => {
    board = { rows: [], coverage: null };
    getResult = () =>
      Promise.resolve({ data: { traceId: 't-1', status: 'success', data: board } });
  });

  afterEach(() => {
    document.body.innerHTML = '';
    vi.restoreAllMocks();
  });

  it('reads "nothing has reported yet" on an empty board, never "all healthy"', async () => {
    board = { rows: [], coverage: { monitoredCount: 0, requiresRecordedRun: true } };

    const el = await mountBoard();

    expect(el.textContent).toContain('No integrations have reported yet.');
    expect(el.textContent?.toLowerCase()).not.toContain('healthy');
    expect(el.querySelector('table')).toBeNull();
  });

  it('states the never-ran blind spot in the coverage footer', async () => {
    board = { rows: [row()], coverage: { monitoredCount: 1, requiresRecordedRun: true } };

    const el = await mountBoard();

    expect(el.textContent).toContain('An integration that has never run is not visible to this board.');
  });

  it('renders a row with its friendly labels and a short copyable reference', async () => {
    board = {
      rows: [row({ integrationType: 'context_syndication', state: 'stuck' })],
      coverage: { monitoredCount: 1, requiresRecordedRun: true },
    };

    const el = await mountBoard();
    const cells = Array.from(el.querySelectorAll('tbody td')).map((td) => td.textContent);

    expect(cells[0]).toBe('Context syndication');
    expect(cells[1]).toBe('0f8a1c2d');
    expect(el.querySelector('tbody button')?.getAttribute('title')).toBe(
      '0f8a1c2d-4e5f-6071-8293-a4b5c6d7e8f9',
    );
    expect(cells[2]).toBe('Stuck');
  });

  it('leaves the overdue cell empty when there is no overdue duration', async () => {
    board = {
      rows: [
        row({ state: 'healthy', overdueSeconds: null }),
        row({ integrationType: 'inventory_feed_poll', state: 'overdue', overdueSeconds: 900 }),
      ],
      coverage: { monitoredCount: 2, requiresRecordedRun: true },
    };

    const el = await mountBoard();
    const overdueCells = Array.from(el.querySelectorAll('tbody tr')).map(
      (tr) => tr.querySelectorAll('td')[5]?.textContent,
    );

    expect(overdueCells[0]).toBe('');
    expect(overdueCells[1]).toBe('15m');
  });

  it('renders a dash for a run with no target reference', async () => {
    board = {
      rows: [row({ targetRef: '' })],
      coverage: { monitoredCount: 1, requiresRecordedRun: true },
    };

    const el = await mountBoard();

    expect(el.querySelectorAll('tbody td')[1]?.textContent).toBe('—');
    expect(el.querySelector('tbody button')).toBeNull();
  });

  it('keys rows so a separator inside a field cannot collide', async () => {
    const warn = vi.spyOn(console, 'error').mockImplementation(() => {});
    board = {
      rows: [row({ integrationType: 'a|b', targetRef: 'c' }), row({ integrationType: 'a', targetRef: 'b|c' })],
      coverage: { monitoredCount: 2, requiresRecordedRun: true },
    };

    const el = await mountBoard();

    expect(el.querySelectorAll('tbody tr')).toHaveLength(2);
    expect(warn.mock.calls.flat().join(' ')).not.toContain('same key');
  });

  it('shows an error instead of an empty board when the fetch fails', async () => {
    getResult = () => Promise.reject(new Error('boom'));

    const el = await mountBoard();

    expect(el.querySelector('[role="alert"]')?.textContent).toBe(
      'Could not load the integration health board.',
    );
    expect(el.textContent).not.toContain('No integrations have reported yet.');
  });
});
