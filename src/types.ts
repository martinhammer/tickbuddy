/** One option of a Choice track: its place (the value a day stores) and label. */
export interface TrackOption {
	value: number
	label: string
}

/** A streak (ticked days in a row) or a break (unticked days in a row). */
export interface Run {
	isStreak: boolean
	length: number
	from: string // YYYY-MM-DD, first day of the run
	to: string // YYYY-MM-DD, last day of the run
}

export type GoalComparison = 'atLeast' | 'atMost' | 'exactly' | 'between'
export type GoalAggregate = 'sum' | 'average'
export type PeriodUnit = 'day' | 'week' | 'month'

/**
 * A goal's period: 1 to 99 days, weeks or months. `type` is "calendar"
 * (weeks, months, 1 day), "fixed" (days, 1 day too) or "untilMet" (any unit:
 * each period ends the day the goal is met, and count and unit only say when
 * that is expected). Answers always carry it, and the web always sends it.
 * Periods are compared by type, unit and count, a 1-day fixed one read as
 * calendar (`samePeriod` in goals.ts).
 */
export interface GoalPeriod {
	type?: string
	unit: PeriodUnit
	count: number
}

/** What a goal asks: the fields of a version, as the form edits and the API takes them. */
export interface GoalFields {
	comparison: GoalComparison
	/** Days, a Counter value or a Number's decimal; for between, the lower end. */
	value: number
	/** Between's upper end. */
	value2: number | null
	/** Number only. */
	aggregate: GoalAggregate | null
	period: GoalPeriod
	/** Choice only: the chosen places, ascending. */
	options: number[] | null
}

/** One version of a goal (`GET /api/goals`). */
export interface GoalVersion extends GoalFields {
	id: number
	goalId: number
	/** The first day, YYYY-MM-DD. */
	since: string
	/** The first day it no longer applies; null while current. */
	until: string | null
}

/** A goal: it keeps its id while its versions change. Versions oldest first. */
export interface Goal {
	id: number
	trackId: number
	versions: GoalVersion[]
}

export type GoalState = 'onTrack' | 'neededToday' | 'met' | 'cantBeMet' | 'atLimit' | 'overLimit' | 'noEntries' | 'inProgress' | 'overdue' | 'reachedLate'

/** How a goal stands, from `goals` in `GET /api/stats`; worked out on the server. */
export interface GoalStats {
	goalId: number
	/** The open period's version; null when the goal ended (as are the next six). */
	versionId: number | null
	/** On an "untilMet" goal `to` is the expected last day, before today while overdue. */
	period: { from: string, to: string } | null
	progress: number | null
	state: GoalState | null
	remaining: number | null
	daysLeft: number | null
	/** Whether the goal needed a tick today as the day began, whatever today's tick (the goal filter). */
	neededAtDayStart: boolean
	/** The goal streak or break, in periods. */
	current: Run | null
	longestStreak: Run | null
	periodsMet: number
	periodsEvaluated: number
	versions: { id: number, periodsMet: number, periodsEvaluated: number }[]
}

/**
 * A track. `type` is "boolean", "counter", "number" or "choice"; any other is
 * shown read-only. Each type's settings are null on every other type.
 */
export interface Track {
	id: number
	name: string
	type: string
	sortOrder: number
	private: boolean
	/** The archive date as YYYY-MM-DD, or null while active. */
	archivedAt: string | null
	/** Live public links; 0 for an archived track, whose links are revoked. */
	publicLinkCount: number
	/** Number: the unit shown after the value, "" when none. */
	unit: string | null
	/** Number: 0 to 3. */
	decimalPlaces: number | null
	/** Number: whether a value below 0 can be entered. */
	allowNegative: boolean | null
	/** Choice: the options in place order. */
	options: TrackOption[] | null
	/** Choice: whether the options are a scale, shaded by place. */
	orderedScale: boolean | null
	/** The current goal version, null without one or after End goal. */
	goal: GoalVersion | null
}

export interface Tick {
	id: number
	trackId: number
	date: string
	value: number
}

/**
 * One track's entry in `GET /api/stats`, worked out up to the track's end day:
 * the `today` sent, or an archived track's archive date if earlier.
 */
export interface TrackStats {
	trackId: number
	total: number
	/** Not rounded. */
	weeklyMean: number
	last7: number
	previous7: number
	peak7: number
	/** The last run, null with no ticks. */
	current: Run | null
	/** True when the current run is a streak that ends yesterday because today is still open. */
	upToYesterday: boolean
	longestStreak: Run | null
	longestBreak: Run | null
	firstTick: string | null
	lastTick: string | null
	/**
	 * Highest value over every day from the first tick, an unticked day counting
	 * as 0. Number and ordered Choice: the highest and lowest entry, null without
	 * one; a plain Choice list: always null.
	 */
	maxValue: number | null
	minValue: number | null
	/** Only when asked for with includeRuns. */
	runs?: Run[]
	/** One entry per goal of the track, [] without one. */
	goals: GoalStats[]
}

/** A note on a track's day (`GET /api/notes`); track and date are its key. */
export interface Note {
	trackId: number
	date: string // YYYY-MM-DD
	text: string
}

/** The Journal's two layouts, as Tickdroid's (`JournalLayout.kt`). */
export type JournalLayout = 'daysDown' | 'tracksDown'

/** Which days a click can change, as Tickdroid's (`EditableDays.kt`). */
export type EditableDays = 'activeDay' | 'activeAndPrevious' | 'oneWeek' | 'allDays'

/** `GET /api/preferences`: the toolbar choices, one value per device class. */
/** Which tracks Today and the Journal show: all, those with a current goal, or those whose goal needed a tick today. */
export type GoalFilter = 'all' | 'withGoal' | 'neededToday'

export interface Preferences {
	journalLayoutDesktop: JournalLayout
	journalLayoutMobile: JournalLayout
	showPrivateDesktop: boolean
	showPrivateMobile: boolean
	editableDaysDesktop: EditableDays
	editableDaysMobile: EditableDays
	goalFilterDesktop: GoalFilter
	goalFilterMobile: GoalFilter
	/** Nextcloud's first day of the week (0 Sunday to 6 Saturday), read-only. */
	firstDayOfWeek?: number
}

/** What a public link does: tick its track, or read it. */
export type LinkPermission = 'tick' | 'view'

/** `GET /api/public-links`: a web address that ticks or reads one track. */
export interface PublicLink {
	id: number
	trackId: number
	name: string
	permission: LinkPermission
	allowedDays: EditableDays
	/** The address, token included. Copied, never shown. */
	url: string
	/** Unix seconds, or null until first called. */
	lastUsedAt: number | null
}
