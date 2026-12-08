<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { showError } from '@nextcloud/dialogs'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { deleteNote, fetchNotes, fetchStats, fetchTicks, fetchTracks, incrementCounter, setNote, setValue, setYesNo } from '../api.ts'
import { cellWrites, keepCells, replaceDays, tickKey } from '../cellWrites.ts'
import { addDays, dayHeading, squaresEnd } from '../dates.ts'
import { isEditable, LOCKED_DAY_MESSAGE } from '../editableDays.ts'
import { goalFilterEmptyTitle, goalFilterTrackIds } from '../goalFilter.ts'
import { fillFor, getPrimaryColor, trackLevel } from '../heatmap.ts'
import { MDI_BULLSEYE_ARROW, MDI_CALENDAR_TODAY, MDI_CHEVRON_LEFT, MDI_CHEVRON_RIGHT } from '../icons.ts'
import { decimalsOf, toWire } from '../numberValue.ts'
import { editableDays, goalFilter, loadPreferences, showPrivate } from '../preferences.ts'
import type { Track, TrackStats } from '../types.ts'
import { useToday } from '../useToday.ts'
import { writeFailed } from '../writeErrors.ts'
import EditableDaysMenu from './EditableDaysMenu.vue'
import GoalFilterMenu from './GoalFilterMenu.vue'
import PrivateToggle from './PrivateToggle.vue'
import TodayRow from './TodayRow.vue'

const props = defineProps<{
	/** The day shown as YYYY-MM-DD, or null for today (which then follows midnight) */
	day: string | null
}>()

const emit = defineEmits<{
	'update:day': [day: string | null]
}>()

type LoadStatus = 'loading' | 'ready' | 'error'

const status = ref<LoadStatus>('loading')
const tracks = ref<Track[]>([])
const stats = ref<TrackStats[]>([])
// Tick values and notes by tickKey(), for the last seven days and the squares'
// days (the same seven unless the day shown is further back)
const tickValues = ref<Record<string, number>>({})
const notes = ref<Record<string, string>>({})
const primaryColor = ref(getPrimaryColor())
const tickWrites = cellWrites()
const noteWrites = cellWrites()
let loadSeq = 0
let daySeq = 0
let inFlight = 0

// A new day works the goal filter's list out again with the reload it brings
let newDay = false
const { today, loaded } = useToday(() => load('quiet'), () => { newDay = true })

const shownDay = computed(() => props.day ?? today.value)

const visibleTracks = computed(() => showPrivate.value ? tracks.value : tracks.value.filter(t => !t.private))

// The goal filter's tracks, held from the view's load, a pick or a new day to
// the next (null keeps every track): a tick never makes a row vanish. Always
// as of the real today, whatever day is shown.
const keptIds = ref<Set<number> | null>(null)

function workOutGoalFilter(): void {
	keptIds.value = goalFilterTrackIds(tracks.value, stats.value, goalFilter.value)
}

watch(goalFilter, workOutGoalFilter)

// After Show private, then the goal filter
const shownTracks = computed(() => {
	const kept = keptIds.value
	return kept ? visibleTracks.value.filter(t => kept.has(t.id)) : visibleTracks.value
})

const view = computed<'loading' | 'error' | 'empty' | 'allPrivate' | 'goalEmpty' | 'list'>(() => {
	if (status.value === 'loading') return 'loading'
	if (status.value === 'error') return 'error'
	if (tracks.value.length === 0) return 'empty'
	if (visibleTracks.value.length === 0) return 'allPrivate'
	if (shownTracks.value.length === 0) return 'goalEmpty'
	return 'list'
})

const statsByTrack = computed(() => new Map(stats.value.map(s => [s.trackId, s])))

// A Number or Choice on screen widens the value column, on every row. Only the tracks
// shown count: a hidden private track changing the layout would hint that it exists.
const wideControls = computed(() => shownTracks.value.some(t => t.type === 'number' || t.type === 'choice'))

// The squares follow the day shown (squaresEnd), newest first, its square
// outlined; the run stays today's.
const week = computed(() => {
	const end = squaresEnd(shownDay.value, today.value)
	return Array.from({ length: 7 }, (_, i) => addDays(end, -i))
})

const locked = computed(() => !isEditable(shownDay.value, today.value, editableDays.value))

// The Editable days button shows while the day is locked, and stays on a day
// unlocked with it until another day is shown, so the choice can be undone.
const changedEditableDaysOn = ref<string | null>(null)
const showEditableDays = computed(() => locked.value || changedEditableDaysOn.value === shownDay.value)

// --- Header ---
const heading = computed(() => dayHeading(shownDay.value, today.value))

function goToDay(day: string): void {
	emit('update:day', day >= today.value ? null : day)
}

// --- Rows ---
// A day without a tick is null: for a Number, 0 is a reading
const rows = computed(() => shownTracks.value.map((track) => {
	const trackStats = statsByTrack.value.get(track.id)
	return {
		track,
		stats: trackStats,
		value: tickValues.value[tickKey(track.id, shownDay.value)] ?? null,
		note: notes.value[tickKey(track.id, shownDay.value)] ?? '',
		squares: week.value.map((date) => {
			const value = tickValues.value[tickKey(track.id, date)] ?? null
			return { date, value, fill: fillFor(trackLevel(value, track, trackStats), primaryColor.value), shown: date === shownDay.value }
		}),
	}
}))

// --- Loading ---
// The squares' days when they aren't the last seven, which load() fetches anyway
function squaresRange(day: string): [string, string] | null {
	const end = squaresEnd(day, today.value)
	return end === today.value ? null : [addDays(end, -6), end]
}

async function load(mode: 'initial' | 'quiet' | 'retry'): Promise<void> {
	// A quiet reload never competes with one already running.
	if (mode === 'quiet' && inFlight > 0) return
	const seq = ++loadSeq
	inFlight++
	if (mode === 'retry') status.value = 'loading'
	const now = today.value
	const day = shownDay.value
	const range = squaresRange(day)
	const tickMark = tickWrites.mark()
	const noteMark = noteWrites.mark()
	try {
		const [t, k, dayTicks, s, n] = await Promise.all([
			fetchTracks(),
			fetchTicks(addDays(now, -6), now),
			range ? fetchTicks(...range) : Promise.resolve([]),
			fetchStats(now),
			fetchNotes(day, day),
			loadPreferences(),
		])
		// A newer load started meanwhile: let it have the last word.
		if (seq !== loadSeq) return
		tracks.value = t
		stats.value = s
		// The goal filter's list holds through quiet reloads, but not a new day
		if (mode !== 'quiet' || newDay) {
			newDay = false
			workOutGoalFilter()
		}
		const values: Record<string, number> = {}
		for (const tick of [...k, ...dayTicks]) values[tickKey(tick.trackId, tick.date)] = tick.value
		// A cell written since this load started keeps what the write left
		tickValues.value = keepCells(values, tickValues.value, tickWrites.changedSince(tickMark))
		const dayNotes: Record<string, string> = {}
		for (const note of n) dayNotes[tickKey(note.trackId, note.date)] = note.text
		notes.value = keepCells(dayNotes, notes.value, noteWrites.changedSince(noteMark))
		status.value = 'ready'
		loaded()
		// The day shown changed while this ran
		if (day !== shownDay.value) loadDay(shownDay.value)
	} catch {
		if (seq !== loadSeq) return
		// Quiet reloads keep whatever is on screen.
		if (mode !== 'quiet') status.value = 'error'
	} finally {
		inFlight--
	}
}

// Another day: its notes, and the squares' ticks when they aren't the last seven.
async function loadDay(day: string): Promise<void> {
	const seq = ++daySeq
	const range = squaresRange(day)
	const tickMark = tickWrites.mark()
	const noteMark = noteWrites.mark()
	try {
		const [dayTicks, n] = await Promise.all([
			range ? fetchTicks(...range) : Promise.resolve(null),
			fetchNotes(day, day),
		])
		if (seq !== daySeq || day !== shownDay.value) return
		// Sparse: a day's cell the answer doesn't have is removed
		if (range && dayTicks) {
			const fresh: Record<string, number> = {}
			for (const tick of dayTicks) fresh[tickKey(tick.trackId, tick.date)] = tick.value
			tickValues.value = keepCells(replaceDays(tickValues.value, fresh, range[0], range[1]), tickValues.value, tickWrites.changedSince(tickMark))
		}
		const fresh: Record<string, string> = {}
		for (const note of n) fresh[tickKey(note.trackId, note.date)] = note.text
		notes.value = keepCells(replaceDays(notes.value, fresh, day, day), notes.value, noteWrites.changedSince(noteMark))
	} catch {
		if (seq !== daySeq) return
		showError('Could not load the day')
	}
}

watch(shownDay, (day, previous) => {
	if (day !== previous) changedEditableDaysOn.value = null
	if (status.value === 'ready' && day !== previous) loadDay(day)
})

function reload(): Promise<void> {
	return load('quiet')
}

// --- Writes ---
// The control shows the server's answer, not an optimistic guess. A cell's
// writes go one at a time, so its last answer is its value.
async function refreshStats(trackId: number): Promise<void> {
	try {
		const [entry] = await fetchStats(today.value, { trackId })
		if (entry) stats.value = stats.value.map(s => s.trackId === trackId ? entry : s)
	} catch {
		// The streak catches up on the next load
	}
}

function lockedClick(): void {
	showError(LOCKED_DAY_MESSAGE)
}

async function onSetYesNo(track: Track, value: boolean): Promise<void> {
	const day = shownDay.value
	const key = tickKey(track.id, day)
	try {
		tickValues.value[key] = await tickWrites.run(key, () => setYesNo(track.id, day, value))
	} catch (e) {
		await writeFailed(e, track.name, reload)
		return
	}
	refreshStats(track.id)
}

async function onIncrement(track: Track, delta: number): Promise<void> {
	const day = shownDay.value
	const key = tickKey(track.id, day)
	try {
		tickValues.value[key] = await tickWrites.run(key, () => incrementCounter(track.id, day, delta))
	} catch (e) {
		await writeFailed(e, track.name, reload)
		return
	}
	refreshStats(track.id)
}

// A Number's value or a Choice's place, null clearing the day; resolves false when it wasn't saved
function valueSaver(track: Track): (value: number | null) => Promise<boolean> {
	const day = shownDay.value
	const key = tickKey(track.id, day)
	return async (value: number | null) => {
		const wire = value === null ? null : track.type === 'number' ? toWire(value, decimalsOf(track)) : String(value)
		try {
			const stored = await tickWrites.run(key, () => setValue(track.id, day, wire))
			if (stored === null) {
				delete tickValues.value[key]
			} else {
				tickValues.value[key] = stored
			}
		} catch (e) {
			await writeFailed(e, track.name, reload)
			return false
		}
		refreshStats(track.id)
		return true
	}
}

function noteSaver(track: Track): (text: string) => Promise<boolean> {
	const day = shownDay.value
	const key = tickKey(track.id, day)
	return async (text: string) => {
		try {
			notes.value[key] = await noteWrites.run(key, () => text === ''
				? deleteNote(track.id, day).then(() => '')
				: setNote(track.id, day, text))
			return true
		} catch (e) {
			await writeFailed(e, track.name, reload, 'Could not save the note')
			return false
		}
	}
}

onMounted(() => {
	primaryColor.value = getPrimaryColor()
	load('initial')
})
</script>

<template>
	<div :class="$style.column">
		<header :class="$style.header">
			<div :class="$style.heading">
				<h2 :class="$style.title">
					{{ heading.title }}
				</h2>
				<div :class="$style.date">
					{{ heading.line }}
				</div>
			</div>
			<div :class="$style.actions">
				<PrivateToggle />
				<GoalFilterMenu />
				<EditableDaysMenu v-if="showEditableDays" @changed="changedEditableDaysOn = shownDay" />
				<NcButton v-if="shownDay !== today" variant="secondary" @click="goToDay(today)">
					<template #icon>
						<NcIconSvgWrapper :path="MDI_CALENDAR_TODAY" />
					</template>
					Today
				</NcButton>
				<NcButton variant="tertiary"
					aria-label="Previous day"
					title="Previous day"
					@click="goToDay(addDays(shownDay, -1))">
					<template #icon>
						<NcIconSvgWrapper :path="MDI_CHEVRON_LEFT" directional />
					</template>
				</NcButton>
				<NcButton variant="tertiary"
					aria-label="Next day"
					title="Next day"
					:disabled="shownDay >= today"
					@click="goToDay(addDays(shownDay, 1))">
					<template #icon>
						<NcIconSvgWrapper :path="MDI_CHEVRON_RIGHT" directional />
					</template>
				</NcButton>
			</div>
		</header>

		<NcLoadingIcon v-if="view === 'loading'" :size="32" :class="$style.loading" />
		<NcEmptyContent v-else-if="view === 'empty'" name="No tracks yet">
			<template #description>
				Add one in <a href="#tracks" :class="$style.link">Tracks</a>.
			</template>
		</NcEmptyContent>
		<NcEmptyContent v-else-if="view === 'allPrivate'"
			name="All your tracks are private"
			description="Use Show private to show them." />
		<NcEmptyContent v-else-if="view === 'goalEmpty'"
			:name="goalFilterEmptyTitle(visibleTracks, goalFilter)"
			description="Use the Goal filter to see all tracks.">
			<template #icon>
				<NcIconSvgWrapper :path="MDI_BULLSEYE_ARROW" :class="$style.emptyIcon" />
			</template>
		</NcEmptyContent>
		<NcEmptyContent v-else-if="view === 'error'"
			name="Couldn't load your tracks"
			description="Check your connection, then try again.">
			<template #action>
				<NcButton @click="load('retry')">
					Try again
				</NcButton>
			</template>
		</NcEmptyContent>
		<ul v-else :class="[$style.rows, wideControls && $style.rowsWide]">
			<!-- Keyed by day too: a note field left open belongs to its day -->
			<TodayRow v-for="row in rows"
				:key="`${row.track.id}|${shownDay}`"
				:track="row.track"
				:value="row.value"
				:squares="row.squares"
				:stats="row.stats"
				:today="today"
				:note="row.note"
				:locked="locked"
				:save-value="valueSaver(row.track)"
				:save-note="noteSaver(row.track)"
				@set-yes-no="(value) => onSetYesNo(row.track, value)"
				@increment="(delta) => onIncrement(row.track, delta)"
				@locked="lockedClick" />
		</ul>
	</div>
</template>

<style module>
/* Left-aligned, as Analytics lays out its page */
/* Rows start under the title, both clear of the navigation's toggle, which
   sits over the top left of the content (as on the Tracks page). The 660px
   column plus the 44px indent. */
.column {
	box-sizing: border-box;
	max-width: 704px;
	padding: 16px;
	padding-inline-start: 60px;
}

.header {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-start;
	justify-content: space-between;
	gap: 8px;
	margin-block-end: 8px;
}

.heading {
	min-width: 0;
}

.title {
	margin: 0;
	font-size: 20px;
	font-weight: bold;
	line-height: 1.3;
}

.date {
	color: var(--color-text-maxcontrast);
}

.actions {
	flex: none;
	display: flex;
	align-items: center;
	gap: 4px;
	margin-inline-start: auto;
}

.loading {
	margin-block-start: 48px;
}

.link {
	text-decoration: underline;
}

.emptyIcon {
	color: var(--color-text-maxcontrast);
}

/* Three columns every row takes as a subgrid: the name block, the value (its
   controls end on one edge down the page), and the last column, as wide as the
   + or the widest unit on screen (TodayRow caps a unit at 8ch). The narrow
   sizes put "− 0 +" and the checkbox where they always were. */
.rows {
	--today-value-width: calc(var(--default-clickable-area) + 3ch);
	--today-control-gap: 0px;
	display: grid;
	grid-template-columns: minmax(0, 1fr) var(--today-value-width) minmax(var(--default-clickable-area), auto);
	column-gap: var(--today-control-gap);
}

/* A Number or Choice on screen (wideControls): the field and the drop-down
   share one width, on phones too */
.rowsWide {
	--today-value-width: 140px;
	--today-control-gap: 6px;
}

/* At phone width the rows take the full width; only the header still clears
   the navigation's toggle (56px from the content's edge) */
@media (max-width: 1023px) {
	.column {
		padding: 12px;
	}

	/* Stuck to the top, so the toggle always sits beside the title and the rows
	   scroll under the header, the day arrows staying in reach. It takes the
	   column's top padding and its own space below as padding, so its
	   background covers both and nothing shows above or behind the title. */
	.header {
		position: sticky;
		inset-block-start: 0;
		z-index: 1;
		margin-block: -12px 0;
		padding-block: 12px 8px;
		padding-inline-start: 44px;
		background-color: var(--color-main-background);
	}
}
</style>
