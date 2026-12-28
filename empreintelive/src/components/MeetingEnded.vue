<!--
  - SPDX-FileCopyrightText: 2026 EMPREINTE
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Écran affiché dans la salle quand la réunion est terminée : retour à la liste,
  - dossier des documents et enregistrement déposé pendant la réunion.
-->
<template>
	<div class="ec-ended">
		<NcEmptyContent
			:name="t('empreintelive', 'The meeting has ended')"
			:description="description">
			<template #icon>
				<CheckCircleOutline />
			</template>
			<template #action>
				<div class="ec-ended__actions">
					<NcButton ref="back" variant="primary" @click="$emit('close')">
						{{ t('empreintelive', 'Back to video meetings') }}
					</NcButton>
					<NcButton
						v-if="recordingUrl"
						variant="secondary"
						:href="recordingUrl"
						target="_blank">
						{{ t('empreintelive', 'Open the recording folder') }}
					</NcButton>
					<NcButton
						v-if="folderUrl && !sameFolder"
						variant="secondary"
						:href="folderUrl"
						target="_blank">
						{{ t('empreintelive', 'Open the documents folder') }}
					</NcButton>
				</div>
			</template>
		</NcEmptyContent>
	</div>
</template>

<script>
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import CheckCircleOutline from 'vue-material-design-icons/CheckCircleOutline.vue'
import api from '../services/api.js'

export default {
	name: 'MeetingEnded',

	components: {
		CheckCircleOutline,
		NcButton,
		NcEmptyContent,
	},

	props: {
		liveId: {
			type: [String, Number],
			default: null,
		},

		/** Un enregistrement est encore en cours d'envoi. */
		saving: {
			type: Boolean,
			default: false,
		},

		/** Chemin du dernier enregistrement déposé dans Files, ou chaîne vide. */
		recordingPath: {
			type: String,
			default: '',
		},
	},

	emits: ['close'],

	data() {
		return {
			folderUrl: null,
			folderName: '',
		}
	},

	computed: {
		description() {
			if (this.saving) {
				return this.t('empreintelive', 'The recording is still being saved to Nextcloud. Keep this page open.')
			}
			return this.recordingPath
				? this.t('empreintelive', 'Recording saved in {path}', { path: this.recordingPath })
				: this.t('empreintelive', 'You can close this page or go back to your meetings.')
		},

		// L'enregistrement va dans le dossier de la réunion : un seul bouton suffit alors.
		sameFolder() {
			return this.recordingPath.split('/').at(-2) === this.folderName
		},

		recordingUrl() {
			if (!this.recordingPath) {
				return null
			}
			const dir = this.recordingPath.replace(/\/[^/]*$/, '') || '/'
			return generateUrl('/apps/files/') + '?dir=' + encodeURIComponent(dir)
		},
	},

	async mounted() {
		this.$refs.back?.$el?.focus?.()
		if (!this.liveId) {
			return
		}
		try {
			const state = await api.folder(this.liveId)
			if (state.linked && state.accessible && state.folder?.id) {
				this.folderName = state.folder.name
				this.folderUrl = generateUrl('/f/{fileId}', { fileId: state.folder.id })
			}
		} catch {
			// Le dossier est un raccourci : sans lui, le reste de l'écran suffit.
		}
	},
}
</script>

<style scoped lang="scss">
.ec-ended {
	display: flex;
	flex: 1 1 auto;
	align-items: center;
	justify-content: center;
	min-width: 0;
	overflow: auto;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);

	&__actions {
		display: flex;
		flex-wrap: wrap;
		justify-content: center;
		gap: 8px;
	}
}
</style>
