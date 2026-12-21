import React, { useCallback, useMemo, useRef, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import type { CatalogueArticleItem } from '@/api/catalogues/catalogues';
import {
	catalogueItemsQueryKey,
	useCatalogueKanjiPages,
	useCatalogueRadicalPages,
	useCatalogueSentencePages,
	useCatalogueWordPages,
	useRemoveCatalogueItem,
} from '@/api/catalogues/items';
import type { KanjiResource } from '@/api/generated/model/kanjiResource';
import type { RadicalResource } from '@/api/generated/model/radicalResource';
import type { SentenceResource } from '@/api/generated/model/sentenceResource';
import type { ViewerCatalogueStateResource } from '@/api/generated/model/viewerCatalogueStateResource';
import type { WordResource } from '@/api/generated/model/wordResource';
import { updateCachedRows, type PagedIndex } from '@/api/pagedIndex';
import { KanjiTable } from '@/components/features/japanese/Kanji/KanjiTable';
import { PagedControls, PagedListFilters } from '@/components/features/japanese/dictionaryList';
import { RadicalTable } from '@/components/features/japanese/radical/RadicalTable';
import { SentenceTable } from '@/components/features/japanese/sentence/SentenceTable';
import { WordTable } from '@/components/features/japanese/word/WordTable';
import { Button } from '@/components/shared/Button';
import type { DataTableColumn, DataTableEmpty } from '@/components/shared/DataTable';
import { ConfirmModal } from '@/components/shared/modals';
import { useModal } from '@/hooks/useModal';
import { resolveCatalogueFamily, type CatalogueFamily } from '@/shared/constants/catalogues';
import { CatalogueArticleList } from './CatalogueArticleList';
import styles from './CatalogueItems.module.css';

interface CatalogueItemsProps {
	catalogueUuid: string;
	/** The catalogue's numeric type; mapped to its family once, here. */
	catalogueType: number;
	/** The detail payload's `items`, read only for article catalogues. */
	payloadItems: unknown[];
	isOwner: boolean;
	/** Signed-in viewers get a Save column on kanji and word rows. */
	showSave: boolean;
}

interface PendingRemoval {
	id: number;
	label: string;
}

const SINGULAR_NOUNS: Record<CatalogueFamily, string> = {
	kanji: 'kanji',
	words: 'word',
	radicals: 'radical',
	sentences: 'sentence',
	articles: 'article',
};

const ADD_HINTS: Record<CatalogueFamily, string> = {
	kanji: 'Use Save to a catalogue on any kanji page or in the Kanji list to add some.',
	words: 'Use Save to a catalogue on any word page or in the Words list to add some.',
	radicals: 'Use Save to a catalogue on any radical page to add some.',
	sentences: 'Use Save to a catalogue on any sentence page to add some.',
	articles: 'Use Save to a catalogue on any article page to add some.',
};

const LOAD_ERROR = 'The items could not be loaded. Reload the page to try again.';

/** A short accessible name for a row, so each Remove button says what it removes. */
const shortLabel = (text: string | null | undefined, max = 24) => {
	const value = (text ?? '').trim();
	const characters = Array.from(value);

	return characters.length > max ? `${characters.slice(0, max).join('')}…` : value || 'this item';
};

const PAGE_LABELS: Record<string, string> = {
	kanji: 'Kanji pages',
	words: 'Word pages',
	radicals: 'Radical pages',
	sentences: 'Sentence pages',
};

const SEARCH_PLACEHOLDERS: Record<string, string> = {
	kanji: 'Kanji, reading or meaning',
	words: 'Word, reading or meaning',
	radicals: 'Radical, reading or meaning',
	sentences: 'Words in the sentence',
};

/**
 * Search and page size above a table, the paged controls under it, or a user-written error in place
 * of a list that failed.
 */
const ItemsList: React.FC<{
	list: PagedIndex<unknown>;
	noun: string;
	children: React.ReactNode;
}> = ({ list, noun, children }) =>
	list.isError && list.rows.length === 0 && !list.keyword ? (
		<p className={styles.message} role="status">
			{LOAD_ERROR}
		</p>
	) : (
		<>
			<PagedListFilters list={list} noun={noun} placeholder={SEARCH_PLACEHOLDERS[noun] ?? 'Search'} />
			{children}
			<PagedControls list={list} noun={noun} label={PAGE_LABELS[noun] ?? 'Pages'} />
		</>
	);

/** The empty panel: no items at all, or none matching the search. */
const emptyFor = (list: PagedIndex<unknown>, noun: string, empty: DataTableEmpty): DataTableEmpty =>
	list.keyword ? { title: `No ${noun} match “${list.keyword}”.`, hint: 'Try another search.' } : empty;

type RemoveHandler = (id: number, label: string) => void;

/** The owner's Remove column, or no column when removing is off. */
const removeColumn = <Row,>(
	onRemove: RemoveHandler | undefined,
	idOf: (row: Row) => number,
	labelOf: (row: Row) => string,
): DataTableColumn<Row>[] =>
	onRemove
		? [
				{
					id: 'remove',
					header: 'Remove',
					headerHidden: true,
					width: 'shrink',
					cell: (row) => (
						<Button
							variant="secondary-outline"
							size="sm"
							onClick={() => onRemove(idOf(row), labelOf(row))}
							aria-label={`Remove ${labelOf(row)} from this catalogue`}
						>
							Remove
						</Button>
					),
				},
			]
		: [];

/**
 * A catalogue's items: kanji, words, radicals and sentences as the dictionary tables, 25 to a
 * numbered page with a page size and a search, and articles as a compact list. The owner can switch on "Manage items" to get a Remove button
 * on every row; each removal is confirmed first.
 */
export const CatalogueItems: React.FC<CatalogueItemsProps> = ({
	catalogueUuid,
	catalogueType,
	payloadItems,
	isOwner,
	showSave,
}) => {
	const family = resolveCatalogueFamily(catalogueType);
	const [isManaging, setIsManaging] = useState(false);
	const [pendingRemoval, setPendingRemoval] = useState<PendingRemoval | null>(null);
	const dialogRef = useRef<HTMLDialogElement>(null);
	const confirmRemoval = useModal(dialogRef, {
		id: 'catalogue-remove-item-modal',
		onClose: () => setPendingRemoval(null),
	});
	const { open: openRemoval } = confirmRemoval;
	const removeItem = useRemoveCatalogueItem(catalogueUuid, family ?? 'articles');
	const canManage = isOwner && isManaging;

	// Stable while the dialog's `open` is, so each family's Remove column, and the table rows under
	// it, keep their identity across renders.
	const askToRemove = useCallback(
		(id: number, label: string) => {
			setPendingRemoval({ id, label });
			openRemoval();
		},
		[openRemoval],
	);
	const onRemove = canManage ? askToRemove : undefined;

	if (!family) {
		return (
			<p className={styles.message} role="status">
				This kind of catalogue can't be shown here.
			</p>
		);
	}

	const noun = SINGULAR_NOUNS[family];
	const empty: DataTableEmpty = {
		title: 'This catalogue has no items yet.',
		hint: isOwner ? ADD_HINTS[family] : undefined,
	};

	return (
		<section className={styles.items} aria-label="Items">
			{isOwner ? (
				<div className={styles.toolbar}>
					<Button
						variant="outline"
						size="sm"
						aria-pressed={isManaging}
						onClick={() => setIsManaging((current) => !current)}
					>
						{isManaging ? 'Done managing' : 'Manage items'}
					</Button>
				</div>
			) : null}

			{family === 'kanji' ? (
				<KanjiItems catalogueUuid={catalogueUuid} showSave={showSave} empty={empty} onRemove={onRemove} />
			) : null}
			{family === 'words' ? (
				<WordItems catalogueUuid={catalogueUuid} showSave={showSave} empty={empty} onRemove={onRemove} />
			) : null}
			{family === 'radicals' ? (
				<RadicalItems catalogueUuid={catalogueUuid} empty={empty} onRemove={onRemove} />
			) : null}
			{family === 'sentences' ? (
				<SentenceItems catalogueUuid={catalogueUuid} empty={empty} onRemove={onRemove} />
			) : null}
			{family === 'articles' ? (
				<CatalogueArticleList
					articles={payloadItems as CatalogueArticleItem[]}
					empty={empty}
					onRemove={
						canManage ? (article) => askToRemove(article.id, shortLabel(article.title_jp)) : undefined
					}
				/>
			) : null}

			<ConfirmModal
				controller={confirmRemoval}
				title={`Remove this ${noun}?`}
				confirmLabel="Yes, remove"
				confirmVariant="danger"
				ariaLabel={`Remove ${noun} from catalogue`}
				isConfirmLoading={removeItem.isPending}
				onConfirm={() => {
					if (!pendingRemoval) return;
					removeItem.mutate(pendingRemoval.id, { onSettled: () => confirmRemoval.close() });
				}}
			>
				{pendingRemoval
					? `This removes ${pendingRemoval.label} from the catalogue. You can add it again later.`
					: null}
			</ConfirmModal>
		</section>
	);
};

interface FamilyItemsProps {
	catalogueUuid: string;
	empty: DataTableEmpty;
	/** Set while the owner manages items: adds a Remove column. */
	onRemove: RemoveHandler | undefined;
}

/** Saving from a row writes the new state into every cached page of the family's list. */
const useSaveStateWriter = (family: CatalogueFamily, catalogueUuid: string) => {
	const queryClient = useQueryClient();

	return useCallback(
		(rowId: number, state: ViewerCatalogueStateResource) => {
			const queryKey = catalogueItemsQueryKey(family, catalogueUuid);

			if (!queryKey) return;

			queryClient.setQueriesData({ queryKey }, (data) =>
				updateCachedRows<{ id: number; viewer_catalogue_state?: ViewerCatalogueStateResource | null }>(
					data,
					rowId,
					(row) => ({ ...row, viewer_catalogue_state: state }),
				),
			);
		},
		[queryClient, family, catalogueUuid],
	);
};

const KanjiItems: React.FC<FamilyItemsProps & { showSave: boolean }> = ({
	catalogueUuid,
	showSave,
	empty,
	onRemove,
}) => {
	const list = useCatalogueKanjiPages(catalogueUuid);
	const writeSaveState = useSaveStateWriter('kanji', catalogueUuid);
	const trailingColumns = useMemo(
		() =>
			removeColumn<KanjiResource>(
				onRemove,
				(kanji) => kanji.id,
				(kanji) => kanji.character,
			),
		[onRemove],
	);

	return (
		<ItemsList list={list} noun="kanji">
			<KanjiTable
				kanjis={list.rows}
				loading={list.isPending}
				showSave={showSave}
				empty={emptyFor(list, 'kanji', empty)}
				onBookmarkStateChange={writeSaveState}
				trailingColumns={trailingColumns}
			/>
		</ItemsList>
	);
};

const WordItems: React.FC<FamilyItemsProps & { showSave: boolean }> = ({
	catalogueUuid,
	showSave,
	empty,
	onRemove,
}) => {
	const list = useCatalogueWordPages(catalogueUuid);
	const writeSaveState = useSaveStateWriter('words', catalogueUuid);
	const trailingColumns = useMemo(
		() =>
			removeColumn<WordResource>(
				onRemove,
				(word) => word.id,
				(word) => word.word,
			),
		[onRemove],
	);

	return (
		<ItemsList list={list} noun="words">
			<WordTable
				words={list.rows}
				loading={list.isPending}
				showSave={showSave}
				empty={emptyFor(list, 'words', empty)}
				onBookmarkStateChange={writeSaveState}
				trailingColumns={trailingColumns}
			/>
		</ItemsList>
	);
};

const RadicalItems: React.FC<FamilyItemsProps> = ({ catalogueUuid, empty, onRemove }) => {
	const list = useCatalogueRadicalPages(catalogueUuid);
	const trailingColumns = useMemo(
		() =>
			removeColumn<RadicalResource>(
				onRemove,
				(radical) => radical.id,
				(radical) => shortLabel(radical.radical),
			),
		[onRemove],
	);

	return (
		<ItemsList list={list} noun="radicals">
			<RadicalTable
				radicals={list.rows}
				loading={list.isPending}
				empty={emptyFor(list, 'radicals', empty)}
				trailingColumns={trailingColumns}
			/>
		</ItemsList>
	);
};

const SentenceItems: React.FC<FamilyItemsProps> = ({ catalogueUuid, empty, onRemove }) => {
	const list = useCatalogueSentencePages(catalogueUuid);
	const trailingColumns = useMemo(
		() =>
			removeColumn<SentenceResource>(
				onRemove,
				(sentence) => sentence.id,
				(sentence) => shortLabel(sentence.content),
			),
		[onRemove],
	);

	return (
		<ItemsList list={list} noun="sentences">
			<SentenceTable
				sentences={list.rows}
				loading={list.isPending}
				empty={emptyFor(list, 'sentences', empty)}
				trailingColumns={trailingColumns}
			/>
		</ItemsList>
	);
};

export default CatalogueItems;
