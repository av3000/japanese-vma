import type { AxiosInstance } from 'axios';
import type { ChannelAuthorizationCallback } from 'pusher-js';

/**
 * Authorizes private and presence channels through the shared axios instance, so the request
 * carries the session cookie and the X-XSRF-TOKEN header the same way every other API call does.
 * Echo's built-in authorizer would use its own XHR without that header and be refused.
 */
export const createBroadcastAuthorizer = (client: AxiosInstance) => (channel: { name: string }) => ({
	authorize(socketId: string, callback: ChannelAuthorizationCallback) {
		client
			.post('broadcasting/auth', { socket_id: socketId, channel_name: channel.name })
			.then((response) => callback(null, response.data))
			.catch((error: unknown) => callback(error instanceof Error ? error : new Error(String(error)), null));
	},
});
