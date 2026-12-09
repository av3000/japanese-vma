// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import {
	FakeIntersectionObserver,
	installFakeIntersectionObserver,
	removeFakeIntersectionObserver,
	reveal,
} from '@/test/intersectionObserver';
import { renderWithAct } from '@/test/renderWithAct';
import { useInView } from './useInView';

const Probe = ({ rootMargin }: { rootMargin?: string }) => {
	const [ref, inView] = useInView<HTMLDivElement>({ rootMargin });

	return (
		<div ref={ref} data-testid="target">
			{inView ? 'seen' : 'not seen'}
		</div>
	);
};

const target = (container: HTMLElement) => container.querySelector('[data-testid="target"]') as HTMLElement;

afterEach(() => removeFakeIntersectionObserver());

describe('useInView', () => {
	describe('with IntersectionObserver', () => {
		beforeEach(() => installFakeIntersectionObserver());

		it('is false until the element intersects, then true', async () => {
			const { container, unmount } = await renderWithAct(<Probe />);

			expect(container.textContent).toBe('not seen');
			await reveal(target(container), false);
			expect(container.textContent).toBe('not seen');
			await reveal(target(container));
			expect(container.textContent).toBe('seen');

			await unmount();
		});

		it('stays true after the element scrolls away again, and stops observing', async () => {
			const { container, unmount } = await renderWithAct(<Probe />);
			const observer = FakeIntersectionObserver.instances[0];

			await reveal(target(container));
			await reveal(target(container), false);

			expect(container.textContent).toBe('seen');
			expect(observer.disconnected).toBe(true);

			await unmount();
		});

		it('passes the root margin on, so a list can start just before it is on screen', async () => {
			const { unmount } = await renderWithAct(<Probe rootMargin="200px" />);

			expect(FakeIntersectionObserver.instances[0].options?.rootMargin).toBe('200px');

			await unmount();
		});

		it('disconnects when the component goes away', async () => {
			const { unmount } = await renderWithAct(<Probe />);
			const observer = FakeIntersectionObserver.instances[0];

			await unmount();

			expect(observer.disconnected).toBe(true);
		});
	});

	it('is true at once where IntersectionObserver does not exist, so content is never held back', async () => {
		const { container, unmount } = await renderWithAct(<Probe />);

		expect(container.textContent).toBe('seen');

		await unmount();
	});
});
