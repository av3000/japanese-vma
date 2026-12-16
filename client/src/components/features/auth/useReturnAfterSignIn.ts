import { useEffect } from 'react';
import { useLocation, useNavigate } from 'react-router-dom';
import { followReturnTo, resolveReturnTo } from './returnTo';

/**
 * Sends a signed-in visitor on from an auth page: to the page they were bounced from, to an AI
 * assistant's "Allow" page (`?returnTo=`), or home. A successful sign-in flips `isAuthenticated`,
 * and so does arriving already signed in, so this is the one navigation path of the auth pages.
 */
export const useReturnAfterSignIn = (isAuthenticated: boolean): void => {
	const navigate = useNavigate();
	const location = useLocation();

	useEffect(() => {
		if (isAuthenticated) {
			followReturnTo(resolveReturnTo(location.state, location.search), navigate);
		}
	}, [isAuthenticated, location.state, location.search, navigate]);
};
