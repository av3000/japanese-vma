import { useCallback, useEffect, useState } from 'react';

interface UseInViewOptions {
	/** Grows the viewport the element is tested against, e.g. `200px` to start just before it scrolls in. */
	rootMargin?: string;
}

/**
 * Whether an element has come into view, for loading content only when it can be seen. Once true
 * it stays true: a section that has loaded is not unloaded by scrolling past it. Attach the
 * returned ref to the element.
 *
 * Without `IntersectionObserver` it is true straight away, so content is never held back by a
 * browser that cannot say what is visible.
 */
export const useInView = <T extends Element>({ rootMargin }: UseInViewOptions = {}) => {
	const [element, setElement] = useState<T | null>(null);
	const [inView, setInView] = useState(false);
	const ref = useCallback((node: T | null) => setElement(node), []);

	useEffect(() => {
		if (inView) return;

		if (typeof IntersectionObserver === 'undefined') {
			setInView(true);
			return;
		}

		if (!element) return;

		const observer = new IntersectionObserver(
			(entries) => {
				if (entries.some((entry) => entry.isIntersecting)) {
					setInView(true);
					observer.disconnect();
				}
			},
			{ rootMargin },
		);
		observer.observe(element);

		return () => observer.disconnect();
	}, [element, inView, rootMargin]);

	return [ref, inView] as const;
};
