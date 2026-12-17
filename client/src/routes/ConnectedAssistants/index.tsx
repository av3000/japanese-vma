import React from 'react';
import ConnectedAssistants from '@/components/features/assistants/ConnectedAssistants';
import { PageHeader } from '@/components/shared/PageHeader';
import { Container, Stack } from '@/components/shared/layout';

/**
 * The learner's connected assistants, behind sign-in. The list and its states live in the feature
 * component; this route only sets the page (MCP-LISTS-04, #814).
 */
const ConnectedAssistantsPage: React.FC = () => (
	<Container as="section" size="md">
		<Stack gap="lg">
			<PageHeader
				title="Connected assistants"
				meta="Assistants you let into your account. Each one can read your lists, quiz you from them, save your quiz results and change your lists until you remove it."
			/>
			<ConnectedAssistants />
		</Stack>
	</Container>
);

export default ConnectedAssistantsPage;
