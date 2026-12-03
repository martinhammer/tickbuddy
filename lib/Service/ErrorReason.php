<?php

declare(strict_types=1);

namespace OCA\Tickbuddy\Service;

/**
 * The machine-readable `reason` every Tickbuddy error answer carries next to its
 * `message`. Clients branch on these, so they are API: never rename one once
 * released. Nextcloud's own errors (a disabled app's 404 among them) carry none,
 * which is how clients tell them apart from Tickbuddy's verdict.
 */
final class ErrorReason {
	/** 404: the track doesn't exist or isn't the user's */
	public const TRACK_NOT_FOUND = 'trackNotFound';
	/** 400: a parameter is missing or wrong; `message` says which */
	public const INVALID_VALUE = 'invalidValue';
	/** 400: the endpoint doesn't take this track's type */
	public const WRONG_TRACK_TYPE = 'wrongTrackType';
	/** 400: an import with no file, an upload error, or a file over the size limit */
	public const INVALID_UPLOAD = 'invalidUpload';
	/** 400: the import file was read and refused; nothing imported */
	public const IMPORT_FAILED = 'importFailed';
	/** 403: the user already has the most tracks allowed */
	public const TRACK_LIMIT_REACHED = 'trackLimitReached';
	/** 403: the track already has the most public links allowed */
	public const PUBLIC_LINK_LIMIT_REACHED = 'publicLinkLimitReached';
	/** 403: a public link was called for a day outside its allowed days */
	public const DAY_NOT_ALLOWED = 'dayNotAllowed';
	/** 404: the public link doesn't exist, was revoked, or its owner can't sign in */
	public const PUBLIC_LINK_NOT_FOUND = 'publicLinkNotFound';
	/** 404: the Choice track has no option at this place */
	public const OPTION_NOT_FOUND = 'optionNotFound';
	/** 404: the goal doesn't exist or isn't the user's, or the version isn't the goal's */
	public const GOAL_NOT_FOUND = 'goalNotFound';
	/** 409: the track already has a goal (ended or not) */
	public const GOAL_EXISTS = 'goalExists';
	/** 409: a goal version's dates clash with another version's */
	public const GOAL_DATES_OVERLAP = 'goalDatesOverlap';
	/** 409: other writers kept changing the note while appending */
	public const NOTE_CONFLICT = 'noteConflict';
	/** 409: the database refused a track change */
	public const DATABASE_CONFLICT = 'databaseConflict';
	/** 409: a request with the same Idempotency-Key is still being handled; try again shortly */
	public const REQUEST_IN_PROGRESS = 'requestInProgress';
	/** 422: the Idempotency-Key was already used for another request; nothing written */
	public const IDEMPOTENCY_KEY_REUSED = 'idempotencyKeyReused';
	/** 423: the track is archived (strict clients only) */
	public const ARCHIVED = 'archived';
}
