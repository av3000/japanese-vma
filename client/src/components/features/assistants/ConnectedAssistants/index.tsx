import React, { useRef, useState } from 'react';
import { parseApiError } from '@/api/apiError';
import { useConnectedAssistants, useRemoveConnectedAssistant } from '@/api/assistants/useConnectedAssistants';
import type { ConnectedAssistantResource } from '@/api/generated/model';
import { Alert } from '@/components/shared/Alert';
import { Button } from '@/components/shared/Button';
import { Stack } from '@/components/shared/layout';
import { ConfirmModal } from '@/components/shared/modals/ConfirmModal';
import { formatDate } from '@/helpers/date';
import { useModal } from '@/hooks/useModal';
import styles from './ConnectedAssistants.module.css';
import { CopyAddress } from './CopyAddress';

/**
 * The assistants the signed-in learner let into their account: who each one is, when it was
 * connected and when it last renewed its access, and a way to cut one off (MCP-LISTS-04, #814).
 *
 * An assistant names itself when it registers, so its name and the address it sends the learner
 * back to are shown as plain text, side by side, for the learner to judge.
 */
const ConnectedAssistants: React.FC = () => {
	const { assistants, connectUrl, isPending, isError, error, refetch, isRefetching } = useConnectedAssistants();
	const removal = useRemoveConnectedAssistant();

	const dialogRef = useRef<HTMLDialogElement | null>(null);
	const confirmModal = useModal(dialogRef, { id: 'remove-assistant-modal' });
	const [target, setTarget] = useState<ConnectedAssistantResource | null>(null);
	const [removed, setRemoved] = useState<string | null>(null);
	const [removalFailure, setRemovalFailure] = useState<string | null>(null);

	const askToRemove = (assistant: ConnectedAssistantResource) => {
		setRemoved(null);
		setRemovalFailure(null);
		setTarget(assistant);
		confirmModal.open();
	};

	const confirmRemoval = () => {
		if (!target) return;

		removal.mutate(target.uuid, {
			onSuccess: () => {
				setRemoved(target.name);
				confirmModal.close();
			},
			onError: (failure) => {
				setRemovalFailure(parseApiError(failure).message);
				confirmModal.close();
			},
		});
	};

	if (isPending) {
		return (
			<p role="status" className={styles.status}>
				Loading your connected assistants…
			</p>
		);
	}

	if (isError) {
		return (
			<Alert
				tone="danger"
				heading="Your connected assistants could not be loaded"
				actions={
					<Button variant="secondary" size="sm" onClick={() => void refetch()} disabled={isRefetching}>
						{isRefetching ? 'Trying…' : 'Try again'}
					</Button>
				}
			>
				{parseApiError(error).message}
			</Alert>
		);
	}

	return (
		<Stack gap="md">
			{removed ? (
				<Alert tone="success">
					{removed} was removed. It can no longer use your account, and it will ask you again if you connect
					it later.
				</Alert>
			) : null}
			{removalFailure ? (
				<Alert tone="danger" heading="The assistant was not removed">
					{removalFailure}
				</Alert>
			) : null}

			{assistants.length === 0 ? (
				<section className={styles.empty} aria-labelledby="no-assistants-heading">
					<h2 id="no-assistants-heading" className={styles.emptyTitle}>
						No assistants are connected
					</h2>
					<p>
						An assistant can read your lists, quiz you from them, save your quiz results and change your lists (add an item or remove one) once you let it in. To connect one, add
						this address as an MCP server in the assistant's own settings. It will send you here to log in,
						and you choose Allow.
					</p>
					{connectUrl ? (
						<CopyAddress address={connectUrl} />
					) : (
						<p>The server for assistants is switched off on this site, so none can be connected yet.</p>
					)}
				</section>
			) : (
				<ul className={styles.list} aria-label="Connected assistants">
					{assistants.map((assistant) => (
						<li key={assistant.uuid} className={styles.item}>
							<div className={styles.identity}>
								<h2 className={styles.name}>{assistant.name}</h2>
								<p className={styles.address}>
									<span className={styles.addressLabel}>Sends you back to</span>
									<code className={styles.addressValue}>{assistant.redirect_uri}</code>
								</p>
							</div>
							<dl className={styles.dates}>
								<div>
									<dt>Connected</dt>
									<dd>
										<time dateTime={assistant.connected_at}>
											{formatDate(assistant.connected_at, 'default', true)}
										</time>
									</dd>
								</div>
								<div>
									<dt>Last renewed</dt>
									<dd>
										<time dateTime={assistant.last_renewed_at}>
											{formatDate(assistant.last_renewed_at, 'default', true)}
										</time>
									</dd>
								</div>
							</dl>
							<div className={styles.actions}>
								<Button
									variant="secondary-outline"
									size="sm"
									aria-label={`Remove ${assistant.name}`}
									onClick={() => askToRemove(assistant)}
								>
									Remove
								</Button>
							</div>
						</li>
					))}
				</ul>
			)}

			<ConfirmModal
				controller={confirmModal}
				title={target ? `Remove ${target.name}?` : 'Remove assistant?'}
				ariaLabel={target ? `Remove ${target.name}` : 'Remove assistant'}
				confirmLabel="Remove"
				confirmVariant="danger"
				isConfirmLoading={removal.isPending}
				onConfirm={confirmRemoval}
			>
				<p>
					It stops working for your account at once and cannot renew its access. Your lists are not changed.
					If you connect it again, you will be asked to allow it again.
				</p>
			</ConfirmModal>
		</Stack>
	);
};

export default ConnectedAssistants;
