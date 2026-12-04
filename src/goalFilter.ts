import { MDI_BULLSEYE, MDI_BULLSEYE_ARROW } from './icons.ts'
import type { GoalFilter, Track, TrackStats } from './types.ts'

// The goal filter on Today and the Journal: every track, those with a current
// goal, or those whose goal needed a tick today as the day began. Applied
// after Show private. The tracks it keeps are worked out when the view opens,
// when an option is picked and when the day changes, then held, so ticking a
// needed track never makes it vanish.

/** From least to most restricted, as the menu lists them */
export const GOAL_FILTERS: GoalFilter[] = ['all', 'withGoal', 'neededToday']

export const GOAL_FILTER_LABELS: Record<GoalFilter, string> = {
	all: 'All tracks',
	withGoal: 'With a goal',
	neededToday: 'Needed today',
}

/** The button's icon: the rings for All, the target otherwise (in the theme colour for Needed today) */
export const GOAL_FILTER_ICONS: Record<GoalFilter, string> = {
	all: MDI_BULLSEYE,
	withGoal: MDI_BULLSEYE_ARROW,
	neededToday: MDI_BULLSEYE_ARROW,
}

/**
 * Whether the filter keeps a track: With a goal keeps a current goal
 * (`track.goal`, so an ended one drops out), Needed today one whose goal
 * needed a tick as today began (`neededAtDayStart`), whatever today's tick.
 *
 * @param track the track
 * @param stats its stats as of the real today, if loaded
 * @param filter the goal filter
 */
export function goalFilterKeeps(track: Track, stats: TrackStats | undefined, filter: GoalFilter): boolean {
	if (filter === 'all') return true
	const version = track.goal
	if (!version) return false
	if (filter === 'withGoal') return true
	return stats?.goals?.some(g => g.versionId === version.id && g.neededAtDayStart) ?? false
}

/**
 * The ids the filter keeps, to hold until the next open, pick or new day; null
 * for All, which keeps every track, new ones included.
 *
 * @param tracks the tracks loaded
 * @param stats their stats as of the real today
 * @param filter the goal filter
 */
export function goalFilterTrackIds(tracks: Track[], stats: TrackStats[], filter: GoalFilter): Set<number> | null {
	if (filter === 'all') return null
	const byTrack = new Map(stats.map(s => [s.trackId, s]))
	return new Set(tracks.filter(t => goalFilterKeeps(t, byTrack.get(t.id), filter)).map(t => t.id))
}

/**
 * The empty state when the filter leaves nothing of the tracks Show private
 * shows: "No goals need a tick today" when Needed today is chosen and one of
 * them has a current goal, else "No tracks with goals".
 *
 * @param shown the tracks Show private leaves
 * @param filter the goal filter (not All)
 */
export function goalFilterEmptyTitle(shown: Track[], filter: GoalFilter): string {
	return filter === 'neededToday' && shown.some(t => t.goal !== null)
		? 'No goals need a tick today'
		: 'No tracks with goals'
}
