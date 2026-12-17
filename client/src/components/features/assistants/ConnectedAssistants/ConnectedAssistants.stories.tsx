import type { Meta, StoryObj } from '@storybook/react-vite';
import { delay } from 'msw';
import { expect, userEvent, waitFor, within } from 'storybook/test';
import { API_ERROR_MESSAGES } from '@/api/apiError';
import {
	getConnectedAssistantDestroyMockHandler,
	getConnectedAssistantIndexMockHandler,
} from '@/api/generated/connected-assistant/connected-assistant.msw';
import type { ConnectedAssistantResource } from '@/api/generated/model';
import { users } from '@/storybook/fixtures/users';
import ConnectedAssistants from './index';

const claude: ConnectedAssistantResource = {
	uuid: '6c1d2e3f-4a5b-4c6d-8e7f-90a1b2c3d4e5',
	name: 'Claude Code',
	redirect_uri: 'http://localhost:33418/callback',
	connected_at: '2026-12-10T09:14:00+00:00',
	last_renewed_at: '2026-12-17T07:52:00+00:00',
};

const web: ConnectedAssistantResource = {
	uuid: '7d2e3f40-5b6c-4d7e-8f80-a1b2c3d4e5f6',
	name: 'Claude',
	redirect_uri: 'https://claude.ai/api/mcp/auth_callback',
	connected_at: '2026-11-02T18:30:00+00:00',
	last_renewed_at: '2026-12-16T21:05:00+00:00',
};

/** The assistant chose this name and address itself, so both must show as text, not as markup. */
const hostile: ConnectedAssistantResource = {
	uuid: '8e3f4051-6c7d-4e8f-9091-b2c3d4e5f607',
	name: '<img src=x onerror=alert(1)> Helpful assistant, with a very long name that keeps going and going',
	redirect_uri: 'http://127.0.0.1:8976/callback/with/a/path/that/is/long/enough/to/need/wrapping/on/a/phone',
	connected_at: '2026-12-01T12:00:00+00:00',
	last_renewed_at: '2026-12-01T13:00:00+00:00',
};

const connectUrl = 'https://api.example.com/mcp/my-study';

const meta = {
	title: 'Features/Assistants/ConnectedAssistants',
	component: ConnectedAssistants,
	parameters: {
		layout: 'padded',
		auth: { user: users.member },
		router: { initialEntries: ['/settings/assistants'] },
	},
	beforeEach: ({ msw }) => {
		msw.use(
			getConnectedAssistantIndexMockHandler({
				success: true,
				data: [claude, web, hostile],
				connect_url: connectUrl,
			}),
		);
	},
} satisfies Meta<typeof ConnectedAssistants>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Opens the confirmation for the named assistant and waits for the dialog to finish fading in. */
const askToRemove = async (canvasElement: HTMLElement, name: string) => {
	await userEvent.click(await within(canvasElement).findByRole('button', { name: `Remove ${name}` }));

	const dialog = within(await within(document.body).findByRole('dialog', { name: `Remove ${name}` }));
	await waitFor(() => expect(dialog.getByRole('heading')).toBeVisible());

	return dialog;
};

/** Three assistants, one row each: name, the address it sends the learner back to, and both dates. */
export const Filled: Story = {
	play: async ({ canvasElement }) => {
		const canvas = within(canvasElement);
		const rows = await canvas.findAllByRole('listitem');

		await expect(rows).toHaveLength(3);
		await expect(within(rows[0]).getByRole('heading', { name: 'Claude Code' })).toBeVisible();
		await expect(within(rows[0]).getByText('http://localhost:33418/callback')).toBeVisible();
		await expect(within(rows[0]).getByText('Connected')).toBeVisible();
		await expect(within(rows[0]).getByText('Last renewed')).toBeVisible();
		await expect(within(rows[0]).getAllByText(/\d{2}:\d{2}/)).toHaveLength(2);
	},
};

/** Markup in an assistant's name is shown as typed; nothing in the page becomes an element. */
export const NameIsPlainText: Story = {
	play: async ({ canvasElement }) => {
		const canvas = within(canvasElement);

		await expect(await canvas.findByText(/<img src=x onerror=alert\(1\)>/)).toBeVisible();
		await expect(canvasElement.querySelector('img')).toBeNull();
	},
};

/**
 * Nothing connected: the page says so, tells the learner what an assistant may do once let in
 * (including changing their lists), gives the address to add and a button to copy it.
 */
export const Empty: Story = {
	beforeEach: ({ msw }) => {
		msw.use(getConnectedAssistantIndexMockHandler({ success: true, data: [], connect_url: connectUrl }));
	},
	play: async ({ canvasElement }) => {
		const canvas = within(canvasElement);

		await expect(await canvas.findByRole('heading', { name: 'No assistants are connected' })).toBeVisible();
		await expect(canvas.getByText(/quiz you from them, save your quiz results and change your lists \(add an item or remove one\)/)).toBeVisible();
		await expect(canvas.getByText(connectUrl)).toBeVisible();
		await expect(canvas.getByRole('button', { name: 'Copy address' })).toBeEnabled();
		await expect(canvas.queryByRole('list')).toBeNull();
	},
};

/** The copy button puts the address on the clipboard and says so. */
export const CopiesAddress: Story = {
	beforeEach: ({ msw }) => {
		msw.use(getConnectedAssistantIndexMockHandler({ success: true, data: [], connect_url: connectUrl }));
	},
	play: async ({ canvasElement }) => {
		const copied: string[] = [];
		Object.defineProperty(navigator, 'clipboard', {
			configurable: true,
			value: {
				writeText: async (text: string) => {
					copied.push(text);
				},
			},
		});
		const canvas = within(canvasElement);

		await userEvent.click(await canvas.findByRole('button', { name: 'Copy address' }));

		await expect(copied).toEqual([connectUrl]);
		await expect(await canvas.findByText('Copied')).toBeVisible();
	},
};

/** The browser refuses the copy: the page says so and the address stays selectable. */
export const CopyRefused: Story = {
	beforeEach: ({ msw }) => {
		msw.use(getConnectedAssistantIndexMockHandler({ success: true, data: [], connect_url: connectUrl }));
	},
	play: async ({ canvasElement }) => {
		Object.defineProperty(navigator, 'clipboard', {
			configurable: true,
			value: {
				writeText: async () => {
					throw new DOMException('Denied', 'NotAllowedError');
				},
			},
		});
		const canvas = within(canvasElement);

		await userEvent.click(await canvas.findByRole('button', { name: 'Copy address' }));

		await expect(await canvas.findByText(/Could not copy/)).toBeVisible();
		await expect(canvas.getByText(connectUrl)).toBeVisible();
	},
};

/** The signed-in server is switched off here: there is no address to give, and the page says why. */
export const EmptyServerOff: Story = {
	beforeEach: ({ msw }) => {
		msw.use(getConnectedAssistantIndexMockHandler({ success: true, data: [], connect_url: null }));
	},
	play: async ({ canvasElement }) => {
		const canvas = within(canvasElement);

		await expect(await canvas.findByText(/switched off on this site/i)).toBeVisible();
		await expect(canvas.queryByRole('button', { name: 'Copy address' })).toBeNull();
	},
};

/** The list has not answered yet. */
export const Loading: Story = {
	beforeEach: ({ msw }) => {
		msw.use(
			getConnectedAssistantIndexMockHandler(async () => {
				await delay('infinite');

				return { success: true, data: [], connect_url: null };
			}),
		);
	},
	play: async ({ canvasElement }) => {
		await expect(await within(canvasElement).findByRole('status')).toHaveTextContent(
			'Loading your connected assistants',
		);
	},
};

/** The list failed to load: a plain message and a way to try again. */
export const LoadError: Story = {
	beforeEach: ({ msw }) => {
		msw.use(
			getConnectedAssistantIndexMockHandler(() => {
				throw new Response(null, { status: 500 });
			}),
		);
	},
	play: async ({ canvasElement }) => {
		const canvas = within(canvasElement);
		const alert = await canvas.findByRole('alert');

		await expect(alert).toHaveTextContent('Your connected assistants could not be loaded');
		await expect(alert).toHaveTextContent(API_ERROR_MESSAGES.unknown);
		await expect(canvas.getByRole('button', { name: 'Try again' })).toBeEnabled();
	},
};

/** Remove asks first, and says what will happen. Nothing is sent until the learner confirms. */
export const Confirming: Story = {
	play: async ({ canvasElement }) => {
		const dialog = await askToRemove(canvasElement, 'Claude Code');

		await expect(dialog.getByText(/stops working for your account at once/i)).toBeVisible();
		await expect(dialog.getByRole('button', { name: 'Remove' })).toBeEnabled();
		await expect(dialog.getByRole('button', { name: 'Cancel' })).toBeEnabled();
	},
};

/** The uuids the generated DELETE handler received. */
const removed: string[] = [];

/** Confirming sends the DELETE for that connection, and the row goes after the list is read again. */
export const Removes: Story = {
	beforeEach: ({ msw }) => {
		removed.length = 0;
		let remaining = [claude, web, hostile];

		msw.use(
			getConnectedAssistantIndexMockHandler(() => ({ success: true, data: remaining, connect_url: connectUrl })),
			getConnectedAssistantDestroyMockHandler(({ params }) => {
				removed.push(String(params.uuid));
				remaining = remaining.filter((assistant) => assistant.uuid !== params.uuid);

				return '';
			}),
		);
	},
	play: async ({ canvasElement }) => {
		const canvas = within(canvasElement);
		const dialog = await askToRemove(canvasElement, 'Claude Code');

		await userEvent.click(dialog.getByRole('button', { name: 'Remove' }));

		await waitFor(() => expect(removed).toEqual([claude.uuid]));
		await expect(await canvas.findByRole('status')).toHaveTextContent('Claude Code was removed');
		await waitFor(() => expect(canvas.queryByRole('heading', { name: 'Claude Code' })).toBeNull());
		await expect(canvas.getAllByRole('listitem')).toHaveLength(2);
	},
};

/** The DELETE has not answered: the confirm button is disabled so the request is not sent twice. */
export const Removing: Story = {
	beforeEach: ({ msw }) => {
		msw.use(
			getConnectedAssistantDestroyMockHandler(async () => {
				await delay('infinite');

				return '';
			}),
		);
	},
	play: async ({ canvasElement }) => {
		const dialog = await askToRemove(canvasElement, 'Claude Code');
		await userEvent.click(dialog.getByRole('button', { name: 'Remove' }));

		await expect(await dialog.findByRole('button', { name: 'Working...' })).toBeDisabled();
	},
};

/** The DELETE failed: the dialog closes and the page says the assistant is still connected. */
export const RemoveFailed: Story = {
	beforeEach: ({ msw }) => {
		msw.use(
			getConnectedAssistantDestroyMockHandler(() => {
				throw new Response(null, { status: 500 });
			}),
		);
	},
	play: async ({ canvasElement }) => {
		const canvas = within(canvasElement);
		const dialog = await askToRemove(canvasElement, 'Claude Code');
		await userEvent.click(dialog.getByRole('button', { name: 'Remove' }));

		await expect(await canvas.findByRole('alert')).toHaveTextContent('The assistant was not removed');
		await expect(canvas.getByRole('heading', { name: 'Claude Code' })).toBeVisible();
	},
};
