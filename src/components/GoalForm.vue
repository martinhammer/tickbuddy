<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { parseDateStr, toDateStr } from '../dates.ts'
import {
	type GoalDraft,
	draftFrom,
	goalSentence,
	hasFinishedPeriod,
	newGoalOptionLabel,
	newGoalOptionText,
	readDraft,
	sameGoal,
	shortDate,
	startDateHint,
} from '../goals.ts'
import { MDI_TARGET } from '../icons.ts'
import type { GoalAggregate, GoalComparison, GoalFields, GoalVersion, PeriodUnit, Track } from '../types.ts'

// The New goal and Change goal form, in place of the Goal tab's view, as New
// public link replaces its tab: labelled fields in a two-column grid (as
// Calendar's repeat editor and the Number settings), the goal sentence under
// them, then Start date (New goal) or the choice between fixing the goal and a
// new goal from this period (Change goal, once a period has finished).

export type GoalSave =
	| { kind: 'new', fields: GoalFields, since: string }
	| { kind: 'fix', fields: GoalFields }
	| { kind: 'newFromPeriod', fields: GoalFields }

const props = defineProps<{
	track: Track
	/** The current version, to change; null for New goal */
	current: GoalVersion | null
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
const TIMES_PER_DAY: Choice<string>[] = [{ id: '1', label: '1' }, { id: '0', label: '0' }]

const units = computed<Choice<PeriodUnit>[]>(() => {
	const plural = draft.value.unit !== 'day' && Number(draft.value.count) > 1
	return (['day', 'week', 'month'] as PeriodUnit[]).map(unit => ({ id: unit, label: plural && unit !== 'day' ? `${unit}s` : unit }))
})

function selectModel<T>(choices: () => Choice<T>[], get: () => T, set: (value: T) => void) {
	return computed({
		get: () => choices().find(c => c.id === get()) ?? null,
		set: (choice: Choice<T> | null) => { if (choice) set(choice.id) },
	})
}

const comparison = selectModel(() => COMPARISONS, () => draft.value.comparison, (v) => { draft.value.comparison = v })
const aggregate = selectModel(() => AGGREGATES, () => draft.value.aggregate, (v) => { draft.value.aggregate = v })
const unit = selectModel(() => units.value, () => draft.value.unit, (v) => {
	draft.value.unit = v
	// A day is always 1, and a count goal per day is 1 or 0
	if (v === 'day') {
		draft.value.count = '1'
		if (isCount.value) {
			if (!['0', '1'].includes(draft.value.value.trim())) draft.value.value = '1'
			if (!['0', '1'].includes(draft.value.value2.trim())) draft.value.value2 = '1'
		}
	}
})
const timesPerDay = selectModel(() => TIMES_PER_DAY, () => draft.value.value.trim(), (v) => { draft.value.value = v })
const timesPerDay2 = selectModel(() => TIMES_PER_DAY, () => draft.value.value2.trim(), (v) => { draft.value.value2 = v })

const optionChoices = computed(() => (props.track.options ?? []).map(o => ({ id: o.value, label: o.label })))
const chosenOptions = computed({
	get: () => optionChoices.value.filter(c => draft.value.options.includes(c.id)),
	set: (chosen: { id: number }[] | null) => { draft.value.options = (chosen ?? []).map(c => c.id) },
})

const isDaily = computed(() => draft.value.unit === 'day')
const isBetween = computed(() => draft.value.comparison === 'between')
const dailyTimes = computed(() => isCount.value && isDaily.value)

// "Times", "Value (km)", "From", "To"
const valueLabel = computed(() => {
	if (isBetween.value) return 'From'
	if (isCount.value) return 'Times'
	return isNumber.value && props.track.unit ? `Value (${props.track.unit})` : 'Value'
})
const value2Label = computed(() => isNumber.value && props.track.unit ? `To (${props.track.unit})` : 'To')
const fromLabel = computed(() => isNumber.value && props.track.unit ? `From (${props.track.unit})` : 'From')

// --- Checking and the sentence ---

const read = computed(() => readDraft(draft.value, props.track))
// While a field is invalid, the last valid goal shows greyed
const lastValid = ref<GoalFields | null>(read.value.fields ?? props.current)
watch(read, (r) => { if (r.fields) lastValid.value = r.fields })
const sentence = computed(() => lastValid.value ? goalSentence(lastValid.value, props.track) : '')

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
const hint = computed(() => read.value.fields
	? startDateHint(since.value, read.value.fields.period, props.today, props.firstDay)
	: '')

// --- Change goal: fix, or a new goal from this period ---

const offersNewFromPeriod = computed(() => props.current !== null && hasFinishedPeriod(props.current, props.today, props.firstDay))
const newPeriod = computed(() => read.value.fields?.period ?? props.current?.period ?? { unit: 'week' as const, count: 1 })

const canSave = computed(() => read.value.fields !== null && !props.saving && (isChange.value || sinceError.value === ''))

function save(): void {
	const fields = read.value.fields
	if (!fields || !canSave.value) return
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
			<NcIconSvgWrapper :path="MDI_TARGET" />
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
					:class="$style.select" />
				<p v-if="read.errors.options" :class="$style.error">
					{{ read.errors.options }}
				</p>
			</div>

			<NcSelect v-model="comparison"
				:options="COMPARISONS"
				:clearable="false"
				:searchable="false"
				input-label="Comparison"
				:class="[$style.select, { [$style.full]: isBetween && !isNumber }]" />

			<NcSelect v-if="isNumber && !isDaily"
				v-model="aggregate"
				:options="AGGREGATES"
				:clearable="false"
				:searchable="false"
				input-label="Aggregate"
				:class="$style.select">
				<template #option="option">
					<span :class="$style.optionLines">
						<span>{{ option.label }}</span>
						<span :class="$style.optionDescription">{{ option.description }}</span>
					</span>
				</template>
			</NcSelect>

			<!-- A count goal per day can only be 1 or 0 -->
			<template v-if="dailyTimes">
				<NcSelect v-model="timesPerDay"
					:options="TIMES_PER_DAY"
					:clearable="false"
					:searchable="false"
					:input-label="isBetween ? 'From' : 'Times'"
					:class="$style.select" />
				<NcSelect v-if="isBetween"
					v-model="timesPerDay2"
					:options="TIMES_PER_DAY"
					:clearable="false"
					:searchable="false"
					input-label="To"
					:class="$style.select" />
				<p v-if="read.errors.value || read.errors.value2" :class="[$style.error, $style.full]">
					{{ read.errors.value || read.errors.value2 }}
				</p>
			</template>
			<template v-else>
				<NcTextField v-model="draft.value"
					:label="isBetween ? fromLabel : valueLabel"
					inputmode="decimal"
					:error="!!read.errors.value"
					:helper-text="read.errors.value ?? ''"
					:class="[$style.number, { [$style.full]: isNumber && !isBetween }]" />
				<NcTextField v-if="isBetween"
					v-model="draft.value2"
					:label="value2Label"
					inputmode="decimal"
					:error="!!read.errors.value2"
					:helper-text="read.errors.value2 ?? ''"
					:class="$style.number" />
			</template>

			<NcTextField :model-value="isDaily ? '1' : draft.count"
				label="Every"
				inputmode="numeric"
				:disabled="isDaily"
				:error="!!read.errors.count"
				:helper-text="read.errors.count ?? ''"
				:class="$style.number"
				@update:model-value="(value: string | number) => { draft.count = String(value) }" />
			<NcSelect v-model="unit"
				:options="units"
				:clearable="false"
				:searchable="false"
				input-label="Period"
				:class="$style.select" />
		</div>

		<p :class="[$style.sentence, { [$style.stale]: read.fields === null }]" aria-live="polite">
			{{ sentence }}
		</p>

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

		<fieldset v-else-if="offersNewFromPeriod" :class="$style.fieldset">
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
				{{ newGoalOptionLabel(newPeriod) }}
				<template #description>
					{{ newGoalOptionText(current, newPeriod, today, firstDay) }}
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

.number {
	min-width: 0;
}

/* Numbers end on the field's right edge, as the Number field on Today */
.number :global(input) {
	text-align: end;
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

/* While a field is invalid: the last valid goal, greyed */
.stale {
	opacity: 0.5;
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
