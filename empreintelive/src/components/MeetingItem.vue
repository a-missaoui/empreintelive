<!--
  - SPDX-FileCopyrightText: 2026 EMPREINTE
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Une réunion de la liste : titre, horaire, action principale et menu.
-->
<template>
	<li class="ec-item" :class="'ec-item--' + status">
		<div class="ec-item__info">
			<div class="ec-item__head">
				<span class="ec-item__title" :title="title">{{ title }}</span>
				<span v-if="status === 'live'" class="ec-item__badge">
					{{ t('empreintelive', 'In progress') }}
				</span>
			</div>
			<span v-if="when" class="ec-item__date">{{ when }}</span>
		</div>

		<div class="ec-item__actions">
			<!-- Une seule action visible : la plus probable. Le reste est rangé dans
			     le menu, et la suppression n'est plus à un clic du pouce. -->
			<NcButton
				v-if="url"
				:variant="status === 'live' ? 'primary' : 'secondary'"
				:aria-label="openLabel"
				@click="$emit('open')">
				{{ status === 'live' ? t('empreintelive', 'Join') : t('empreintelive', 'Open') }}
			</NcButton>

			<NcActions :aria-label="t('empreintelive', 'More actions for {title}', { title })">
				<NcActionLink
					v-if="url"
					:href="url"
					target="_blank"
					:closeAfterClick="true">
					<template #icon>
						<OpenInNew :size="20" />
					</template>
					{{ t('empreintelive', 'Open in a new tab') }}
				</NcActionLink>
				<NcActionButton v-if="link" :closeAfterClick="true" @click="$emit('copy')">
					<template #icon>
						<ContentCopy :size="20" />
					</template>
					{{ t('empreintelive', 'Copy link') }}
				</NcActionButton>
				<NcActionButton v-if="talkAvailable && link" :closeAfterClick="true" @click="$emit('talk')">
					<template #icon>
						<ChatPlus :size="20" />
					</template>
					{{ t('empreintelive', 'Create a Talk conversation') }}
				</NcActionButton>
				<NcActionButton v-if="talkAvailable && link" :closeAfterClick="true" @click="$emit('share')">
					<template #icon>
						<Send :size="20" />
					</template>
					{{ t('empreintelive', 'Post in a conversation') }}
				</NcActionButton>
				<NcActionSeparator />
				<NcActionButton :closeAfterClick="true" @click="$emit('remove')">
					<template #icon>
						<Delete :size="20" />
					</template>
					{{ t('empreintelive', 'Delete') }}
				</NcActionButton>
			</NcActions>
		</div>
	</li>
</template>

<script>
import { getCanonicalLocale } from '@nextcloud/l10n'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionLink from '@nextcloud/vue/components/NcActionLink'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionSeparator from '@nextcloud/vue/components/NcActionSeparator'
import NcButton from '@nextcloud/vue/components/NcButton'
import ChatPlus from 'vue-material-design-icons/ChatPlus.vue'
import ContentCopy from 'vue-material-design-icons/ContentCopy.vue'
import Delete from 'vue-material-design-icons/Delete.vue'
import OpenInNew from 'vue-material-design-icons/OpenInNew.vue'
import Send from 'vue-material-design-icons/Send.vue'
import { meetingStatus, meetingWhen, participantLink } from '../utils/meetings.js'

export default {
	name: 'MeetingItem',

	components: {
		ChatPlus,
		ContentCopy,
		Delete,
		NcActionButton,
		NcActionLink,
		NcActions,
		NcActionSeparator,
		NcButton,
		OpenInNew,
		Send,
	},

	props: {
		meeting: {
			type: Object,
			required: true,
		},

		/** Instant de référence, en millisecondes. */
		now: {
			type: Number,
			required: true,
		},

		talkAvailable: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['open', 'copy', 'talk', 'share', 'remove'],

	computed: {
		status() {
			return meetingStatus(this.meeting, this.now)
		},

		title() {
			return this.meeting?.title || this.meeting?.name || this.t('empreintelive', 'Untitled')
		},

		when() {
			return meetingWhen(this.meeting, this.now, this.t, getCanonicalLocale())
		},

		// Accès défensif : la forme exacte de l'objet dépend de l'API EMPREINTE.
		url() {
			const m = this.meeting
			return m?.url ?? m?.liveUrl ?? m?.join_url ?? m?.participant_url ?? null
		},

		link() {
			return participantLink(this.meeting)
		},

		// Le bouton est répété sur chaque réunion : le lecteur d'écran dit laquelle.
		openLabel() {
			return this.status === 'live'
				? this.t('empreintelive', 'Join {title}', { title: this.title })
				: this.t('empreintelive', 'Open {title}', { title: this.title })
		},
	},
}
</script>

<style scoped lang="scss">
.ec-item {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 12px;
	min-width: 0;
	padding: 12px 12px 12px 16px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);

	&:hover {
		background: var(--color-background-hover);
	}

	&--live {
		border: 2px solid var(--color-primary-element);
		background: var(--color-primary-element-light);

		&:hover {
			background: var(--color-primary-element-light);
		}
	}

	// L'info prend toute la largeur disponible ; les actions gardent la leur.
	// Sans min-width: 0, un titre long repousse les boutons au lieu de se couper.
	&__info {
		display: flex;
		flex-direction: column;
		gap: 2px;
		flex: 1 1 auto;
		min-width: 0;
	}

	&__head {
		display: flex;
		align-items: center;
		gap: 8px;
		min-width: 0;
	}

	&__title {
		min-width: 0;
		overflow: hidden;
		font-weight: 600;
		text-overflow: ellipsis;
		white-space: nowrap;
	}

	&__badge {
		flex: 0 0 auto;
		padding: 1px 8px;
		border-radius: var(--border-radius-pill, 999px);
		background: var(--color-primary-element);
		color: var(--color-primary-element-text);
		font-size: 0.75em;
		font-weight: 600;
		white-space: nowrap;
	}

	&__date {
		overflow: hidden;
		color: var(--color-text-maxcontrast);
		font-size: 0.9em;
		text-overflow: ellipsis;
		white-space: nowrap;
	}

	&__actions {
		display: flex;
		align-items: center;
		gap: 2px;
		flex: 0 0 auto;
	}

	&--live &__date {
		color: var(--color-primary-element-light-text);
	}
}
</style>
