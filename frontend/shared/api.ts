export type Capabilities = {
  bookings: boolean;
  catalog: boolean;
  customers: boolean;
  editCustomers: boolean;
  settings: boolean;
  reconcileNotifications: boolean;
  purge: boolean;
};

export type ApiConfig = { root: string; nonce?: string };
export type RequestOptions = {
  method?: string;
  query?: Record<string, string | number | undefined>;
  body?: unknown;
  key?: string;
  signal?: AbortSignal;
};
export type Api = <T>(path: string, options?: RequestOptions) => Promise<T>;

type WordPressI18n = { __: (message: string, domain: string) => string };
export function t(message: string): string {
  const runtime = globalThis as typeof globalThis & { wp?: { i18n?: WordPressI18n } };
  return runtime.wp?.i18n?.__(message, 'appointbridge') ?? message;
}

export class ApiError extends Error {
  constructor(
    readonly code: string,
    readonly status: number,
    message: string,
    readonly retryAfter?: number,
  ) {
    super(message);
    this.name = 'ApiError';
  }
}

function endpoint(root: string, path: string, query: RequestOptions['query']): URL {
  const url = new URL(root, location.href);
  if (url.origin !== location.origin || !/^\/[A-Za-z0-9/_-]+$/.test(path)) {
    throw new ApiError('configuration_error', 0, t('The booking connection is unavailable.'));
  }
  const restRoute = url.searchParams.get('rest_route');
  if (restRoute) {
    url.searchParams.set('rest_route', restRoute.replace(/\/$/, '') + path);
  } else {
    url.pathname = url.pathname.replace(/\/$/, '') + path;
  }
  for (const [key, value] of Object.entries(query ?? {})) {
    if (value !== undefined) url.searchParams.set(key, String(value));
  }
  return url;
}

export function createApi(config: ApiConfig): Api {
  let nonce = config.nonce;
  return async <T>(path: string, options: RequestOptions = {}): Promise<T> => {
    const url = endpoint(config.root, path, options.query);
    const headers = new Headers({ Accept: 'application/json' });
    if (nonce) headers.set('X-WP-Nonce', nonce);
    if (options.key) headers.set('Idempotency-Key', options.key);
    if (options.body !== undefined) headers.set('Content-Type', 'application/json');

    let response: Response;
    try {
      response = await fetch(url, {
        method: options.method ?? 'GET',
        body: options.body === undefined ? undefined : JSON.stringify(options.body),
        credentials: nonce ? 'same-origin' : 'omit',
        redirect: 'error',
        cache: 'no-store',
        headers,
        signal: options.signal,
      });
    } catch (error) {
      if (options.signal?.aborted) throw error;
      throw new ApiError('connection_error', 0, t('The server response could not be received.'));
    }
    const refreshedNonce = response.headers.get('X-WP-Nonce');
    if (nonce && refreshedNonce) nonce = refreshedNonce;
    const wait = response.headers.get('Retry-After');
    const retryAfter = wait && /^[0-9]{1,6}$/.test(wait) ? Number(wait) : undefined;
    const data: unknown = await response.json().catch(() => undefined);
    if (response.ok && data && typeof data === 'object') return data as T;

    const failure = data && typeof data === 'object' ? data as Record<string, unknown> : {};
    const code = typeof failure.code === 'string' ? failure.code : 'invalid_response';
    const safeMessage = code.startsWith('appointbridge_') && typeof failure.message === 'string'
      ? failure.message
      : response.status === 401 || response.status === 403
        ? t('Your session or permissions may have changed. Refresh the page and sign in again if needed.')
        : t('The server could not complete this request.');
    throw new ApiError(code, response.status, safeMessage, retryAfter);
  };
}

export function intentKey(timestamp = Date.now()): string {
  const bytes = crypto.getRandomValues(new Uint8Array(16));
  let current = timestamp;
  for (let index = 5; index >= 0; index--) {
    bytes[index] = current % 256;
    current = Math.floor(current / 256);
  }
  bytes[6] = (bytes[6] & 0x0f) | 0x70;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  const hex = Array.from(bytes, (value) => value.toString(16).padStart(2, '0')).join('');
  return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
}
