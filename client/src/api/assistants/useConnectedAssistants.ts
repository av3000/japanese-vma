import { useMutation, useQueryClient } from '@tanstack/react-query';
import {
	connectedAssistantDestroy,
	getConnectedAssistantIndexQueryKey,
	useConnectedAssistantIndex,
} from '@/api/generated/connected-assistant/connected-assistant';
import type { ConnectedAssistantResource } from '@/api/generated/model';

export const assistantKeys = {
	list: () => getConnectedAssistantIndexQueryKey(),
} as const;

const NO_ASSISTANTS: ConnectedAssistantResource[] = [];

/**
 * The assistants the signed-in learner approved, newest renewal first (the order the API sends).
 * `assistants` is empty until the list arrives; read `isPending` for that. `connectUrl` is the address to
 * paste into an assistant's settings, or null where the signed-in MCP server is switched off.
 */
export const useConnectedAssistants = () => {
	const query = useConnectedAssistantIndex();

	return { ...query, assistants: query.data?.data ?? NO_ASSISTANTS, connectUrl: query.data?.connect_url ?? null };
};

/**
 * Removes one assistant by the uuid of its connection. The list is read again afterwards, whether
 * or not the request worked: a 404 means the row is already gone, and any other failure should not
 * leave a stale row on screen that looks removable.
 */
export const useRemoveConnectedAssistant = () => {
	const queryClient = useQueryClient();

	return useMutation({
		mutationFn: (uuid: string) => connectedAssistantDestroy(uuid),
		onSettled: () => queryClient.invalidateQueries({ queryKey: assistantKeys.list() }),
	});
};
