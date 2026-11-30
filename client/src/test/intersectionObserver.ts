import { act } from 'react';
import { vi } from 'vitest';

/**
 * A scriptable `IntersectionObserver` for jsdom, which has none. A test installs it, renders, and
 * then decides when an observed element scrolls into view with `reveal`.
 */
export class FakeIntersectionObserver {
	static instances: FakeIntersectionObserver[] = [];

	readonly observed = new Set<Element>();
	disconnected = false;

	constructor(
		private readonly callback: IntersectionObserverCallback,
		readonly options?: IntersectionObserverInit,
	) {
		FakeIntersectionObserver.instances.push(this);
	}

	observe = (element: Element) => {
		this.observed.add(element);
	};

	unobserve = (element: Element) => {
		this.observed.delete(element);
	};

	disconnect = () => {
		this.observed.clear();
		this.disconnected = true;
	};

	takeRecords = () => [];

	fire(element: Element, isIntersecting: boolean) {
		this.callback([{ target: element, isIntersecting } as IntersectionObserverEntry], this as never);
	}
}

export const installFakeIntersectionObserver = () => {
	FakeIntersectionObserver.instances = [];
	vi.stubGlobal('IntersectionObserver', FakeIntersectionObserver);
};

export const removeFakeIntersectionObserver = () => {
	FakeIntersectionObserver.instances = [];
	vi.unstubAllGlobals();
};

/** Scrolls `element` into (or out of) view for every observer that watches it. */
export const reveal = (element: Element, isIntersecting = true) =>
	act(() => {
		for (const observer of FakeIntersectionObserver.instances) {
			if (observer.observed.has(element)) observer.fire(element, isIntersecting);
		}
	});
