import { describe, expect, it } from 'vitest'
import {
	daysBetween,
	daysOverdue,
	deleteVersionText,
	draftFrom,
	draftMissing,
	draftSentence,
	endGoalText,
	goalLineParts,
	goalLineText,
	goalRunTooltip,
	goalSentence,
	goalStreakText,
	goalSummary,
	hasFinishedPeriod,
	isNeededState,
	metCardLabel,
	newGoalOptionLabel,
	newGoalOptionText,
	periodOf,
	periodsMetSince,
	periodSpan,
	progressText,
	readDraft,
	sameGoal,
	samePeriod,
	sinceText,
	startDateHint,
	stateText,
	versionDatesText,
	versionResultText,
	weekStartOf,
	journalGoalTitle,
	periodRangeText,
	thisPeriodText,
	untilMetExpectedEnd,
	widgetGoalText,
} from './goals.ts'
import type { GoalFields, GoalPeriod, GoalStats, GoalVersion, Run, Track } from './types.ts'
import goalTexts from '../tests/fixtures/goal-texts.json'

// Weeks start on Monday unless a test says otherwise. 2026-11-30 is a Monday,
// 2026-12-05 a Saturday. English (UK) throughout: dates as "30 Nov 2026".
const L = 'en-GB'
const MONDAY = 1
const WEEK: GoalPeriod = { unit: 'week', count: 1 }

const base: Track = { id: 3, name: 'Exercise', type: 'boolean', sortOrder: 1, private: false, archivedAt: null, publicLinkCount: 0, unit: null, decimalPlaces: null, allowNegative: null, options: null, orderedScale: null, goal: null }
const yesNo = base
const counter: Track = { ...base, type: 'counter' }
const km: Track = { ...base, type: 'number', unit: 'km', decimalPlaces: 0, allowNegative: false }
const kg: Track = { ...base, type: 'number', unit: 'kg', decimalPlaces: 1, allowNegative: false }
const hours: Track = { ...base, type: 'number', unit: 'h', decimalPlaces: 0, allowNegative: false }
const grams: Track = { ...base, type: 'number', unit: 'g', decimalPlaces: 2, allowNegative: false }
const plainNumber: Track = { ...base, type: 'number', unit: '', decimalPlaces: 0, allowNegative: false }
const mood: Track = {
	...base,
	type: 'choice',
	options: ['Awful', 'Bad', 'OK', 'Good', 'Great', 'Excellent'].map((label, i) => ({ value: i + 1, label })),
	orderedScale: true,
}

function goal(fields: Partial<GoalFields> = {}): GoalFields {
	return { comparison: 'atLeast', value: 3, value2: null, aggregate: null, period: WEEK, options: null, ...fields }
}

function version(fields: Partial<GoalVersion> = {}): GoalVersion {
	return { id: 41, goalId: 12, since: '2026-11-30', until: null, ...goal(), ...fields }
}

function stats(fields: Partial<GoalStats> = {}): GoalStats {
	return {
		goalId: 12,
		versionId: 41,
		period: { from: '2026-11-30', to: '2026-12-06' },
		progress: 1,
		state: 'onTrack',
		remaining: 2,
		daysLeft: 2,
		neededAtDayStart: false,
		current: null,
		longestStreak: null,
		periodsMet: 0,
		periodsEvaluated: 0,
		versions: [],
		...fields,
	}
}

const run = (isStreak: boolean, length: number): Run => ({ isStreak, length, from: '2026-11-09', to: '2026-11-29' })

describe('goalSentence', () => {
	it.each([
		[yesNo, goal(), 'At least 3 times per week'],
		[yesNo, goal({ value: 1 }), 'At least 1 time per week'],
		[yesNo, goal({ comparison: 'atMost', value: 0, period: { unit: 'month', count: 1 } }), '0 times per month'],
		[yesNo, goal({ comparison: 'exactly', value: 0 }), '0 times per week'],
		[yesNo, goal({ comparison: 'exactly', value: 6, period: { unit: 'week', count: 2 } }), 'Exactly 6 times per 2 weeks'],
		[yesNo, goal({ value: 1, period: { unit: 'month', count: 2 } }), 'At least 1 time per 2 months'],
		[yesNo, goal({ value: 1, period: { unit: 'day', count: 1 } }), 'At least 1 time per day'],
		[counter, goal({ comparison: 'atMost', value: 15 }), 'At most 15 per week'],
		[counter, goal({ value: 1 }), 'At least 1 per week'],
		[counter, goal({ comparison: 'exactly', value: 1, period: { unit: 'day', count: 1 } }), 'Exactly 1 per day'],
		[counter, goal({ value: 10000, period: { unit: 'day', count: 1 } }), 'At least 10,000 per day'],
		[counter, goal({ comparison: 'between', value: 2, value2: 4, period: { unit: 'week', count: 2 } }), 'Between 2 and 4 per 2 weeks'],
		[counter, goal({ comparison: 'between', value: 10, value2: 20, period: { unit: 'month', count: 3 } }), 'Between 10 and 20 per 3 months'],
		[km, goal({ value: 100, aggregate: 'sum', period: { unit: 'month', count: 1 } }), 'At least 100 km in total per month'],
		[plainNumber, goal({ comparison: 'atMost', value: 10, aggregate: 'sum' }), 'At most 10 in total per week'],
		[hours, goal({ value: 7, aggregate: 'average', period: { unit: 'day', count: 1 } }), 'At least 7 h per day'],
		[yesNo, goal({ value: 2, period: { unit: 'day', count: 3 } }), 'At least 2 times per 3 days'],
		[km, goal({ value: 20, aggregate: 'sum', period: { unit: 'day', count: 3 } }), 'At least 20 km in total per 3 days'],
		[kg, goal({ comparison: 'between', value: 70, value2: 72, aggregate: 'average', period: { unit: 'day', count: 2 } }), 'Between 70.0 and 72.0 kg on average per 2 days'],
		[kg, goal({ comparison: 'between', value: 70, value2: 72, aggregate: 'average' }), 'Between 70.0 and 72.0 kg on average per week'],
		[kg, goal({ comparison: 'atMost', value: 72, aggregate: 'average' }), 'At most 72.0 kg on average per week'],
		[mood, goal({ value: 5, options: [3, 4, 5] }), 'At least 5 times "OK", "Good" or "Great" per week'],
		[mood, goal({ comparison: 'exactly', value: 0, options: [2] }), '0 times "Bad" per week'],
		[mood, goal({ value: 2, options: [4, 5] }), 'At least 2 times "Good" or "Great" per week'],
		[mood, goal({ value: 5, options: [1, 2, 3, 4, 5, 6] }), 'At least 5 times one of 6 options per week'],
	])('%#: %s', (track, fields, expected) => {
		expect(goalSentence(fields, track, L)).toBe(expected)
	})

	it('reads an option\'s current label', () => {
		const renamed: Track = { ...mood, options: mood.options!.map(o => o.value === 2 ? { ...o, label: 'Poor' } : o) }
		expect(goalSentence(goal({ comparison: 'atMost', value: 1, options: [2] }), renamed, L)).toBe('At most 1 time "Poor" per week')
	})

	it('writes numbers in the user\'s language', () => {
		expect(goalSentence(goal({ comparison: 'between', value: 70, value2: 72.5, aggregate: 'average' }), kg, 'de-DE'))
			.toBe('Between 70,0 and 72,5 kg on average per week')
	})
})

describe('periods in words', () => {
	it('names the open period and the met card', () => {
		expect(periodSpan({ unit: 'day', count: 1 })).toBe('today')
		expect(periodSpan(WEEK)).toBe('this week')
		expect(periodSpan({ unit: 'month', count: 1 })).toBe('this month')
		expect(periodSpan({ unit: 'week', count: 2 })).toBe('these 2 weeks')
		expect(periodSpan({ unit: 'month', count: 3 })).toBe('these 3 months')
		expect(periodSpan({ unit: 'day', count: 3 })).toBe('these 3 days')
		expect(metCardLabel({ unit: 'day', count: 3 })).toBe('Periods met')
		expect(goalStreakText(run(true, 4), { unit: 'day', count: 3 })).toBe('12-day goal streak')
		expect(metCardLabel(WEEK)).toBe('Weeks met')
		expect(metCardLabel({ unit: 'day', count: 1 })).toBe('Days met')
		expect(metCardLabel({ unit: 'month', count: 1 })).toBe('Months met')
		expect(metCardLabel({ unit: 'week', count: 2 })).toBe('Periods met')
	})

	it('counts goal streaks in the period\'s unit', () => {
		expect(goalStreakText(run(true, 3), WEEK)).toBe('3-week goal streak')
		expect(goalStreakText(run(true, 2), { unit: 'month', count: 1 })).toBe('2-month goal streak')
		expect(goalStreakText(run(true, 4), { unit: 'day', count: 1 })).toBe('4-day goal streak')
		expect(goalStreakText(run(false, 1), WEEK)).toBe('1-week goal break')
		expect(goalStreakText(run(true, 3), { unit: 'week', count: 2 })).toBe('6-week goal streak')
		expect(goalStreakText(null, WEEK)).toBe('')
	})
})

describe('Analytics\' goal tooltips', () => {
	const fmt = (ds: string) => ds
	const streak: Run = { isStreak: true, length: 3, from: '2026-11-09', to: '2026-11-29' }

	it('says since when, and that the open period isn\'t met yet', () => {
		expect(goalRunTooltip(stats({ current: streak }), WEEK, fmt)).toEqual(['Since 2026-11-09', 'Up to last week, this week not met yet'])
		expect(goalRunTooltip(stats({ current: streak, period: { from: '2026-12-01', to: '2026-12-31' } }), { unit: 'month', count: 1 }, fmt))
			.toEqual(['Since 2026-11-09', 'Up to last month, this month not met yet'])
		expect(goalRunTooltip(stats({ current: { ...streak, to: '2026-12-02' }, period: { from: '2026-12-03', to: '2026-12-03' } }), { unit: 'day', count: 1 }, fmt))
			.toEqual(['Since 2026-11-09', 'Up to yesterday, today not met yet'])
		expect(goalRunTooltip(stats({ current: streak, period: { from: '2026-11-30', to: '2026-12-13' } }), { unit: 'week', count: 2 }, fmt))
			.toEqual(['Since 2026-11-09', 'Up to the last 2 weeks, these 2 weeks not met yet'])
	})

	it('has one line once the open period is met, and for a goal break', () => {
		expect(goalRunTooltip(stats({ state: 'met', current: { ...streak, to: '2026-12-06' } }), WEEK, fmt)).toEqual(['Since 2026-11-09'])
		expect(goalRunTooltip(stats({ current: { ...streak, isStreak: false } }), WEEK, fmt)).toEqual(['Since 2026-11-09'])
		expect(goalRunTooltip(stats({ current: null }), WEEK, fmt)).toEqual([])
	})

	it('counts periods met from the first period of the earliest version with the current period', () => {
		const current = version({ id: 50, since: '2026-11-04' })
		const versions = [
			version({ id: 30, since: '2026-06-03', until: '2026-09-01' }),
			version({ id: 40, since: '2026-09-01', until: '2026-11-04', period: { unit: 'month', count: 1 } }),
			current,
		]
		// Wed 3 Jun counts from Mon 1 Jun
		expect(periodsMetSince(versions, current, MONDAY)).toBe('2026-06-01')
		expect(periodsMetSince([current], current, MONDAY)).toBe('2026-11-02')
	})
})

describe('Today\'s goal line', () => {
	const today = '2026-12-05'

	it('needed today, with a goal streak', () => {
		const parts = goalLineParts(stats({ state: 'neededToday', current: run(true, 3) }), goal(), yesNo, today, L)
		expect(goalLineText(parts)).toBe('At least 3 times per week · 1 of 3 this week · Needed today · 3-week goal streak')
		expect(parts.needed).toBe(true)
	})

	it('met leaves the progress out', () => {
		const parts = goalLineParts(stats({ state: 'met', progress: 4, remaining: null, current: run(true, 6) }), goal({ value: 4 }), yesNo, today, L)
		expect(goalLineText(parts)).toBe('At least 4 times per week · Met this week · 6-week goal streak')
	})

	it('can\'t be met, with a goal break', () => {
		const parts = goalLineParts(stats({ state: 'cantBeMet', progress: 2, remaining: 3, current: run(false, 1) }), goal({ value: 5 }), yesNo, today, L)
		expect(goalLineText(parts)).toBe('At least 5 times per week · 2 of 5 this week · Can\'t be met this week · 1-week goal break')
	})

	it('at most, within the limit', () => {
		const parts = goalLineParts(stats({ progress: 13, remaining: 2, current: run(true, 4) }), goal({ comparison: 'atMost', value: 15 }), counter, today, L)
		expect(goalLineText(parts)).toBe('At most 15 per week · 13 of at most 15 this week · 2 under the limit · 4-week goal streak')
	})

	it('an average in progress compares itself with the goal', () => {
		const parts = goalLineParts(stats({ state: 'inProgress', progress: 71.4, remaining: null, current: run(true, 5) }), goal({ comparison: 'between', value: 70, value2: 72, aggregate: 'average' }), kg, today, L)
		expect(goalLineText(parts)).toBe('Between 70.0 and 72.0 kg on average per week · 71.4 kg on average this week · On target so far · 5-week goal streak')
		expect(parts.needed).toBe(false)
	})

	it.each([
		[stats({ remaining: 2 }), goal(), yesNo, '2 more by tomorrow'],
		[stats({ remaining: 1, progress: 2 }), goal(), yesNo, '1 more by tomorrow'],
		[stats({ period: { from: '2026-12-01', to: '2026-12-31' }, remaining: 3 }), goal({ value: 4, period: { unit: 'month', count: 1 } }), yesNo, '3 more by 31 Dec'],
		[stats({ period: { from: '2026-12-01', to: '2027-01-31' }, remaining: 3 }), goal({ value: 4, period: { unit: 'month', count: 2 } }), yesNo, '3 more by 31 Jan 2027'],
		// Sums say "more by" as counts do, a Number with its unit
		[stats({ period: { from: '2026-12-01', to: '2026-12-31' }, progress: 18, remaining: 82, daysLeft: 27 }), goal({ value: 100, aggregate: 'sum', period: { unit: 'month', count: 1 } }), km, '82 km more by 31 Dec'],
		[stats({ progress: 18, remaining: 82, daysLeft: 1 }), goal({ value: 100, aggregate: 'sum' }), km, '82 km more by tomorrow'],
		[stats({ progress: 5, remaining: 3 }), goal({ value: 8 }), counter, '3 more by tomorrow'],
		// Exactly below its value, and at it
		[stats({ progress: 1, remaining: 2 }), goal({ comparison: 'exactly', value: 3 }), yesNo, '2 more by tomorrow'],
		[stats({ state: 'atLimit', progress: 3, remaining: null }), goal({ comparison: 'exactly', value: 3 }), yesNo, 'On target'],
		// Between, below its lower end: what's left to each end
		[stats({ period: { from: '2026-12-01', to: '2027-02-28' }, progress: 4, remaining: 6 }), goal({ comparison: 'between', value: 10, value2: 20, period: { unit: 'month', count: 3 } }), counter, '6 to 16 more by 28 Feb 2027'],
		[stats({ period: { from: '2026-12-01', to: '2027-02-28' }, progress: 4, remaining: 6 }), goal({ comparison: 'between', value: 10, value2: 20, aggregate: 'sum', period: { unit: 'month', count: 3 } }), km, '6 to 16 km more by 28 Feb 2027'],
		[stats({ progress: 70.3, remaining: 29.7 }), goal({ comparison: 'between', value: 100, value2: 120.5, aggregate: 'sum' }), kg, '29.7 to 50.2 kg more by tomorrow'],
		// Within an upper limit
		[stats({ progress: 3, remaining: 1 }), goal({ comparison: 'between', value: 2, value2: 4 }), counter, '1 under the limit'],
		[stats({ progress: 9, remaining: 6 }), goal({ comparison: 'atMost', value: 15 }), counter, '6 under the limit'],
		[stats({ progress: 13.5, remaining: 1.5 }), goal({ comparison: 'atMost', value: 15, aggregate: 'sum' }), kg, '1.5 kg under the limit'],
		[stats({ state: 'neededToday' }), goal(), yesNo, 'Needed today'],
		[stats({ state: 'met' }), goal({ period: { unit: 'day', count: 1 } }), yesNo, 'Met today'],
		[stats({ state: 'met' }), goal({ period: { unit: 'week', count: 2 } }), yesNo, 'Met these 2 weeks'],
		[stats({ state: 'atLimit', progress: 15, remaining: null }), goal({ comparison: 'atMost', value: 15 }), counter, 'At the limit'],
		[stats({ state: 'atLimit', progress: 4, remaining: null }), goal({ comparison: 'between', value: 2, value2: 4 }), counter, 'At the limit'],
		[stats({ state: 'overLimit', progress: 16, remaining: null }), goal({ comparison: 'atMost', value: 15 }), counter, '1 over the limit'],
		[stats({ state: 'overLimit', progress: 15.1, remaining: null }), goal({ comparison: 'atMost', value: 15, aggregate: 'sum' }), kg, '0.1 kg over the limit'],
		// Settled Number goals: the shortfall or the excess, with the unit; a count stays generic
		[stats({ state: 'overLimit', progress: 72.4, remaining: null }), goal({ comparison: 'between', value: 70, value2: 72, aggregate: 'average' }), kg, '0.4 kg over the limit'],
		[stats({ state: 'cantBeMet', progress: 96, remaining: 4 }), goal({ value: 100, aggregate: 'sum' }), km, '4 km below target'],
		[stats({ state: 'cantBeMet', progress: 6.8, remaining: null }), goal({ value: 7, aggregate: 'average' }), kg, '0.2 kg below target'],
		[stats({ state: 'cantBeMet', progress: 68.8, remaining: null }), goal({ comparison: 'between', value: 70, value2: 72, aggregate: 'average' }), kg, '1.2 kg below target'],
		[stats({ state: 'cantBeMet', progress: 2, remaining: 3 }), goal({ value: 5 }), yesNo, "Can't be met this week"],
		[stats({ state: 'met', progress: 2 }), goal({ comparison: 'atMost', value: 3 }), yesNo, 'Met this week'],
		// "At least" in total on a track allowing negative values, at or above its goal while days are open
		[stats({ state: 'inProgress', progress: 18, remaining: null }), goal({ value: 10, aggregate: 'sum' }), km, 'On target so far'],
		[stats({ state: 'noEntries', progress: null }), goal({ aggregate: 'average' }), kg, 'No entries yet this week'],
		// An average in progress, against each comparison, on the track's decimals
		[stats({ state: 'inProgress', progress: 72 }), goal({ value: 72, aggregate: 'average' }), kg, 'On target so far'],
		[stats({ state: 'inProgress', progress: 70.8 }), goal({ value: 72, aggregate: 'average' }), kg, '1.2 kg under so far'],
		[stats({ state: 'inProgress', progress: 80 }), goal({ value: 72, aggregate: 'average' }), kg, 'On target so far'],
		[stats({ state: 'inProgress', progress: 72.6 }), goal({ comparison: 'atMost', value: 72, aggregate: 'average' }), kg, '0.6 kg over so far'],
		[stats({ state: 'inProgress', progress: 60 }), goal({ comparison: 'atMost', value: 72, aggregate: 'average' }), kg, 'On target so far'],
		[stats({ state: 'inProgress', progress: 72 }), goal({ comparison: 'exactly', value: 72, aggregate: 'average' }), kg, 'On target so far'],
		[stats({ state: 'inProgress', progress: 71.9 }), goal({ comparison: 'exactly', value: 72, aggregate: 'average' }), kg, '0.1 kg under so far'],
		[stats({ state: 'inProgress', progress: 72.1 }), goal({ comparison: 'exactly', value: 72, aggregate: 'average' }), kg, '0.1 kg over so far'],
		[stats({ state: 'inProgress', progress: 71.4 }), goal({ comparison: 'between', value: 70, value2: 72, aggregate: 'average' }), kg, 'On target so far'],
		[stats({ state: 'inProgress', progress: 70 }), goal({ comparison: 'between', value: 70, value2: 72, aggregate: 'average' }), kg, 'On target so far'],
		[stats({ state: 'inProgress', progress: 72 }), goal({ comparison: 'between', value: 70, value2: 72, aggregate: 'average' }), kg, 'On target so far'],
		[stats({ state: 'inProgress', progress: 68.8 }), goal({ comparison: 'between', value: 70, value2: 72, aggregate: 'average' }), kg, '1.2 kg under so far'],
		[stats({ state: 'inProgress', progress: 72.6 }), goal({ comparison: 'between', value: 70, value2: 72, aggregate: 'average' }), kg, '0.6 kg over so far'],
		// Rounded to the decimals before comparing: 71.96 shows as 72.0
		[stats({ state: 'inProgress', progress: 71.96 }), goal({ comparison: 'exactly', value: 72, aggregate: 'average' }), kg, 'On target so far'],
		[stats({ state: 'inProgress', progress: 9.6 }), goal({ value: 12, aggregate: 'average' }), km, '2 km under so far'],
		[stats({ state: 'inProgress', progress: 10.4 }), goal({ value: 10, aggregate: 'average' }), km, 'On target so far'],
		[stats({ state: 'inProgress', progress: 2.505 }), goal({ comparison: 'atMost', value: 2.5, aggregate: 'average' }), grams, '0.01 g over so far'],
		[stats({ state: 'inProgress', progress: 4.5 }), goal({ comparison: 'between', value: 5, value2: 6, aggregate: 'average' }), plainNumber, 'On target so far'],
		[stats({ state: 'inProgress', progress: 3.5 }), goal({ comparison: 'between', value: 5, value2: 6, aggregate: 'average' }), plainNumber, '1 under so far'],
		[stats({ state: 'inProgress', progress: null }), goal({ aggregate: 'average' }), kg, ''],
	])('state %#: %s', (s, fields, track, expected) => {
		expect(stateText(s, fields, track, today, L)).toBe(expected)
	})

	it('progress for between and over several months', () => {
		expect(progressText(stats({ progress: 4 }), goal({ comparison: 'between', value: 10, value2: 20, period: { unit: 'month', count: 3 } }), counter, L))
			.toBe('4 of 10 to 20 these 3 months')
		expect(progressText(stats({ progress: 18 }), goal({ value: 100, aggregate: 'sum', period: { unit: 'month', count: 1 } }), km, L))
			.toBe('18 of 100 km this month')
		expect(progressText(stats({ state: 'noEntries', progress: null }), goal({ aggregate: 'average' }), kg, L)).toBe('')
	})
})

describe('N-day goals name the block\'s last day', () => {
	// Monday 7 Dec 2026, in the block Mon 7 to Wed 9 Dec
	const today = '2026-12-07'
	const threeDays: GoalPeriod = { unit: 'day', count: 3 }
	const block = (fields: Partial<GoalStats> = {}) => stats({ period: { from: '2026-12-07', to: '2026-12-09' }, daysLeft: 3, ...fields })

	it('after the progress, or after the state once met', () => {
		expect(goalLineText(goalLineParts(block({ state: 'met', progress: 2, remaining: null }), goal({ value: 2, period: threeDays }), yesNo, today, L)))
			.toBe('At least 2 times per 3 days · Met these 3 days, ending Wednesday')
		expect(goalLineText(goalLineParts(block({ state: 'neededToday', progress: 0, remaining: 2, period: { from: '2026-12-06', to: '2026-12-08' } }), goal({ value: 2, period: threeDays }), yesNo, today, L)))
			.toBe('At least 2 times per 3 days · 0 of 2 these 3 days, ending tomorrow · Needed today')
		expect(goalLineText(goalLineParts(block({ state: 'cantBeMet', progress: 0, remaining: 2, period: { from: '2026-12-05', to: '2026-12-07' } }), goal({ value: 2, period: threeDays }), yesNo, today, L)))
			.toBe('At least 2 times per 3 days · 0 of 2 these 3 days, ending today · Can\'t be met these 3 days')
		expect(goalLineText(goalLineParts(block({ state: 'inProgress', progress: 71.4, remaining: null }), goal({ comparison: 'between', value: 70, value2: 72, aggregate: 'average', period: threeDays }), kg, today, L)))
			.toBe('Between 70.0 and 72.0 kg on average per 3 days · 71.4 kg on average these 3 days, ending Wednesday · On target so far')
	})

	it('not when the state already says by when', () => {
		expect(goalLineText(goalLineParts(block({ progress: 0, remaining: 2 }), goal({ value: 2, period: threeDays }), yesNo, today, L)))
			.toBe('At least 2 times per 3 days · 0 of 2 these 3 days · 2 more by Wednesday')
	})

	it('N weeks and N months too, and never a plain day, week or month', () => {
		expect(stateText(stats({ state: 'met', period: { from: '2026-12-07', to: '2026-12-20' } }), goal({ period: { unit: 'week', count: 2 } }), yesNo, today, L))
			.toBe('Met these 2 weeks')
		expect(goalSummary(stats({ state: 'met', period: { from: '2026-12-07', to: '2026-12-20' } }), goal({ period: { unit: 'week', count: 2 } }), yesNo, today, L))
			.toBe('At least 3 times per 2 weeks · Met these 2 weeks, ending 20 Dec')
		expect(goalSummary(stats({ state: 'met' }), goal(), yesNo, today, L)).toBe('At least 3 times per week · Met this week')
	})

	it('in the widget and the Journal', () => {
		expect(widgetGoalText(block({ state: 'met', progress: 2 }), goal({ value: 2, period: threeDays }), yesNo, today, L))
			.toEqual({ line: 'At least 2 times per 3 days · Met these 3 days, ending Wednesday', label: 'Goal: at least 2 times per 3 days, met these 3 days, ending Wednesday' })
		expect(journalGoalTitle(block({ state: 'neededToday', progress: 0 }), goal({ value: 2, period: threeDays }), yesNo, today, L))
			.toBe('◎ At least 2 times per 3 days · Needed today')
		expect(journalGoalTitle(block({ progress: 0, remaining: 2 }), goal({ value: 2, period: threeDays }), yesNo, today, L))
			.toBe('◎ At least 2 times per 3 days · 2 more by Wednesday')
	})
})

describe('the Journal', () => {
	const today = '2026-12-05'

	it('titles the goal with the target, its sentence and its state', () => {
		expect(journalGoalTitle(stats({ state: 'neededToday' }), goal({ value: 5 }), yesNo, today, L)).toBe('◎ At least 5 times per week · Needed today')
		expect(journalGoalTitle(stats({ progress: 13, remaining: 2 }), goal({ comparison: 'atMost', value: 15 }), counter, today, L)).toBe('◎ At most 15 per week · 2 under the limit')
		expect(journalGoalTitle(stats({ state: 'met', progress: 4 }), goal({ value: 4 }), yesNo, today, L)).toBe('◎ At least 4 times per week · Met this week')
		expect(journalGoalTitle(stats({ state: 'inProgress', progress: 71.4 }), goal({ comparison: 'between', value: 70, value2: 72, aggregate: 'average' }), kg, today, L)).toBe('◎ Between 70.0 and 72.0 kg on average per week · On target so far')
		expect(journalGoalTitle(stats({ state: 'inProgress', progress: 70.8 }), goal({ aggregate: 'average', value: 72 }), kg, today, L)).toBe('◎ At least 72.0 kg on average per week · 1.2 kg under so far')
	})
})

describe('the widget', () => {
	const today = '2026-12-05'

	// The tooltip's line after the target, then the aria-label's words after "Goal: "
	it.each([
		[stats({ state: 'neededToday' }), goal(), yesNo, 'At least 3 times per week · Needed today', 'at least 3 times per week, needed today'],
		[stats({ state: 'met' }), goal(), yesNo, 'At least 3 times per week · Met this week', 'at least 3 times per week, met this week'],
		[stats({ progress: 0, remaining: 16 }), goal({ comparison: 'atMost', value: 16 }), counter, 'At most 16 per week · 16 under the limit', 'at most 16 per week, 16 under the limit'],
		[stats({ period: { from: '2026-12-01', to: '2026-12-31' }, progress: 83, remaining: 17 }), goal({ value: 100, period: { unit: 'month', count: 1 } }), counter, 'At least 100 per month · 17 more by 31 Dec', 'at least 100 per month, 17 more by 31 Dec'],
		[stats({ period: { from: '2026-12-01', to: '2027-02-28' }, progress: 4, remaining: 6 }), goal({ comparison: 'between', value: 10, value2: 20, period: { unit: 'month', count: 3 } }), counter, 'Between 10 and 20 per 3 months · 6 to 16 more by 28 Feb 2027', 'between 10 and 20 per 3 months, 6 to 16 more by 28 Feb 2027'],
		[stats({ state: 'atLimit', progress: 3 }), goal({ comparison: 'exactly', value: 3 }), yesNo, 'Exactly 3 times per week · On target', 'exactly 3 times per week, on target'],
		[stats({ progress: 2, remaining: 1 }), goal(), yesNo, 'At least 3 times per week · 1 more by tomorrow', 'at least 3 times per week, 1 more by tomorrow'],
		[stats({ state: 'cantBeMet' }), goal(), yesNo, 'At least 3 times per week · Can\'t be met this week', 'at least 3 times per week, can\'t be met this week'],
		[stats({ state: 'atLimit', progress: 15 }), goal({ comparison: 'atMost', value: 15 }), counter, 'At most 15 per week · At the limit', 'at most 15 per week, at the limit'],
		[stats({ state: 'overLimit', progress: 16 }), goal({ comparison: 'atMost', value: 15 }), counter, 'At most 15 per week · 1 over the limit', 'at most 15 per week, 1 over the limit'],
		[stats({ state: 'noEntries', progress: null }), goal({ aggregate: 'average' }), kg, 'At least 3.0 kg on average per week · No entries yet this week', 'at least 3.0 kg on average per week, no entries yet this week'],
		[stats({ state: 'inProgress', progress: 71.4 }), goal({ comparison: 'between', value: 70, value2: 72, aggregate: 'average' }), kg, 'Between 70.0 and 72.0 kg on average per week · On target so far', 'between 70.0 and 72.0 kg on average per week, on target so far'],
		[stats({ state: 'inProgress', progress: 72.6 }), goal({ comparison: 'atMost', value: 72, aggregate: 'average' }), kg, 'At most 72.0 kg on average per week · 0.6 kg over so far', 'at most 72.0 kg on average per week, 0.6 kg over so far'],
		[stats({ state: 'inProgress', progress: 70.8 }), goal({ value: 72, aggregate: 'average', period: { unit: 'month', count: 1 } }), kg, 'At least 72.0 kg on average per month · 1.2 kg under so far', 'at least 72.0 kg on average per month, 1.2 kg under so far'],
	])('state %#: %s', (s, fields, track, line, words) => {
		expect(widgetGoalText(s, fields, track, today, L)).toEqual({ line, label: `Goal: ${words}` })
	})
})

describe('dates and periods', () => {
	it('counts days across a DST change', () => {
		expect(daysBetween('2026-10-24', '2026-10-26')).toBe(2)
		expect(daysBetween('2026-03-28', '2026-03-30')).toBe(2)
	})

	it('finds the week start for Sunday, Monday and Saturday starts, across DST', () => {
		// Sunday 25 Oct 2026 is the 25-hour day in Berlin
		expect(weekStartOf('2026-10-27', 1)).toBe('2026-10-26')
		expect(weekStartOf('2026-10-27', 0)).toBe('2026-10-25')
		expect(weekStartOf('2026-10-27', 6)).toBe('2026-10-24')
		expect(weekStartOf('2026-10-25', 1)).toBe('2026-10-19')
		expect(weekStartOf('2026-03-29', 0)).toBe('2026-03-29')
		expect(weekStartOf('2027-01-01', 1)).toBe('2026-12-28')
	})

	it('anchors N weeks and N months on since', () => {
		expect(periodOf('2026-12-03', { unit: 'week', count: 2 }, '2026-11-04', MONDAY)).toEqual({ from: '2026-11-30', to: '2026-12-13' })
		expect(periodOf('2026-12-03', { unit: 'month', count: 3 }, '2026-07-20', MONDAY)).toEqual({ from: '2026-10-01', to: '2026-12-31' })
		expect(periodOf('2027-02-10', { unit: 'month', count: 1 }, '2026-07-20', MONDAY)).toEqual({ from: '2027-02-01', to: '2027-02-28' })
		expect(periodOf('2026-12-03', { unit: 'day', count: 1 }, '2026-07-20', MONDAY)).toEqual({ from: '2026-12-03', to: '2026-12-03' })
	})

	it('counts N days in blocks from since itself, whatever the week start', () => {
		const threeDays: GoalPeriod = { unit: 'day', count: 3 }
		expect(periodOf('2026-12-07', threeDays, '2026-12-07', MONDAY)).toEqual({ from: '2026-12-07', to: '2026-12-09' })
		expect(periodOf('2026-12-10', threeDays, '2026-12-07', MONDAY)).toEqual({ from: '2026-12-10', to: '2026-12-12' })
		expect(periodOf('2026-12-07', threeDays, '2026-12-02', 0)).toEqual({ from: '2026-12-05', to: '2026-12-07' })
		// Across the DST change and the new year
		expect(periodOf('2026-10-26', threeDays, '2026-10-24', MONDAY)).toEqual({ from: '2026-10-24', to: '2026-10-26' })
		expect(periodOf('2027-01-01', { unit: 'day', count: 7 }, '2026-12-30', MONDAY)).toEqual({ from: '2026-12-30', to: '2027-01-05' })
	})

	it('knows when a version has a finished period', () => {
		expect(hasFinishedPeriod(version({ since: '2026-11-30' }), '2026-12-03', MONDAY, null)).toBe(false)
		expect(hasFinishedPeriod(version({ since: '2026-11-29' }), '2026-12-03', MONDAY, null)).toBe(true)
		expect(hasFinishedPeriod(version({ since: '2026-12-03', period: { unit: 'day', count: 1 } }), '2026-12-03', MONDAY, null)).toBe(false)
		expect(hasFinishedPeriod(version({ since: '2026-12-01', period: { unit: 'day', count: 3 } }), '2026-12-03', MONDAY, null)).toBe(false)
		expect(hasFinishedPeriod(version({ since: '2026-12-01', period: { unit: 'day', count: 3 } }), '2026-12-04', MONDAY, null)).toBe(true)
	})
})

describe('the Goal tab', () => {
	it('says since when, and the week start on weekly goals', () => {
		expect(sinceText(version(), MONDAY, L)).toBe('Since 30 Nov 2026 · weeks start Monday')
		expect(sinceText(version(), 0, L)).toBe('Since 30 Nov 2026 · weeks start Sunday')
		expect(sinceText(version({ period: { unit: 'month', count: 1 } }), MONDAY, L)).toBe('Since 30 Nov 2026')
	})

	it('names this period for counts of 2 or more', () => {
		const today = '2026-12-07'
		expect(thisPeriodText({ unit: 'day', count: 3 }, { from: '2026-12-07', to: '2026-12-09' }, today, L)).toBe('This period: Mon 7 to Wed 9 Dec')
		expect(thisPeriodText({ unit: 'week', count: 2 }, { from: '2026-11-30', to: '2026-12-13' }, today, L)).toBe('This period: Mon 30 Nov to Sun 13 Dec')
		expect(thisPeriodText({ unit: 'month', count: 3 }, { from: '2026-10-01', to: '2026-12-31' }, today, L)).toBe('This period: Thu 1 Oct to Thu 31 Dec')
		expect(thisPeriodText(WEEK, { from: '2026-12-07', to: '2026-12-13' }, today, L)).toBe('')
		expect(thisPeriodText({ unit: 'day', count: 3 }, null, today, L)).toBe('')
		expect(periodRangeText('2026-12-30', '2027-01-01', today, L)).toBe('Wed 30 Dec 2026 to Fri 1 Jan 2027')
		expect(periodRangeText('2027-01-04', '2027-01-06', today, L)).toBe('Mon 4 to Wed 6 Jan 2027')
	})

	it('dates and results of earlier goals', () => {
		const old = version({ since: '2026-10-05', until: '2026-11-02' })
		expect(versionDatesText(old, L)).toBe('5 Oct 2026 to 1 Nov 2026')
		expect(versionResultText({ periodsMet: 3, periodsEvaluated: 4 }, WEEK)).toBe('3 of 4 weeks met')
		expect(versionResultText({ periodsMet: 3, periodsEvaluated: 4 }, { unit: 'week', count: 2 })).toBe('3 of 4 periods met')
		expect(versionResultText({ periodsMet: 1, periodsEvaluated: 1 }, WEEK)).toBe('met')
		expect(versionResultText({ periodsMet: 0, periodsEvaluated: 1 }, WEEK)).toBe('missed')
		expect(versionResultText({ periodsMet: 0, periodsEvaluated: 0 }, WEEK)).toBe('not evaluated')
		expect(versionResultText(undefined, WEEK)).toBe('not evaluated')
		expect(deleteVersionText(old, L)).toBe('This will permanently delete this earlier goal and its results (5 Oct 2026 to 1 Nov 2026). Those weeks will have no goal. Your ticks and notes aren\'t affected.')
	})

	it('words the End goal confirm', () => {
		expect(endGoalText('At least 3 times per week', WEEK)).toBe('Goal "At least 3 times per week" ends today. Earlier weeks keep their results; this week isn\'t evaluated.')
		expect(endGoalText('At least 1 time per day', { unit: 'day', count: 1 })).toBe('Goal "At least 1 time per day" ends today. Earlier days keep their results; today isn\'t evaluated.')
		expect(endGoalText('At least 2 times per 3 days', { unit: 'day', count: 3 })).toBe('Goal "At least 2 times per 3 days" ends today. Earlier periods keep their results; these 3 days aren\'t evaluated.')
	})

	it.each([
		['2026-06-03', WEEK, 'The goal is evaluated from the week this date falls in, Monday 1 Jun 2026. Ticks from then on are included, so past weeks get results and a goal streak.'],
		['2026-06-10', { unit: 'month', count: 1 }, 'The goal is evaluated from the month this date falls in, 1 Jun 2026. Ticks from then on are included, so past months get results and a goal streak.'],
		['2026-06-10', { unit: 'day', count: 1 }, 'The goal is evaluated from this day. Ticks from then on are included, so past days get results and a goal streak.'],
		['2026-06-03', { unit: 'week', count: 2 }, 'The goal is evaluated from the 2 weeks starting Monday 1 Jun 2026. Ticks from then on are included, so past periods get results and a goal streak.'],
		['2026-12-02', WEEK, 'The goal is evaluated from this week, Monday 30 Nov 2026.'],
		['2026-12-02', { unit: 'month', count: 1 }, 'The goal is evaluated from this month, 1 Dec 2026.'],
		['2026-12-02', { unit: 'day', count: 1 }, 'The goal is evaluated from today.'],
		['2026-12-02', { unit: 'day', count: 3 }, 'The goal is evaluated in blocks of 3 days, starting Wed 2 Dec 2026.'],
		['2026-11-23', { unit: 'day', count: 3 }, 'The goal is evaluated in blocks of 3 days, starting Mon 23 Nov 2026. Ticks from then on are included, so past days get results and a goal streak.'],
	] as [string, GoalPeriod, string][])('start date hint %#', (date, period, expected) => {
		expect(startDateHint(date, period, '2026-12-02', MONDAY, L)).toBe(expected)
	})

	describe('New goal from this period', () => {
		const today = '2026-12-02'
		const weekly = version({ since: '2026-10-05' })
		const monthly = version({ since: '2026-10-05', period: { unit: 'month', count: 1 } })
		const daily = version({ since: '2026-10-05', period: { unit: 'day', count: 1 } })

		it('labels the option by the new period', () => {
			expect(newGoalOptionLabel(WEEK, WEEK)).toBe('New goal from this week')
			expect(newGoalOptionLabel({ unit: 'month', count: 1 }, WEEK)).toBe('New goal from this month')
			expect(newGoalOptionLabel({ unit: 'day', count: 1 }, WEEK)).toBe('New goal from today')
			expect(newGoalOptionLabel({ unit: 'week', count: 2 }, WEEK)).toBe('New goal from these 2 weeks')
			expect(newGoalOptionLabel({ unit: 'day', count: 3 }, WEEK)).toBe('New goal from today')
		})

		it.each([
			[weekly, WEEK, 'Weeks up to 29 Nov 2026 keep their results. This week, from 30 Nov 2026, is evaluated with the new goal.'],
			[weekly, { unit: 'month', count: 1 }, 'Weeks up to 29 Nov 2026 keep their results. The week from 30 Nov 2026 isn\'t evaluated. December 2026 is evaluated with the new goal, from 1 Dec 2026. The goal streak is reset, as the period changes.'],
			[monthly, WEEK, 'Months up to November 2026 keep their results. December 2026 isn\'t evaluated. The week from 30 Nov 2026 is evaluated with the new goal. The goal streak is reset, as the period changes.'],
			// Today starts the old day: nothing is cut short
			[daily, WEEK, 'Days up to 1 Dec 2026 keep their results. The week from 30 Nov 2026 is evaluated with the new goal. The goal streak is reset, as the period changes.'],
			[daily, { unit: 'day', count: 1 }, 'Days up to 1 Dec 2026 keep their results. Today is evaluated with the new goal.'],
			// The type never counts: a 1-day fixed goal to a 1-day one keeps its goal streak
			[version({ since: '2026-10-05', period: { type: 'fixed', unit: 'day', count: 1 } }), { unit: 'day', count: 1 }, 'Days up to 1 Dec 2026 keep their results. Today is evaluated with the new goal.'],
			[weekly, { unit: 'week', count: 2 }, 'Weeks up to 29 Nov 2026 keep their results. The week from 30 Nov 2026 isn\'t evaluated. The 2 weeks from 30 Nov 2026 are evaluated with the new goal. The goal streak is reset, as the period changes.'],
			[version({ since: '2026-11-16', period: { unit: 'week', count: 2 } }), { unit: 'week', count: 2 }, 'Weeks up to 29 Nov 2026 keep their results. These 2 weeks, from 30 Nov 2026, are evaluated with the new goal.'],
		] as [GoalVersion, GoalPeriod, string][])('variant %#', (old, next, expected) => {
			expect(newGoalOptionText(old, next, today, MONDAY, null, L)).toBe(expected)
		})

		it.each([
			// Blocks 30 Nov to 2 Dec, 3 to 5 Dec, …: on Mon 7 Dec the block from 6 Dec is cut short
			[version({ since: '2026-11-30', period: { unit: 'day', count: 3 } }), { unit: 'day', count: 3 }, 'Days up to 5 Dec 2026 keep their results. The 3 days from 6 Dec 2026 aren\'t evaluated. The 3 days from 7 Dec 2026 are evaluated with the new goal.'],
			// The old block starts today: nothing is cut short
			[version({ since: '2026-12-01', period: { unit: 'day', count: 3 } }), { unit: 'day', count: 3 }, 'Days up to 6 Dec 2026 keep their results. The 3 days from 7 Dec 2026 are evaluated with the new goal.'],
			[version({ since: '2026-11-30', period: { unit: 'day', count: 3 } }), { unit: 'day', count: 1 }, 'Days up to 5 Dec 2026 keep their results. The 3 days from 6 Dec 2026 aren\'t evaluated. Today is evaluated with the new goal. The goal streak is reset, as the period changes.'],
			[version({ since: '2026-11-30', period: { unit: 'day', count: 3 } }), WEEK, 'Days up to 5 Dec 2026 keep their results. The 3 days from 6 Dec 2026 aren\'t evaluated. The week from 7 Dec 2026 is evaluated with the new goal. The goal streak is reset, as the period changes.'],
			// The old week starts today: nothing is cut short
			[version({ since: '2026-11-25' }), { unit: 'day', count: 3 }, 'Weeks up to 6 Dec 2026 keep their results. The 3 days from 7 Dec 2026 are evaluated with the new goal. The goal streak is reset, as the period changes.'],
		] as [GoalVersion, GoalPeriod, string][])('N days %#', (old, next, expected) => {
			expect(newGoalOptionText(old, next, '2026-12-07', MONDAY, null, L)).toBe(expected)
		})
	})
})

describe('the form', () => {
	it('starts at least, every 1 week, with the values empty', () => {
		expect(draftFrom(null, yesNo)).toEqual({ comparison: 'atLeast', value: '', value2: '', unit: 'week', count: '1', aggregate: 'sum', oneDayAggregate: 'average', untilMet: false, options: [] })
		expect(draftFrom(null, kg)).toMatchObject({ value: '', aggregate: 'sum' })
		expect(draftFrom(goal({ comparison: 'between', value: 70, value2: 72.5, aggregate: 'average' }), kg, 'de-DE')).toMatchObject({ value: '70', value2: '72,5', aggregate: 'average' })
	})

	it('reads a valid goal', () => {
		const { fields, errors } = readDraft({ ...draftFrom(null, mood), value: '5', options: [5, 3, 4] }, mood, L)
		expect(errors).toEqual({})
		expect(fields).toEqual(goal({ value: 5, options: [3, 4, 5], period: { type: 'calendar', ...WEEK } }))
		expect(readDraft({ ...draftFrom(null, kg), value: '7', unit: 'day' }, kg, L).fields?.aggregate).toBe('average')
		expect(readDraft({ ...draftFrom(null, counter), value: '3', unit: 'day', count: '1' }, counter, L).fields?.period).toEqual({ type: 'calendar', unit: 'day', count: 1 })
		// N days: counts up to N, a Number's sum or average as chosen
		expect(readDraft({ ...draftFrom(null, yesNo), value: '3', unit: 'day', count: '3' }, yesNo, L).fields).toEqual(goal({ period: { type: 'fixed', unit: 'day', count: 3 } }))
		expect(readDraft({ ...draftFrom(null, km), value: '20', unit: 'day', count: '3' }, km, L).fields?.aggregate).toBe('sum')
		expect(readDraft({ ...draftFrom(null, km), value: '20', unit: 'day', count: '1' }, km, L).fields?.aggregate).toBe('average')
	})

	it.each([
		[yesNo, { value: '8' }, 'value', 'Yes/No and Choice goals take a whole number of days, 0 to 7 per week'],
		[yesNo, { value: '15', count: '2' }, 'value', 'Yes/No and Choice goals take a whole number of days, 0 to 14 per 2 weeks'],
		[yesNo, { value: '0' }, 'value', 'At least starts at 1'],
		[yesNo, { count: '100' }, 'count', 'Periods can be 1 to 99 days, weeks or months'],
		[yesNo, { count: '' }, 'count', 'Periods can be 1 to 99 days, weeks or months'],
		[yesNo, { value: '4', unit: 'day', count: '3' }, 'value', 'Yes/No and Choice goals take a whole number of days, 0 to 3 per 3 days'],
		[yesNo, { value: '2', unit: 'day', count: '1' }, 'value', 'Yes/No and Choice goals take a whole number of days, 0 to 1 per day'],
		[yesNo, { unit: 'day', count: '100' }, 'count', 'Periods can be 1 to 99 days, weeks or months'],
		[counter, { value: '-1' }, 'value', 'Counter goals take a whole number, 0 or more'],
		[counter, { value: '2147483648' }, 'value', 'Counter goals can be at most 2147483647'],
		[counter, { comparison: 'between', value: '4', value2: '' }, 'value2', 'Between needs two values'],
		[counter, { comparison: 'between', value: '4', value2: '4' }, 'value2', 'The first value must be below the second'],
		[kg, { value: 'ten' }, 'value', 'Number tracks take a number, such as 10.4'],
		[kg, { value: '-1' }, 'value', 'This track doesn\'t allow negative values'],
		[kg, { value: '3000000' }, 'value', 'Numbers must be between -2147483.647 and 2147483.647'],
		[mood, { options: [] }, 'options', 'Choice goals need at least one option'],
	] as [Track, Partial<ReturnType<typeof draftFrom>>, string, string][])('refuses %#', (track, change, field, message) => {
		const { fields, errors } = readDraft({ ...draftFrom(null, track), value: '3', options: track.type === 'choice' ? [1] : [], ...change }, track, L)
		expect(fields).toBeNull()
		expect(errors).toEqual({ [field]: message })
	})

	it('a Number may aim at or below 0 when the track allows it', () => {
		expect(readDraft({ ...draftFrom(null, kg), value: '-5' }, { ...kg, allowNegative: true }, L).fields?.value).toBe(-5)
	})

	it.each([
		[yesNo, {}, 'At least … times per week'],
		[yesNo, { value: '8' }, 'At least 8 times per week'],
		[yesNo, { value: '1' }, 'At least 1 time per week'],
		[counter, { comparison: 'atMost', value: '0' }, '0 per week'],
		[kg, { comparison: 'between', aggregate: 'average' }, 'Between … and … kg on average per week'],
		[kg, { comparison: 'between', value: '70', value2: '72.5', aggregate: 'average' }, 'Between 70.0 and 72.5 kg on average per week'],
		[kg, { value: 'ten' }, 'At least ten kg in total per week'],
		[yesNo, { value: '3', count: '' }, 'At least 3 times per … weeks'],
		[yesNo, { value: '3', count: '2' }, 'At least 3 times per 2 weeks'],
		[yesNo, { value: '1', unit: 'day', count: '1' }, 'At least 1 time per day'],
		[yesNo, { value: '1', unit: 'day', count: '' }, 'At least 1 time per … days'],
		[yesNo, { value: '2', unit: 'day', count: '3' }, 'At least 2 times per 3 days'],
		[kg, { value: '70', unit: 'day', count: '1', aggregate: 'sum' }, 'At least 70.0 kg per day'],
		[kg, { value: '70', unit: 'day', count: '2', aggregate: 'sum' }, 'At least 70.0 kg in total per 2 days'],
		[mood, { value: '2', options: [5, 3] }, 'At least 2 times "OK" or "Great" per week'],
	] as [Track, Partial<ReturnType<typeof draftFrom>>, string][])('sentence as typed %#', (track, change, expected) => {
		expect(draftSentence({ ...draftFrom(null, track), ...change }, track, L)).toBe(expected)
	})

	it('waits for the required fields', () => {
		expect(draftMissing(draftFrom(null, yesNo), yesNo)).toBe(true)
		expect(draftMissing({ ...draftFrom(null, yesNo), value: '8' }, yesNo)).toBe(false)
		expect(draftMissing({ ...draftFrom(null, counter), comparison: 'between', value: '2' }, counter)).toBe(true)
		expect(draftMissing({ ...draftFrom(null, mood), value: '2' }, mood)).toBe(true)
		expect(draftMissing({ ...draftFrom(null, mood), value: '2', options: [1] }, mood)).toBe(false)
		// Every isn't required: Save reports it
		expect(draftMissing({ ...draftFrom(null, yesNo), value: '2', count: '' }, yesNo)).toBe(false)
	})

	it('compares periods by type, unit and count, 1 day alike', () => {
		expect(samePeriod({ type: 'calendar', unit: 'day', count: 1 }, { type: 'fixed', unit: 'day', count: 1 })).toBe(true)
		expect(samePeriod({ type: 'fixed', unit: 'day', count: 3 }, { unit: 'day', count: 3 })).toBe(true)
		expect(samePeriod({ type: 'calendar', unit: 'week', count: 1 }, { unit: 'week', count: 1 })).toBe(true)
		expect(samePeriod({ type: 'rolling', unit: 'week', count: 1 }, { type: 'calendar', unit: 'week', count: 1 })).toBe(false)
		expect(samePeriod({ unit: 'day', count: 1 }, { unit: 'day', count: 3 })).toBe(false)
	})

	it('tells an unchanged goal', () => {
		expect(sameGoal(goal({ value: 70.0 }), goal({ value: 70 }), kg)).toBe(true)
		expect(sameGoal(goal(), goal({ value: 4 }), yesNo)).toBe(false)
		expect(sameGoal(goal({ options: [1, 2] }), goal({ options: [1, 2] }), mood)).toBe(true)
		expect(sameGoal(goal(), goal({ period: { unit: 'week', count: 2 } }), yesNo)).toBe(false)
		// A 1-day goal reads alike, calendar or fixed
		expect(sameGoal(goal({ period: { type: 'fixed', unit: 'day', count: 1 } }), goal({ period: { unit: 'day', count: 1 } }), yesNo)).toBe(true)
		expect(sameGoal(goal({ period: { type: 'fixed', unit: 'day', count: 1 } }), goal({ period: { type: 'calendar', unit: 'day', count: 1 } }), yesNo)).toBe(true)
		// A missing type reads as the server's default; another type on the same unit is another period
		expect(sameGoal(goal({ period: { type: 'fixed', unit: 'day', count: 3 } }), goal({ period: { unit: 'day', count: 3 } }), yesNo)).toBe(true)
		expect(sameGoal(goal({ period: { type: 'rolling', unit: 'week', count: 1 } }), goal(), yesNo)).toBe(false)
	})
})

// Goals whose next period starts when the goal is met. 11 Dec 2026 is a
// Friday, 16 Dec a Wednesday. Their texts on Today are in the fixture below.
describe('goals that wait until they\'re met', () => {
	const today = '2026-12-16'
	const TEN: GoalPeriod = { type: 'untilMet', unit: 'day', count: 10 }
	const ONE_WEEK: GoalPeriod = { type: 'untilMet', unit: 'week', count: 1 }
	const open = (from: string, to: string, fields: Partial<GoalStats> = {}) => stats({ period: { from, to }, ...fields })

	it('counts an overdue goal as needing a tick', () => {
		expect(['neededToday', 'overdue'].map(s => isNeededState(s as GoalStats['state']))).toEqual([true, true])
		expect(['onTrack', 'cantBeMet', 'reachedLate', 'met', null].some(s => isNeededState(s as GoalStats['state']))).toBe(false)
		const overdue = open('2026-12-04', '2026-12-13', { state: 'overdue', progress: 0, remaining: 1 })
		expect(daysOverdue(overdue, today)).toBe(3)
		expect(goalLineParts(overdue, goal({ value: 1, period: TEN }), yesNo, today, L).needed).toBe(true)
	})

	it('reads the same in the widget and the Journal', () => {
		const overdue = open('2026-12-04', '2026-12-13', { state: 'overdue', progress: 0, remaining: 1 })
		expect(widgetGoalText(overdue, goal({ value: 1, period: TEN }), yesNo, today, L))
			.toEqual({ line: 'At least 1 time within 10 days · 3 days overdue', label: 'Goal: at least 1 time within 10 days, 3 days overdue' })
		expect(journalGoalTitle(overdue, goal({ value: 1, period: TEN }), yesNo, today, L)).toBe('◎ At least 1 time within 10 days · 3 days overdue')
	})

	it.each([
		['2027-01-28', 1, '2027-02-27'],
		['2027-01-29', 1, '2027-02-28'],
		['2027-01-31', 1, '2027-02-28'],
		['2027-02-01', 1, '2027-02-28'],
		['2027-02-28', 1, '2027-03-31'],
		['2028-01-29', 1, '2028-02-28'],
		['2028-01-30', 1, '2028-02-29'],
		['2028-02-28', 1, '2028-03-27'],
		['2028-02-29', 1, '2028-03-31'],
		['2027-04-30', 1, '2027-05-31'],
		['2027-03-31', 2, '2027-05-31'],
		['2028-02-29', 12, '2029-02-28'],
		['2027-02-28', 12, '2028-02-29'],
		['2026-12-15', 1, '2027-01-14'],
	])('months from %s, %i', (start, count, last) => {
		expect(untilMetExpectedEnd(start, { type: 'untilMet', unit: 'month', count })).toBe(last)
	})

	it('counts days and weeks from the first day, across DST', () => {
		expect(untilMetExpectedEnd('2026-12-11', TEN)).toBe('2026-12-20')
		expect(untilMetExpectedEnd('2026-12-03', { ...ONE_WEEK, count: 2 })).toBe('2026-12-16')
		expect(untilMetExpectedEnd('2026-10-20', TEN)).toBe('2026-10-29')
	})

	it('says this period and since when in the Goal tab, whatever the count', () => {
		expect(sinceText(version({ period: ONE_WEEK }), MONDAY, L)).toBe('Since 30 Nov 2026')
		expect(thisPeriodText(TEN, { from: '2026-12-11', to: '2026-12-20' }, today, L)).toBe('This period: from Fri 11 Dec, expected by Sun 20 Dec')
		expect(thisPeriodText(ONE_WEEK, { from: '2026-12-28', to: '2027-01-03' }, today, L)).toBe('This period: from Mon 28 Dec 2026, expected by Sun 3 Jan 2027')
		expect(versionResultText({ periodsMet: 5, periodsEvaluated: 7 }, ONE_WEEK)).toBe('5 of 7 periods met')
		expect(endGoalText('At least 1 time within 10 days', TEN)).toBe('Goal "At least 1 time within 10 days" ends today. Earlier periods keep their results; this period isn\'t evaluated.')
		expect(deleteVersionText(version({ until: '2026-12-10', period: ONE_WEEK }), L)).toContain('Those periods will have no goal.')
	})

	it('counts periods in Analytics', () => {
		expect(metCardLabel(ONE_WEEK)).toBe('Periods met')
		expect(goalStreakText(run(true, 3), TEN)).toBe('3-period goal streak')
		const waiting = open('2026-12-11', '2026-12-20', { current: { isStreak: true, length: 3, from: '2026-11-09', to: '2026-12-10' } })
		expect(goalRunTooltip(waiting, TEN, ds => ds)).toEqual(['Since 2026-11-09', 'Up to the last period, this period not met yet'])
		// From the start date itself, not its week
		const current = version({ since: '2026-12-03', period: ONE_WEEK })
		expect(periodsMetSince([current], current, MONDAY)).toBe('2026-12-03')
	})

	it.each([
		['2026-12-11', TEN, '2026-12-11', 'The first period starts today and is expected to be met by Sun 20 Dec 2026. Each next period starts the day after the goal is met.'],
		['2026-12-01', TEN, '2026-12-11', 'The first period starts on Tue 1 Dec 2026, expected to be met by Thu 10 Dec 2026. Each next period starts the day after the goal is met. Ticks from then on are included, so past periods get results and a goal streak.'],
		['2027-01-31', { type: 'untilMet', unit: 'month', count: 1 }, '2027-01-31', 'The first period starts today and is expected to be met by Sun 28 Feb 2027. Each next period starts the day after the goal is met.'],
	] as [string, GoalPeriod, string, string][])('start date hint %#', (date, period, now, expected) => {
		expect(startDateHint(date, period, now, MONDAY, L)).toBe(expected)
	})

	it('offers a new goal once the stats have a result, and calls it from today', () => {
		const current = version({ period: TEN })
		const counts = (periodsEvaluated: number) => stats({ versions: [{ id: 41, periodsMet: 0, periodsEvaluated }] })
		expect(hasFinishedPeriod(current, today, MONDAY, counts(0))).toBe(false)
		expect(hasFinishedPeriod(current, today, MONDAY, counts(1))).toBe(true)
		expect(hasFinishedPeriod(current, today, MONDAY, null)).toBe(false)
		expect(newGoalOptionLabel(ONE_WEEK, WEEK)).toBe('New goal from today')
		expect(newGoalOptionLabel(WEEK, ONE_WEEK)).toBe('New goal from today')
	})

	const waits = version({ period: TEN })
	const keeps = 'Periods up to 10 Dec 2026 keep their results.'
	const starts = 'The new goal\'s first period starts today.'
	const reset = 'The goal streak is reset, as the period changes.'
	it.each([
		[waits, TEN, { state: 'overdue' }, `${keeps} The period from 11 Dec 2026 isn't evaluated. ${starts}`],
		[waits, ONE_WEEK, { state: 'onTrack' }, `${keeps} The period from 11 Dec 2026 isn't evaluated. ${starts} ${reset}`],
		[waits, { type: 'fixed', unit: 'day', count: 10 }, { state: 'onTrack' }, `${keeps} The period from 11 Dec 2026 isn't evaluated. ${starts} ${reset}`],
		[waits, TEN, { state: 'met' }, `${keeps} The period from 11 Dec 2026 isn't evaluated, though it was met today. ${starts}`],
		[waits, TEN, { state: 'atLimit' }, `${keeps} The period from 11 Dec 2026 isn't evaluated, though it was met today. ${starts}`],
		[waits, TEN, { state: 'reachedLate' }, `${keeps} The period from 11 Dec 2026 isn't evaluated, though it was reached today. ${starts}`],
		// Past an "exactly" value: reached, not met
		[waits, TEN, { state: 'overLimit' }, `${keeps} The period from 11 Dec 2026 isn't evaluated, though it was reached today. ${starts}`],
		[waits, TEN, { state: 'onTrack', period: { from: today, to: '2026-12-25' } }, `Periods up to 15 Dec 2026 keep their results. ${starts}`],
		// A calendar week counts from its own first day, not from today
		[waits, WEEK, { state: 'onTrack' }, `${keeps} The period from 11 Dec 2026 isn't evaluated. The week from 14 Dec 2026 is evaluated with the new goal. ${reset}`],
		[version(), TEN, {}, `Weeks up to 13 Dec 2026 keep their results. The week from 14 Dec 2026 isn't evaluated. ${starts} ${reset}`],
		[version({ period: { type: 'calendar', unit: 'day', count: 1 } }), { type: 'untilMet', unit: 'day', count: 1 }, {}, `Days up to 15 Dec 2026 keep their results. ${starts} ${reset}`],
	] as [GoalVersion, GoalPeriod, Partial<GoalStats>, string][])('new goal from today %#', (old, next, fields, expected) => {
		expect(newGoalOptionText(old, next, today, MONDAY, open('2026-12-11', '2026-12-20', fields), L)).toBe(expected)
	})

	it('compares as a period of its own, 1 day too', () => {
		expect(samePeriod(TEN, { unit: 'day', count: 10 })).toBe(false)
		expect(samePeriod({ ...TEN, count: 1 }, { type: 'calendar', unit: 'day', count: 1 })).toBe(false)
		expect(samePeriod(TEN, { ...TEN })).toBe(true)
	})

	describe('in the form', () => {
		const waiting = (fields: Partial<ReturnType<typeof draftFrom>> = {}) => ({ ...draftFrom(null, yesNo), value: '3', unit: 'day' as const, count: '10', untilMet: true, ...fields })

		it('always sends the period type', () => {
			expect(readDraft(waiting(), yesNo, L).fields?.period).toEqual(TEN)
			expect(readDraft(waiting({ untilMet: false }), yesNo, L).fields?.period.type).toBe('fixed')
			expect(readDraft(waiting({ untilMet: false, unit: 'month' }), yesNo, L).fields?.period.type).toBe('calendar')
			const stored = goal({ period: TEN })
			expect(readDraft(draftFrom(stored, yesNo), yesNo, L).fields).toEqual(stored)
		})

		it('takes 1 time within a day, whatever was typed', () => {
			expect(readDraft(waiting({ count: '1' }), yesNo, L).fields?.value).toBe(1)
			expect(draftSentence(waiting({ count: '1', value: '' }), yesNo, L)).toBe('At least 1 time within a day')
			expect(draftMissing(waiting({ count: '1', value: '' }), yesNo)).toBe(false)
			// A Counter takes any number
			expect(readDraft(waiting({ count: '1' }), counter, L).fields?.value).toBe(3)
		})

		it.each([
			[yesNo, {}, 'At least 3 times within 10 days'],
			[yesNo, { count: '' }, 'At least 3 times within … days'],
			[km, {}, 'At least 3 km within 10 days'],
			[km, { count: '' }, 'At least 3 km within … days'],
			[km, { count: '1' }, 'At least 3 km within a day'],
		] as [Track, object, string][])('sentence as typed %#', (track, fields, expected) => {
			expect(draftSentence(waiting(fields), track, L)).toBe(expected)
		})

		it.each([
			[yesNo, { comparison: 'atMost' }, { comparison: 'A goal whose next period starts when it\'s met takes at least or exactly' }],
			[km, { aggregate: 'average' }, { aggregate: 'A goal whose next period starts when it\'s met is always in total' }],
			[yesNo, { comparison: 'exactly', value: '0' }, { value: 'A goal whose next period starts when it\'s met needs a value above 0' }],
			[km, { value: '0' }, { value: 'A goal whose next period starts when it\'s met needs a value above 0' }],
			[yesNo, { value: '0' }, { value: 'At least starts at 1' }],
		] as [Track, object, object][])('refuses %#', (track, fields, errors) => {
			expect(readDraft(waiting(fields), track, L)).toEqual({ fields: null, errors })
		})
	})
})

describe('a Number goal per day', () => {
	const daily = { ...draftFrom(null, km), value: '10', unit: 'day' as const, count: '1' }

	it('starts on average and can be in total', () => {
		expect(readDraft(daily, km, L).fields?.aggregate).toBe('average')
		expect(draftSentence(daily, km, L)).toBe('At least 10 km per day')
		expect(readDraft({ ...daily, oneDayAggregate: 'sum' }, km, L).fields?.aggregate).toBe('sum')
		expect(draftSentence({ ...daily, oneDayAggregate: 'sum' }, km, L)).toBe('At least 10 km in total per day')
	})

	it('keeps its own choice apart from longer periods, and a stored total as it is', () => {
		// Typing Every 10 passes through 1
		expect(readDraft({ ...daily, count: '10' }, km, L).fields?.aggregate).toBe('sum')
		const stored = goal({ value: 10, aggregate: 'sum', period: { type: 'calendar', unit: 'day', count: 1 } })
		expect(readDraft(draftFrom(stored, km), km, L).fields).toEqual(stored)
	})
})

// The shared fixture every client's tests read (tests/fixtures/goal-texts.json):
// the web proves it here, so a change to a goal text changes it in the same commit.
describe('the shared goal-text fixture', () => {
	interface FixtureCase {
		name: string
		/** en-GB when missing */
		locale?: string
		today: string
		track: Pick<Track, 'type' | 'unit' | 'decimalPlaces' | 'options'>
		version: GoalVersion
		stats: GoalStats | null
		expect: { sentence?: string, progress?: string, state?: string, streak?: string, line?: string, summary?: string, thisPeriod?: string, dates?: string }
	}
	const fixture = goalTexts as unknown as { cases: FixtureCase[] }

	it.each(fixture.cases.map(c => [c.name, c] as const))('%s', (_, c) => {
		const track: Track = { ...base, ...c.track }
		const want = c.expect
		const locale = c.locale ?? L
		if (want.sentence !== undefined) expect(goalSentence(c.version, track, locale)).toBe(want.sentence)
		if (want.dates !== undefined) expect(versionDatesText(c.version, locale)).toBe(want.dates)
		if (c.stats === null) return
		if (want.thisPeriod !== undefined) expect(thisPeriodText(c.version.period, c.stats.period, c.today, locale)).toBe(want.thisPeriod)
		const parts = goalLineParts(c.stats, c.version, track, c.today, locale)
		if (want.progress !== undefined) expect(parts.progress).toBe(want.progress)
		if (want.state !== undefined) expect(parts.state).toBe(want.state)
		if (want.streak !== undefined) expect(parts.streak).toBe(want.streak)
		if (want.line !== undefined) expect(goalLineText(parts)).toBe(want.line)
		if (want.summary !== undefined) expect(goalSummary(c.stats, c.version, track, c.today, locale)).toBe(want.summary)
	})
})
