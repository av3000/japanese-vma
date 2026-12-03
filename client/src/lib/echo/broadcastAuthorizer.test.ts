import type { AxiosInstance } from 'axios';
import { describe, expect, it, vi } from 'vitest';
import { createBroadcastAuthorizer } from './broadcastAuthorizer';

const clientWith = (post: ReturnType<typeof vi.fn>) => ({ post }) as unknown as AxiosInstance;

describe('createBroadcastAuthorizer', () => {
	it('posts the socket and channel to broadcasting/auth and hands back the answer', async () => {
		const data = { auth: 'key:signature' };
		const post = vi.fn().mockResolvedValue({ data });
		const callback = vi.fn();

		createBroadcastAuthorizer(clientWith(post))({ name: 'private-App.User.x' }).authorize('1.1', callback);
		await vi.waitFor(() => expect(callback).toHaveBeenCalled());

		expect(post).toHaveBeenCalledWith('broadcasting/auth', {
			socket_id: '1.1',
			channel_name: 'private-App.User.x',
		});
		expect(callback).toHaveBeenCalledWith(null, data);
	});

	it('reports a rejected request as an error', async () => {
		const failure = new Error('Request failed with status code 403');
		const post = vi.fn().mockRejectedValue(failure);
		const callback = vi.fn();

		createBroadcastAuthorizer(clientWith(post))({ name: 'private-App.User.x' }).authorize('1.1', callback);
		await vi.waitFor(() => expect(callback).toHaveBeenCalled());

		expect(callback).toHaveBeenCalledWith(failure, null);
	});
});
