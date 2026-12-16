import { addDays, comingDayName, fmtDate, parseDateStr, userLocale, weekStartOf } from './dates.ts'
import { decimalsOf, formatNumber, fromMilli, parseNumber, roundMilli, toMilli } from './numberValue.ts'
import type {
	GoalAggregate,
	GoalComparison,
	GoalFields,
	GoalPeriod,
	GoalState,
	GoalStats,
	GoalVersion,
	PeriodUnit,
	Run,
	Track,
} from './types.ts'

export { weekStartOf }

// Every word a goal shows, on every screen: the sentence, Today's goal line,
// the widget's tooltip, the Goal tab's hints and the form's checks. Pure, so
// it is tested without a component. Progress, states and goal streaks come
// from the server (`goals` in stats); only the form's hints work out periods
// here (`periodOf`), the web's copy of the server's anchoring, for dates the
// server hasn't seen yet.

/** The server's limits (GoalFields::MAX_PERIOD_COUNT, TickService::MAX_VALUE, NumberValue::MAX_MILLI) */
export const MAX_PERIOD_COUNT = 99
const MAX_COUNTER = 2147483647
const MAX_MILLI = 2147483647

// --- Dates ---

/**
 * Whole days from one YYYY-MM-DD date to another, on UTC calendar days.
 *
 * @param from the first date, YYYY-MM-DD
 * @param to the second date, YYYY-MM-DD
 */
export function daysBetween(from: string, to: string): number {
	const utc = (ds: string) => {
		const [y, m, d] = ds.split('-').map(Number)
		return Date.UTC(y, m - 1, d)
	}
	return Math.round((utc(to) - utc(from)) / 86400000)
}

function monthStart(date: string, months = 0): string {
	const [y, m] = date.split('-').map(Number)
	const index = y * 12 + (m - 1) + months
	return `${String(Math.floor(index / 12)).padStart(4, '0')}-${String(index % 12 + 1).padStart(2, '0')}-01`
}

function monthIndex(date: string): number {
	const [y, m] = date.split('-').map(Number)
	return y * 12 + m - 1
}

/**
 * The period holding a day, for a goal anchored on `since`: the block of N
 * days counted from `since` itself, or of N weeks or months counted from the
 * week or month holding `since`.
 * The web's copy of the server's rule, for the form's hints only. Not for an
 * "untilMet" goal, whose periods follow from its ticks: only the stats know them.
 *
 * @param date the day, YYYY-MM-DD, on or after `since`'s period
 * @param period the goal's period
 * @param since the version's first day
 * @param firstDay 0 (Sunday) to 6
 */
export function periodOf(date: string, period: GoalPeriod, since: string, firstDay: number): { from: string, to: string } {
	if (period.unit === 'day') {
		const k = Math.floor(daysBetween(since, date) / period.count)
		const from = addDays(since, k * period.count)
		return { from, to: addDays(from, period.count - 1) }
	}
	if (period.unit === 'week') {
		const anchor = weekStartOf(since, firstDay)
		const length = 7 * period.count
		const k = Math.floor(daysBetween(anchor, date) / length)
		const from = addDays(anchor, k * length)
		return { from, to: addDays(from, length - 1) }
	}
	const anchor = monthStart(since)
	const k = Math.floor((monthIndex(date) - monthIndex(anchor)) / period.count)
	const from = monthStart(anchor, k * period.count)
	return { from, to: addDays(monthStart(from, period.count), -1) }
}

/**
 * The day an "untilMet" period is expected to be met by: N days, 7 × N days or
 * N months from its first day. Months end the day before the same date, or on
 * the month's last day when the period starts on one or that month has no such
 * date (28 Jan to 27 Feb, 31 Jan to 28 Feb, 28 Feb to 31 Mar): the web's copy
 * of the server's `GoalEvaluator::monthPeriodLastDay`, for the form's hint
 * only. Never `setMonth`, which overflows into the next month.
 *
 * @param start the period's first day, YYYY-MM-DD
 * @param period the goal's period
 */
export function untilMetExpectedEnd(start: string, period: GoalPeriod): string {
	if (period.unit !== 'month') return addDays(start, (period.unit === 'week' ? 7 : 1) * period.count - 1)
	const target = monthStart(start, period.count)
	const targetLast = addDays(monthStart(start, period.count + 1), -1)
	const sameDay = addDays(target, Number(start.slice(8)) - 1)
	const startsOnMonthEnd = start === addDays(monthStart(start, 1), -1)
	return startsOnMonthEnd || sameDay > targetLast ? targetLast : addDays(sameDay, -1)
}

/**
 * A date as the locale writes it, without the comma right after the weekday:
 * "Wed 16 Dec 2026", "Wed Dec 16, 2026". Any other comma stays.
 *
 * @param ds the date as YYYY-MM-DD
 * @param options the parts to show
 * @param locale a BCP 47 tag
 */
function format(ds: string, options: Intl.DateTimeFormatOptions, locale: string): string {
	return new Intl.DateTimeFormat(locale, options).formatToParts(parseDateStr(ds))
		.map((part, i, parts) => parts[i - 1]?.type === 'weekday' ? part.value.replace(/^,/, '') : part.value)
		.join('')
}

/**
 * Whether the locale writes the day before the month: "16 Dec", not "Dec 16".
 *
 * @param locale a BCP 47 tag
 */
function dayBeforeMonth(locale: string): boolean {
	const types = new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'short' }).formatToParts().map(part => part.type)
	return types.indexOf('day') < types.indexOf('month')
}

/**
 * "30 Nov 2026"
 *
 * @param ds the date as YYYY-MM-DD
 * @param locale a BCP 47 tag; the user's locale unless testing
 */
export function shortDate(ds: string, locale: string = userLocale): string {
	return format(ds, { day: 'numeric', month: 'short', year: 'numeric' }, locale)
}

/**
 * "Monday 1 Jun 2026", months abbreviated as everywhere in the Goal tab
 *
 * @param ds the date as YYYY-MM-DD
 * @param locale a BCP 47 tag; the user's locale unless testing
 */
function weekdayDate(ds: string, locale: string): string {
	return format(ds, { weekday: 'long', day: 'numeric', month: 'short', year: 'numeric' }, locale)
}

/**
 * "Mon 7 Dec 2026"
 *
 * @param ds the date as YYYY-MM-DD
 * @param locale a BCP 47 tag
 */
function shortWeekdayDate(ds: string, locale: string): string {
	return format(ds, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' }, locale)
}

/**
 * "November 2026"
 *
 * @param ds the date as YYYY-MM-DD
 * @param locale a BCP 47 tag; the user's locale unless testing
 */
function monthYear(ds: string, locale: string): string {
	return format(ds, { month: 'long', year: 'numeric' }, locale)
}

/**
 * "by tomorrow", "by Sunday", "by 31 Dec" (`comingDayName`).
 *
 * @param last the period's last day, YYYY-MM-DD
 * @param today the local date as YYYY-MM-DD
 * @param locale a BCP 47 tag; the user's locale unless testing
 */
function byDay(last: string, today: string, locale: string): string {
	return `by ${comingDayName(last, today, locale)}`
}

/**
 * "Mon 7 to Wed 9 Dec", "Mon 30 Nov to Wed 2 Dec", "Wed 30 Dec 2026 to Fri 1
 * Jan 2027": a period's first and last day, the year only outside this one.
 * Within one month the first date leaves the month out only where the day comes
 * first: "Mon Dec 7 to Wed Dec 9" in US English. Not `formatRange`, which
 * writes a dash instead of "to".
 *
 * @param from the first day, YYYY-MM-DD
 * @param to the last day, YYYY-MM-DD
 * @param today the local date as YYYY-MM-DD
 * @param locale a BCP 47 tag; the user's locale unless testing
 */
export function periodRangeText(from: string, to: string, today: string, locale: string = userLocale): string {
	const year = today.slice(0, 4)
	const withYear = from.slice(0, 4) !== to.slice(0, 4) || to.slice(0, 4) !== year
	const end: Intl.DateTimeFormatOptions = { weekday: 'short', day: 'numeric', month: 'short' }
	if (withYear) end.year = 'numeric'
	const start: Intl.DateTimeFormatOptions = { weekday: 'short', day: 'numeric' }
	if (from.slice(0, 7) !== to.slice(0, 7) || !dayBeforeMonth(locale)) start.month = 'short'
	if (from.slice(0, 4) !== to.slice(0, 4)) start.year = 'numeric'
	return `${format(from, start, locale)} to ${format(to, end, locale)}`
}

// --- Periods in words ---

/**
 * Whether each period ends the day the goal is met and the next one starts the
 * day after ("When the goal is met"), instead of on a fixed schedule.
 *
 * @param period the goal's period
 */
export function isUntilMet(period: GoalPeriod): boolean {
	return period.type === 'untilMet'
}

/**
 * "day", "week", "month"; "days", "weeks", "months" when plural.
 *
 * @param unit day, week or month
 * @param plural whether more than one
 */
export function periodWord(unit: PeriodUnit, plural: boolean): string {
	return plural ? `${unit}s` : unit
}

/**
 * A goal's periods when there are several: "days", "weeks", "months";
 * "periods" for a count above 1 and for every "untilMet" goal, whose periods
 * have no fixed length.
 *
 * @param period the goal's period
 */
export function periodsWord(period: GoalPeriod): string {
	return period.count > 1 || isUntilMet(period) ? 'periods' : periodWord(period.unit, true)
}

/**
 * "per day", "per week", "per 2 weeks", "per 3 months"; "within a week",
 * "within 10 days" on an "untilMet" goal.
 *
 * @param period the goal's period
 */
export function perPeriod(period: GoalPeriod): string {
	if (isUntilMet(period)) {
		return period.count === 1 ? `within a ${period.unit}` : `within ${period.count} ${period.unit}s`
	}
	return period.count === 1 ? `per ${period.unit}` : `per ${period.count} ${period.unit}s`
}

/**
 * The open period: "today", "this week", "this month", "these 3 days", "these
 * 2 weeks", "these 3 months"; "this period" on an "untilMet" goal.
 *
 * @param period the goal's period
 */
export function periodSpan(period: GoalPeriod): string {
	if (isUntilMet(period)) return 'this period'
	if (period.count > 1) return `these ${period.count} ${period.unit}s`
	return period.unit === 'day' ? 'today' : `this ${period.unit}`
}

/**
 * The open period with its last day, when it isn't a plain day, week or month:
 * "these 3 days, ending Wednesday", "these 2 weeks, ending 13 Dec"; `periodSpan`
 * otherwise, without the period's dates, or on an "untilMet" goal, whose state
 * names the expected day or the days overdue.
 *
 * @param period the goal's period
 * @param stats the goal's entry in the stats
 * @param today the local date as YYYY-MM-DD
 * @param locale a BCP 47 tag
 */
function endingSpan(period: GoalPeriod, stats: GoalStats, today: string, locale: string): string {
	const span = periodSpan(period)
	if (period.count < 2 || isUntilMet(period) || stats.period === null) return span
	return `${span}, ending ${comingDayName(stats.period.to, today, locale)}`
}

/**
 * Analytics' first goal card: "Weeks met", "Days met", "Months met"; "Periods met" above 1 and on an "untilMet" goal.
 *
 * @param period the goal's period
 */
export function metCardLabel(period: GoalPeriod): string {
	return `${capitalise(periodsWord(period))} met`
}

function capitalise(text: string): string {
	return text.charAt(0).toUpperCase() + text.slice(1)
}

function lowerFirst(text: string): string {
	return text.charAt(0).toLowerCase() + text.slice(1)
}

/**
 * A goal streak's or break's length in the period's unit: periods × count; on
 * an "untilMet" goal, whose periods have no fixed length, the periods.
 *
 * @param run a goal streak or break, null without one
 * @param period the goal's period
 */
export function goalRunLength(run: Run, period: GoalPeriod): number {
	return isUntilMet(period) ? run.length : run.length * period.count
}

/**
 * "3-week goal streak", "4-day goal streak", "1-week goal break"; "6-week goal
 * streak" for 3 periods of 2 weeks; "3-period goal streak" on an "untilMet"
 * goal. Empty without one.
 *
 * @param run a goal streak or break, null without one
 * @param period the goal's period
 */
export function goalStreakText(run: Run | null, period: GoalPeriod): string {
	if (!run) return ''
	return `${goalRunLength(run, period)}-${isUntilMet(period) ? 'period' : period.unit} goal ${run.isStreak ? 'streak' : 'break'}`
}

/**
 * The period before the open one: "yesterday", "last week", "last month",
 * "the last 2 weeks"; "the last period" on an "untilMet" goal.
 *
 * @param period the goal's period
 */
export function previousSpan(period: GoalPeriod): string {
	if (isUntilMet(period)) return 'the last period'
	if (period.count > 1) return `the last ${period.count} ${period.unit}s`
	return period.unit === 'day' ? 'yesterday' : `last ${period.unit}`
}

/**
 * Analytics' "Current goal streak" tooltip: "Since <first day of its first
 * period>", and, for a goal streak that runs up to the previous period because
 * the open one isn't met yet, "Up to last week, this week not met yet".
 *
 * @param stats the goal's entry in the stats
 * @param period the current version's period
 * @param fmt how a date is written; the tooltips' `fmtDate` unless testing
 */
export function goalRunTooltip(stats: GoalStats, period: GoalPeriod, fmt: (ds: string) => string = fmtDate): string[] {
	const run = stats.current
	if (!run) return []
	const lines = [`Since ${fmt(run.from)}`]
	if (run.isStreak && stats.state !== 'met' && stats.period !== null && run.to < stats.period.from) {
		lines.push(`Up to ${previousSpan(period)}, ${periodSpan(period)} not met yet`)
	}
	return lines
}

/**
 * The first day "Weeks met" counts from: the first period of the earliest
 * version with the current version's period (`samePeriod`), as the server's
 * counts cover every such version. A version set on Wed 3 Jun counts from Mon
 * 1 Jun; an "untilMet" one counts from its start date itself.
 *
 * @param versions the goal's versions
 * @param current the current version
 * @param firstDay 0 (Sunday) to 6, getFirstDay()
 */
export function periodsMetSince(versions: GoalVersion[], current: GoalVersion, firstDay: number): string {
	const earliest = versions
		.filter(v => samePeriod(v.period, current.period))
		.reduce((first, v) => v.since < first.since ? v : first, current)
	if (isUntilMet(earliest.period)) return earliest.since
	return periodOf(earliest.since, earliest.period, earliest.since, firstDay).from
}

// --- The sentence ---

function isCount(track: Track): boolean {
	return track.type === 'boolean' || track.type === 'choice'
}

/**
 * A goal value as the screens show it: a Number at the track's decimal places,
 * anything else as a whole number, in the user's language.
 *
 * @param value the stored value
 * @param track the goal's track
 * @param locale a BCP 47 tag; the user's locale unless testing
 */
export function goalValueText(value: number, track: Track, locale: string = userLocale): string {
	return formatNumber(value, track.type === 'number' ? decimalsOf(track) : 0, locale)
}

function optionsText(places: number[], track: Track): string {
	if (places.length >= 4) return `one of ${places.length} options`
	const labels = places.map(place => `"${track.options?.find(o => o.value === place)?.label ?? place}"`)
	if (labels.length <= 1) return labels.join('')
	return `${labels.slice(0, -1).join(', ')} or ${labels[labels.length - 1]}`
}

/** A value in the sentence: as shown, and as a number when it is one */
interface SentenceValue { text: string, number: number | null }

/**
 * The goal in one sentence, the same on every screen: comparison, value,
 * "times" or the unit, options, aggregate, per period. "At least 3 times per
 * week", "At most 15 per week", "At least 100 km in total per month",
 * "Between 70.0 and 72.0 kg on average per week", "0 times "Bad" per week". An
 * "untilMet" goal says "within": "Exactly 3 times within 10 days". Its Number
 * goals are always totals, so they leave "in total" out, as a 1-day average
 * leaves out "on average".
 * A Choice option's label is the track's current one.
 *
 * @param fields the goal
 * @param track its track
 * @param locale a BCP 47 tag
 */
export function goalSentence(fields: GoalFields, track: Track, locale: string = userLocale): string {
	const shown = (value: number): SentenceValue => ({ text: goalValueText(value, track, locale), number: value })
	return sentenceOf({
		comparison: fields.comparison,
		value: shown(fields.value),
		value2: fields.value2 === null ? null : shown(fields.value2),
		aggregate: shownAggregate(fields.aggregate, fields.period),
		per: perPeriod(fields.period),
		options: fields.options,
	}, track)
}

/**
 * The aggregate when the sentence names it: not where it can't be anything
 * else ("untilMet", always in total), nor for a 1-day average.
 *
 * @param aggregate the goal's aggregate, null except on a Number
 * @param period the goal's period
 */
function shownAggregate(aggregate: GoalAggregate | null, period: GoalPeriod): GoalAggregate | null {
	if (isUntilMet(period)) return null
	return period.unit === 'day' && period.count === 1 && aggregate === 'average' ? null : aggregate
}

// Shared by the stored goal's sentence and the form's, which may hold gaps
function sentenceOf(goal: {
	comparison: GoalComparison
	value: SentenceValue
	value2: SentenceValue | null
	/** Null when the sentence leaves it out (`shownAggregate`) */
	aggregate: GoalAggregate | null
	per: string
	options: number[] | null
}, track: Track): string {
	const value = goal.value.text
	const amount = goal.comparison === 'between' && goal.value2 !== null
		? `Between ${value} and ${goal.value2.text}`
		// 0 drops the comparison: "at most 0 times" reads as "0 times"
		: goal.value.number === 0 && goal.comparison !== 'atLeast'
			? value
			: `${COMPARISON_WORDS[goal.comparison]} ${value}`
	const parts = [amount]
	if (isCount(track)) {
		parts.push(goal.comparison !== 'between' && goal.value.number === 1 ? 'time' : 'times')
		if (track.type === 'choice' && goal.options && goal.options.length > 0) parts.push(optionsText(goal.options, track))
	} else if (track.type === 'number') {
		if (track.unit) parts.push(track.unit)
		if (goal.aggregate) parts.push(goal.aggregate === 'sum' ? 'in total' : 'on average')
	}
	parts.push(goal.per)
	return parts.join(' ')
}

export const COMPARISON_WORDS: Record<GoalComparison, string> = {
	atLeast: 'At least',
	atMost: 'At most',
	exactly: 'Exactly',
	between: 'Between',
}

// --- How it stands (Today, the widget) ---

/**
 * Whether the goal asks for a tick today, shown in the theme colour with
 * today's square outlined: needed today, or overdue.
 *
 * @param state the goal's state in the stats
 */
export function isNeededState(state: GoalState | null): boolean {
	return state === 'neededToday' || state === 'overdue'
}

/**
 * The days since an "untilMet" period's expected last day: how long it is
 * overdue, or how late it was reached today.
 *
 * @param stats the goal's entry in the stats
 * @param today the local date as YYYY-MM-DD
 */
export function daysOverdue(stats: GoalStats, today: string): number {
	return stats.period === null ? 0 : daysBetween(stats.period.to, today)
}

/**
 * "3 days", "1 day", always in days: never turned into weeks or months.
 *
 * @param days the number of days
 * @param locale a BCP 47 tag
 */
function daysText(days: number, locale: string): string {
	return `${formatNumber(days, 0, locale)} ${days === 1 ? 'day' : 'days'}`
}

/**
 * The goal's lower end, null for "at most"
 *
 * @param version the goal version
 */
function lowerEnd(version: GoalFields): number | null {
	return version.comparison === 'atMost' ? null : version.value
}

/**
 * The goal's upper end, null for "at least"
 *
 * @param version the goal version
 */
function upperEnd(version: GoalFields): number | null {
	if (version.comparison === 'between') return version.value2
	return version.comparison === 'atLeast' ? null : version.value
}

function amountText(value: number, track: Track, locale: string): string {
	const shown = goalValueText(value, track, locale)
	return track.type === 'number' && track.unit ? `${shown} ${track.unit}` : shown
}

/**
 * What's been done so far: "1 of 3 this week", "13 of at most 15 this week",
 * "4 of 10 to 20 these 3 months", "18 of 100 km this month", "71.4 kg on
 * average this week", "1 of 3 this period". Empty once met or reached late,
 * and for an average without entries.
 *
 * @param stats the goal's entry in the stats
 * @param version the goal version
 * @param track the goal's track
 * @param locale a BCP 47 tag; the user's locale unless testing
 * @param span the period in words; `periodSpan` unless it names its last day
 */
export function progressText(stats: GoalStats, version: GoalFields, track: Track, locale: string = userLocale, span: string = periodSpan(version.period)): string {
	if (stats.state === 'met' || stats.state === 'reachedLate' || stats.progress === null) return ''
	if (track.type === 'number' && version.aggregate === 'average') {
		return `${amountText(stats.progress, track, locale)} on average ${span}`
	}
	const done = goalValueText(stats.progress, track, locale)
	const target = version.comparison === 'between' && version.value2 !== null
		? `${goalValueText(version.value, track, locale)} to ${amountText(version.value2, track, locale)}`
		: `${version.comparison === 'atMost' ? 'at most ' : ''}${amountText(version.value, track, locale)}`
	return `${done} of ${target} ${span}`
}

/**
 * The state in words, starting with a capital: "2 more by Sunday", "82 km more
 * by 31 Dec", "6 to 16 more by 28 Feb" (between, below its lower end), "2
 * under the limit", "Needed today" (the only "needed"), "Met this week",
 * "Can't be met this week" ("4 km below target" on a Number goal, which can't
 * be met only once its last day has a value), "On target" (exactly, at its
 * value), "At the limit", "1 over the limit" ("0.4 kg over the limit"), "No
 * entries yet this week"; a Number goal in progress (an average, or "at least"
 * in total on a track allowing negative values) compared with the goal, "On
 * target so far", "1.2 kg under so far", "0.6 kg over so far". An "untilMet"
 * goal has words of its own (`untilMetStateText`).
 *
 * @param stats the goal's entry in the stats
 * @param version the goal version
 * @param track the goal's track
 * @param today the local date as YYYY-MM-DD
 * @param locale a BCP 47 tag; the user's locale unless testing
 * @param span the period in words; `periodSpan` unless it names its last day
 */
export function stateText(stats: GoalStats, version: GoalFields, track: Track, today: string, locale: string = userLocale, span: string = periodSpan(version.period)): string {
	if (isUntilMet(version.period)) {
		const text = untilMetStateText(stats, version, track, today, locale)
		if (text !== null) return text
	}
	switch (stats.state) {
	case 'onTrack': {
		const remaining = stats.remaining ?? 0
		if (!saysBy(stats, version)) return `${amountText(remaining, track, locale)} under the limit`
		const progress = stats.progress ?? 0
		const by = byDay(stats.period?.to ?? today, today, locale)
		// Between: what's left to each end, as "4 of 10 to 20" writes the range
		if (version.comparison === 'between' && version.value2 !== null) {
			const toUpper = fromMilliDiff(version.value2, progress, track)
			return `${goalValueText(remaining, track, locale)} to ${amountText(toUpper, track, locale)} more ${by}`
		}
		return `${amountText(remaining, track, locale)} more ${by}`
	}
	case 'neededToday':
		return 'Needed today'
	case 'met':
		return `Met ${span}`
	case 'cantBeMet': {
		// A Number goal can't be met only once its last day has a value: the final shortfall is known
		const lo = lowerEnd(version)
		if (track.type === 'number' && lo !== null && stats.progress !== null) {
			return `${amountText(fromMilliDiff(lo, stats.progress, track), track, locale)} below target`
		}
		return `Can't be met ${span}`
	}
	case 'atLimit':
		return version.comparison === 'exactly' ? 'On target' : 'At the limit'
	case 'overLimit':
		return overText(stats, version, track, locale)
	case 'noEntries':
		return `No entries yet ${span}`
	case 'inProgress':
		return averageHint(stats.progress, version, track, locale)
	default:
		return ''
	}
}

/**
 * "1 over the limit", "0.4 kg over the limit": the progress past the upper end.
 *
 * @param stats the goal's entry in the stats
 * @param version the goal version
 * @param track the goal's track
 * @param locale a BCP 47 tag
 */
function overText(stats: GoalStats, version: GoalFields, track: Track, locale: string): string {
	const over = stats.progress === null ? 0 : fromMilliDiff(stats.progress, upperEnd(version) ?? 0, track)
	return `${amountText(over, track, locale)} over the limit`
}

/**
 * An "untilMet" goal's states where its words differ, null where they don't
 * ("2 more by Wednesday", "Needed today"): "Can't be met on time" (the period
 * carries on), "3 days overdue", and, on the day the period closes, "Met
 * today", "Reached today, on target", "Reached today, 1 over the limit" or
 * "Reached today, 3 days late" (", 1 over the limit" past an "exactly" value).
 *
 * @param stats the goal's entry in the stats
 * @param version the goal version
 * @param track the goal's track
 * @param today the local date as YYYY-MM-DD
 * @param locale a BCP 47 tag
 */
function untilMetStateText(stats: GoalStats, version: GoalFields, track: Track, today: string, locale: string): string | null {
	switch (stats.state) {
	case 'met':
		return 'Met today'
	case 'cantBeMet':
		return 'Can\'t be met on time'
	case 'overdue':
		return `${daysText(daysOverdue(stats, today), locale)} overdue`
	case 'atLimit':
		return 'Reached today, on target'
	case 'overLimit':
		return `Reached today, ${overText(stats, version, track, locale)}`
	case 'reachedLate': {
		const late = `Reached today, ${daysText(daysOverdue(stats, today), locale)} late`
		const hi = upperEnd(version)
		return hi !== null && stats.progress !== null && stats.progress > hi
			? `${late}, ${overText(stats, version, track, locale)}`
			: late
	}
	default:
		return null
	}
}

/**
 * A Number goal in progress so far against the goal, on thousandths at the track's decimal
 * places: "On target so far", "1.2 kg under so far" (below the value or the
 * lower end), "0.6 kg over so far" (above the value or the upper end).
 *
 * @param progress the average so far
 * @param version the goal version
 * @param track the goal's track
 * @param locale a BCP 47 tag
 */
function averageHint(progress: number | null, version: GoalFields, track: Track, locale: string): string {
	if (progress === null) return ''
	const decimals = track.type === 'number' ? decimalsOf(track) : 0
	const shown = roundMilli(toMilli(progress), decimals)
	const lo = lowerEnd(version)
	const hi = upperEnd(version)
	if (lo !== null && shown < toMilli(lo)) return `${amountText(fromMilli(toMilli(lo) - shown), track, locale)} under so far`
	if (hi !== null && shown > toMilli(hi)) return `${amountText(fromMilli(shown - toMilli(hi)), track, locale)} over so far`
	return 'On target so far'
}

/**
 * Whether the state names the period's last day itself ("2 more by Wednesday"):
 * on track and still below the lower end.
 *
 * @param stats the goal's entry in the stats
 * @param version the goal version
 */
function saysBy(stats: GoalStats, version: GoalFields): boolean {
	const lo = lowerEnd(version)
	return stats.state === 'onTrack' && lo !== null && stats.progress !== null && stats.progress < lo
}

// Differences of Number values on thousandths, so 15.1 - 15 is 0.1, not 0.0999…
function fromMilliDiff(a: number, b: number, track: Track): number {
	return track.type === 'number' ? (toMilli(a) - toMilli(b)) / 1000 : a - b
}

/** Today's goal line, in parts so the row places the icon and colours "Needed today" and "3 days overdue" */
export interface GoalLineParts {
	sentence: string
	progress: string
	state: string
	/** Needed today or overdue, shown in the theme colour (`isNeededState`) */
	needed: boolean
	streak: string
}

/**
 * Today's goal line: sentence · progress · state · goal streak; empty parts
 * left out by the row.
 *
 * @param stats the goal's entry in the stats
 * @param version the goal version
 * @param track the goal's track
 * @param today the local date as YYYY-MM-DD
 * @param locale a BCP 47 tag; the user's locale unless testing
 */
export function goalLineParts(stats: GoalStats, version: GoalFields, track: Track, today: string, locale: string = userLocale): GoalLineParts {
	// The period's last day is named once on the line: after the first span,
	// unless the state already says "by Wednesday"
	const plain = periodSpan(version.period)
	const ending = saysBy(stats, version) ? plain : endingSpan(version.period, stats, today, locale)
	const progress = progressText(stats, version, track, locale, ending)
	return {
		sentence: goalSentence(version, track, locale),
		progress,
		state: stateText(stats, version, track, today, locale, progress === '' ? ending : plain),
		needed: isNeededState(stats.state),
		streak: goalStreakText(stats.current, version.period),
	}
}

/**
 * The parts joined with " · ", for a plain-text title.
 *
 * @param parts the goal line's parts
 */
export function goalLineText(parts: GoalLineParts): string {
	return [parts.sentence, parts.progress, parts.state, parts.streak].filter(p => p !== '').join(' · ')
}

/**
 * The sentence and the state as Today's goal line writes them, joined with
 * " · ": "At least 5 times per week · Needed today", "At most 16 per week · 16
 * under the limit", "Between 70.0 and 72.0 kg on average per week · On target
 * so far". No period is added; a state that has its own keeps it ("Met this
 * week", "No entries yet this week"). The sentence alone when there is no state.
 *
 * @param stats the goal's entry in the stats
 * @param version the goal version
 * @param track the goal's track
 * @param today the local date as YYYY-MM-DD
 * @param locale a BCP 47 tag; the user's locale unless testing
 */
export function goalSummary(stats: GoalStats, version: GoalFields, track: Track, today: string, locale: string = userLocale): string {
	return summaryParts(stats, version, track, today, locale).join(' · ')
}

// The sentence and the state, the state's span naming the period's last day
function summaryParts(stats: GoalStats, version: GoalFields, track: Track, today: string, locale: string): string[] {
	const state = stateText(stats, version, track, today, locale, endingSpan(version.period, stats, today, locale))
	return [goalSentence(version, track, locale), state].filter(p => p !== '')
}

/**
 * The goal's line in a Journal header's title, the target written as text:
 * "◎ At least 5 times per week · Needed today" (`goalSummary`).
 *
 * @param stats the goal's entry in the stats
 * @param version the goal version
 * @param track the goal's track
 * @param today the local date as YYYY-MM-DD
 * @param locale a BCP 47 tag; the user's locale unless testing
 */
export function journalGoalTitle(stats: GoalStats, version: GoalFields, track: Track, today: string, locale: string = userLocale): string {
	return `◎ ${goalSummary(stats, version, track, today, locale)}`
}

/**
 * The widget's goal: `line` for the name's tooltip, after the target icon
 * ("At most 16 per week · 16 under the limit", `goalSummary`), and `label` in
 * words for the link's aria-label, after the name ("Goal: at most 16 per week,
 * 16 under the limit").
 *
 * @param stats the goal's entry in the stats
 * @param version the goal version
 * @param track the goal's track
 * @param today the local date as YYYY-MM-DD
 * @param locale a BCP 47 tag; the user's locale unless testing
 */
export function widgetGoalText(stats: GoalStats, version: GoalFields, track: Track, today: string, locale: string = userLocale): { line: string, label: string } {
	const parts = summaryParts(stats, version, track, today, locale)
	return {
		line: parts.join(' · '),
		label: `Goal: ${parts.map(lowerFirst).join(', ')}`,
	}
}

// --- The Goal tab ---

/**
 * "Since 30 Nov 2026 · weeks start Monday": "weeks start …" only on
 * weekly goals that follow the calendar.
 *
 * @param version the goal version
 * @param firstDay 0 (Sunday) to 6
 * @param locale a BCP 47 tag; the user's locale unless testing
 */
export function sinceText(version: GoalVersion, firstDay: number, locale: string = userLocale): string {
	const since = `Since ${shortDate(version.since, locale)}`
	if (version.period.unit !== 'week' || isUntilMet(version.period)) return since
	// 4 Jan 1970 was a Sunday
	const weekday = format(addDays('1970-01-04', firstDay), { weekday: 'long' }, locale)
	return `${since} · weeks start ${weekday}`
}

/**
 * The Goal tab's "This period: Mon 7 to Wed 9 Dec", for a period of 2 or more
 * days, weeks or months; empty otherwise. An "untilMet" goal always says it,
 * as its dates move: "This period: from Fri 11 Dec, expected by Sun 20 Dec".
 *
 * @param period the goal's period
 * @param current the open period's first and last day, from the stats
 * @param today the local date as YYYY-MM-DD
 * @param locale a BCP 47 tag; the user's locale unless testing
 */
export function thisPeriodText(period: GoalPeriod, current: { from: string, to: string } | null, today: string, locale: string = userLocale): string {
	if (current === null) return ''
	if (isUntilMet(period)) {
		// The year only where periodRangeText shows it
		const day: Intl.DateTimeFormatOptions = { weekday: 'short', day: 'numeric', month: 'short' }
		const crosses = current.from.slice(0, 4) !== current.to.slice(0, 4)
		const from = format(current.from, crosses ? { ...day, year: 'numeric' } : day, locale)
		const to = format(current.to, crosses || current.to.slice(0, 4) !== today.slice(0, 4) ? { ...day, year: 'numeric' } : day, locale)
		return `This period: from ${from}, expected by ${to}`
	}
	if (period.count < 2) return ''
	return `This period: ${periodRangeText(current.from, current.to, today, locale)}`
}

/**
 * "Monday" for "(currently Monday)" in How goals work.
 *
 * @param firstDay 0 (Sunday) to 6 (Saturday), getFirstDay()
 * @param locale a BCP 47 tag; the user's locale unless testing
 */
export function weekdayName(firstDay: number, locale: string = userLocale): string {
	return format(addDays('1970-01-04', firstDay), { weekday: 'long' }, locale)
}

/**
 * An earlier version's dates: "5 Oct 2026 to 1 Nov 2026" (the day before `until`).
 *
 * @param version the goal version
 * @param locale a BCP 47 tag; the user's locale unless testing
 */
export function versionDatesText(version: GoalVersion, locale: string = userLocale): string {
	const last = version.until === null ? null : addDays(version.until, -1)
	return last === null
		? `From ${shortDate(version.since, locale)}`
		: `${shortDate(version.since, locale)} to ${shortDate(last, locale)}`
}

/**
 * An earlier version's result: "3 of 4 weeks met", "met" or "missed" with one
 * evaluated period, "not evaluated" with none; "periods" as `periodsWord` has it.
 *
 * @param counts the version's counts from the stats
 * @param period the goal's period
 */
export function versionResultText(counts: { periodsMet: number, periodsEvaluated: number } | undefined, period: GoalPeriod): string {
	const evaluated = counts?.periodsEvaluated ?? 0
	const met = counts?.periodsMet ?? 0
	if (evaluated === 0) return 'not evaluated'
	if (evaluated === 1) return met === 1 ? 'met' : 'missed'
	return `${met} of ${evaluated} ${periodsWord(period)} met`
}

/**
 * The hint under Start date: where counting really starts, and, on an
 * "untilMet" goal, when the first period is expected to be met.
 *
 * @param date the chosen start, YYYY-MM-DD
 * @param period the goal's period
 * @param today the local date
 * @param firstDay 0 (Sunday) to 6
 * @param locale a BCP 47 tag; the user's locale unless testing
 */
export function startDateHint(date: string, period: GoalPeriod, today: string, firstDay: number, locale: string = userLocale): string {
	if (isUntilMet(period)) {
		const expected = shortWeekdayDate(untilMetExpectedEnd(date, period), locale)
		const next = 'Each next period starts the day after the goal is met.'
		return date === today
			? `The first period starts today and is expected to be met by ${expected}. ${next}`
			: `The first period starts on ${shortWeekdayDate(date, locale)}, expected to be met by ${expected}. ${next} Ticks from then on are included, so past periods get results and a goal streak.`
	}
	const first = periodOf(date, period, date, firstDay)
	const several = period.count > 1
	const ticks = 'Ticks from then on are included, so past'
	if (period.unit === 'day' && several) {
		const blocks = `The goal is evaluated in blocks of ${period.count} days, starting ${shortWeekdayDate(date, locale)}.`
		return date === today ? blocks : `${blocks} ${ticks} days get results and a goal streak.`
	}
	if (date === today) {
		if (period.unit === 'day') return 'The goal is evaluated from today.'
		if (period.unit === 'week') {
			return several
				? `The goal is evaluated from these ${period.count} weeks, starting ${weekdayDate(first.from, locale)}.`
				: `The goal is evaluated from this week, ${weekdayDate(first.from, locale)}.`
		}
		return several
			? `The goal is evaluated from these ${period.count} months, starting ${shortDate(first.from, locale)}.`
			: `The goal is evaluated from this month, ${shortDate(first.from, locale)}.`
	}
	if (period.unit === 'day') {
		return `The goal is evaluated from this day. ${ticks} days get results and a goal streak.`
	}
	if (period.unit === 'week') {
		return several
			? `The goal is evaluated from the ${period.count} weeks starting ${weekdayDate(first.from, locale)}. ${ticks} periods get results and a goal streak.`
			: `The goal is evaluated from the week this date falls in, ${weekdayDate(first.from, locale)}. ${ticks} weeks get results and a goal streak.`
	}
	return several
		? `The goal is evaluated from the ${period.count} months starting ${shortDate(first.from, locale)}. ${ticks} periods get results and a goal streak.`
		: `The goal is evaluated from the month this date falls in, ${shortDate(first.from, locale)}. ${ticks} months get results and a goal streak.`
}

/**
 * "New goal from this week", "… this month", "… these 2 weeks"; "… today" on
 * every day period, whose new blocks start today, and whenever the old or the
 * new goal is "untilMet".
 *
 * @param period the new goal's period
 * @param old the current goal's period
 */
export function newGoalOptionLabel(period: GoalPeriod, old: GoalPeriod): string {
	const today = period.unit === 'day' || isUntilMet(period) || isUntilMet(old)
	return `New goal from ${today ? 'today' : periodSpan(period)}`
}

/**
 * A period's type for comparing periods, as the server's `GoalEvaluator::samePeriod`
 * reads it: a 1-day fixed goal is calendar, a 1-day "untilMet" one stays its
 * own, and a period without a type takes the server's default, fixed from 2
 * days and calendar otherwise.
 *
 * @param period the goal's period
 */
function periodKind(period: GoalPeriod): string {
	if (period.unit === 'day' && period.count === 1 && !isUntilMet(period)) return 'calendar'
	return period.type ?? (period.unit === 'day' ? 'fixed' : 'calendar')
}

/**
 * Whether two periods are the same: type, unit and count (`periodKind`).
 *
 * @param a one period
 * @param b the other period
 */
export function samePeriod(a: GoalPeriod, b: GoalPeriod): boolean {
	return periodKind(a) === periodKind(b) && a.unit === b.unit && a.count === b.count
}

/**
 * "The week from 30 Nov 2026", "December 2026", "Today", "The 3 days from …",
 * "The 2 weeks from …"
 *
 * @param period the goal's period
 * @param from the first date, YYYY-MM-DD
 * @param today the local date as YYYY-MM-DD
 * @param locale a BCP 47 tag; the user's locale unless testing
 */
function periodName(period: GoalPeriod, from: string, today: string, locale: string): string {
	if (period.unit === 'day') {
		if (period.count > 1) return `The ${period.count} days from ${shortDate(from, locale)}`
		return from === today ? 'Today' : shortDate(from, locale)
	}
	if (period.unit === 'week') {
		return period.count === 1 ? `The week from ${shortDate(from, locale)}` : `The ${period.count} weeks from ${shortDate(from, locale)}`
	}
	return period.count === 1 ? monthYear(from, locale) : `The ${period.count} months from ${monthYear(from, locale)}`
}

/**
 * The line under "New goal from this period": which results stay, which
 * period is cut short, which is the new goal's first. From the old version's
 * period holding today and the new goal's first period (from today). An
 * "untilMet" version's open period comes from the stats: only the server knows
 * where it started.
 *
 * @param old the current version
 * @param next the new goal's period
 * @param today the local date
 * @param firstDay 0 (Sunday) to 6
 * @param stats the goal's entry in the stats
 * @param locale a BCP 47 tag; the user's locale unless testing
 */
export function newGoalOptionText(old: GoalVersion, next: GoalPeriod, today: string, firstDay: number, stats: GoalStats | null, locale: string = userLocale): string {
	const newPeriod = isUntilMet(next) ? { from: today } : periodOf(today, next, today, firstDay)
	const reset = samePeriod(old.period, next) ? [] : ['The goal streak is reset, as the period changes.']
	// A new calendar week or month counts from its own first day, so only these start today
	const starts = isUntilMet(next) || newPeriod.from === today
		? 'The new goal\'s first period starts today.'
		: newPeriodText(next, newPeriod.from, today, locale)
	if (isUntilMet(old.period)) {
		const from = stats?.period?.from ?? today
		const parts = [`Periods up to ${shortDate(addDays(from, -1), locale)} keep their results.`]
		if (from < today) {
			const closed = CLOSED_TODAY[stats?.state ?? '']
			parts.push(`The period from ${shortDate(from, locale)} isn't evaluated${closed ? `, though it was ${closed} today` : ''}.`)
		}
		return [...parts, starts, ...reset].join(' ')
	}
	const oldPeriod = periodOf(today, old.period, old.since, firstDay)
	const lastKept = addDays(oldPeriod.from, -1)
	const kept = old.period.unit === 'month'
		? `Months up to ${monthYear(lastKept, locale)}`
		: `${capitalise(periodWord(old.period.unit, true))} up to ${shortDate(lastKept, locale)}`
	const keep = `${kept} keep their results.`
	const continues = samePeriod(old.period, next) && oldPeriod.from === newPeriod.from
	if (continues && next.unit !== 'day') {
		const span = capitalise(periodSpan(next))
		return `${keep} ${span}, from ${shortDate(newPeriod.from, locale)}, ${next.count > 1 ? 'are' : 'is'} evaluated with the new goal.`
	}
	// The old period holding today is cut short, unless it starts today (it then has no day before the change)
	const parts = [keep]
	if (!continues && oldPeriod.from < today) {
		parts.push(`${periodName(old.period, oldPeriod.from, today, locale)} ${old.period.count > 1 ? 'aren\'t' : 'isn\'t'} evaluated.`)
	}
	parts.push(isUntilMet(next) ? starts : newPeriodText(next, newPeriod.from, today, locale))
	return [...parts, ...reset].join(' ')
}

/** The states of an "untilMet" period that closed today, in a word: sure to be met, or only reached */
const CLOSED_TODAY: Record<string, string | undefined> = {
	met: 'met',
	atLimit: 'met',
	overLimit: 'reached',
	reachedLate: 'reached',
}

/**
 * "The week from 30 Nov 2026 is evaluated with the new goal."
 *
 * @param next the new goal's period, not "untilMet"
 * @param from its first period's first day, YYYY-MM-DD
 * @param today the local date as YYYY-MM-DD
 * @param locale a BCP 47 tag
 */
function newPeriodText(next: GoalPeriod, from: string, today: string, locale: string): string {
	const fromText = next.unit === 'month' ? `, from ${shortDate(from, locale)}` : ''
	return `${periodName(next, from, today, locale)} ${next.count > 1 ? 'are' : 'is'} evaluated with the new goal${fromText}.`
}

/**
 * Whether a version has a finished period as of today: its period holding
 * today isn't its first. Only then does Change goal offer "New goal from this
 * period"; before, Save fixes the version. An "untilMet" version's periods
 * follow from its ticks, so there the stats say whether one has a result.
 *
 * @param version the goal version
 * @param today the local date as YYYY-MM-DD
 * @param firstDay 0 (Sunday) to 6 (Saturday), getFirstDay()
 * @param stats the goal's entry in the stats
 */
export function hasFinishedPeriod(version: GoalVersion, today: string, firstDay: number, stats: GoalStats | null): boolean {
	if (isUntilMet(version.period)) {
		return (stats?.versions.find(v => v.id === version.id)?.periodsEvaluated ?? 0) > 0
	}
	return periodOf(today, version.period, version.since, firstDay).from
		> periodOf(version.since, version.period, version.since, firstDay).from
}

/**
 * The End goal confirm's text: 'Goal "At least 3 times per week" ends today.
 * Earlier weeks keep their results; this week isn't evaluated.'
 *
 * @param sentence the goal's sentence
 * @param period the goal's period
 */
export function endGoalText(sentence: string, period: GoalPeriod): string {
	return `Goal "${sentence}" ends today. Earlier ${periodsWord(period)} keep their results; ${periodSpan(period)} ${period.count > 1 && !isUntilMet(period) ? 'aren\'t' : 'isn\'t'} evaluated.`
}

/**
 * The Delete this goal confirm's text, for an earlier version.
 *
 * @param version the goal version
 * @param locale a BCP 47 tag; the user's locale unless testing
 */
export function deleteVersionText(version: GoalVersion, locale: string = userLocale): string {
	return `This will permanently delete this earlier goal and its results (${versionDatesText(version, locale)}). Those ${periodsWord(version.period)} will have no goal. Your ticks and notes aren't affected.`
}

// --- The form ---

/** The form's fields as typed */
export interface GoalDraft {
	comparison: GoalComparison
	value: string
	value2: string
	aggregate: GoalAggregate
	/** Every 1 day on a fixed schedule: its own choice, as it starts as an average */
	oneDayAggregate: GoalAggregate
	unit: PeriodUnit
	count: string
	/** Next period starts: "When the goal is met", else "On a fixed schedule" */
	untilMet: boolean
	options: number[]
}

export type GoalDraftField = 'comparison' | 'aggregate' | 'value' | 'value2' | 'count' | 'options'

/**
 * Whether the form says every 1 day (Every also takes 2 to 99 days).
 *
 * @param draft the form's fields as typed
 */
export function draftIsOneDay(draft: GoalDraft): boolean {
	return draft.unit === 'day' && /^\s*1\s*$/.test(draft.count)
}

/**
 * A Number goal's aggregate as the form shows it: every 1 day on a fixed
 * schedule has its own, so typing "1" on the way to "10" keeps the other.
 *
 * @param draft the form's fields as typed
 */
export function draftAggregate(draft: GoalDraft): GoalAggregate {
	return draftIsOneDay(draft) && !draft.untilMet ? draft.oneDayAggregate : draft.aggregate
}

/**
 * Whether Times can only be 1: a day ticked within a day.
 *
 * @param draft the form's fields as typed
 * @param track the goal's track
 */
export function draftTimesFixed(draft: GoalDraft, track: Track): boolean {
	return draft.untilMet && isCount(track) && draftIsOneDay(draft)
}

/**
 * Times or Value as the form shows it.
 *
 * @param draft the form's fields as typed
 * @param track the goal's track
 */
export function draftValue(draft: GoalDraft, track: Track): string {
	return draftTimesFixed(draft, track) ? '1' : draft.value
}

/** Where the form's sentence has an empty value */
export const SENTENCE_GAP = '…'

/**
 * The form's sentence, as typed: out-of-range values as they are ("At least 8
 * times per week"), a gap for an empty one ("At least … times per week",
 * "Between … and … kg on average per week"), text that isn't a number as typed.
 *
 * @param draft the form's fields as typed
 * @param track the goal's track
 * @param locale a BCP 47 tag; the user's locale unless testing
 */
export function draftSentence(draft: GoalDraft, track: Track, locale: string = userLocale): string {
	const typed = (text: string): SentenceValue => {
		const trimmed = text.trim()
		if (trimmed === '') return { text: SENTENCE_GAP, number: null }
		const number = track.type === 'number'
			? parseNumber(trimmed, locale)
			: /^\d+$/.test(trimmed) ? Number(trimmed) : null
		return typeof number === 'number'
			? { text: goalValueText(number, track, locale), number }
			: { text: trimmed, number: null }
	}
	const count = draft.count.trim()
	const period: GoalPeriod | null = /^\d+$/.test(count)
		? { type: draftPeriodType(draft, Number(count)), unit: draft.unit, count: Number(count) }
		: null
	const per = period
		? perPeriod(period)
		: `${draft.untilMet ? 'within' : 'per'} ${count === '' ? SENTENCE_GAP : count} ${draft.unit}s`
	const aggregate = track.type === 'number' ? draftAggregate(draft) : null
	return sentenceOf({
		comparison: draft.comparison,
		value: typed(draftValue(draft, track)),
		value2: draft.comparison === 'between' ? typed(draft.value2) : null,
		// While Every has no number, only "untilMet" is known to leave it out
		aggregate: period ? shownAggregate(aggregate, period) : draft.untilMet ? null : aggregate,
		per,
		options: track.type === 'choice' ? [...draft.options].sort((a, b) => a - b) : null,
	}, track)
}

/**
 * Whether a field the goal needs is still empty: Times or Value, From and To
 * for between, an option on a Choice. Save waits for them, as New track waits
 * for a name; anything else is checked on Save (`readDraft`).
 *
 * @param draft the form's fields as typed
 * @param track the goal's track
 */
export function draftMissing(draft: GoalDraft, track: Track): boolean {
	return draftValue(draft, track).trim() === ''
		|| (draft.comparison === 'between' && draft.value2.trim() === '')
		|| (track.type === 'choice' && draft.options.length === 0)
}

/**
 * The period type the form asks for, always sent: without one, a Fix would keep
 * the version's own "untilMet" after the form switched to a fixed schedule.
 * Otherwise what the server picks: fixed from 2 days, calendar for the rest.
 *
 * @param draft the form's fields as typed
 * @param count Every, read
 */
function draftPeriodType(draft: GoalDraft, count: number): string {
	if (draft.untilMet) return 'untilMet'
	return draft.unit === 'day' && count > 1 ? 'fixed' : 'calendar'
}

/**
 * The form's period while its Every is valid, for the hints; null otherwise.
 *
 * @param draft the form's fields as typed
 */
export function draftPeriod(draft: GoalDraft): GoalPeriod | null {
	const count = /^\s*\d+\s*$/.test(draft.count) ? Number(draft.count) : NaN
	return count >= 1 && count <= MAX_PERIOD_COUNT ? { type: draftPeriodType(draft, count), unit: draft.unit, count } : null
}

/**
 * The form's starting values: from a version, else At least, every 1 week, In
 * total (On average while every 1 day), on a fixed schedule, no options, and
 * the values empty.
 *
 * @param version the goal version
 * @param track the goal's track
 * @param locale a BCP 47 tag; the user's locale unless testing
 */
export function draftFrom(version: GoalFields | null, track: Track, locale: string = userLocale): GoalDraft {
	if (version) {
		const oneDay = version.period.unit === 'day' && version.period.count === 1
		return {
			comparison: version.comparison,
			value: goalValueTextPlain(version.value, track, locale),
			value2: version.value2 === null ? '' : goalValueTextPlain(version.value2, track, locale),
			aggregate: version.aggregate ?? 'sum',
			oneDayAggregate: oneDay ? version.aggregate ?? 'average' : 'average',
			unit: version.period.unit,
			count: String(version.period.count),
			untilMet: isUntilMet(version.period),
			options: [...(version.options ?? [])],
		}
	}
	return {
		comparison: 'atLeast',
		value: '',
		value2: '',
		aggregate: 'sum',
		oneDayAggregate: 'average',
		unit: 'week',
		count: '1',
		untilMet: false,
		options: [],
	}
}

// A value as typed: no grouping, so it reads back the same
function goalValueTextPlain(value: number, track: Track, locale: string): string {
	if (track.type !== 'number') return String(value)
	return new Intl.NumberFormat(locale, { useGrouping: false, maximumFractionDigits: 3 }).format(value)
}

/**
 * The form read and checked as the server checks it (§6.4 of the spec), with
 * the server's messages: the goal when every field is valid, and a message per
 * wrong field (the first wrong field of each).
 *
 * @param draft the form's fields as typed
 * @param track the goal's track
 * @param locale a BCP 47 tag; the user's locale unless testing
 */
export function readDraft(draft: GoalDraft, track: Track, locale: string = userLocale): { fields: GoalFields | null, errors: Partial<Record<GoalDraftField, string>> } {
	const errors: Partial<Record<GoalDraftField, string>> = {}
	const count = /^\s*\d+\s*$/.test(draft.count) ? Number(draft.count) : NaN
	if (!(count >= 1 && count <= MAX_PERIOD_COUNT)) errors.count = `Periods can be 1 to ${MAX_PERIOD_COUNT} days, weeks or months`
	const period: GoalPeriod = { type: draftPeriodType(draft, errors.count ? 1 : count), unit: draft.unit, count: errors.count ? 1 : count }

	// The form's own rules keep these two from happening; the server checks them too
	if (draft.untilMet && draft.comparison !== 'atLeast' && draft.comparison !== 'exactly') {
		errors.comparison = 'A goal whose next period starts when it\'s met takes at least or exactly'
	}
	const aggregate = track.type === 'number' ? draftAggregate(draft) : null
	if (draft.untilMet && aggregate === 'average') {
		errors.aggregate = 'A goal whose next period starts when it\'s met is always in total'
	}

	if (track.type === 'choice' && draft.options.length === 0) errors.options = 'Choice goals need at least one option'

	// While Every is wrong, its message is the one shown: no limit on the days
	const maxDays = errors.count
		? Infinity
		: period.unit === 'week' ? 7 * period.count : period.unit === 'month' ? 31 * period.count : period.count
	const read = (text: string): { value: number } | { error: string } => {
		if (isCount(track)) {
			const days = /^\s*\d+\s*$/.test(text) ? Number(text) : NaN
			if (!(days >= 0 && days <= maxDays)) {
				const per = period.count === 1 ? period.unit : `${period.count} ${period.unit}s`
				return { error: `Yes/No and Choice goals take a whole number of days, 0 to ${maxDays} per ${per}` }
			}
			return { value: days }
		}
		if (track.type === 'number') {
			const value = parseNumber(text, locale)
			if (value === null || value === 'invalid') return { error: 'Number tracks take a number, such as 10.4' }
			if (Math.abs(toMilli(value)) > MAX_MILLI) return { error: 'Numbers must be between -2147483.647 and 2147483.647' }
			if (value < 0 && !track.allowNegative) return { error: 'This track doesn\'t allow negative values' }
			return { value }
		}
		const number = /^\s*\d+\s*$/.test(text) ? Number(text) : NaN
		if (Number.isNaN(number)) return { error: 'Counter goals take a whole number, 0 or more' }
		if (number > MAX_COUNTER) return { error: `Counter goals can be at most ${MAX_COUNTER}` }
		return { value: number }
	}

	const first = read(draftValue(draft, track))
	let value = 0
	if ('error' in first) {
		errors.value = first.error
	} else {
		value = first.value
		if (draft.comparison === 'atLeast' && track.type !== 'number' && value < 1) errors.value = 'At least starts at 1'
		else if (draft.untilMet && value <= 0) errors.value = 'A goal whose next period starts when it\'s met needs a value above 0'
	}
	let value2: number | null = null
	if (draft.comparison === 'between') {
		if (draft.value2.trim() === '') {
			errors.value2 = 'Between needs two values'
		} else {
			const second = read(draft.value2)
			if ('error' in second) {
				errors.value2 = second.error
			} else {
				value2 = second.value
				if (!errors.value && value >= value2) errors.value2 = 'The first value must be below the second'
			}
		}
	}

	if (Object.keys(errors).length > 0) return { fields: null, errors }
	return {
		fields: {
			comparison: draft.comparison,
			value,
			value2,
			aggregate,
			period,
			options: track.type === 'choice' ? [...draft.options].sort((a, b) => a - b) : null,
		},
		errors,
	}
}

/**
 * Whether two goals ask the same, so an unchanged Change goal closes without a request.
 *
 * @param a one goal
 * @param b the other goal
 * @param track the goal's track
 */
export function sameGoal(a: GoalFields, b: GoalFields, track: Track): boolean {
	const same = (x: number | null, y: number | null) => x === null || y === null
		? x === y
		: track.type === 'number' ? toMilli(x) === toMilli(y) : x === y
	return a.comparison === b.comparison
		&& same(a.value, b.value)
		&& same(a.value2, b.value2)
		&& (track.type !== 'number' || a.aggregate === b.aggregate)
		&& samePeriod(a.period, b.period)
		&& (a.options ?? []).join(',') === (b.options ?? []).join(',')
}
