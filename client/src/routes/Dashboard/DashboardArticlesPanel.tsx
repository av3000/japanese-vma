import React, { useCallback, useMemo } from 'react';
import { Link } from 'react-router-dom';
import { useDeleteArticleMutation } from '@/api/articles/hooks/useDeleteArticleMutation';
import { useInfiniteArticles, type ArticleListFilters } from '@/api/articles/hooks/useInfiniteArticles';
import { OwnerProcessingSubscription } from '@/api/articles/hooks/useOwnerProcessingSubscription';
import type { ArticleResource } from '@/api/generated/model';
import { DeleteInstanceModal } from '@/components/features/DeleteInstanceModal';
import { DashboardArticlesTable } from '@/components/features/dashboard/DashboardArticlesTable';
import { Alert } from '@/components/shared/Alert';
import type { DataTableEmpty } from '@/components/shared/DataTable';
import { FilterBar } from '@/components/shared/FilterBar';
import type { User } from '@/types';
import { DASHBOARD_PER_PAGE, DashboardListSection } from './DashboardListSection';
import {
	appliedSearch,
	ARTICLE_STATUS_FILTER_OPTIONS,
	statusesForFilter,
	type ArticleStatusFilter,
	type DashboardViewChange,
	type DashboardViewState,
} from './dashboardSearchParams';
import { useDashboardDelete } from './useDashboardDelete';
import { useDashboardKeyword } from './useDashboardKeyword';

/**
 * Whether the list request may be sent. `empty`: the owner's article count is 0, so the list is
 * known to be empty and nothing is requested. `waiting`: the count has not arrived yet.
 */
export type ArticleListGate = 'waiting' | 'empty' | 'open';

interface DashboardArticlesPanelProps {
	user: User;
	/** Defaults to `open`: a panel rendered without the dashboard's count loads its list. */
	listGate?: ArticleListGate;
	view: DashboardViewState;
	onViewChange: DashboardViewChange;
}

/** The request for one view of the owner's articles. Exported so the mapping can be tested alone. */
export const dashboardArticleFilters = (
	ownerUuid: string,
	q: string,
	status: ArticleStatusFilter,
): ArticleListFilters => {
	const search = appliedSearch(q);
	const statuses = statusesForFilter(status);

	return {
		author_uid: ownerUuid,
		// Canonical `q`, not the legacy `search` alias.
		...(search !== '' ? { q: search } : {}),
		...(statuses.length > 0 ? { 'statuses[]': statuses } : {}),
		per_page: DASHBOARD_PER_PAGE,
		include_stats_counts: true,
		// The table shows no tags and no facet controls.
		include_hashtags: false,
		include_facets: false,
	};
};

const emptyArticles = (q: string, status: ArticleStatusFilter): DataTableEmpty => {
	// The same rule as the request: a one-letter term was not sent, so it is not reported as a search.
	const search = appliedSearch(q);

	if (search !== '') {
		return {
			title: (
				<>
					No articles match “<span lang="ja">{search}</span>”
				</>
			),
			hint: 'Try a shorter search, or set Approval back to All.',
		};
	}

	if (status !== 'all') {
		return { title: 'No articles match this filter', hint: 'Set Approval back to All to see every article.' };
	}

	return {
		title: 'You have no articles yet',
		hint: (
			<>
				<Link to="/newarticle">Write your first article</Link>. It is analysed for kanji and words, and a
				reviewer may check it before it is public.
			</>
		),
	};
};

/** The Articles tab: the signed-in user's own articles, with search and an approval filter. */
const DashboardArticlesPanel: React.FC<DashboardArticlesPanelProps> = ({
	user,
	view,
	onViewChange,
	listGate = 'open',
}) => {
	const commitKeyword = useCallback((q: string) => onViewChange({ q }, { replace: true }), [onViewChange]);
	const { draft, setDraft, applyNow } = useDashboardKeyword(view.q, commitKeyword);

	const filters = useMemo(
		() => dashboardArticleFilters(user.uuid, view.q, view.status),
		[user.uuid, view.q, view.status],
	);
	const { articles, ...loaded } = useInfiniteArticles({ filters, enabled: listGate === 'open' });
	// A list known to be empty is not "loading", although its query never ran.
	const query = listGate === 'empty' ? { ...loaded, isPending: false, isError: false, total: 0 } : loaded;

	const deleteMutation = useDeleteArticleMutation();
	const { summaryRef, deleteModal, target, deleteFailed, isDeleting, requestDelete, confirmDelete } =
		useDashboardDelete<ArticleResource>({ mutation: deleteMutation, modalId: 'dashboard-article-delete' });

	return (
		<>
			{/* One channel for every article the owner lists (#263); polling covers the rest. */}
			<OwnerProcessingSubscription userUuid={user.uuid} />
			<DashboardListSection
				noun="articles"
				subject="Your articles"
				itemCount={articles.length}
				query={query}
				summaryRef={summaryRef}
				notice={
					deleteFailed ? (
						<Alert tone="danger">The article could not be deleted. Try again in a moment.</Alert>
					) : null
				}
				filters={
					<FilterBar onSubmit={applyNow} label="Article filters">
						<FilterBar.Search
							label="Search your articles"
							placeholder="Ex.: title, text, #tag"
							value={draft}
							onChange={setDraft}
						/>
						<FilterBar.Filters>
							<FilterBar.Select
								label="Approval"
								value={view.status}
								options={ARTICLE_STATUS_FILTER_OPTIONS}
								onChange={(status) => onViewChange({ status })}
							/>
						</FilterBar.Filters>
					</FilterBar>
				}
			>
				{({ loading }) => (
					<DashboardArticlesTable
						articles={articles}
						loading={loading}
						empty={emptyArticles(view.q, view.status)}
						onDelete={requestDelete}
					/>
				)}
			</DashboardListSection>
			<DeleteInstanceModal
				controller={deleteModal}
				instanceName={target?.title_jp ?? ''}
				onDelete={confirmDelete}
				isProcessing={isDeleting}
				title="Delete this article?"
				deleteLabel="Delete article"
				ariaLabel="Delete article"
			/>
		</>
	);
};

export default DashboardArticlesPanel;
