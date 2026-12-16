import type { Location } from 'react-router-dom';

/** Router state the auth pages read and forward. `PrivateRoute` sets `from` when it bounces a guest. */
export interface AuthLocationState {
	from?: Pick<Location, 'pathname' | 'search' | 'hash'>;
}

const AUTH_PATHS = ['/login', '/register'];

/**
 * The one address outside the React app that a sign-in may return to: the "Allow" page of an AI
 * assistant (the backend page that asks the learner to allow it). The backend sends a signed-out
 * visitor here as `/login?returnTo=<the page and its request>`. Nothing else is accepted, so the
 * parameter cannot be used to send a learner to another site or to another page of ours.
 */
export const ASSISTANT_ALLOW_PATH = '/oauth/authorize?';

/** The name of the query parameter that carries it. */
export const RETURN_TO_PARAM = 'returnTo';

const ASSISTANT_ALLOW_PATTERN = /^\/oauth\/authorize\?[\x21-\x7e]+$/;

/**
 * The "Allow" page address a `returnTo` query parameter names, or `null` for anything else. The
 * address must start with the page's own path and query, hold printable ASCII only (a request to
 * that page is percent-encoded, so no space, control character or backslash belongs in it), and
 * not name a host.
 */
export const readAssistantReturn = (search: string): string | null => {
	const value = new URLSearchParams(search).get(RETURN_TO_PARAM);

	if (value === null || !value.startsWith(ASSISTANT_ALLOW_PATH) || !ASSISTANT_ALLOW_PATTERN.test(value)) {
		return null;
	}

	return value.includes('\\') ? null : value;
};

/** Whether `target` is that backend page: the React router does not know it, so it needs a full page load. */
export const isAssistantReturn = (target: string): boolean => target.startsWith(ASSISTANT_ALLOW_PATH);

/**
 * Where to go after signing in: the page `PrivateRoute` bounced the user from, the assistant's
 * "Allow" page named by `returnTo`, or home. `from` lives in router state, which a link from
 * another site cannot set, but anything that is not an in-app path is still refused, and so are
 * the auth pages themselves so a detour cannot loop.
 */
export const resolveReturnTo = (state: unknown, search = ''): string => {
	const from = (state as AuthLocationState | null | undefined)?.from;
	const pathname = from?.pathname;

	if (typeof pathname === 'string' && pathname.startsWith('/') && !pathname.startsWith('//')) {
		return AUTH_PATHS.includes(pathname) ? '/' : `${pathname}${from?.search ?? ''}${from?.hash ?? ''}`;
	}

	return readAssistantReturn(search) ?? '/';
};

/**
 * Leaves the auth page for `target`: through the router for a page of the app, with a full page
 * load for the assistant's "Allow" page, which the backend serves.
 */
export const followReturnTo = (
	target: string,
	navigate: (to: string, options: { replace: boolean }) => void,
	assign: (url: string) => void = (url) => window.location.assign(url),
): void => {
	if (isAssistantReturn(target)) {
		assign(target);
		return;
	}

	navigate(target, { replace: true });
};
