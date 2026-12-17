import React, { useState } from 'react';
import { Button } from '@/components/shared/Button';
import styles from './ConnectedAssistants.module.css';

type CopyState = 'idle' | 'copied' | 'failed';

/**
 * An address to paste into an assistant's settings, shown as selectable text with a button that
 * copies it. If the browser refuses the copy, the text says so and the address stays selectable.
 */
export const CopyAddress: React.FC<{ readonly address: string }> = ({ address }) => {
	const [state, setState] = useState<CopyState>('idle');

	const copy = async () => {
		try {
			await navigator.clipboard.writeText(address);
			setState('copied');
		} catch {
			setState('failed');
		}
	};

	return (
		<div className={styles.copyRow}>
			<code className={styles.copyAddress}>{address}</code>
			<Button variant="secondary-outline" size="sm" onClick={() => void copy()}>
				Copy address
			</Button>
			<span role="status" className={styles.copyNote}>
				{state === 'copied' ? 'Copied' : state === 'failed' ? 'Could not copy: select the address instead' : ''}
			</span>
		</div>
	);
};
