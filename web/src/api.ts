export type Action = 'create' | 'update' | 'unchanged' | 'skip' | 'conflict';

export interface Count {
  action: Action;
  reason: string;
  count: number;
}

export interface Summary {
  file_name: string;
  warning: string | null;
  total: number;
  counts: Count[];
  removals: { removed: number; skipped: number };
}

export interface Preview extends Summary {
  id: string;
}

export interface Row {
  line: number;
  action: Action;
  reason: string;
  name: string | null;
  email: string | null;
  course_code: string | null;
  role: string | null;
  changes: string[];
  problem: string | null;
}

export interface Removal {
  email: string;
  course_code: string;
  role: string;
  skipped_because: string | null;
}

export interface Page<T> {
  items: T[];
  page: number;
  per_page: number;
  total: number;
}

export type Filters = Record<string, string | number>;

export class ApiError extends Error {
  /**
   * @param code One of the API's error codes, or 'no_answer' when the API itself didn't answer
   */
  constructor(
    readonly code: string,
    message: string,
  ) {
    super(message);
  }
}

export function createPreview(file: File): Promise<Preview> {
  const body = new FormData();
  body.append('file', file);

  return request('', { method: 'POST', body });
}

export function applyPreview(id: string): Promise<Summary> {
  return request(`/${id}/apply`, { method: 'POST' });
}

export function getRows(id: string, filters: Filters, signal: AbortSignal): Promise<Page<Row>> {
  return request(`/${id}/rows?${toQuery(filters)}`, { signal });
}

export function getRemovals(id: string, filters: Filters, signal: AbortSignal): Promise<Page<Removal>> {
  return request(`/${id}/removals?${toQuery(filters)}`, { signal });
}

export function rejectsUrl(id: string): string {
  return `/api/previews/${id}/rejects.csv`;
}

function toQuery(filters: Filters): string {
  const used = Object.entries(filters).filter(([, value]) => value !== '');

  return new URLSearchParams(used.map(([name, value]) => [name, String(value)])).toString();
}

async function request<T>(path: string, init: RequestInit): Promise<T> {
  let status: number;
  let body: unknown;

  try {
    const response = await fetch(`/api/previews${path}`, init);
    status = response.status;
    body = await response.json();
  } catch {
    // No connection, or something other than our API answered, such as a proxy error page.
    throw new ApiError('no_answer', 'The server did not answer.');
  }

  if (isErrorBody(body)) {
    throw new ApiError(body.error.code, body.error.message);
  }

  if (status >= 400) {
    throw new ApiError('no_answer', `The server answered with an unexpected error (${status}).`);
  }

  return body as T;
}

function isErrorBody(body: unknown): body is { error: { code: string; message: string } } {
  return typeof body === 'object' && body !== null && 'error' in body;
}
