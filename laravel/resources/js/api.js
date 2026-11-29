/**
 * The one fetch wrapper for same-origin JSON calls (spec 01).
 * - Sends the session cookie and the X-CSRF-TOKEN from <meta name="csrf-token">.
 * - Resolves to `data`, or `{ data, pagination }` for list responses.
 * - Rejects with ApiError carrying the server's code / message / details,
 *   so components show the server's validation errors instead of inventing their own.
 */
export class ApiError extends Error {
    constructor(status, code, message, details = [], requestId = null, retryAfter = null) {
        super(message);
        this.name = 'ApiError';
        this.status = status;
        this.code = code;
        this.details = details;
        this.requestId = requestId;
        this.retryAfter = retryAfter;
    }

    /** Field-level messages keyed by field name, e.g. { phone: 'Invalid phone.' } */
    fieldErrors() {
        return Object.fromEntries(this.details.map((d) => [d.field, d.message]));
    }
}

const GENERIC_MESSAGE = 'An unexpected error occurred.';
const RATE_LIMITED_MESSAGE = 'Too many attempts. Please wait a few minutes and try again.';

export async function api(path, { method = 'GET', body, headers = {}, signal } = {}) {
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

    let response;
    try {
        response = await fetch(path, {
            method,
            credentials: 'same-origin',
            signal,
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
                ...(token ? { 'X-CSRF-TOKEN': token } : {}),
                ...headers,
            },
            body: body !== undefined ? JSON.stringify(body) : undefined,
        });
    } catch (error) {
        if (error?.name === 'AbortError') throw error;
        throw new ApiError(0, 'NETWORK_ERROR', 'Could not reach the server. Check your connection and try again.');
    }

    let payload = null;
    try {
        payload = await response.json();
    } catch {
        payload = null;
    }

    if (!response.ok) {
        const error = payload?.error ?? {};
        const limited = response.status === 429 || error.code === 'RATE_LIMITED';
        throw new ApiError(
            response.status,
            error.code ?? 'INTERNAL_ERROR',
            limited ? RATE_LIMITED_MESSAGE : (error.message ?? GENERIC_MESSAGE),
            error.details ?? [],
            payload?.requestId ?? response.headers.get('X-Request-Id'),
            limited ? parseInt(response.headers.get('Retry-After') ?? '', 10) || null : null,
        );
    }

    return payload?.pagination ? { data: payload.data, pagination: payload.pagination } : payload?.data;
}
