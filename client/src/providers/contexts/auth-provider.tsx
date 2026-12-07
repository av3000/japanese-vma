import React, { createContext, useEffect, useState, useCallback, useMemo, useRef, ReactNode } from 'react';
import { useNavigate } from 'react-router-dom';
import { fetchCurrentUser, loginSession, registerSession, revokeSession } from '@/api/auth/session';
import { User } from '@/types';

interface AuthContextType {
	user: User | null;
	isAuthenticated: boolean;
	isLoading: boolean;
	sessionExpired: boolean;
	login: ({ email, password }: { email: string; password: string }) => Promise<void>;
	register: ({
		name,
		email,
		password,
		password_confirmation,
	}: {
		name: string;
		email: string;
		password: string;
		password_confirmation: string;
	}) => Promise<void>;
	logout: () => Promise<void>;
	clearSessionExpired: () => void;
}

interface AuthProviderProps {
	children: ReactNode;
}

export const AuthContext = createContext<AuthContextType | undefined>(undefined);

export const AuthProvider: React.FC<AuthProviderProps> = ({ children }) => {
	const [user, setUser] = useState<User | null>(null);
	const [isLoading, setIsLoading] = useState(true);
	const [sessionExpired, setSessionExpired] = useState(false);
	const navigate = useNavigate();
	// Set once a sign-in, registration or sign-out decides who the user is. The startup /me answer
	// was asked before that, so it is ignored from then on instead of overwriting the newer state.
	const userDecidedRef = useRef(false);

	const isAuthenticated = Boolean(user);

	const login = useCallback(async (loginPayload) => {
		const signedInUser = await loginSession(loginPayload);

		userDecidedRef.current = true;
		setUser(signedInUser);
		setIsLoading(false);
		setSessionExpired(false);
	}, []);

	const register = useCallback(async (registerPayload) => {
		const registeredUser = await registerSession(registerPayload);

		userDecidedRef.current = true;
		setUser(registeredUser);
		setIsLoading(false);
		setSessionExpired(false);
	}, []);

	/**
	 * Forgetting the user is the part that must never be skipped, so it lives on its own and every
	 * sign-out path ends here regardless of what the server did.
	 */
	const clearSession = useCallback(
		(loginState?: { from: { pathname: string; search: string; hash: string } }) => {
			userDecidedRef.current = true;
			setUser(null);
			setIsLoading(false);
			if (loginState) {
				navigate('/login', { state: loginState });
			} else {
				navigate('/login');
			}
		},
		[navigate],
	);

	const logout = useCallback(async () => {
		try {
			await revokeSession();
		} finally {
			clearSession();
		}
	}, [clearSession]);

	const clearSessionExpired = useCallback(() => {
		setSessionExpired(false);
	}, []);

	useEffect(() => {
		// A 401 means the session is already over, so calling the sign-out endpoint would only produce
		// a second 401. This path clears locally and skips the server round trip.
		// The user did not choose to leave, so Login gets the page they were on as `from` and returns
		// them there after signing in again. Read from `window.location` at the moment of the 401 so
		// the provider does not re-render on every route change just to know it.
		const handleUnauthorized = () => {
			const { pathname, search, hash } = window.location;

			setSessionExpired(true);
			clearSession({ from: { pathname, search, hash } });
		};

		window.addEventListener('auth:unauthorized', handleUnauthorized);
		return () => window.removeEventListener('auth:unauthorized', handleUnauthorized);
	}, [clearSession]);

	// The session lives in an HttpOnly cookie the page cannot read, so the only way to know whether
	// someone is signed in is to ask the API. A 401 is the normal answer for a guest.
	useEffect(() => {
		let isActive = true;

		const restoreSession = async () => {
			try {
				const currentUser = await fetchCurrentUser();

				if (isActive && !userDecidedRef.current) {
					setUser(currentUser);
				}
			} catch {
				if (isActive && !userDecidedRef.current) {
					setUser(null);
				}
			} finally {
				if (isActive) {
					setIsLoading(false);
				}
			}
		};

		void restoreSession();

		return () => {
			isActive = false;
		};
	}, []);

	// TODO:
	// Doublecheck if this context consumption doesnt cause full app re-renders on unwanted occasions.
	// Might need to consider Zustand to be able use State selectors that ensure only selected store value consumer is re-rendered. instead of all the context consuming components.
	const value = useMemo(
		() => ({
			user,
			isAuthenticated,
			isLoading,
			sessionExpired,
			login,
			register,
			logout,
			clearSessionExpired,
		}),
		[user, isAuthenticated, isLoading, sessionExpired, login, register, logout, clearSessionExpired],
	);

	return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
};
