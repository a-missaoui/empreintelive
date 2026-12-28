<!--
  - SPDX-FileCopyrightText: 2026 EMPREINTE
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Formulaire de création d'une visioconférence (Live).
-->
<template>
	<form class="ec-create" :class="{ 'ec-create--dialog': inDialog }" @submit.prevent="submit">
		<h4 v-if="!inDialog">
			{{ t('empreintelive', 'New video meeting') }}
		</h4>

		<NcTextField
			ref="title"
			v-model="title"
			:label="t('empreintelive', 'Title')"
			required />

		<NcTextArea
			v-model="description"
			:label="t('empreintelive', 'Description (optional)')" />

		<div class="ec-dates">
			<!-- NcDateTimePicker suit la langue de Nextcloud ; un champ natif suit celle du
			     navigateur. « confirm » : sans lui, ne changer que le jour est perdu. -->
			<div class="ec-date">
				<span aria-hidden="true">{{ t('empreintelive', 'Start') }}</span>
				<NcDateTimePicker
					:modelValue="start"
					type="datetime"
					:minuteStep="5"
					:ariaLabel="t('empreintelive', 'Start')"
					appendToBody
					confirm
					@update:modelValue="onStart" />
			</div>
			<div class="ec-date">
				<span aria-hidden="true">{{ t('empreintelive', 'End') }}</span>
				<NcDateTimePicker
					v-model="end"
					type="datetime"
					:minuteStep="5"
					:ariaLabel="t('empreintelive', 'End')"
					appendToBody
					confirm />
			</div>
		</div>

		<div class="ec-attendees">
			<span class="ec-attendees__label">{{ t('empreintelive', 'Participants') }}</span>
			<NcSelect
				v-model="participants"
				:options="attendeeOptions"
				:multiple="true"
				:loading="attendeeLoading"
				:filterable="false"
				:closeOnSelect="false"
				label="displayName"
				trackBy="email"
				:placeholder="t('empreintelive', 'Search for a user or a contact')"
				@search="onAttendeeSearch">
				<template #no-options>
					{{ attendeeLoading
						? t('empreintelive', 'Searching…')
						: t('empreintelive', 'Type a name to search for a user or a contact') }}
				</template>
			</NcSelect>
		</div>

		<NcNoteCard v-if="error" type="error">
			{{ error }}
		</NcNoteCard>

		<NcButton
			variant="primary"
			type="submit"
			:disabled="busy || !title.trim() || !start">
			<template v-if="busy" #icon>
				<NcLoadingIcon :size="20" />
			</template>
			{{ t('empreintelive', 'Create meeting') }}
		</NcButton>
	</form>
</template>

<script>
import { showSuccess } from '@nextcloud/dialogs'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTimePicker from '@nextcloud/vue/components/NcDateTimePicker'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import api from '../services/api.js'
import { defaultEnd, nextHalfHour } from '../utils/meetings.js'

export default {
	name: 'CreateMeeting',
	components: {
		NcButton,
		NcDateTimePicker,
		NcTextField,
		NcTextArea,
		NcNoteCard,
		NcLoadingIcon,
		NcSelect,
	},

	props: {
		/** Affiché dans une boîte de dialogue, qui porte déjà le titre. */
		inDialog: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['created', 'notConnected'],
	data() {
		const start = nextHalfHour(Date.now())
		return {
			title: '',
			description: '',
			start,
			end: defaultEnd(start),
			participants: [],
			attendeeOptions: [],
			attendeeLoading: false,
			searchTimer: null,
			busy: false,
			error: '',
		}
	},

	mounted() {
		if (this.inDialog) {
			this.$refs.title?.focus()
		}
	},

	methods: {
		/**
		 * La fin suit le début : la durée choisie est conservée.
		 *
		 * @param {Date|null} start - Le nouveau début.
		 */
		onStart(start) {
			if (start && this.start && this.end > this.start) {
				this.end = new Date(start.getTime() + (this.end - this.start))
			}
			this.start = start
		},

		/**
		 * Recherche débouncée des participants (utilisateurs / contacts Nextcloud).
		 *
		 * @param {string} query - Texte de recherche saisi par l'utilisateur.
		 */
		onAttendeeSearch(query) {
			clearTimeout(this.searchTimer)
			if (!query || query.trim().length < 1) {
				this.attendeeOptions = []
				return
			}
			this.searchTimer = setTimeout(async () => {
				this.attendeeLoading = true
				try {
					const results = await api.searchAttendees(query.trim())
					this.attendeeOptions = results.map((r) => ({
						...r,
						displayName: r.name && r.name !== r.email ? `${r.name} (${r.email})` : r.email,
					}))
				} catch {
					this.attendeeOptions = []
				} finally {
					this.attendeeLoading = false
				}
			}, 300)
		},

		/**
		 * Validation côté client : renvoie un message d'erreur en français, ou une
		 * chaîne vide si le formulaire est valide. Évite d'afficher les messages
		 * bruts (en anglais) renvoyés par l'API EMPREINTE pour les cas courants.
		 */
		validate() {
			if (!this.title.trim()) {
				return this.t('empreintelive', 'Please enter a title.')
			}
			if (!this.start) {
				return this.t('empreintelive', 'Please enter a start date.')
			}
			if (this.end && this.end <= this.start) {
				return this.t('empreintelive', 'The end date must be after the start date.')
			}
			return ''
		},

		async submit() {
			this.error = this.validate()
			if (this.error) {
				return
			}
			this.busy = true
			try {
				const res = await api.createLive({
					title: this.title,
					description: this.description,
					startTime: this.start.toISOString(),
					// Sans heure de fin : une heure, comme le bot Talk et l'agenda.
					// Une fin égale au début donnerait une réunion de durée nulle.
					endTime: (this.end ?? defaultEnd(this.start)).toISOString(),
					attendees: this.participants.map((p) => p.email),
				})
				showSuccess(res?.eventCreated
					? this.t('empreintelive', 'Video meeting created and added to your calendar.')
					: this.t('empreintelive', 'Video meeting created.'))
				this.reset()
				this.$emit('created', res?.data)
			} catch (e) {
				const data = e?.response?.data ?? {}
				if (data.error === 'not_connected') {
					// Compte refusé par EMPREINTE : le parent propose la connexion. Le
					// formulaire garde sa saisie pour être renvoyé une fois connecté.
					this.$emit('notConnected', data.message ?? '')
					return
				}
				this.error = this.friendlyError(data.error)
			} finally {
				this.busy = false
			}
		},

		/**
		 * Traduit en français les messages d'erreur connus renvoyés par l'API
		 * EMPREINTE (en anglais / format technique). Tout message non reconnu est
		 * remplacé par un message générique plutôt que d'exposer du texte brut.
		 *
		 * @param {string} [raw] Message d'erreur brut renvoyé par le serveur.
		 * @return {string} Message d'erreur lisible en français.
		 */
		friendlyError(raw) {
			const generic = this.t('empreintelive', 'Could not create the video meeting.')
			if (!raw || typeof raw !== 'string') {
				return generic
			}
			const lower = raw.toLowerCase()
			if (lower.includes('end date') || lower.includes('dateend')) {
				return this.t('empreintelive', 'The end date must be after the start date.')
			}
			if (lower.includes('title') && lower.includes('required')) {
				return this.t('empreintelive', 'Please enter a title.')
			}
			// Message technique (validateur Go, trace…) : on ne l'affiche pas tel quel.
			if (lower.includes('validation for') || lower.includes('error:field')) {
				return generic
			}
			return raw
		},

		reset() {
			this.title = ''
			this.description = ''
			this.start = nextHalfHour(Date.now())
			this.end = defaultEnd(this.start)
			this.participants = []
			this.attendeeOptions = []
		},
	},
}
</script>

<style scoped lang="scss">
.ec-create {
	display: flex;
	flex-direction: column;
	gap: 12px;
	max-width: 500px;
	padding: 16px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);

	// La boîte de dialogue fournit déjà le cadre et la largeur.
	&--dialog {
		max-width: none;
		padding: 4px 0 12px;
		border: none;
	}
}

.ec-dates {
	display: flex;
	gap: 16px;
	flex-wrap: wrap;
}

.ec-date {
	display: flex;
	flex-direction: column;
	gap: 4px;
	// Assez large pour afficher date + heure en entier ; sinon les deux champs
	// passent l'un sous l'autre (wrap) plutôt que de tronquer l'heure.
	flex: 1 1 220px;
	min-width: 0;

	:deep(.vue-date-time-picker__wrapper),
	:deep(.dp__main) {
		width: 100%;
	}
}

.ec-attendees {
	display: flex;
	flex-direction: column;
	gap: 4px;

	&__label {
		font-weight: 500;
	}

	:deep(.v-select) {
		width: 100%;
	}
}
</style>

<style lang="scss">
// Le calendrier est rendu dans <body>, hors de portée d'un style « scoped ». Son
// bouton d'heure a la couleur de son propre fond : l'horloge était invisible.
.vue-date-time-picker__wrapper .dp__menu .dp__btn.dp__button.dp__button_bottom {
	color: var(--color-primary-element-light-text);
}
</style>
