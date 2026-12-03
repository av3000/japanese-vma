import axios, { AxiosInstance } from 'axios';
import { captureApiError, isSentryEnabled } from '@/lib/monitoring/sentry';

const axiosInstance: AxiosInstance = axios.create({
	baseURL: `${import.meta.env.VITE_API_URL ?? ''}/api/`,
	headers: {
		'Content-Type': 'application/json',
	},
});

/**
 * Endpoints that answer 401 as a normal outcome and whose caller renders the failure itself:
 * bad credentials on sign-in, a session the server has already ended on sign-out, and the
 * current-user lookup, which answers 401 for every guest on every page load. Escalating any of these
 * to `auth:unauthorized` would replace the caller's message with a spurious "session expired"
 * bounce, or send a guest to the login page.
 *
 * A 419 (expired CSRF token) on any other endpoint means the session has lapsed on the server, so it
 * is treated like a 401 and ends the signed-in state in the browser too.
 *
 * Matching on the final path segment rather than the whole URL keeps this working regardless of how
 * much version prefix the caller carries. The generated clients send a bare path against a
 * versioned base URL, so `login` arrives here as `/login` on one call site and `/v1/login` on
 * another depending on how the base URL is composed; a prefix-sensitive check would silently stop
 * suppressing one of them.
 */
const SELF_HANDLED_401_ENDPOINTS = ['login', 'register', 'logout', 'me'];

const isSelfHandled401 = (url: string) => {
	const [path] = url.split('?');
	const segment = path.split('/').filter(Boolean).pop() ?? '';

	return SELF_HANDLED_401_ENDPOINTS.includes(segment);
};

axiosInstance.interceptors.response.use(
	(response) => response,
	(error) => {
		const sessionEnded = error.response?.status === 401 || error.response?.status === 419;

		if (sessionEnded && !isSelfHandled401(error.config?.url || '')) {
			window.dispatchEvent(new CustomEvent('auth:unauthorized'));
		}

		const status = error.response?.status;
		const shouldCapture = isSentryEnabled && (status === undefined || status >= 500);

		if (shouldCapture) {
			captureApiError(error, {
				baseURL: error.config?.baseURL,
				method: error.config?.method,
				status,
				url: error.config?.url,
			});
		}

		return Promise.reject(error);
	},
);

export default axiosInstance;
