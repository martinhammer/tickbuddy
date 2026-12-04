import { describe, expect, it } from 'vitest'
import { goalFilterEmptyTitle, goalFilterKeeps, goalFilterTrackIds } from './goalFilter.ts'
import type { GoalStats, GoalVersion, Track, TrackStats } from './types.ts'

const version = (id: number): GoalVersion => ({ id, goalId: id, comparison: 'atLeast', value: 1, value2: null, aggregate: null, period: { unit: 'day', count: 1 }, options: null, since: '2026-12-01', until: null })

const track = (id: number, goal: GoalVersion | null): Track => ({ id, name: `Track ${id}`, type: 'boolean', sortOrder: id, private: false, archivedAt: null, publicLinkCount: 0, unit: null, decimalPlaces: null, allowNegative: null, options: null, orderedScale: null, goal })

const goalStats = (versionId: number | null, fields: Partial<GoalStats> = {}): GoalStats => ({ goalId: versionId ?? 0, versionId, period: null, progress: null, state: null, remaining: null, daysLeft: null, neededAtDayStart: false, current: null, longestStreak: null, periodsMet: 0, periodsEvaluated: 0, versions: [], ...fields })

const stats = (trackId: number, goals: GoalStats[]): TrackStats => ({ trackId, total: 0, weeklyMean: 0, last7: 0, previous7: 0, peak7: 0, current: null, upToYesterday: false, longestStreak: null, longestBreak: null, firstTick: null, lastTick: null, maxValue: null, minValue: null, goals })

// No goal; a goal ended (no current version); Floss, needed this morning and
// ticked since ("met"); a goal on track, not needed
const plain = track(1, null)
const ended = track(2, null)
const floss = track(3, version(30))
const onTrack = track(4, version(40))
const allStats = [
	stats(1, []),
	stats(2, [goalStats(null)]),
	stats(3, [goalStats(30, { state: 'met', neededAtDayStart: true })]),
	stats(4, [goalStats(40, { state: 'onTrack' })]),
]
const tracks = [plain, ended, floss, onTrack]

describe('the goal filter', () => {
	it('keeps every track on All', () => {
		expect(tracks.every(t => goalFilterKeeps(t, undefined, 'all'))).toBe(true)
		expect(goalFilterTrackIds(tracks, allStats, 'all')).toBeNull()
	})

	it('keeps a current goal on With a goal, not an ended one', () => {
		expect([...goalFilterTrackIds(tracks, allStats, 'withGoal') ?? []]).toEqual([3, 4])
	})

	it('keeps a goal needed as the day began on Needed today, also once met', () => {
		expect([...goalFilterTrackIds(tracks, allStats, 'neededToday') ?? []]).toEqual([3])
		// Without its stats, a goal isn't needed
		expect(goalFilterKeeps(floss, undefined, 'neededToday')).toBe(false)
		// Stats of an older version don't count
		expect(goalFilterKeeps(floss, stats(3, [goalStats(29, { neededAtDayStart: true })]), 'neededToday')).toBe(false)
	})

	it('names the empty state', () => {
		expect(goalFilterEmptyTitle([plain, onTrack], 'neededToday')).toBe('No goals need a tick today')
		expect(goalFilterEmptyTitle([plain, ended], 'neededToday')).toBe('No tracks with goals')
		expect(goalFilterEmptyTitle([plain], 'withGoal')).toBe('No tracks with goals')
	})
})
