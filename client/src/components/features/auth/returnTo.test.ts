import { describe, expect, it, vi } from 'vitest';
import { followReturnTo, readAssistantReturn, resolveReturnTo } from './returnTo';

describe('resolveReturnTo', () => {
	it('returns to the page PrivateRoute bounced from, with its query and hash', () => {
		expect(resolveReturnTo({ from: { pathname: '/dashboard', search: '?tab=catalogues', hash: '#top' } })).toBe(
			'/dashboard?tab=catalogues#top',
		);
	});

	it('goes home without state', () => {
		expect(resolveReturnTo(undefined)).toBe('/');
		expect(resolveReturnTo(null)).toBe('/');
		expect(resolveReturnTo({})).toBe('/');
	});

	it('never returns to an auth page', () => {
		expect(resolveReturnTo({ from: { pathname: '/login', search: '', hash: '' } })).toBe('/');
		expect(resolveReturnTo({ from: { pathname: '/register', search: '', hash: '' } })).toBe('/');
	});

	it('refuses anything that is not an in-app path', () => {
		expect(resolveReturnTo({ from: { pathname: '//evil.example/x', search: '', hash: '' } })).toBe('/');
		expect(resolveReturnTo({ from: { pathname: 'https://evil.example', search: '', hash: '' } })).toBe('/');
		expect(resolveReturnTo({ from: { pathname: 42 } })).toBe('/');
	});
});

const ALLOW_PAGE =
	'/oauth/authorize?response_type=code&client_id=7&state=abc%20123&redirect_uri=http%3A%2F%2Flocalhost%3A33418%2Fcb';
const asSearch = (returnTo: string) => `?${new URLSearchParams({ returnTo }).toString()}`;

describe('resolveReturnTo with a returnTo address', () => {
	it('returns to the assistant’s "Allow" page with its request intact', () => {
		expect(resolveReturnTo(undefined, asSearch(ALLOW_PAGE))).toBe(ALLOW_PAGE);
		expect(resolveReturnTo(null, asSearch(ALLOW_PAGE))).toBe(ALLOW_PAGE);
	});

	it('prefers the page PrivateRoute bounced from', () => {
		expect(resolveReturnTo({ from: { pathname: '/dashboard', search: '', hash: '' } }, asSearch(ALLOW_PAGE))).toBe(
			'/dashboard',
		);
	});

	it.each([
		['another site', 'https://evil.example/oauth/authorize?x=1'],
		['a protocol-relative address', '//evil.example/oauth/authorize?x=1'],
		['a host in front of the path', 'https://site.example/oauth/authorize?x=1'],
		['another page of the app', '/dashboard'],
		['another backend page', '/oauth/token?x=1'],
		['the Allow path without a request', '/oauth/authorize'],
		['the Allow path with an empty request', '/oauth/authorize?'],
		['a look-alike path', '/oauth/authorizeevil?x=1'],
		['a path that climbs out', '/oauth/authorize/../../login?x=1'],
		['a backslash', '/oauth/authorize?x=\\evil.example'],
		['a newline', '/oauth/authorize?x=1\nSet-Cookie: a=b'],
		['a space', '/oauth/authorize?x= 1'],
		['a script address', 'javascript:alert(1)'],
		['an empty value', ''],
	])('ignores %s', (_name, returnTo) => {
		expect(resolveReturnTo(undefined, asSearch(returnTo))).toBe('/');
	});

	it('ignores a search without the parameter', () => {
		expect(resolveReturnTo(undefined, '')).toBe('/');
		expect(resolveReturnTo(undefined, '?other=1')).toBe('/');
		expect(resolveReturnTo(undefined, '?returnTo')).toBe('/');
	});
});

describe('readAssistantReturn', () => {
	it('reads the address from a query string with or without the question mark', () => {
		expect(readAssistantReturn(asSearch(ALLOW_PAGE))).toBe(ALLOW_PAGE);
		expect(readAssistantReturn(asSearch(ALLOW_PAGE).slice(1))).toBe(ALLOW_PAGE);
	});

	it('is null for anything else', () => {
		expect(readAssistantReturn('')).toBeNull();
		expect(readAssistantReturn(asSearch('/dashboard'))).toBeNull();
	});
});

describe('followReturnTo', () => {
	it('uses the router for a page of the app', () => {
		const navigate = vi.fn();
		const assign = vi.fn();

		followReturnTo('/catalogues?page=2', navigate, assign);

		expect(navigate).toHaveBeenCalledWith('/catalogues?page=2', { replace: true });
		expect(assign).not.toHaveBeenCalled();
	});

	it('loads the assistant’s "Allow" page with a full page load, which the backend serves', () => {
		const navigate = vi.fn();
		const assign = vi.fn();

		followReturnTo(ALLOW_PAGE, navigate, assign);

		expect(assign).toHaveBeenCalledWith(ALLOW_PAGE);
		expect(navigate).not.toHaveBeenCalled();
	});
});
