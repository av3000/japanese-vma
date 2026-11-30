import { useQuery } from '@tanstack/react-query';
import { AWAITING_REVIEW_STATUSES } from '@/api/articles/articleStatus';
import { articleIndex } from '@/api/generated/article/article';
import { catalogueIndex } from '@/api/generated/catalogue/catalogue';
import { dashboardKeys } from './keys';

export interface DashboardCounts {
	articles: number;
	lists: number;
	awaitingReview: number;
}

/** One row per request, with every include off: only `pagination.total` is read. */
const COUNT_ONLY = { per_page: 1, include_stats_counts: false, include_hashtags: false } as const;

/**
 * The owner's totals for the dashboard header, unfiltered so they do not move while the tables
 * are filtered (UI-DASH-00, #450). One-row reads of the existing list endpoints; no summary
 * endpoint. The article and list counts go out together. Nothing awaits review when the owner has
 * no articles, so that third read is only sent once the article count says it can return a row.
 */
export const fetchDashboardCounts = async (ownerUuid: string, signal?: AbortSignal): Promise<DashboardCounts> => {
	const [articles, lists] = await Promise.all([
		articleIndex({ author_uid: ownerUuid, ...COUNT_ONLY, include_facets: false }, undefined, signal),
		catalogueIndex(
			{ owner_uid: ownerUuid, ...COUNT_ONLY, public_only: false, custom_only: false },
			undefined,
			signal,
		),
	]);

	const awaiting =
		articles.pagination.total === 0
			? 0
			: (
					await articleIndex(
						{
							author_uid: ownerUuid,
							...COUNT_ONLY,
							include_facets: false,
							'statuses[]': [...AWAITING_REVIEW_STATUSES],
						},
						undefined,
						signal,
					)
				).pagination.total;

	return {
		articles: articles.pagination.total,
		lists: lists.pagination.total,
		awaitingReview: awaiting,
	};
};

export const useDashboardCounts = (ownerUuid: string | undefined) =>
	useQuery({
		queryKey: dashboardKeys.counts(ownerUuid ?? ''),
		queryFn: ({ signal }) => fetchDashboardCounts(ownerUuid as string, signal),
		enabled: Boolean(ownerUuid),
	});
