// @vitest-environment jsdom
import { act } from 'react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { searchCountsIndex } from '@/api/generated/search-counts/search-counts';
import { typeInto } from '@/test/formEvents';
import { renderWithAct, requireElement } from '@/test/renderWithAct';
import { HeaderSearch } from './index';

vi.mock('@/api/generated/search-counts/search-counts', async (importOriginal) => ({
	...(await importOriginal<typeof import('@/api/generated/search-counts/search-counts')>()),
	searchCountsIndex: vi.fn(),
}));

vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ user: null, isLoading: false }) }));

let view: Awaited<ReturnType<typeof renderWithAct>>;

/** The real hit-count hook runs here; only the generated request is replaced, so a call is a request sent. */
const mount = async () => {
	view = await renderWithAct(
		<QueryClientProvider client={new QueryClient()}>
			<MemoryRouter>
				<HeaderSearch />
			</MemoryRouter>
		</QueryClientProvider>,
	);
};

const input = () =>
	requireElement<HTMLInputElement>(
		requireElement<HTMLFormElement>(view.container, 'form[role="search"]'),
		'input[role="combobox"]',
	);

const debounce = () => act(() => vi.advanceTimersByTimeAsync(300));

beforeEach(() => {
	vi.useFakeTimers();
	localStorage.clear();
	vi.mocked(searchCountsIndex).mockReset();
	vi.mocked(searchCountsIndex).mockResolvedValue({
		q: 'bl',
		articles: 0,
		kanji: 0,
		words: 0,
		sentences: 0,
		radicals: 0,
	});
});

afterEach(async () => {
	await view.unmount();
	vi.useRealTimers();
});

describe('HeaderSearch requests', () => {
	it('sends no hit-count request for one character, however long it rests', async () => {
		await mount();

		typeInto(input(), 'b');
		await debounce();

		expect(searchCountsIndex).not.toHaveBeenCalled();
	});

	it('sends one hit-count request for a single kanji, after the 300 ms debounce', async () => {
		await mount();

		typeInto(input(), '食');
		await act(() => vi.advanceTimersByTimeAsync(299));
		expect(searchCountsIndex).not.toHaveBeenCalled();

		await act(() => vi.advanceTimersByTimeAsync(1));
		expect(searchCountsIndex).toHaveBeenCalledTimes(1);
		expect(searchCountsIndex).toHaveBeenCalledWith({ q: '食' }, undefined, expect.any(AbortSignal));
	});

	it('sends no hit-count request for a single kana', async () => {
		await mount();

		typeInto(input(), 'あ');
		await debounce();

		expect(searchCountsIndex).not.toHaveBeenCalled();
	});

	it('sends one hit-count request for two characters, after the 300 ms debounce', async () => {
		await mount();

		typeInto(input(), 'bl');
		await act(() => vi.advanceTimersByTimeAsync(299));
		expect(searchCountsIndex).not.toHaveBeenCalled();

		await act(() => vi.advanceTimersByTimeAsync(1));
		expect(searchCountsIndex).toHaveBeenCalledTimes(1);
		expect(searchCountsIndex).toHaveBeenCalledWith({ q: 'bl' }, undefined, expect.any(AbortSignal));
	});

	it('asks again once the query has grown past one character, and only then', async () => {
		await mount();

		typeInto(input(), 'b');
		await debounce();
		typeInto(input(), 'blu');
		await debounce();

		expect(searchCountsIndex).toHaveBeenCalledTimes(1);
		expect(searchCountsIndex).toHaveBeenCalledWith({ q: 'blu' }, undefined, expect.any(AbortSignal));
	});
});
