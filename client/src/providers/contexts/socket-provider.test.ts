import { describe, expect, it } from 'vitest';
import { shouldStartWebSocket } from './socket-provider';

describe('shouldStartWebSocket', () => {
	it('keeps anonymous homepage sessions disconnected', () => {
		expect(shouldStartWebSocket({ isConfigured: true, isAuthenticated: false })).toBe(false);
	});

	it('starts for a signed-in user when Reverb is configured, without any token', () => {
		expect(shouldStartWebSocket({ isConfigured: true, isAuthenticated: true })).toBe(true);
	});

	it('stays off when Reverb is not configured', () => {
		expect(shouldStartWebSocket({ isConfigured: false, isAuthenticated: true })).toBe(false);
	});
});
