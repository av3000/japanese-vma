---
title: Memoise Only for a Reader That Compares Identity
impact: MEDIUM
impactDescription: memos that do nothing mislead readers; a broken chain costs the one optimisation that matters
tags: repo, rerender, useMemo, useCallback, React.memo, DataTable
---

## Memoise Only for a Reader That Compares Identity

**Impact: MEDIUM (memos that do nothing mislead readers; a broken chain costs the one optimisation that matters)**

`useMemo`, `useCallback` and `React.memo` only pay off when something compares the value by identity and the value's own inputs are stable. Otherwise they cost code, make people and agents think an optimisation was needed, and hide the places where one really is.

Before you memoise, name the reader. These compare identity:

- A `React.memo` child, such as `DataTable`'s rows: they re-render only when the row or `columns` changes.
- A dependency list of `useEffect`, `useMemo` or `useCallback` that something above reads.
- A context `value`: every consumer re-renders when its identity changes.
- A library that keys on identity, for example removing an event listener by the same function reference.

Then check the chain back to its inputs. One unstable link (a whole object returned by a hook, an inline arrow, an array built during render) breaks it, and every memo above that link does nothing.

- **No reader, or a chain that cannot be stable:** remove the memo.
- **A real reader:** fix the chain. Depend on the stable part (`modal.open`, not `modal`), and build arrays and objects inside the memo, not during render.

A `useMemo` for a costly computation, with no identity reader, is allowed only with the measurement in a comment. Building a filter object, a Zod schema or a short list is not costly. Query keys need no memo: TanStack Query hashes them. So do `refetchInterval` functions, which it calls, and `useForm`'s `resolver`, which it reads on every render.

**Incorrect (looks memoised; `confirmRemoval` is a new object every render, and the columns are rebuilt during render):**

```tsx
const confirmRemoval = useModal(dialogRef, { id: 'catalogue-remove-item-modal' });

const askToRemove = useCallback(
	(id: number, label: string) => {
		setPendingRemoval({ id, label });
		confirmRemoval.open();
	},
	[confirmRemoval],
);

const removeColumn = useCallback(
	<Row,>(idOf: (row: Row) => number, labelOf: (row: Row) => string) => (canManage ? [/* … */] : []),
	[canManage, askToRemove],
);

// A new array on every render: KanjiTable's columns memo and DataTable's memoised rows recompute every time.
<KanjiTable trailingColumns={removeColumn<KanjiResource>((kanji) => kanji.id, (kanji) => kanji.character)} />;

// No reader: a plain <button> does not compare its onClick.
const handleReset = useCallback(() => setSearchParams(new URLSearchParams()), [setSearchParams]);
<Button onClick={handleReset}>Reset</Button>;
```

**Correct (the chain is stable to its inputs, and the memo with no reader is gone):**

```tsx
const confirmRemoval = useModal(dialogRef, { id: 'catalogue-remove-item-modal' });
const { open: openRemoval } = confirmRemoval;

const askToRemove = useCallback(
	(id: number, label: string) => {
		setPendingRemoval({ id, label });
		openRemoval();
	},
	[openRemoval],
);

// In the family component: the array is built inside the memo, keyed on a stable callback.
const trailingColumns = useMemo(
	() => removeColumn<KanjiResource>(onRemove, (kanji) => kanji.id, (kanji) => kanji.character),
	[onRemove],
);

const handleReset = () => setSearchParams(new URLSearchParams());
```

References: [useMemo: should you add it everywhere?](https://react.dev/reference/react/useMemo#should-you-add-usememo-everywhere), [useCallback: should you add it everywhere?](https://react.dev/reference/react/useCallback#should-you-add-usecallback-everywhere)

_Source: local addition, maintainer decision (#827)._
