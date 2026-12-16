<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { getFirstDay } from '@nextcloud/l10n'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import {
	addGoalVersion,
	createGoal,
	deleteGoal,
	deleteGoalVersion,
	endGoalVersion,
	fetchGoals,
	fetchStats,
	fixGoalVersion,
} from '../api.ts'
import { todayStr } from '../dates.ts'
import {
	deleteVersionText,
	endGoalText,
	goalSentence,
	periodsWord,
	sinceText,
	thisPeriodText,
	versionDatesText,
	versionResultText,
	weekdayName,
} from '../goals.ts'
import {
	MDI_ARCHIVE_OUTLINE,
	MDI_BULLSEYE_ARROW,
	MDI_CHEVRON_DOWN,
	MDI_CHEVRON_RIGHT,
	MDI_DELETE_OUTLINE,
	MDI_INFORMATION_OUTLINE,
	MDI_PENCIL_OUTLINE,
	MDI_PLUS,
} from '../icons.ts'
import { ocsErrorMessage } from '../ocsError.ts'
import { httpStatus } from '../strictHandling.ts'
import type { Goal, GoalStats, GoalVersion, Track } from '../types.ts'
import GoalForm, { type GoalSave } from './GoalForm.vue'

// The Goal tab of a track's sidebar: the current goal, earlier goals, and the
// buttons to set, change, end and delete it, with "How goals work". Results
// come from the server's stats. New goal and Change goal replace the view
// with a form, as New public link does. Mounted each time the tab is shown.

const props = defineProps<{
	track: Track
}>()

const emit = defineEmits<{
	/** A goal was written, so the track's `goal` changed */
	changed: []
}>()

const goal = ref<Goal | null>(null)
const stats = ref<GoalStats | null>(null)
const status = ref<'loading' | 'ready' | 'error'>('loading')
const mode = ref<'view' | 'new' | 'change'>('view')
const saving = ref(false)
const earlierOpen = ref(false)
const howToOpen = ref(false)
const ending = ref(false)
const deleting = ref(false)
const deletingVersion = ref<GoalVersion | null>(null)
const today = ref(todayStr())
const firstDay = getFirstDay()

const current = computed(() => goal.value?.versions.find(v => v.until === null) ?? null)
// Oldest first, the current version left out
const earlier = computed(() => goal.value?.versions.filter(v => v.until !== null) ?? [])
// After End goal, a new goal can't start before the last end
const minSince = computed(() => {
	const ends = earlier.value.map(v => v.until ?? '').sort()
	return ends.length > 0 ? ends[ends.length - 1] : null
})
const currentSentence = computed(() => current.value ? goalSentence(current.value, props.track) : '')
// "This period: Mon 7 to Wed 9 Dec" for 2 or more days, weeks or months, and always on a goal that waits until it's met, from the stats' open period
const thisPeriod = computed(() => current.value && stats.value?.versionId === current.value.id
	? thisPeriodText(current.value.period, stats.value.period, today.value)
	: '')

async function load(): Promise<void> {
	status.value = 'loading'
	const trackId = props.track.id
	today.value = todayStr()
	try {
		const [goals, entries] = await Promise.all([fetchGoals(trackId), fetchStats(today.value, { trackId })])
		// Another track was opened meanwhile: its own load answers for it
		if (trackId !== props.track.id) return
		goal.value = goals[0] ?? null
		stats.value = entries[0]?.goals.find(g => g.goalId === goal.value?.id) ?? null
		status.value = 'ready'
	} catch {
		if (trackId === props.track.id) status.value = 'error'
	}
}

watch(() => props.track.id, () => {
	mode.value = 'view'
	earlierOpen.value = false
	howToOpen.value = false
	load()
})

onMounted(load)

function versionCounts(version: GoalVersion) {
	return stats.value?.versions.find(v => v.id === version.id)
}

/** A write's ending: reload, tell the page, back to the view */
async function written(): Promise<void> {
	mode.value = 'view'
	emit('changed')
	await load()
}

function failed(e: unknown, fallback: string): void {
	showError(ocsErrorMessage(e, fallback))
	// Archived elsewhere meanwhile: the page's reload closes the sidebar
	if (httpStatus(e) === 423) emit('changed')
}

async function save(change: GoalSave): Promise<void> {
	saving.value = true
	try {
		if (change.kind === 'new') {
			// After End goal the goal is still there, without a current version
			if (goal.value) await addGoalVersion(goal.value.id, change.fields, change.since)
			else await createGoal(props.track.id, change.fields, change.since)
		} else if (goal.value && current.value) {
			if (change.kind === 'fix') await fixGoalVersion(goal.value.id, current.value.id, change.fields)
			else await addGoalVersion(goal.value.id, change.fields, todayStr())
		}
	} catch (e) {
		// Keep the form as it was, so it can be corrected and sent again
		failed(e, 'Could not save the goal')
		return
	} finally {
		saving.value = false
	}
	await written()
}

async function confirmEnd(): Promise<void> {
	ending.value = false
	if (!goal.value || !current.value) return
	const end = todayStr()
	try {
		// A goal set today has no day before today to keep: ending it removes it
		if (current.value.since >= end) await deleteGoalVersion(goal.value.id, current.value.id)
		else await endGoalVersion(goal.value.id, current.value.id, end)
	} catch (e) {
		failed(e, 'Could not end the goal')
		return
	}
	await written()
}

async function confirmDelete(): Promise<void> {
	deleting.value = false
	if (!goal.value) return
	const sentence = currentSentence.value
	try {
		await deleteGoal(goal.value.id)
	} catch (e) {
		failed(e, 'Could not delete the goal')
		return
	}
	if (sentence) showSuccess(`Deleted goal "${sentence}".`)
	await written()
}

function endInstead(): void {
	deleting.value = false
	ending.value = true
}

async function confirmDeleteVersion(): Promise<void> {
	const version = deletingVersion.value
	deletingVersion.value = null
	if (!goal.value || !version) return
	try {
		await deleteGoalVersion(goal.value.id, version.id)
	} catch (e) {
		failed(e, 'Could not delete the goal')
		return
	}
	await written()
}
</script>

<template>
	<div :class="$style.tab">
		<GoalForm v-if="mode !== 'view'"
			:track="track"
			:current="mode === 'change' ? current : null"
			:stats="mode === 'change' ? stats : null"
			:min-since="mode === 'new' ? minSince : null"
			:today="today"
			:first-day="firstDay"
			:saving="saving"
			@cancel="mode = 'view'"
			@save="save" />

		<template v-else>
			<p :class="$style.help">
				A goal is an ongoing target or expectation. It has a period (day, week or month), a value, and a comparison such as "at least" or "exactly". The Today view gives hints on what's needed to meet it.
			</p>

			<NcLoadingIcon v-if="status === 'loading'" :size="32" :class="$style.loading" />
			<NcEmptyContent v-else-if="status === 'error'"
				name="Couldn't load the goal"
				description="Check your connection, then try again.">
				<template #action>
					<NcButton @click="load">
						Try again
					</NcButton>
				</template>
			</NcEmptyContent>
			<template v-else>
				<div v-if="current" :class="$style.current">
					<NcIconSvgWrapper :path="MDI_BULLSEYE_ARROW" :class="$style.currentIcon" />
					<div :class="$style.text">
						<div :class="$style.currentSentence">
							{{ currentSentence }}
						</div>
						<div :class="$style.details">
							{{ [sinceText(current, firstDay), thisPeriod].filter(part => part !== '').join(' · ') }}
						</div>
					</div>
				</div>
				<!-- Not NcEmptyContent, which is too large for the sidebar -->
				<div v-else :class="$style.empty">
					<p :class="$style.emptyName">
						{{ goal ? 'No active goal' : 'No goal yet' }}
					</p>
					<p>Add one with New goal.</p>
				</div>

				<template v-if="earlier.length > 0">
					<NcButton variant="tertiary"
						:aria-expanded="String(earlierOpen)"
						aria-controls="tickbuddy-earlier-goals"
						:class="$style.disclosure"
						@click="earlierOpen = !earlierOpen">
						<template #icon>
							<NcIconSvgWrapper :path="earlierOpen ? MDI_CHEVRON_DOWN : MDI_CHEVRON_RIGHT" directional />
						</template>
						Earlier goals
					</NcButton>
					<ul v-show="earlierOpen" id="tickbuddy-earlier-goals" :class="$style.earlier">
						<li v-for="version in earlier" :key="version.id" :class="$style.earlierRow">
							<div :class="$style.text">
								<div>{{ goalSentence(version, track) }}</div>
								<div :class="$style.details">
									{{ versionDatesText(version) }} · {{ versionResultText(versionCounts(version), version.period) }}
								</div>
							</div>
							<!-- Always the ⋯, as a public link's row, though it holds one action -->
							<NcActions force-menu>
								<NcActionButton close-after-click @click="deletingVersion = version">
									<template #icon>
										<NcIconSvgWrapper :path="MDI_DELETE_OUTLINE" />
									</template>
									Delete this goal
								</NcActionButton>
							</NcActions>
						</li>
					</ul>
				</template>

				<template v-if="current">
					<!-- One row, wrapping in a narrow sidebar, as Details' Archive and Delete -->
					<div :class="$style.buttons">
						<NcButton variant="secondary" @click="mode = 'change'">
							<template #icon>
								<NcIconSvgWrapper :path="MDI_PENCIL_OUTLINE" />
							</template>
							Change goal
						</NcButton>
						<NcButton variant="secondary" @click="ending = true">
							<template #icon>
								<NcIconSvgWrapper :path="MDI_ARCHIVE_OUTLINE" />
							</template>
							End goal
						</NcButton>
						<NcButton variant="error" @click="deleting = true">
							<template #icon>
								<NcIconSvgWrapper :path="MDI_DELETE_OUTLINE" />
							</template>
							Delete goal
						</NcButton>
					</div>
				</template>
				<NcButton v-else
					variant="primary"
					:class="$style.newButton"
					@click="mode = 'new'">
					<template #icon>
						<NcIconSvgWrapper :path="MDI_PLUS" />
					</template>
					New goal
				</NcButton>

				<NcButton variant="tertiary"
					alignment="start-reverse"
					:aria-expanded="String(howToOpen)"
					aria-controls="tickbuddy-how-goals-work"
					:class="$style.disclosure"
					@click="howToOpen = !howToOpen">
					<template #icon>
						<NcIconSvgWrapper :path="howToOpen ? MDI_CHEVRON_DOWN : MDI_CHEVRON_RIGHT" directional />
					</template>
					<span :class="$style.howToLabel">
						How goals work
						<NcIconSvgWrapper :path="MDI_INFORMATION_OUTLINE"
							:size="16"
							:class="$style.infoIcon"
							aria-hidden="true" />
					</span>
				</NcButton>
				<div v-show="howToOpen" id="tickbuddy-how-goals-work" :class="$style.howTo">
					<p>
						<strong>Periods.</strong> A goal is evaluated per day, week or month, or per several of them. Weeks start on the first day of the week in your Nextcloud settings (currently {{ weekdayName(firstDay) }}). Several days are counted in blocks from the goal's start date ("per 3 days" from Mon 7 Dec: 7 to 9 Dec, 10 to 12 Dec, …), and several weeks or months from the week or month it starts in. Changing a goal to another period resets its goal streak.
					</p>
					<p>
						<strong>When the next period starts.</strong> Normally on a fixed schedule, when the period ends. "At least" and "exactly" goals can instead start the next period when the goal is met; on a Number track, only "in total" goals can. "At least 1 time within 10 days" then ends on the day you tick, and the next 10 days start the day after. A period that runs past its 10 days shows as overdue until the goal is met, and counts as missed.
					</p>
					<p>
						<strong>What counts.</strong> Yes/No: the days ticked. Counter: the values added up; a day without an entry counts as 0. Number: the values added up ("in total") or averaged ("on average"); days without an entry are left out, and a period with no entries isn't evaluated. Choice: the days on which one of the goal's options was chosen.
					</p>
					<p>
						<strong>Comparisons.</strong> "At least", "at most", "exactly", or "between", which includes both numbers.
					</p>
					<p>
						<strong>Goal streak.</strong> The periods in a row in which the goal was met; a goal break counts the periods missed in a row. A period without a result is skipped.
					</p>
				</div>
			</template>
		</template>

		<NcDialog v-if="ending && current"
			:open="true"
			name="End goal"
			size="small"
			:buttons="[
				{ label: 'Cancel', variant: 'secondary', callback: () => { ending = false } },
				{ label: 'End goal', variant: 'primary', callback: confirmEnd },
			]"
			@update:open="(open) => { if (!open) ending = false }">
			<p :class="$style.dialogText">
				{{ endGoalText(currentSentence, current.period) }}
			</p>
		</NcDialog>

		<!-- The actions slot replaces the `buttons` prop, which can't place a button on the left -->
		<NcDialog v-if="deleting"
			:open="true"
			name="Delete goal"
			size="small"
			@update:open="(open) => { if (!open) deleting = false }">
			<NcNoteCard type="warning">
				This will permanently delete the goal and its results: {{ current ? periodsWord(current.period) : 'periods' }} met and goal streaks. Your ticks and notes aren't affected.
			</NcNoteCard>
			<template #actions>
				<NcButton v-if="current"
					variant="tertiary"
					:class="$style.endInstead"
					@click="endInstead">
					End instead
				</NcButton>
				<NcButton variant="secondary" @click="deleting = false">
					Cancel
				</NcButton>
				<NcButton variant="primary" @click="confirmDelete">
					Delete goal
				</NcButton>
			</template>
		</NcDialog>

		<NcDialog v-if="deletingVersion"
			:open="true"
			name="Delete this goal"
			size="small"
			:buttons="[
				{ label: 'Cancel', variant: 'secondary', callback: () => { deletingVersion = null } },
				{ label: 'Delete', variant: 'primary', callback: confirmDeleteVersion },
			]"
			@update:open="(open) => { if (!open) deletingVersion = null }">
			<p :class="$style.dialogText">
				{{ deleteVersionText(deletingVersion) }}
			</p>
		</NcDialog>
	</div>
</template>

<style module>
/* The sidebar body's padding, as the other tabs */
.tab {
	padding-block: 8px;
	padding-inline: var(--app-sidebar-padding);
}

.help {
	color: var(--color-text-maxcontrast);
}

.loading {
	margin-block: 24px;
}

.current {
	display: flex;
	align-items: flex-start;
	gap: 8px;
	margin-block: 12px;
}

.currentIcon {
	flex: none;
}

.text {
	flex: 1 1 auto;
	min-width: 0;
}

.currentSentence {
	font-weight: bold;
}

.details {
	color: var(--color-text-maxcontrast);
}

.empty {
	margin-block: 12px;
	padding: 16px;
	border: 2px dashed var(--color-border);
	border-radius: var(--border-radius-large);
	color: var(--color-text-maxcontrast);
	text-align: center;
}

.emptyName {
	color: var(--color-main-text);
	font-weight: bold;
}

.earlier {
	margin-block: 4px 8px;
}

.earlierRow {
	display: flex;
	align-items: center;
	gap: 8px;
	padding-block: 6px;
}

/* Side by side, wrapping, as Details' Archive track and Delete track; 16px
   above, as above How goals work, so they stand clear of Earlier goals */
.buttons {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	margin-block-start: 16px;
}

.newButton {
	margin-block-start: 8px;
}

.disclosure {
	margin-block-start: 16px;
}

.howToLabel {
	display: inline-flex;
	align-items: center;
	gap: 4px;
}

.infoIcon {
	color: var(--color-text-maxcontrast);
}

.howTo {
	color: var(--color-text-maxcontrast);
	font-size: var(--font-size-small, 13px);
}

.howTo p {
	margin-block: 8px;
}

.howTo strong {
	color: var(--color-main-text);
}

.dialogText {
	margin-block: 1rem;
}

/* The dialog's action row is justify-content: end; this pushes the button to the left */
.endInstead {
	margin-inline-end: auto;
}
</style>
