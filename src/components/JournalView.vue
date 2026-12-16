<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { showError } from '@nextcloud/dialogs'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcPopover from '@nextcloud/vue/components/NcPopover'
import { useIsMobile } from '@nextcloud/vue/composables/useIsMobile'
import { deleteNote, fetchNotes, fetchStats, fetchTicks, fetchTracks, incrementCounter, setNote, setValue, setYesNo } from '../api.ts'
import { cellWrites, keepCells, replaceDays, tickKey } from '../cellWrites.ts'
import { addDays, fmtDayLabel, parseDateStr, toDateStr } from '../dates.ts'
import { isEditable, LOCKED_DAY_MESSAGE } from '../editableDays.ts'
import { goalFilterEmptyTitle, goalFilterTrackIds } from '../goalFilter.ts'
import { isNeededState, journalGoalTitle } from '../goals.ts'
import { MDI_BULLSEYE_ARROW, MDI_CALENDAR_OUTLINE, MDI_CALENDAR_TODAY, MDI_PHONE_ROTATE_LANDSCAPE, MDI_PHONE_ROTATE_PORTRAIT } from '../icons.ts'
import type { JournalActions, JournalGoal } from '../journal.ts'
import { decimalsOf, toWire } from '../numberValue.ts'
import { editableDays, goalFilter, journalLayout, loadPreferences, showPrivate } from '../preferences.ts'
import type { Note, Tick, Track, TrackStats } from '../types.ts'
import { useToday } from '../useToday.ts'
import { writeFailed } from '../writeErrors.ts'
import DaysDownGrid from './DaysDownGrid.vue'
import EditableDaysMenu from './EditableDaysMenu.vue'
import GoalFilterMenu from './GoalFilterMenu.vue'
import PrivateToggle from './PrivateToggle.vue'
import TracksDownGrid from './TracksDownGrid.vue'

// Edit journal and View journal in one: two layouts, Editable days, controls
// under the pointer, notes in the cells, and Go to date.

const emit = defineEmits<{
	'open-day': [date: string]
	'select-track': [trackId: number]
}>()

const PAGE_DAYS = 30

type LoadStatus = 'loading' | 'ready' | 'error'

const status = ref<LoadStatus>('loading')
const tracks = ref<Track[]>([])
// As of the real today, for the goal targets and the goal filter
const stats = ref<TrackStats[]>([])
// Tick values and notes by tickKey(), for the days loaded
const tickValues = ref<Record<string, number>>({})
const notes = ref<Record<string, string>>({})
// The first day shown, chosen with Go to date; null while it is today (and follows midnight)
const anchor = ref<string | null>(null)
const daysLoaded = ref(PAGE_DAYS)
const loadingMore = ref(false)
const goToDateOpen = ref(false)
// Today's row (Days down) or column (Tracks down) has scrolled out of view
const todayScrolledAway = ref(false)
const scroller = ref<HTMLElement | null>(null)
const isMobile = useIsMobile()
const tickWrites = cellWrites()
const noteWrites = cellWrites()
let loadSeq = 0
// Goes up when the first day changes, which a page of older days loaded before can't follow
let pageSeq = 0
let inFlight = 0

// A new day works the goal filter's list out again with the reload it brings
let newDay = false
const { today, loaded } = useToday(() => load('quiet'), () => { newDay = true })

const firstDay = computed(() => anchor.value ?? today.value)

// Newest first, from the first day back
const dates = computed(() => Array.from({ length: daysLoaded.value }, (_, i) => addDays(firstDay.value, -i)))

const visibleTracks = computed(() => showPrivate.value ? tracks.value : tracks.value.filter(t => !t.private))

// The goal filter's tracks, held from the view's load, a pick or a new day to
// the next (null keeps every track): neither a tick nor a write on an earlier
// day makes a row vanish. Always as of the real today, whichever days show.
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

const view = computed<'loading' | 'error' | 'empty' | 'allPrivate' | 'goalEmpty' | 'grid'>(() => {
	if (status.value === 'loading') return 'loading'
	if (status.value === 'error') return 'error'
	if (tracks.value.length === 0) return 'empty'
	if (visibleTracks.value.length === 0) return 'allPrivate'
	if (shownTracks.value.length === 0) return 'goalEmpty'
	return 'grid'
})

// Each current goal's target and title line, as of the real today
const goals = computed(() => {
	const byTrack = new Map(stats.value.map(s => [s.trackId, s]))
	const out = new Map<number, JournalGoal>()
	for (const track of shownTracks.value) {
		const version = track.goal
		const goalStats = version ? byTrack.get(track.id)?.goals?.find(g => g.versionId === version.id) : undefined
		if (!version || !goalStats) continue
		out.set(track.id, {
			needed: isNeededState(goalStats.state),
			title: journalGoalTitle(goalStats, version, track, today.value),
		})
	}
	return out
})

// --- Toolbar ---
const layoutLabel = computed(() => journalLayout.value === 'daysDown' ? 'Switch to Tracks down' : 'Switch to Days down')

function toggleLayout(): void {
	journalLayout.value = journalLayout.value === 'daysDown' ? 'tracksDown' : 'daysDown'
}

// The picker's value: the first day as a local-midnight Date
const pickedDate = computed<Date>({
	get: () => parseDateStr(firstDay.value),
	set: (date) => {
		goToDateOpen.value = false
		if (!date || Number.isNaN(date.getTime())) return
		const day = toDateStr(date)
		goTo(day >= today.value ? null : day)
	},
})

const maxDate = computed(() => parseDateStr(today.value))

function goTo(day: string | null): void {
	pageSeq++
	anchor.value = day
	daysLoaded.value = PAGE_DAYS
	todayScrolledAway.value = false
	scroller.value?.scrollTo({ top: 0, left: 0 })
	load('page')
}

// Shown whenever today is out of view: after Go to date, or scrolled away from
const showTodayButton = computed(() => anchor.value !== null || todayScrolledAway.value)

function backToToday(): void {
	if (anchor.value !== null) {
		goTo(null)
		return
	}
	scroller.value?.scrollTo({ top: 0, left: 0 })
}

// Today is out of view once it has gone wholly under the sticky header row
// (Days down) or the sticky name column (Tracks down). Measured on scroll rather
// than with an IntersectionObserver, which can't see what a sticky cell covers.
function checkTodayInView(): void {
	const el = scroller.value
	const todayEl = el?.querySelector('[data-today]')
	const sticky = el?.querySelector('[data-sticky]')
	if (!el || !todayEl || !sticky) {
		todayScrolledAway.value = false
		return
	}
	const t = todayEl.getBoundingClientRect()
	const s = sticky.getBoundingClientRect()
	if (journalLayout.value === 'daysDown') {
		todayScrolledAway.value = t.bottom <= s.bottom + 1
	} else if (getComputedStyle(el).direction === 'rtl') {
		todayScrolledAway.value = t.left >= s.left - 1
	} else {
		todayScrolledAway.value = t.right <= s.right + 1
	}
}

// --- Loading ---
// A load's answer for the days from `from` to `to`. Other days stay as they
// are, so a reload and a page of older days can arrive in either order, and so
// does every cell written since the load started (the marks).
function applyRange(from: string, to: string, ticks: Tick[], rangeNotes: Note[], tickMark: number, noteMark: number): void {
	const values: Record<string, number> = {}
	const noteTexts: Record<string, string> = {}
	for (const tick of ticks) values[tickKey(tick.trackId, tick.date)] = tick.value
	for (const note of rangeNotes) noteTexts[tickKey(note.trackId, note.date)] = note.text
	tickValues.value = keepCells(replaceDays(tickValues.value, values, from, to), tickValues.value, tickWrites.changedSince(tickMark))
	notes.value = keepCells(replaceDays(notes.value, noteTexts, from, to), notes.value, noteWrites.changedSince(noteMark))
}

// Everything shown, again. 'page' shows the spinner, as a first load does.
async function load(mode: 'initial' | 'page' | 'quiet' | 'retry'): Promise<void> {
	// A quiet reload never competes with one already running.
	if (mode === 'quiet' && inFlight > 0) return
	const seq = ++loadSeq
	inFlight++
	if (mode !== 'quiet') status.value = 'loading'
	const from = dates.value[dates.value.length - 1]
	const to = dates.value[0]
	const tickMark = tickWrites.mark()
	const noteMark = noteWrites.mark()
	try {
		const [t, k, n, s] = await Promise.all([fetchTracks(), fetchTicks(from, to), fetchNotes(from, to), fetchStats(today.value), loadPreferences()])
		// A newer load started meanwhile: let it have the last word.
		if (seq !== loadSeq) return
		tracks.value = t
		stats.value = s
		// The goal filter's list holds through quiet reloads and Go to date, but not a new day
		if (mode === 'initial' || mode === 'retry' || newDay) {
			newDay = false
			workOutGoalFilter()
		}
		applyRange(from, to, k, n, tickMark, noteMark)
		status.value = 'ready'
		loaded()
	} catch {
		if (seq !== loadSeq) return
		// Quiet reloads keep whatever is on screen.
		if (mode !== 'quiet') status.value = 'error'
	} finally {
		inFlight--
	}
}

// The next 30 older days, as the end of the grid comes into view
async function loadMore(): Promise<void> {
	if (loadingMore.value || status.value !== 'ready') return
	loadingMore.value = true
	const seq = pageSeq
	const last = dates.value[dates.value.length - 1]
	const from = addDays(last, -PAGE_DAYS)
	const to = addDays(last, -1)
	const tickMark = tickWrites.mark()
	const noteMark = noteWrites.mark()
	try {
		const [t, k, n] = await Promise.all([fetchTracks(), fetchTicks(from, to), fetchNotes(from, to)])
		// Go to date started over meanwhile: these days may not follow the new first day
		if (seq !== pageSeq) return
		tracks.value = t
		applyRange(from, to, k, n, tickMark, noteMark)
		daysLoaded.value += PAGE_DAYS
	} catch {
		// The sentinel tries again when it next comes into view
	} finally {
		loadingMore.value = false
	}
}

function reload(): Promise<void> {
	return load('quiet')
}

// --- Cells ---
// A write on a goal track, on any day, can change how its goal stands today:
// its target's colour and title follow (the goal filter's list doesn't)
async function refreshStats(track: Track): Promise<void> {
	if (!track.goal) return
	try {
		const [entry] = await fetchStats(today.value, { trackId: track.id })
		if (entry) stats.value = stats.value.map(s => s.trackId === track.id ? entry : s)
	} catch {
		// The target catches up on the next load
	}
}

// A cell's writes go one at a time, so its last answer is its value.
async function onSetYesNo(track: Track, date: string, value: boolean, input: HTMLInputElement | null): Promise<void> {
	const key = tickKey(track.id, date)
	try {
		tickValues.value[key] = await tickWrites.run(key, () => setYesNo(track.id, date, value))
		refreshStats(track)
	} catch (e) {
		// The native checkbox flipped itself on click. The ticks are unchanged, so the
		// rendered `:checked` prop is unchanged too and Vue patches nothing — the box would
		// stay visually flipped against the stored value. Put it back by hand.
		if (input) input.checked = (tickValues.value[key] ?? 0) > 0
		await writeFailed(e, track.name, reload)
	}
}

async function onIncrement(track: Track, date: string, delta: number): Promise<void> {
	const key = tickKey(track.id, date)
	try {
		tickValues.value[key] = await tickWrites.run(key, () => incrementCounter(track.id, date, delta))
		refreshStats(track)
	} catch (e) {
		await writeFailed(e, track.name, reload)
	}
}

async function onSetValue(track: Track, date: string, value: number | null): Promise<boolean> {
	const key = tickKey(track.id, date)
	const wire = value === null ? null : track.type === 'number' ? toWire(value, decimalsOf(track)) : String(value)
	try {
		const stored = await tickWrites.run(key, () => setValue(track.id, date, wire))
		if (stored === null) {
			delete tickValues.value[key]
		} else {
			tickValues.value[key] = stored
		}
		refreshStats(track)
		return true
	} catch (e) {
		await writeFailed(e, track.name, reload)
		return false
	}
}

async function onSaveNote(track: Track, date: string, text: string): Promise<boolean> {
	const key = tickKey(track.id, date)
	try {
		notes.value[key] = await noteWrites.run(key, () => text === ''
			? deleteNote(track.id, date).then(() => '')
			: setNote(track.id, date, text))
		return true
	} catch (e) {
		await writeFailed(e, track.name, reload, 'Could not save the note')
		return false
	}
}

const actions: JournalActions = {
	valueOf: (trackId, date) => tickValues.value[tickKey(trackId, date)] ?? null,
	noteOf: (trackId, date) => notes.value[tickKey(trackId, date)] ?? '',
	isLocked: date => !isEditable(date, today.value, editableDays.value),
	setYesNo: onSetYesNo,
	increment: onIncrement,
	setValue: onSetValue,
	saveNote: onSaveNote,
	lockedClick: () => { showError(LOCKED_DAY_MESSAGE) },
	openDay: date => emit('open-day', date),
	openTrack: trackId => emit('select-track', trackId),
	dayLabel: date => fmtDayLabel(date, today.value),
}

// Switching layout keeps the first day, and starts at it
watch(journalLayout, async () => {
	await nextTick()
	scroller.value?.scrollTo({ top: 0, left: 0 })
	checkTodayInView()
})

onMounted(() => {
	load('initial')
})
</script>

<template>
	<div :class="$style.journal">
		<div :class="$style.toolbar">
			<div :class="$style.toolbarStart">
				<NcPopover v-model:shown="goToDateOpen" popup-role="dialog">
					<template #trigger>
						<NcButton variant="tertiary"
							:aria-label="isMobile ? 'Go to date' : undefined"
							:title="isMobile ? 'Go to date' : undefined">
							<template #icon>
								<NcIconSvgWrapper :path="MDI_CALENDAR_OUTLINE" />
							</template>
							<template v-if="!isMobile">
								Go to date
							</template>
						</NcButton>
					</template>
					<!-- NcDateTimePickerNative renders an NcInputField, whose root is width: 100% -->
					<div :class="$style.datePicker">
						<NcDateTimePickerNative v-model="pickedDate"
							type="date"
							label="Go to date"
							:max="maxDate" />
					</div>
				</NcPopover>
				<NcButton v-if="showTodayButton" variant="secondary" @click="backToToday">
					<template #icon>
						<NcIconSvgWrapper :path="MDI_CALENDAR_TODAY" />
					</template>
					Today
				</NcButton>
			</div>
			<div :class="$style.toolbarEnd">
				<PrivateToggle />
				<GoalFilterMenu />
				<NcButton variant="tertiary"
					:aria-label="layoutLabel"
					:title="layoutLabel"
					@click="toggleLayout">
					<template #icon>
						<!-- A portrait phone in Days down, a landscape one in Tracks down,
							     with an arrow to the other -->
						<NcIconSvgWrapper :path="journalLayout === 'daysDown' ? MDI_PHONE_ROTATE_LANDSCAPE : MDI_PHONE_ROTATE_PORTRAIT" />
					</template>
				</NcButton>
				<EditableDaysMenu />
			</div>
		</div>

		<div ref="scroller" :class="$style.content" @scroll.passive="checkTodayInView">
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
			<DaysDownGrid v-else-if="journalLayout === 'daysDown'"
				:class="$style.grid"
				:tracks="shownTracks"
				:goals="goals"
				:dates="dates"
				:today="today"
				:actions="actions"
				@more="loadMore" />
			<TracksDownGrid v-else
				:class="$style.grid"
				:tracks="shownTracks"
				:goals="goals"
				:dates="dates"
				:today="today"
				:actions="actions"
				@more="loadMore" />
		</div>
	</div>
</template>

<style module>
/* The toolbar stays put; the grid scrolls under it, both ways, with its
   header row and first column sticky */
.journal {
	display: flex;
	flex-direction: column;
	height: 100%;
}

.toolbar {
	flex: none;
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 8px;
	padding-block: 8px;
	/* The navigation's toggle sits over the top left of the content */
	padding-inline: 52px 8px;
}

.toolbarStart,
.toolbarEnd {
	display: flex;
	align-items: center;
	gap: 4px;
}

.datePicker {
	width: 200px;
	padding: 12px;
}

.content {
	flex: 1;
	min-height: 0;
	overflow: auto;
}

/* Not the scroller's padding: sticky cells stick inside it, and earlier days
   would show through. The start margin is the first column's (see the grids). */
.grid {
	box-sizing: border-box;
	padding-inline-end: 8px;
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
</style>
