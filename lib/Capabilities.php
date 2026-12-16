<?php

declare(strict_types=1);

namespace OCA\Tickbuddy;

use OCA\Tickbuddy\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\Capabilities\ICapability;

/**
 * Advertises Tickbuddy to clients through the capabilities endpoint
 * (GET /ocs/v2.php/cloud/capabilities -> data.capabilities.tickbuddy).
 *
 * Mobile clients read this on connect to discover the installed app
 * version and which optional API features the server supports, instead
 * of sniffing behaviour or the app version string.
 *
 * Note: this is a core Nextcloud route, not a Tickbuddy OCS #[ApiRoute],
 * so the return shape is inlined below rather than declared as a named
 * @psalm-type — the openapi-extractor only resolves named types from
 * ResponseDefinitions and would fatal on one declared here.
 *
 * @psalm-suppress UnusedClass
 */
class Capabilities implements ICapability {
	/**
	 * Version of the Tickbuddy client-facing API contract. Bump this when
	 * the API changes in a way clients must react to; the app version
	 * ({@see getCapabilities}) tracks the installed build, this tracks
	 * what a client may assume.
	 */
	public const API_VERSION = 1;

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		private IAppManager $appManager,
	) {
	}

	/**
	 * @return array{
	 *     tickbuddy: array{
	 *         version: string,
	 *         apiVersion: int,
	 *         features: array{
	 *             import: bool,
	 *             export: bool,
	 *             counterTracks: bool,
	 *             privateTracks: bool,
	 *             tickBounds: bool,
	 *             archivedTracks: bool,
	 *             syncDelta: bool,
	 *             counterIncrement: bool,
	 *             booleanSet: bool,
	 *             stats: bool,
	 *             notes: bool,
	 *             statsPeriod: bool,
	 *             notesAppend: bool,
	 *             idempotencyKey: bool,
	 *             trackFilter: bool,
	 *             notesBounds: bool,
	 *             publicLinks: bool,
	 *             numberTracks: bool,
	 *             choiceTracks: bool,
	 *             goals: bool,
	 *             goalsUntilMet: bool,
	 *         },
	 *     },
	 * }
	 */
	public function getCapabilities(): array {
		return [
			'tickbuddy' => [
				'version' => $this->appManager->getAppVersion(Application::APP_ID),
				'apiVersion' => self::API_VERSION,
				'features' => [
					// Import/export of Tickmate .db and Tickbuddy .json.
					'import' => true,
					'export' => true,
					// Track types and per-track privacy flag.
					'counterTracks' => true,
					'privateTracks' => true,
					// GET /api/ticks/bounds — first/last tick date per track.
					// Absent on older servers, where the route 404s; clients
					// fall back to deriving bounds from a wide range fetch.
					'tickBounds' => true,
					// Archive and restore via PUT /api/tracks/{id} `archived`;
					// GET /api/tracks hides archived tracks unless includeArchived=true.
					'archivedTracks' => true,
					// Known gap (see CLAUDE.md): no "changed since" delta
					// endpoint yet. Flip to true here when it lands.
					'syncDelta' => false,
					// POST /api/ticks/increment — atomic signed delta on a counter.
					'counterIncrement' => true,
					// POST /api/ticks/set on yes/no tracks with value true/false.
					// Older servers answer 400 there.
					'booleanSet' => true,
					// GET /api/stats — totals, streaks and highest/lowest per track.
					'stats' => true,
					// Notes on a track's day: GET/DELETE /api/notes, POST /api/notes/set,
					// and `note` on toggle, set and increment. Older servers 404 the
					// routes and silently ignore `note`, so check this before sending one.
					'notes' => true,
					// GET /api/stats takes a period (`from`, `to`). Older servers
					// ignore both and answer all-time stats, so check this first.
					'statsPeriod' => true,
					// POST /api/notes/append and `appendNote` on toggle, set and increment;
					// notes hold up to 500 characters. Older notes builds 404 the route and
					// silently ignore `appendNote`, so check this before appending.
					'notesAppend' => true,
					// The five writes that aren't safe to repeat (POST /api/tracks, toggle,
					// set, increment, POST /api/notes/append) honour `Idempotency-Key`;
					// see mobile_instructions.md. Older servers ignore the header.
					'idempotencyKey' => true,
					// GET /api/ticks and GET /api/notes take `trackId` (one track's rows).
					// Older servers ignore it and answer every track, so check this
					// before relying on the answer holding one track only.
					'trackFilter' => true,
					// GET /api/notes/bounds — first/last note date per track.
					// Absent on older servers, where the route 404s.
					'notesBounds' => true,
					// Public links: GET/POST /api/public-links, PUT/DELETE /api/public-links/{id},
					// `publicLinkCount` on tracks, and the call at /ping/{token}.
					// Older servers 404 the routes.
					'publicLinks' => true,
					// Number tracks (type "number"): a reading per day with a unit and
					// 0 to 3 decimal places, its fields on tracks, `set` on it (null or
					// "" clears a day), and `includeAllTypes` on GET /api/tracks, ticks,
					// notes and stats and on the reorder's answer. Older servers refuse
					// the type on create and know no `includeAllTypes`.
					'numberTracks' => true,
					// Choice tracks (type "choice"): one option of the track's list per
					// day, stored as its place; `options` and `orderedScale` on tracks,
					// `set` on it, `includeAllTypes` as above, and the option rename
					// PUT /api/tracks/{id}/options/{value}, which older servers 404.
					'choiceTracks' => true,
					// Goals: GET/POST /api/goals, POST /api/goals/{id}/versions,
					// PUT/DELETE /api/goals/{id}/versions/{versionId}, DELETE /api/goals/{id};
					// `goal` on tracks, `goals` in stats and `firstDayOfWeek` in
					// preferences. Older servers 404 the routes and leave the fields out.
					'goals' => true,
					// Goals whose next period starts when the goal is met: `period.type`
					// "untilMet" on goal writes and imports, and the states "overdue" and
					// "reachedLate" in stats. Older servers refuse the type (400).
					'goalsUntilMet' => true,
				],
			],
		];
	}
}
