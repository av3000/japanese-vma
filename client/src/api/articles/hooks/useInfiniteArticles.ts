import { useInfiniteQuery } from '@tanstack/react-query';
import type { InfiniteData } from '@tanstack/react-query';
import { articleIndex } from '@/api/generated/article/article';
import type { ArticleIndexQueryError } from '@/api/generated/article/article';
import type { ArticleIndexParams } from '@/api/generated/model/articleIndexParams';
import type { ArticleListResource } from '@/api/generated/model/articleListResource';
import { articleKeys } from '../keys';
import { listHasNonTerminalProcessing, useProcessingRefetchInterval } from './useProcessingPolling';

export type ArticleListFilters = Omit<ArticleIndexParams, 'page'>;

type UseInfiniteArticlesOptions = {
	enabled?: boolean;
	/** Set false for a list that shows no processing status, so it is never polled for one. */
	pollProcessing?: boolean;
	filters?: ArticleListFilters;
};

export const getInfiniteArticlesQueryKey = (filters: ArticleListFilters = {}) => articleKeys.list(filters);

export const getNextArticlesPageParam = (lastPage: ArticleListResource) =>
	lastPage.pagination.has_more ? lastPage.pagination.page + 1 : undefined;

export const getArticlesTotal = (pages: ArticleListResource[] | undefined) => pages?.[0]?.pagination.total ?? 0;

export const useInfiniteArticles = ({
	enabled = true,
	pollProcessing = true,
	filters = {},
}: UseInfiniteArticlesOptions = {}) => {
	// Polls while any loaded item is still processing and the socket is not connected (#251).
	const refetchInterval = useProcessingRefetchInterval(listHasNonTerminalProcessing);

	const query = useInfiniteQuery<
		ArticleListResource,
		ArticleIndexQueryError,
		InfiniteData<ArticleListResource>,
		ReturnType<typeof getInfiniteArticlesQueryKey>,
		number
	>({
		queryKey: getInfiniteArticlesQueryKey(filters),
		queryFn: ({ pageParam, signal }) => articleIndex({ ...filters, page: pageParam }, undefined, signal),
		initialPageParam: 1,
		getNextPageParam: getNextArticlesPageParam,
		enabled,
		refetchInterval: pollProcessing ? refetchInterval : false,
	});

	const pages = query.data?.pages as ArticleListResource[] | undefined;

	const articles = query.data?.pages.flatMap((page) => page.items) ?? [];
	const total = getArticlesTotal(pages);

	return {
		...query,
		articles,
		total,
	};
};
