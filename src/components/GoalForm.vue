<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { parseDateStr, toDateStr } from '../dates.ts'
import {
	type GoalDraft,
	draftAggregate,
	draftFrom,
	draftIsOneDay,
	draftMissing,
	draftPeriod,
	draftSentence,
	draftTimesFixed,
	draftValue,
	goalSentence,
	hasFinishedPeriod,
	newGoalOptionLabel,
	newGoalOptionText,
	readDraft,
	sameGoal,
	shortDate,
	startDateHint,
} from '../goals.ts'
import { MDI_BULLSEYE_ARROW } from '../icons.ts'
import type { GoalAggregate, GoalComparison, GoalFields, GoalStats, GoalVersion, PeriodUnit, Track } from '../types.ts'

// The New goal and Change goal form, in place of the Goal tab's view, as New
// public link replaces its tab: labelled fields in a two-column grid (as
// Calendar's repeat editor and the Number settings), Start date (New goal),
// the goal sentence, so nothing below it can change it, then the choice between
// fixing the goal and a new goal from this period (Change goal, once a period
// has finished).

export type GoalSave =
	| { kind: 'new', fields: GoalFields, since: string }
	| { kind: 'fix', fields: GoalFields }
	| { kind: 'newFromPeriod', fields: GoalFields }

const props = defineProps<{
	track: Track
	/** The current version, to change; null for New goal */
	current: GoalVersion | null
	/** The goal's entry in the stats, which know an "untilMet" goal's periods */
	stats: GoalStats | null
	/** After End goal: the start date can't go before this day */
	minSince: string | null
	today: string
	/** 0 (Sunday) to 6, getFirstDay() */
	firstDay: number
	saving: boolean
}>()

const emit = defineEmits<{
	cancel: []
	save: [save: GoalSave]
}>()

const isChange = computed(() => props.current !== null)
const isCount = computed(() => props.track.type === 'boolean' || props.track.type === 'choice')
const isNumber = computed(() => props.track.type === 'number')

const draft = ref<GoalDraft>(draftFrom(props.current, props.track))
const since = ref(props.today)
// Change goal: "New goal from this period" to start with, as the spec asks
const changeKind = ref<'fix' | 'newFromPeriod'>('newFromPeriod')

watch(() => props.track.id, () => {
	draft.value = draftFrom(props.current, props.track)
	since.value = props.today
	checked.value = false
})

// --- Options for the selects ---

interface Choice<T> { id: T, label: string, description?: string }

const COMPARISONS: Choice<GoalComparison>[] = [
	{ id: 'atLeast', label: 'At least' },
	{ id: 'atMost', label: 'At most' },
	{ id: 'exactly', label: 'Exactly' },
	{ id: 'between', label: 'Between' },
]
const AGGREGATES: Choice<GoalAggregate>[] = [
	{ id: 'sum', label: 'In total', description: 'adds up every entry' },
	{ id: 'average', label: 'On average', description: 'over the days with an entry' },
]
const FIXED_SCHEDULE: Choice<boolean> = { id: false, label: 'On a fixed schedule', description: 'When the period ends' }
const WHEN_MET: Choice<boolean> = { id: true, label: 'When the goal is met', description: 'The day after the goal is met' }
const NEXT_PERIODS = [FIXED_SCHEDULE, WHEN_MET]
const TIMES_PER_DAY: Choice<string>[] = [{ id: '1', label: '1' }, { id: '0', label: '0' }]

const units = computed<Choice<PeriodUnit>[]>(() => {
	const plural = Number(draft.value.count) > 1
	return (['day', 'week', 'month'] as PeriodUnit[]).map(unit => ({ id: unit, label: plural ? `${unit}s` : unit }))
})

function selectModel<T>(choices: () => Choice<T>[], get: () => T, set: (value: T) => void) {
	return computed({
		get: () => choices().find(c => c.id === get()) ?? null,
		set: (choice: Choice<T> | null) => { if (choice) set(choice.id) },
	})
}

const comparison = selectModel(() => COMPARISONS, () => draft.value.comparison, (v) => {
	draft.value.comparison = v
	if (!canWait.value) draft.value.untilMet = false
})
// Every 1 day starts On average and keeps its own choice; a goal that waits
// until it's met is always In total, shown disabled
const aggregate = selectModel(() => AGGREGATES, () => draftAggregate(draft.value), (v) => {
	if (isOneDay.value) draft.value.oneDayAggregate = v
	else draft.value.aggregate = v
})
// Only At least and Exactly can be reached; the others show the fixed schedule, disabled
const canWait = computed(() => draft.value.comparison === 'atLeast' || draft.value.comparison === 'exactly')
const nextPeriod = selectModel(() => NEXT_PERIODS, () => draft.value.untilMet, (v) => {
	draft.value.untilMet = v
	if (v) draft.value.aggregate = 'sum'
})
const unit = selectModel(() => units.value, () => draft.value.unit, (v) => {
	draft.value.unit = v
	// A count goal per day is 1 or 0
	if (dailyTimes.value) {
		// The 1/0 select can't show anything else: an empty one waits for a choice
		if (!['0', '1'].includes(draft.value.value.trim())) draft.value.value = ''
		if (!['0', '1'].includes(draft.value.value2.trim())) draft.value.value2 = ''
	}
})
const timesPerDay = selectModel(() => TIMES_PER_DAY, () => draftValue(draft.value, props.track).trim(), (v) => { draft.value.value = v })
const timesPerDay2 = selectModel(() => TIMES_PER_DAY, () => draft.value.value2.trim(), (v) => { draft.value.value2 = v })

const optionChoices = computed(() => (props.track.options ?? []).map(o => ({ id: o.value, label: o.label })))
const chosenOptions = computed({
	get: () => optionChoices.value.filter(c => draft.value.options.includes(c.id)),
	set: (chosen: { id: number }[] | null) => { draft.value.options = (chosen ?? []).map(c => c.id) },
})

const isOneDay = computed(() => draftIsOneDay(draft.value))
const isBetween = computed(() => draft.value.comparison === 'between')
const dailyTimes = computed(() => isCount.value && isOneDay.value)
// Within a day, a tick can only be wanted once
const timesFixed = computed(() => draftTimesFixed(draft.value, props.track))

// "Times", "Value (km)", "From", "To"
const valueLabel = computed(() => {
	if (isBetween.value) return 'From'
	if (isCount.value) return 'Times'
	return isNumber.value && props.track.unit ? `Value (${props.track.unit})` : 'Value'
})
const value2Label = computed(() => isNumber.value && props.track.unit ? `To (${props.track.unit})` : 'To')
const fromLabel = computed(() => isNumber.value && props.track.unit ? `From (${props.track.unit})` : 'From')

// --- Checking and the sentence ---

// Checked on Save, not as typed; after a failed Save every change re-checks
// the whole form, so fixing one field (Period to month) can clear another's
// message
const read = computed(() => readDraft(draft.value, props.track))
const checked = ref(false)
const errors = computed(() => checked.value ? read.value.errors : {})
const missing = computed(() => draftMissing(draft.value, props.track))
// As typed, with a gap for an empty value
const sentence = computed(() => draftSentence(draft.value, props.track))
const period = computed(() => draftPeriod(draft.value))

// Ids to focus the first wrong field by
const ids = {
	comparison: useId(),
	aggregate: useId(),
	options: useId(),
	value: useId(),
	value2: useId(),
	count: useId(),
}

// --- Start date (New goal) ---

const sinceDate = computed<Date>({
	get: () => parseDateStr(since.value),
	set: (value: Date | null) => { if (value) since.value = toDateStr(value) },
})
const minDate = computed(() => props.minSince ? parseDateStr(props.minSince) : undefined)
const maxDate = computed(() => parseDateStr(props.today))
const sinceError = computed(() => {
	if (since.value > props.today) return 'The start date can\'t be after today'
	if (props.minSince && since.value < props.minSince) return `The start date can't be before ${shortDate(props.minSince)}, when the last goal ended`
	return ''
})
const hint = computed(() => period.value
	? startDateHint(since.value, period.value, props.today, props.firstDay)
	: '')

// --- Change goal: fix, or a new goal from this period ---

const offersNewFromPeriod = computed(() => props.current !== null && hasFinishedPeriod(props.current, props.today, props.firstDay, props.stats))
const newPeriod = computed(() => period.value ?? props.current?.period ?? { unit: 'week' as const, count: 1 })

// Waits only for the required fields, as New track's canAdd; out-of-range
// values are Save's to report
const canSave = computed(() => !missing.value && !props.saving && (isChange.value || sinceError.value === ''))

async function save(): Promise<void> {
	if (!canSave.value) return
	checked.value = true
	const fields = read.value.fields
	if (!fields) {
		await nextTick()
		const first = (['options', 'comparison', 'aggregate', 'value', 'value2', 'count'] as const).find(field => read.value.errors[field])
		if (first) document.getElementById(ids[first])?.focus()
		return
	}
	if (!props.current) {
		emit('save', { kind: 'new', fields, since: since.value })
		return
	}
	// An unchanged goal closes the form without a request
	if (sameGoal(fields, props.current, props.track)) {
		emit('cancel')
		return
	}
	emit('save', offersNewFromPeriod.value && changeKind.value === 'newFromPeriod'
		? { kind: 'newFromPeriod', fields }
		: { kind: 'fix', fields })
}

// Escape cancels anywhere in the form, except where it only closes a select's list
function onFormEscape(event: KeyboardEvent): void {
	if ((event.target as HTMLElement | null)?.closest('.v-select.vs--open')) return
	event.stopPropagation()
	emit('cancel')
}
</script>

<template>
	<form :class="$style.form" @submit.prevent="save" @keydown.esc="onFormEscape">
		<h3 :class="$style.heading">
			<NcIconSvgWrapper :path="MDI_BULLSEYE_ARROW" />
			{{ isChange ? 'Change goal' : 'New goal' }}
		</h3>

		<p v-if="current" :class="[$style.sentence, $style.oldSentence]">
			{{ goalSentence(current, track) }} · since {{ shortDate(current.since) }}
		</p>

		<div :class="$style.grid">
			<!-- Choice: the options first, across the row, in the track's order -->
			<div v-if="track.type === 'choice'" :class="$style.full">
				<NcSelect v-model="chosenOptions"
					:options="optionChoices"
					multiple
					:close-on-select="false"
					input-label="Options"
					:input-id="ids.options"
					:class="$style.select" />
				<p v-if="errors.options" :class="$style.error">
					{{ errors.options }}
				</p>
			</div>

			<div :class="[$style.cell, { [$style.full]: isBetween && !isNumber }]">
				<NcSelect v-model="comparison"
					:options="COMPARISONS"
					:clearable="false"
					:searchable="false"
					input-label="Comparison"
					:input-id="ids.comparison"
					:class="$style.select" />
				<p v-if="errors.comparison" :class="$style.error">
					{{ errors.comparison }}
				</p>
			</div>

			<div v-if="isNumber" :class="$style.cell">
				<NcSelect v-model="aggregate"
					:options="AGGREGATES"
					:clearable="false"
					:searchable="false"
					:disabled="draft.untilMet"
					input-label="Aggregate"
					:input-id="ids.aggregate"
					:class="$style.select">
					<template #option="option">
						<span :class="$style.optionLines">
							<span>{{ option.label }}</span>
							<span :class="$style.optionDescription">{{ option.description }}</span>
						</span>
					</template>
				</NcSelect>
				<p v-if="errors.aggregate" :class="$style.error">
					{{ errors.aggregate }}
				</p>
			</div>

			<!-- A count goal per day can only be 1 or 0; per N days it is typed -->
			<template v-if="dailyTimes">
				<NcSelect v-model="timesPerDay"
					:options="TIMES_PER_DAY"
					:clearable="false"
					:searchable="false"
					:disabled="timesFixed"
					:input-label="isBetween ? 'From' : 'Times'"
					:input-id="ids.value"
					:class="$style.select" />
				<NcSelect v-if="isBetween"
					v-model="timesPerDay2"
					:options="TIMES_PER_DAY"
					:clearable="false"
					:searchable="false"
					input-label="To"
					:input-id="ids.value2"
					:class="$style.select" />
				<p v-if="errors.value || errors.value2" :class="[$style.error, $style.full]">
					{{ errors.value || errors.value2 }}
				</p>
			</template>
			<template v-else>
				<NcTextField :id="ids.value"
					v-model="draft.value"
					:label="isBetween ? fromLabel : valueLabel"
					placeholder="Enter a number"
					inputmode="decimal"
					:error="!!errors.value"
					:helper-text="errors.value ?? ''"
					:class="[$style.number, { [$style.full]: isNumber && !isBetween }]" />
				<NcTextField v-if="isBetween"
					:id="ids.value2"
					v-model="draft.value2"
					:label="value2Label"
					placeholder="Enter a number"
					inputmode="decimal"
					:error="!!errors.value2"
					:helper-text="errors.value2 ?? ''"
					:class="$style.number" />
			</template>

			<NcTextField :id="ids.count"
				:model-value="draft.count"
				label="Every"
				inputmode="numeric"
				:error="!!errors.count"
				:helper-text="errors.count ?? ''"
				:class="$style.number"
				@update:model-value="(value: string | number) => { draft.count = String(value) }" />
			<NcSelect v-model="unit"
				:options="units"
				:clearable="false"
				:searchable="false"
				input-label="Period"
				:class="$style.select" />

			<div :class="$style.full">
				<NcSelect v-model="nextPeriod"
					:options="NEXT_PERIODS"
					:clearable="false"
					:searchable="false"
					:disabled="!canWait"
					input-label="Next period starts"
					:class="$style.select">
					<template #option="option">
						<span :class="$style.optionLines">
							<span>{{ option.label }}</span>
							<span :class="$style.optionDescription">{{ option.description }}</span>
						</span>
					</template>
				</NcSelect>
			</div>
		</div>

		<template v-if="!current">
			<!-- NcDateTimePickerNative renders an NcInputField, whose root is width: 100% -->
			<div :class="$style.date">
				<NcDateTimePickerNative v-model="sinceDate"
					type="date"
					label="Start date"
					:min="minDate"
					:max="maxDate" />
			</div>
			<p v-if="sinceError" :class="$style.error">
				{{ sinceError }}
			</p>
			<p v-else :class="$style.hint">
				{{ hint }}
			</p>
		</template>

		<p :class="$style.sentence" aria-live="polite">
			{{ sentence }}
		</p>

		<fieldset v-if="current && offersNewFromPeriod" :class="$style.fieldset">
			<legend :class="$style.legend">
				How to apply the change
			</legend>
			<NcCheckboxRadioSwitch v-model="changeKind"
				type="radio"
				value="fix"
				name="tickbuddy-goal-change">
				Fix this goal
				<template #description>
					For a mistake. Existing results are discarded and evaluated again with the new goal, from its start date ({{ shortDate(current.since) }}).
				</template>
			</NcCheckboxRadioSwitch>
			<NcCheckboxRadioSwitch v-model="changeKind"
				type="radio"
				value="newFromPeriod"
				name="tickbuddy-goal-change">
				{{ newGoalOptionLabel(newPeriod, current.period) }}
				<template #description>
					{{ newGoalOptionText(current, newPeriod, today, firstDay, stats) }}
				</template>
			</NcCheckboxRadioSwitch>
		</fieldset>

		<div :class="$style.buttons">
			<NcButton variant="secondary" @click="emit('cancel')">
				Cancel
			</NcButton>
			<NcButton variant="primary" type="submit" :disabled="!canSave">
				Save
			</NcButton>
		</div>
	</form>
</template>

<style module>
.form {
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.heading {
	display: flex;
	align-items: center;
	gap: 8px;
	margin: 0;
	font-size: 16px;
	font-weight: bold;
}

/* Two columns that line up whatever the type; full-width items span both */
.grid {
	display: grid;
	grid-template-columns: 1fr 1fr;
	gap: 12px 8px;
	align-items: start;
}

.full {
	grid-column: 1 / -1;
}

.cell {
	min-width: 0;
}

/* NcSelect's own rule (.nc-select.v-select.select, 0,3,0) sets a 260px
   minimum, so it doesn't follow its column; the selector has to outrank it */
.select:global(.nc-select.v-select.select) {
	width: 100%;
	min-width: 0;
	max-width: none;
	/* The 6px above is room for the label on the border, as NcInputField's
	   own margin-block-start, so selects and fields line up row by row; the
	   grid's gap does the rest */
	margin: 6px 0 0;
}

/* A disabled NcSelect only greys its text; NcInputField fades the whole
   field (.input-field--disabled, 9.14.1), so a disabled select fades the
   same way. */
.select:global(.nc-select.v-select.select.vs--disabled) {
	opacity: 0.4;
	filter: saturate(0.4);
}

.number {
	min-width: 0;
}

/* Numbers end on the field's right edge, as the Number field on Today; the
   placeholder too */
.number :global(input) {
	text-align: end;
}

/* NcInputField draws its error icon at the end but only pads for trailing
   icons on success or a trailing button (hasTrailingIcon, 9.14.1), so a
   right-aligned number would run under it: the same end padding as its own
   .input-field--trailing-icon. Doubled to outrank the library's default
   (.input-field with its scope attribute, 0,2,0). */
.number.number:global(.input-field--error) {
	--input-padding-end: calc(var(--default-clickable-area) - var(--default-grid-baseline));
}

.optionLines {
	display: flex;
	flex-direction: column;
}

.optionDescription {
	color: var(--color-text-maxcontrast);
	font-size: var(--font-size-small, 13px);
}

/* The goal in one sentence, in the theme's light colour pair */
.sentence {
	margin: 0;
	padding: 6px 10px;
	border-radius: var(--border-radius-large);
	background-color: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
}

/* The current goal, above the fields */
.oldSentence {
	background-color: var(--color-background-dark);
	color: var(--color-text-maxcontrast);
}

.date {
	width: 100%;
}

.hint {
	margin: 0;
	color: var(--color-text-maxcontrast);
}

.error {
	margin: 4px 0 0;
	color: var(--color-error-text);
}

.fieldset {
	margin: 0;
	padding: 0;
	border: none;
}

.legend {
	margin-block-end: 6px;
	font-weight: bold;
}

/* At the end, as in the spec's mock-up */
.buttons {
	display: flex;
	flex-wrap: wrap;
	justify-content: flex-end;
	gap: 8px;
}
</style>
