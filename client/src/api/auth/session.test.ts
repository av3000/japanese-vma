import { beforeEach, describe, expect, it, vi } from 'vitest';
import { authLogin, authLogout, authMe, authRegister } from '@/api/generated/auth/auth';
import type { AuthUserResource } from '@/api/generated/model/authUserResource';
import axiosInstance from '@/services/axios';
import { fetchCurrentUser, loginSession, mapAuthUser, registerSession, revokeSession } from './session';

vi.mock('@/api/generated/auth/auth', () => ({
	authLogin: vi.fn(),
	authRegister: vi.fn(),
	authMe: vi.fn(),
	authLogout: vi.fn(),
}));

vi.mock('@/services/axios', () => ({ default: { get: vi.fn() } }));

const resource: AuthUserResource = {
	id: 7,
	uuid: 'user-uuid',
	name: 'Sora',
	email: 'sora@example.com',
	roles: [
		{ name: 'admin', guard_name: 'api', permissions: ['articles.moderate'], is_system_role: true },
		{ name: 'editor', guard_name: 'api', permissions: [], is_system_role: false },
	],
	is_admin: true,
	created_at: '2026-01-02T03:04:05+00:00',
};

describe('mapAuthUser', () => {
	beforeEach(() => {
		vi.spyOn(console, 'error').mockImplementation(() => {});
	});

	it('flattens roles to names and renames the admin flag', () => {
		expect(mapAuthUser(resource)).toEqual({
			id: 7,
			uuid: 'user-uuid',
			name: 'Sora',
			email: 'sora@example.com',
			roles: ['admin', 'editor'],
			isAdmin: true,
			created_at: '2026-01-02T03:04:05+00:00',
		});
	});
});

describe('loginSession', () => {
	beforeEach(() => {
		vi.mocked(axiosInstance.get).mockReset().mockResolvedValue({});
		vi.mocked(authLogin).mockReset();
		vi.mocked(authRegister).mockReset();
	});

	it('fetches the CSRF cookie, then signs in and returns the user', async () => {
		vi.mocked(authLogin).mockResolvedValue({ success: true, data: resource });

		await expect(loginSession({ email: 'sora@example.com', password: 'secret' })).resolves.toEqual(
			mapAuthUser(resource),
		);

		expect(axiosInstance.get).toHaveBeenCalledWith('sanctum/csrf-cookie');
		expect(vi.mocked(axiosInstance.get).mock.invocationCallOrder[0]).toBeLessThan(
			vi.mocked(authLogin).mock.invocationCallOrder[0],
		);
	});

	it('does not sign in when the CSRF cookie request fails', async () => {
		vi.mocked(axiosInstance.get).mockRejectedValue(new Error('Network Error'));

		await expect(loginSession({ email: 'sora@example.com', password: 'secret' })).rejects.toThrow('Network Error');
		expect(authLogin).not.toHaveBeenCalled();
	});

	it('fetches the CSRF cookie before registering', async () => {
		vi.mocked(authRegister).mockResolvedValue({ success: true, data: resource });

		await expect(
			registerSession({
				name: 'Sora',
				email: 'sora@example.com',
				password: 'secret',
				password_confirmation: 'secret',
			}),
		).resolves.toEqual(mapAuthUser(resource));

		expect(vi.mocked(axiosInstance.get).mock.invocationCallOrder[0]).toBeLessThan(
			vi.mocked(authRegister).mock.invocationCallOrder[0],
		);
	});
});

describe('fetchCurrentUser', () => {
	it('maps the me payload', async () => {
		vi.mocked(authMe).mockResolvedValue({ success: true, data: resource });

		await expect(fetchCurrentUser()).resolves.toEqual(mapAuthUser(resource));
	});
});

describe('revokeSession', () => {
	it('reports success when the server revokes the token', async () => {
		vi.mocked(authLogout).mockResolvedValue({ success: true, message: 'Successfully logged out' });

		await expect(revokeSession()).resolves.toBe(true);
	});

	it('swallows a failed revocation so local cleanup can still run', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {});
		vi.mocked(authLogout).mockRejectedValue(new Error('Network down'));

		await expect(revokeSession()).resolves.toBe(false);
	});
});
