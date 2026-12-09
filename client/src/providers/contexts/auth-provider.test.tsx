// @vitest-environment jsdom
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { authLogin, authLogout, authMe, authRegister } from '@/api/generated/auth/auth';
import type { AuthUserResource } from '@/api/generated/model/authUserResource';
import { useAuth } from '@/hooks/useAuth';
import axiosInstance from '@/services/axios';
import { renderWithAct } from '@/test/renderWithAct';
import { AuthProvider } from './auth-provider';

const navigate = vi.fn();

vi.mock('react-router-dom', async () => {
	const actual = await vi.importActual<typeof import('react-router-dom')>('react-router-dom');
	return { ...actual, useNavigate: () => navigate };
});

// Mocking the generated module rather than the session adapter keeps the mapper under test: a
// regression that leaks `is_admin` or a role object into `User` still fails here.
vi.mock('@/api/generated/auth/auth', () => ({
	authLogin: vi.fn(),
	authRegister: vi.fn(),
	authMe: vi.fn(),
	authLogout: vi.fn(),
}));

vi.mock('@/services/axios', () => ({ default: { get: vi.fn() } }));

const authUser = (overrides: Partial<AuthUserResource> = {}): AuthUserResource => ({
	id: 7,
	uuid: 'user-uuid',
	name: 'Sora',
	email: 'sora@example.com',
	roles: [{ name: 'admin', guard_name: 'api', permissions: ['articles.moderate'], is_system_role: true }],
	is_admin: true,
	created_at: '2026-01-02T03:04:05+00:00',
	...overrides,
});

const unauthorizedResponse = () =>
	Object.assign(new Error('Request failed with status code 401'), { response: { status: 401 } });

const snapshots: ReturnType<typeof useAuth>[] = [];

const latest = () => {
	const snapshot = snapshots.at(-1);

	if (!snapshot) {
		throw new Error('AuthProvider never rendered its consumer.');
	}

	return snapshot;
};

const AuthProbe = () => {
	const auth = useAuth();
	snapshots.push(auth);
	return <span>{auth.isLoading ? 'loading' : 'idle'}</span>;
};

const renderAuthProvider = () =>
	renderWithAct(
		<MemoryRouter>
			<AuthProvider>
				<AuthProbe />
			</AuthProvider>
		</MemoryRouter>,
	);

describe('AuthProvider', () => {
	beforeEach(() => {
		snapshots.length = 0;
		navigate.mockClear();
		vi.mocked(authLogin).mockReset();
		vi.mocked(authRegister).mockReset();
		vi.mocked(authMe).mockReset();
		vi.mocked(authLogout).mockReset();
		vi.mocked(axiosInstance.get).mockReset().mockResolvedValue({});
		vi.mocked(authMe).mockRejectedValue(unauthorizedResponse());
		localStorage.clear();
		vi.spyOn(console, 'error').mockImplementation(() => {});
	});

	afterEach(() => {
		vi.restoreAllMocks();
	});

	describe('startup', () => {
		it('restores the signed-in user from /me on load, and stores nothing', async () => {
			vi.mocked(authMe).mockResolvedValue({ success: true, data: authUser() });

			const view = await renderAuthProvider();

			expect(authMe).toHaveBeenCalledTimes(1);
			expect(latest().isAuthenticated).toBe(true);
			expect(latest().isLoading).toBe(false);
			// The mapper owns the wire-to-UI translation: camelCase admin flag and role names only.
			expect(latest().user).toEqual({
				id: 7,
				uuid: 'user-uuid',
				name: 'Sora',
				email: 'sora@example.com',
				roles: ['admin'],
				isAdmin: true,
				created_at: '2026-01-02T03:04:05+00:00',
			});

			await view.unmount();
		});

		it("a guest's 401 from /me leaves a guest and does not navigate", async () => {
			const view = await renderAuthProvider();

			expect(authMe).toHaveBeenCalledTimes(1);
			expect(latest().user).toBeNull();
			expect(latest().isAuthenticated).toBe(false);
			expect(latest().isLoading).toBe(false);
			expect(latest().sessionExpired).toBe(false);
			expect(navigate).not.toHaveBeenCalled();

			await view.unmount();
		});

		it('stays a guest when /me fails for another reason', async () => {
			vi.mocked(authMe).mockRejectedValue(new Error('Network Error'));

			const view = await renderAuthProvider();

			expect(latest().isAuthenticated).toBe(false);
			expect(latest().isLoading).toBe(false);

			await view.unmount();
		});
	});

	describe('login and register', () => {
		it('fetches the CSRF cookie, then signs in, and stores nothing', async () => {
			vi.mocked(authLogin).mockResolvedValue({ success: true, data: authUser() });

			const view = await renderAuthProvider();
			await view.flush(() => latest().login({ email: 'sora@example.com', password: 'secret' }));

			expect(authLogin).toHaveBeenCalledWith({ email: 'sora@example.com', password: 'secret' });
			expect(axiosInstance.get).toHaveBeenCalledWith('sanctum/csrf-cookie');
			expect(vi.mocked(axiosInstance.get).mock.invocationCallOrder[0]).toBeLessThan(
				vi.mocked(authLogin).mock.invocationCallOrder[0],
			);
			expect(localStorage.length).toBe(0);
			expect(latest().isAuthenticated).toBe(true);
			expect(latest().user?.isAdmin).toBe(true);
			expect(latest().sessionExpired).toBe(false);

			await view.unmount();
		});

		it('registers through the generated register client', async () => {
			vi.mocked(authRegister).mockResolvedValue({
				success: true,
				data: authUser({ id: 11, is_admin: false, roles: [] }),
			});

			const view = await renderAuthProvider();
			await view.flush(() =>
				latest().register({
					name: 'Sora',
					email: 'sora@example.com',
					password: 'secret',
					password_confirmation: 'secret',
				}),
			);

			expect(authRegister).toHaveBeenCalledWith({
				name: 'Sora',
				email: 'sora@example.com',
				password: 'secret',
				password_confirmation: 'secret',
			});
			expect(localStorage.length).toBe(0);
			expect(latest().user).toMatchObject({ id: 11, isAdmin: false, roles: [] });

			await view.unmount();
		});

		it('keeps the signed-in user when the startup /me answers 401 after the login', async () => {
			let answerMe: (error: unknown) => void = () => {};
			vi.mocked(authMe).mockReturnValue(
				new Promise((_resolve, reject) => {
					answerMe = reject;
				}),
			);
			vi.mocked(authLogin).mockResolvedValue({ success: true, data: authUser() });

			const view = await renderAuthProvider();
			await view.flush(() => latest().login({ email: 'sora@example.com', password: 'secret' }));
			await view.flush(async () => {
				answerMe(unauthorizedResponse());
			});

			expect(latest().isAuthenticated).toBe(true);
			expect(latest().isLoading).toBe(false);

			await view.unmount();
		});

		it('stays signed out when the startup /me answers with a user after the logout', async () => {
			let answerMe: (value: { success: true; data: AuthUserResource }) => void = () => {};
			vi.mocked(authMe).mockReturnValue(
				new Promise((resolve) => {
					answerMe = resolve;
				}),
			);
			vi.mocked(authLogout).mockResolvedValue({ success: true, message: 'Successfully logged out' });

			const view = await renderAuthProvider();
			await view.flush(() => latest().logout());
			await view.flush(async () => {
				answerMe({ success: true, data: authUser() });
			});

			expect(latest().isAuthenticated).toBe(false);

			await view.unmount();
		});

		it('propagates a rejected login and stays a guest', async () => {
			const failure = Object.assign(new Error('Request failed'), {
				response: { status: 401, data: { message: 'Invalid email or password' } },
			});
			vi.mocked(authLogin).mockRejectedValue(failure);

			const view = await renderAuthProvider();
			await expect(
				view.flush(() => latest().login({ email: 'sora@example.com', password: 'wrong' })),
			).rejects.toBe(failure);

			expect(latest().isAuthenticated).toBe(false);

			await view.unmount();
		});
	});

	describe('logout', () => {
		const signedIn = async () => {
			vi.mocked(authMe).mockResolvedValue({ success: true, data: authUser() });

			return renderAuthProvider();
		};

		it('logs out on the server and clears the user', async () => {
			vi.mocked(authLogout).mockResolvedValue({ success: true, message: 'Successfully logged out' });

			const view = await signedIn();
			await view.flush(() => latest().logout());

			expect(authLogout).toHaveBeenCalledTimes(1);
			expect(latest().isAuthenticated).toBe(false);
			expect(navigate).toHaveBeenCalledWith('/login');

			await view.unmount();
		});

		it('still clears the local session when revocation fails', async () => {
			vi.mocked(authLogout).mockRejectedValue(new Error('Network down'));

			const view = await signedIn();
			await view.flush(() => latest().logout());

			expect(authLogout).toHaveBeenCalledTimes(1);
			expect(latest().isAuthenticated).toBe(false);
			expect(navigate).toHaveBeenCalledWith('/login');

			await view.unmount();
		});

		it('calls the server even when nobody is signed in', async () => {
			vi.mocked(authLogout).mockResolvedValue({ success: true, message: 'Successfully logged out' });

			const view = await renderAuthProvider();
			await view.flush(() => latest().logout());

			expect(authLogout).toHaveBeenCalledTimes(1);
			expect(navigate).toHaveBeenCalledWith('/login');

			await view.unmount();
		});
	});

	describe('session invalidation', () => {
		it('clears the session locally on an unauthorized event without a second server call', async () => {
			vi.mocked(authMe).mockResolvedValue({ success: true, data: authUser() });

			window.history.pushState({}, '', '/dashboard?tab=articles#top');

			const view = await renderAuthProvider();
			await view.flush(() => {
				window.dispatchEvent(new CustomEvent('auth:unauthorized'));
			});

			expect(latest().sessionExpired).toBe(true);
			expect(latest().isAuthenticated).toBe(false);
			// Login returns the user to where the session died.
			expect(navigate).toHaveBeenCalledWith('/login', {
				state: { from: { pathname: '/dashboard', search: '?tab=articles', hash: '#top' } },
			});
			window.history.pushState({}, '', '/');
			// The session that produced the 401 is already over; signing it out would just 401 again.
			expect(authLogout).not.toHaveBeenCalled();

			await view.unmount();
		});

		it('clears sessionExpired on request', async () => {
			const view = await renderAuthProvider();
			await view.flush(() => {
				window.dispatchEvent(new CustomEvent('auth:unauthorized'));
			});
			expect(latest().sessionExpired).toBe(true);

			await view.flush(() => latest().clearSessionExpired());

			expect(latest().sessionExpired).toBe(false);

			await view.unmount();
		});
	});
});
