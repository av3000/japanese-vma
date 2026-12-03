// @vitest-environment jsdom
import { act } from 'react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { authMe } from '@/api/generated/auth/auth';
import type { AuthUserResource } from '@/api/generated/model/authUserResource';
import { AuthProvider } from '@/providers/contexts/auth-provider';
import { customInstance } from '@/services/orval-mutator';
import { renderWithAct } from '@/test/renderWithAct';
import Homepage from './index';

/** Every generated hook sends its request through this one function, so a call here is a request on the wire. */
vi.mock('@/services/orval-mutator', () => ({ customInstance: vi.fn() }));
vi.mock('@/api/generated/auth/auth', () => ({
	authLogin: vi.fn(),
	authRegister: vi.fn(),
	authMe: vi.fn(),
	authLogout: vi.fn(),
}));

const SESSION_RESTORE_MS = 1_500;

const user: AuthUserResource = {
	id: 7,
	uuid: 'user-uuid',
	name: 'Sora',
	email: 'sora@example.com',
	roles: [],
	is_admin: false,
	created_at: '2026-01-02T03:04:05+00:00',
};

const page = (items: unknown[] = []) => ({
	items,
	pagination: { page: 1, per_page: 4, total: items.length, last_page: 1, has_more: false },
});

const article = (status: 'processing' | 'completed') => ({
	id: 1,
	uuid: 'article-1',
	title_jp: '記事',
	created_at: '2026-01-01T00:00:00+00:00',
	jlpt_levels: {},
	processing_status: { status },
});

let view: Awaited<ReturnType<typeof renderWithAct>>;

/** The app's own provider order (QueryClient, Router, AuthProvider) around the real Homepage. */
const mount = async () => {
	view = await renderWithAct(
		<QueryClientProvider
			client={new QueryClient({ defaultOptions: { queries: { staleTime: 300_000, retry: 1 } } })}
		>
			<MemoryRouter>
				<AuthProvider>
					<Homepage />
				</AuthProvider>
			</MemoryRouter>
		</QueryClientProvider>,
	);
};

/** What the API answers per path; the latest-articles list can carry an article still being processed. */
let latestArticles: unknown[] = [];

const requestsTo = (path: string) =>
	vi.mocked(customInstance).mock.calls.filter(([config]) => (config as { url: string }).url === path);

beforeEach(() => {
	vi.useFakeTimers();
	latestArticles = [];
	vi.mocked(authMe)
		.mockReset()
		.mockRejectedValue(Object.assign(new Error('401'), { response: { status: 401 } }));
	vi.mocked(customInstance).mockReset();
	vi.mocked(customInstance).mockImplementation((async (config: { url: string }) => {
		if (config.url === '/articles') return page(latestArticles);
		if (config.url === '/japanese-material/stats') return { radicals: 1, kanjis: 1, words: 1, sentences: 1 };
		return page();
	}) as never);
});

afterEach(async () => {
	await view.unmount();
	vi.useRealTimers();
});

const elapse = (ms: number) => act(() => vi.advanceTimersByTimeAsync(ms));

describe('Homepage requests', () => {
	it('sends each list once for a guest', async () => {
		await mount();
		await elapse(SESSION_RESTORE_MS);

		expect(requestsTo('/articles')).toHaveLength(1);
		expect(requestsTo('/catalogues')).toHaveLength(1);
	});

	it('sends each list once for a signed-in visit, also after the session finishes restoring', async () => {
		vi.mocked(authMe).mockImplementation(
			() =>
				new Promise((resolve) =>
					setTimeout(() => resolve({ success: true, data: user } as never), SESSION_RESTORE_MS - 500),
				),
		);

		await mount();
		await elapse(SESSION_RESTORE_MS);

		// The restore settled and rendered with the user; the lists were not asked for again.
		expect(authMe).toHaveBeenCalledTimes(1);
		expect(requestsTo('/articles')).toHaveLength(1);
		expect(requestsTo('/catalogues')).toHaveLength(1);
	});

	it('does not poll the latest articles for processing status: the Homepage shows none', async () => {
		latestArticles = [article('processing')];

		await mount();
		// Past the 5 s fast poll and the 60 s back-off, with no socket connected.
		await elapse(90_000);

		expect(requestsTo('/articles')).toHaveLength(1);
	});
});
