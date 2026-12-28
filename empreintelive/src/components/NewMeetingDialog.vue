<!--
  - SPDX-FileCopyrightText: 2026 EMPREINTE
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Création d'une réunion depuis la page EMPREINTE Live.
-->
<template>
	<NcDialog
		:name="t('empreintelive', 'New meeting')"
		size="normal"
		@closing="$emit('close')">
		<CreateMeeting
			inDialog
			@created="$emit('created', $event)"
			@notConnected="$emit('notConnected', $event)" />
	</NcDialog>
</template>

<script>
import NcDialog from '@nextcloud/vue/components/NcDialog'
import CreateMeeting from './CreateMeeting.vue'

export default {
	name: 'NewMeetingDialog',
	components: { CreateMeeting, NcDialog },
	emits: ['close', 'created', 'notConnected'],
}
</script>
