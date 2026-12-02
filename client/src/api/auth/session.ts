import { authLogin, authLogout, authMe, authRegister } from '@/api/generated/auth/auth';
import type { AuthUserResource } from '@/api/generated/model/authUserResource';
import type { LoginRequest } from '@/api/generated/model/loginRequest';
import type { RegisterRequest } from '@/api/generated/model/registerRequest';
import axiosInstance from '@/services/axios';
import { User } from '@/types';

/**
 * The one place the wire shape of an authenticated user turns into the UI shape.
 *
 * `AuthUserResource` speaks snake_case and exposes roles as full objects, neither of which
 * belongs on `User`, so only the fields the UI uses are copied instead of spreading the resource
 * into app state.
 */
export const mapAuthUser = (resource: AuthUserResource): User => ({
	id: resource.id,
	uuid: resource.uuid,
	name: resource.name,
	email: resource.email,
	roles: (resource.roles ?? []).map((role) => role.name),
	isAdmin: resource.is_admin,
	created_at: resource.created_at,
});

/**
 * Sets the XSRF-TOKEN cookie and starts the browser session that sign-in needs. The API refuses a
 * sign-in or registration that has no session, so both call this first.
 */
export const ensureCsrfCookie = async (): Promise<void> => {
	await axiosInstance.get('sanctum/csrf-cookie');
};

export const loginSession = async (credentials: LoginRequest): Promise<User> => {
	await ensureCsrfCookie();
	const response = await authLogin(credentials);

	return mapAuthUser(response.data);
};

export const registerSession = async (details: RegisterRequest): Promise<User> => {
	await ensureCsrfCookie();
	const response = await authRegister(details);

	return mapAuthUser(response.data);
};

export const fetchCurrentUser = async (signal?: AbortSignal): Promise<User> => {
	const response = await authMe(undefined, signal);

	return mapAuthUser(response.data);
};

/**
 * Best-effort server-side sign-out. The caller clears the local user either way, so a failure
 * here must never surface as a rejected logout: an unreachable API or an already-ended session
 * should still leave the browser signed out.
 */
export const revokeSession = async (): Promise<boolean> => {
	try {
		await authLogout();

		return true;
	} catch (error) {
		console.error('Logout revocation failed:', error);

		return false;
	}
};
