# Tickbuddy Mobile Integration Guide

Handoff document for building an Android companion app that syncs to the Tickbuddy Nextcloud backend. This file is the single source of truth for the HTTP API, data model, auth, and sync semantics. If anything here contradicts the code, the code wins — re-read `lib/Controller/*.php` and `lib/Service/*.php` and update this doc.

Backend repo: https://github.com/martinhammer/Tickbuddy
Nextcloud compatibility: 33–36
Backend version at time of writing: 1.0.6

> Don't hardcode that version — the app now advertises its version and feature set at runtime through the Nextcloud capabilities endpoint. Read it on connect; see §1 "Capability & version discovery".

---

## 1. Transport, auth, and request conventions

Tickbuddy exposes an **OCS (Open Collaboration Services) API** hosted inside a Nextcloud instance. OCS is a thin Nextcloud convention layered on top of plain HTTP + JSON.

### Base URL

```
{nextcloudBaseUrl}/ocs/v2.php/apps/tickbuddy
```

Example: `https://cloud.example.com/ocs/v2.php/apps/tickbuddy/api/tracks`

The user must supply their Nextcloud server URL — it is not discoverable. Accept it as a configuration field, validate scheme is `https://` (allow `http://` only with a toggle for self-hosted dev), strip trailing slashes.

### Authentication

Use **HTTP Basic Auth** with a Nextcloud **app password** (NOT the user's login password).

1. Direct users to `Settings → Security → Devices & sessions → Create new app password` on their Nextcloud instance.
2. They copy the generated token and paste it (or scan a QR) into the app, along with their login name.
3. Store credentials in Android's `EncryptedSharedPreferences` or the Keystore-backed `MasterKey` API. Never log them.
4. Send on every request: `Authorization: Basic base64(login:app-password)`.

App passwords can be revoked per-device without affecting the user's main password. If a request returns `401`, treat credentials as invalid and prompt re-entry.

> There is also a "Login Flow v2" poll-based flow (`/index.php/login/v2`) if you want to avoid having users paste tokens — recommended for production UX. See [Nextcloud login flow docs](https://docs.nextcloud.com/server/latest/developer_manual/client_apis/LoginFlow/index.html). Out of scope for this doc, but worth implementing.

### Required headers

Every request MUST include:

| Header | Value | Purpose |
|---|---|---|
| `OCS-APIRequest` | `true` | Required by Nextcloud for any signed-in OCS call. Missing it → 404 or HTML error page. (The public link call, §3 Public links, needs none of these headers.) |
| `Accept` | `application/json` | Forces JSON response envelope. |
| `Authorization` | `Basic …` | See above. |

Recommended on every request to `/ocs/v2.php/apps/tickbuddy/api/…`, reads included:

| Header | Value | Purpose |
|---|---|---|
| `Prefer` | `handling=strict` | RFC 7240. A write to an archived track is refused with `423` instead of a quiet `200` that changes nothing (see Read-only tracks below). A server that honours it answers with `Preference-Applied: handling=strict` on every response; an older server, or a proxy that strips the header, doesn't, and then the old answers apply. |

On the five writes that aren't safe to repeat, when you may retry them (requires `features.idempotencyKey`):

| Header | Value | Purpose |
|---|---|---|
| `Idempotency-Key` | `"<a new UUID>"` | A retry with the same key and the same parameters is answered as the first request was, instead of the write happening twice. See Retrying writes safely below. |

For `POST`/`PUT` requests sending form data, also set `Content-Type: application/x-www-form-urlencoded`. The backend reads params via `$this->request->getParam(...)`, which works with form-encoded bodies AND JSON bodies (Nextcloud merges both into the same param bag). Prefer form-encoded — it's what the existing web frontend uses and is well tested.

### OCS response envelope

Every OCS response is wrapped. A successful `GET /api/tracks` returns:

```json
{
  "ocs": {
    "meta": {
      "status": "ok",
      "statuscode": 200,
      "message": "OK"
    },
    "data": [ /* actual payload */ ]
  }
}
```

Your HTTP client should unwrap `response.ocs.data` before handing it to the rest of the app. Error responses have the same envelope with `status: "failure"` and `statuscode` matching the HTTP status.

Every error answer of Tickbuddy's own carries `{message, reason}` in `ocs.data`: `message` is text for people (show it, never parse it), `reason` is for code:

```json
{"message": "Track not found", "reason": "trackNotFound"}
```

| Status | `reason` | When |
|---|---|---|
| 404 | `trackNotFound` | the track doesn't exist or isn't yours |
| 400 | `invalidValue` | a parameter is missing or wrong (value, delta, date, note, name, archive date, track type on create, empty `trackIds`, import mode); `message` says which |
| 400 | `wrongTrackType` | the endpoint doesn't take this track's type (`toggle` on a counter, `increment` on a yes/no track) |
| 400 | `invalidUpload` | an import with no file, an upload error, or a file over 20 MB |
| 400 | `importFailed` | the import file was read and refused; nothing imported |
| 403 | `trackLimitReached` | 99 tracks already |
| 403 | `publicLinkLimitReached` | the track already has 99 public links |
| 403 | `dayNotAllowed` | a public link was called for a day outside its allowed days |
| 404 | `publicLinkNotFound` | the public link doesn't exist, was revoked, or its owner can't sign in (also an unknown link id on `/api/public-links/{id}`) |
| 409 | `noteConflict` | other writers kept changing the note while appending |
| 409 | `databaseConflict` | the database refused a track change (in practice a `sortOrder` another track holds): `The tracks changed while saving; try again` |
| 409 | `requestInProgress` | a request with the same `Idempotency-Key` is still being handled; try again shortly |
| 422 | `idempotencyKeyReused` | the `Idempotency-Key` was already used for another request; nothing written |
| 423 | `archived` | the track is archived (only with `Prefer: handling=strict`) |

- **Accept unknown values.** Treat a `reason` you don't know like a `message`-only error; values are added without a capability flag. Values are never renamed.
- **No `reason` means it isn't Tickbuddy's verdict.** Nextcloud answers some errors itself: a disabled app's `404` (during an upgrade, for example), `503` in maintenance mode, `401`, the bare `400` for a parameter it can't convert, a `500`. Treat those as temporary: don't drop a queued write on a `404` or `400` without a `reason`. To tell, check that `reason` is a non-empty string, not its value. An older server sends no `reason` at all.

HTTP status codes used by the backend:

| Code | Meaning |
|---|---|
| 200 | OK (reads, most writes) |
| 201 | Created (new track) |
| 204 | No Content (delete) |
| 400 | Bad input (invalid type/name, missing required param, wrong mode, file too large) |
| 401 | Unauthenticated |
| 403 | Track limit reached |
| 404 | Track not found |
| 409 | DB constraint conflict (e.g. duplicate on reorder), a note append that kept losing to other writers, or a request with the same `Idempotency-Key` still being handled |
| 422 | An `Idempotency-Key` reused for another request |
| 423 | The track is archived (only with `Prefer: handling=strict`, see below) |

### Read-only tracks (423)

With `Prefer: handling=strict`, every change to an archived track **except deleting and restoring it** answers `423 Locked` and changes nothing: `toggle`, `set`, `increment` (also with `note`/`appendNote`), `notes/set`, `notes/append`, `DELETE /api/notes`, `PUT /api/tracks/{id}` with `name`, `private`, `sortOrder` or `archived=true`, and a `reorder` listing the track. The body:

```json
{"message": "Exercise is archived, so nothing was changed", "reason": "archived"}
```

- A write that wouldn't change anything (the same name, `set` to the stored value, an empty append, deleting a note that isn't there) is refused all the same.
- `404` and every `400` check come first, so a malformed request still says so on an archived track.
- `reason` is `archived` today; a later kind of read-only track will bring another value (see above: accept unknown ones). Drop the write, show the message, and pull the tracks again.
- `423` means read-only only on `/ocs/v2.php/apps/tickbuddy/api/…`. On `/ocs/v1.php` it arrives as HTTP 200 with `statuscode: 423`, like every other error there; use v2.
- Without the header, ticks and notes on an archived track keep their quiet `200`/`204` with the stored state, and the track changes above are quietly ignored (`200` with the unchanged track). That will end after a deprecation period, when every client gets `423`.

### Retrying writes safely

> Requires `features.idempotencyKey` (§1). An older server ignores the header, so a retried write may happen twice there.

Five writes aren't safe to repeat: if the server did the write and the answer was lost, a plain retry does it again.

| Write | What a plain retry does |
|---|---|
| `POST /api/tracks` | makes a second track |
| `POST /api/ticks/toggle` | flips the day back |
| `POST /api/ticks/increment` | counts twice |
| `POST /api/notes/append` | with `allowDuplicate`, adds the line twice |
| `POST /api/ticks/set` | safe on its own, but not with `appendNote` and `allowDuplicateNote` |

All five take the `Idempotency-Key` header ([draft-ietf-httpapi-idempotency-key-header](https://datatracker.ietf.org/doc/html/draft-ietf-httpapi-idempotency-key-header)). Without it they work as before; every other endpoint ignores it.

- **The key** is a new UUID (RFC 9562, any version; v4 is fine) for each write, sent as a Structured Fields string, so in double quotes: `Idempotency-Key: "8e03978e-40d5-43e8-bc93-6894a57f9324"`. The server also accepts it without the quotes, and compares it without case. Anything else answers `400` `invalidValue` `Idempotency-Key must be a UUID`, nothing written.
- **Keep the key with the queued write** until the server answers, and on every retry send the same key with exactly the same parameters (the same endpoint, and every parameter the same, including ones you send with their default value).
- **A repeat** gets the first request's answer, status and body, and changes nothing. That holds for an error too: a repeat of a request that got `423` or `409` `noteConflict` gets that answer again. The answer is the one the first request got, even if the day has changed since.
- **`422` `idempotencyKeyReused`**: the key was used for a request with other parameters, or on another endpoint. Nothing written. A client bug: don't retry with that key.
- **`409` `requestInProgress`**: the first request with this key is still being handled. Try again shortly with the same key. If the first request died on the server (a crash between doing the write and storing the answer), the key is released after 5 minutes and the next retry is handled as new, so in that one case the write may happen twice.
- **Keys are kept for 30 days**, then forgotten. A retry after that is handled as a new request: a write whose answer was lost more than 30 days ago may happen twice.
- Keys are per user: another account's key never collides with yours.

### CSRF

Not applicable for API clients authenticating with Basic auth — Nextcloud exempts Basic-authenticated OCS requests from CSRF. Don't send any CSRF token.

### Capability & version discovery

Tickbuddy registers a Nextcloud **capability**, so the client can discover the installed app version and which optional API features the server supports — without version-sniffing or probing endpoints.

**Important: this endpoint is NOT under the Tickbuddy base URL.** It's a core Nextcloud endpoint:

```
GET {nextcloudBaseUrl}/ocs/v2.php/cloud/capabilities
```

Same headers as every other call (`OCS-APIRequest: true`, `Accept: application/json`, Basic auth). Unwrap the usual OCS envelope, then read `data.capabilities.tickbuddy`:

```json
{
  "version": "1.0.6",
  "apiVersion": 1,
  "features": {
    "import": true,
    "export": true,
    "counterTracks": true,
    "privateTracks": true,
    "tickBounds": true,
    "archivedTracks": true,
    "syncDelta": false,
    "counterIncrement": true,
    "booleanSet": true,
    "stats": true,
    "notes": true,
    "statsPeriod": true,
    "notesAppend": true,
    "idempotencyKey": true,
    "trackFilter": true,
    "notesBounds": true,
    "publicLinks": true,
    "numberTracks": true,
    "choiceTracks": true,
    "goals": true,
    "goalsUntilMet": true
  }
}
```

- **`version`** — the installed app version string (from `info.xml`). Show it in an "About" / server-info screen.
- **`apiVersion`** — an integer contract version for the client-facing API. Bumped on a breaking change. Branch on this, not on `version`, when you need to gate behavior.
- **`features`** — capability flags. Treat every flag as **optional and possibly absent**: if the whole `tickbuddy` key is missing, the app isn't installed on that server (fail the connection with a clear message). If a specific flag is missing, assume `false`. Four flags gate optional behaviour: `tickBounds` (`GET /api/ticks/bounds` exists — see §3; absent on older servers, where that route 404s), `archivedTracks` (tracks can be archived and restored — see §3 `PUT /api/tracks/{id}`; an older server silently ignores the `archived` field and answers 200 without archiving, so **don't offer archive or restore without this flag**), `counterIncrement` (`POST /api/ticks/increment` exists — see §3 and §4), `booleanSet` (`POST /api/ticks/set` also takes yes/no tracks — see §3; an older server answers `400` there), `stats` (`GET /api/stats` exists — see §3; absent on older servers, where that route 404s), `notes` (notes on a track's day — see §3 Notes; an older server 404s the `/api/notes` routes and **silently ignores `note` on tick calls**, so never send one without this flag), `statsPeriod` (`GET /api/stats` takes `from` and `to` — see §3 Stats; an older server ignores both and answers all-time stats as if they were the period's, so **never send them without this flag**), `notesAppend` (`POST /api/notes/append` and `appendNote` on tick calls exist, and notes hold up to 500 characters — see §3 Notes; an older notes build 404s the route and **silently ignores `appendNote`**, so never send one without this flag), `idempotencyKey` (`POST /api/tracks`, `toggle`, `set`, `increment` and `POST /api/notes/append` honour `Idempotency-Key` — see Retrying writes safely above; an older server ignores the header, so **a retried increment can count twice there**), `trackFilter` (`GET /api/ticks` and `GET /api/notes` take `trackId` — see §3; an older server ignores it and answers every track, so **never assume the answer holds only the track asked for without this flag**), `notesBounds` (`GET /api/notes/bounds` exists — see §3 Notes; absent on older servers, where that route 404s), `publicLinks` (the `/api/public-links` endpoints, `publicLinkCount` on tracks, and the call — see §3 Public links; older servers 404 the routes), `numberTracks` and `choiceTracks` (the two track types, their fields, `set` on them, `includeAllTypes` on the reads, and for Choice `PUT /api/tracks/{id}/options/{value}` — see §2 Track; an older server refuses the types on create and ignores `includeAllTypes`), `goals` (the `/api/goals` endpoints, `goal` on tracks, `goals` in stats and `firstDayOfWeek` in preferences — see §3 Goals; an older server 404s the routes and leaves the fields out), `goalsUntilMet` (goals whose next period starts when the goal is met: `period.type` `"untilMet"` on goal writes and imports, and the states `overdue` and `reachedLate` in stats — see §3 Goals; an older server refuses the type with `400`, so **don't offer the setting without this flag**), plus `syncDelta`, which will flip to `true` in a future backend (see §4): a "changed since X" delta endpoint exists. Gate those code paths on the flags so the app lights them up automatically when the server is upgraded — no client release required.

Recommended usage: fetch capabilities once right after credential validation and cache it (refresh on app update or daily). A present `data.capabilities.tickbuddy` also doubles as a clean "is Tickbuddy installed here?" check during onboarding.

---

## 2. Data model

Two per-user tables, both scoped by `user_id` on the server side (you never send `user_id` — it's inferred from auth).

### Track

```
id          int        server-assigned
name        string     1..? chars, trimmed, non-empty
type        enum       "boolean" | "counter" | "number" | "choice"    (immutable after create; more may come)
sortOrder   int        client-influenced display order
private     bool       hides from default views; export must opt-in
archivedAt  string?    "YYYY-MM-DD" the track was archived on; null while active
publicLinkCount int    live public links (features.publicLinks; absent on older servers); 0 when archived
unit        string?    number only: the unit shown after the value, "" when none; null on other types
decimalPlaces int?     number only: 0..3, the decimals shown and kept on entry; null on other types
allowNegative bool?    number only: whether a value below 0 can be entered; null on other types
options     list?      choice only: [{"value": 1, "label": "Excited"}, …] in place order; null on other types
orderedScale bool?     choice only: whether the options are a scale (shaded by place); null on other types
goal        object?    the current goal version (features.goals; absent on older servers), see §3 Goals; null without one
```

- **Number and Choice** (`features.numberTracks`, `features.choiceTracks`). `GET /api/tracks`, `/api/ticks`, `/api/notes`, `/api/stats` and the reorder's answer **leave them out unless you send `includeAllTypes=true`**, so a client that predates them never meets them. Send it only once your client can show them (read-only with "update required" is fine), and on stats too. `trackId` answers its track whatever its type, without the flag. `bounds` and the export always cover every track.
- **A type your client doesn't know** must be shown read-only, never as a counter: more types may come, each behind its own flag.

- **Max 99 tracks per user.** Creating the 100th returns `403` with `{message: "Maximum of 99 tracks reached"}`.
- **Track `type` is immutable.** `PUT /api/tracks/{id}` silently ignores any `type` field. If a user wants a different type, they must delete and recreate.
- **Deleting a track cascades**: all its ticks, notes, public links and goals are deleted server-side. Archiving leaves its goal as it is. **Archiving revokes its public links**, from any client; restoring brings none back.
- **Archived tracks** (`archivedAt` set) are hidden from `GET /api/tracks` unless asked for, keep their ticks, and can't change: ticks, notes, rename, private, sort order and re-archiving are quietly ignored, or refused with `423` when you send `Prefer: handling=strict` (see §1, Read-only tracks). Only restore and delete work. They still count towards the 99-track limit, so creating a track can fail with fewer than 99 visible.

### Tick

```
id       int       server-assigned (do not persist client-side; see sync section)
trackId  int       foreign key to Track
date     string    ISO date, "YYYY-MM-DD" exactly (no time, no timezone)
value    number    boolean: always 1 when present; counter: > 0; number: the stored reading,
                   a JSON number (10.4, -1.5, 0, 72), 0 included; choice: the option's place, 1..n
```

- **A Number's value is exact to 3 decimals**, from -2147483.647 to 2147483.647 (stored in thousandths), and at most 10 significant digits, so a `double` holds it exactly. It is answered as stored: after Decimal places went from 2 to 1, a day stored as 10.45 still reads `10.45`; round it for display (half away from zero). Write it to `set` as a string with a point and no grouping (`"10.4"`), or a JSON number; the server rounds it to the track's decimal places.
- **Number and Choice store every value**: a Number's 0 is a reading, and a day without a row has no value (`null`), not 0. Clear a day with `set` and `value` null or `""`; a `set` without `value` is `400`.

Two hard rules that your sync layer must respect:

1. **Sparse storage.** A tick row existing means "yes" or "count = value". No row means "no" or "count = 0". A boolean tick is never stored as `value=0`. A counter tick with value 0 is deleted, not kept.
2. **Uniqueness.** `(user_id, track_id, date)` is unique. You can't have two ticks for the same track on the same day.

### Note

> Requires `features.notes` (§1).

```
trackId  int       foreign key to Track
date     string    "YYYY-MM-DD"
text     string    plain text, 1..500 characters
```

- **One note per track per day**, keyed by `(trackId, date)`; there is no note id.
- **Independent of ticks.** A note can sit on a day with no tick, and unticking (which deletes the tick row) never deletes the note. A note-only day is not a tick anywhere: not in `GET /api/ticks`, `bounds` or `stats`.
- **Plain text, stored as sent.** The server turns `\r\n` and `\r` into `\n` and trims spaces, tabs and line breaks at both ends, nothing more. Inner line breaks and tabs are kept. It never strips or escapes markup, so **escape it for your own output** (Compose `Text` does). Length is counted in Unicode code points (`é` is one, a family or flag emoji several).
- **Empty means none.** Setting an empty (or whitespace-only) text deletes the note, everywhere a note is written.

### Dates

- Always `YYYY-MM-DD`, e.g. `"2026-04-24"`.
- Dates are **user-local**. The backend does no timezone math — the day a tick belongs to is whatever day the client says it is. Use the device's local date when the user taps "today".
- Weekend highlighting, first-day-of-week, etc. are **client concerns**. Backend stores and returns dates verbatim.

---

## 3. Endpoint reference

All paths below are relative to `{nextcloudBaseUrl}/ocs/v2.php/apps/tickbuddy`. All requests need the headers from §1. (The one exception is version/feature discovery, which lives on the core `/ocs/v2.php/cloud/capabilities` endpoint — see §1.)

### Tracks

#### `GET /api/tracks`
List the current user's tracks. Returns tracks in `sortOrder` ascending, then `id`.

Query params:
- `includeArchived` (boolean, default `false`; read as every flag is, see §5 Boolean encoding: anything but a yes/no word is `400`). Without it, **archived tracks are left out** — which is what keeps clients that predate archiving working: an archived track simply disappears for them. With `true`, archived tracks are included in the same `sortOrder` order; split and sort them client-side.

Response `data`:
```json
[
  {"id": 1, "name": "Meditate", "type": "boolean", "sortOrder": 1, "private": false, "archivedAt": null},
  {"id": 2, "name": "Cups of coffee", "type": "counter", "sortOrder": 2, "private": false, "archivedAt": null}
]
```

Every endpoint that returns a track (list, create, update, reorder) includes `archivedAt`.

#### `POST /api/tracks`
Create a new track.

Form params:
- `name` (string, required, trimmed, non-empty, at most 255 characters)
- `type` (string, required, `"boolean"` or `"counter"`)

Responses:
- `201` + serialized track on success
- `400` on invalid name or type: `{message: "..."}` (`Track name cannot be empty`, `Track names can be at most 255 characters`)
- `403` if already at 99 tracks

Takes `Idempotency-Key` (with `features.idempotencyKey`), so a retry can't make a second track: see §1, Retrying writes safely.

#### `PUT /api/tracks/{id}`
Update an existing track. All fields optional; omitted fields untouched.

Form params (any subset):
- `name` (string, trimmed, non-empty if provided, at most 255 characters)
- `sortOrder` (int) — usually set via `/reorder` instead
- `private` (boolean: `true`/`false`, `1`/`0`, `on`/`off`, `yes`/`no`, any case; anything else, empty included, is `400` `private must be true or false`)
- `archived` (boolean) — requires `features.archivedTracks`. `true` archives the track; `false` restores it, moving it to the **end of the list** (restoring an active track does nothing). Archiving an archived track changes nothing: the first date stands (`423` with `Prefer: handling=strict`; then treat it as done, since the track is archived as asked).
- `archivedAt` (string, `YYYY-MM-DD`) — only read with `archived=true`. **Send the device's local today**, as for ticks. If omitted the server uses its own date (its default time zone, usually UTC), which can be a day off for the user.

`type` is silently ignored if sent. **Change one thing per call**: several fields in one call are applied together, but this is strongly discouraged. Name, sortOrder and private are applied before `archived`, so a restore's end-of-list position wins over a `sortOrder` sent with it.

An **archived** track only takes a restore (`archived=false`, with a new `name` or `private` if you must). Anything else (`name`, `private`, `sortOrder`, `archived=true`) changes nothing: `423` with `Prefer: handling=strict`, otherwise `200` with the unchanged track. A request with none of those fields is a `200` either way.

Responses: `200` + updated track, `400` (nothing is saved) with `Track name cannot be empty`, `Track names can be at most 255 characters` or `Archive date must be a date as YYYY-MM-DD` (checked before the `423`), `404`, `409`, or `423`.

#### `PUT /api/tracks/reorder`
Bulk reorder. Send the desired order of track IDs. The listed tracks come first, in the order sent (ids that aren't yours are dropped, a repeated id counts once at its first place); **every other track follows in its previous relative order** — archived tracks, and any track created elsewhere since your last read. `sortOrder` is then renumbered `1..N` over all of the user's tracks.

Form params:
- `trackIds[]` (array of ints, required, non-empty). In form-encoded bodies this is `trackIds[]=1&trackIds[]=5&trackIds[]=3`.

Response: `200` + the user's **active** tracks in the new order (the same list as `GET /api/tracks`), or `409` (`databaseConflict`) when tracks kept being created or restored elsewhere while it ran: nothing changed, pull the tracks and try again.

If `trackIds` lists **any** archived track, nothing changes: `423` with `Prefer: handling=strict` (the message names the first archived track listed; pull and try again), otherwise `200` with the active tracks in their current order. Unlisted archived tracks are fine.

#### `DELETE /api/tracks/{id}`
Delete a track and all its ticks. `204` on success, `404` if not found.

### Ticks

#### `GET /api/ticks?from=YYYY-MM-DD&to=YYYY-MM-DD[&trackId=n]`
Fetch all ticks for the current user with `date` in `[from, to]` inclusive. Both dates required: a missing one or one that isn't a real date answers `400` `From and to must be dates as YYYY-MM-DD`, and `from` after `to` answers `400` `From must be on or before to` (`from` = `to` reads one day). No pagination — keep ranges sensible (the web client uses 30-day windows, with infinite scroll extending ~30 days at a time).

- `trackId` (int, optional, requires `features.trackFilter`): that track's ticks only, also an archived track's. Missing or `0` is every track. A track that isn't yours answers `404` `trackNotFound` (`Track not found`), after the date checks. **Without `features.trackFilter` the server ignores `trackId` and answers every track**: always filter the answer by `trackId` yourself, and use the flag to decide whether a long range for one track is cheap.

**One track's whole history** (for per-track stats): `from` = the track's first day (`firstTick` from `GET /api/stats` with `trackId`, or `oldest` from `GET /api/ticks/bounds`), `to` = today, `trackId` = the track. Nothing to read if it has no first tick.

Response `data`:
```json
[
  {"id": 42, "trackId": 1, "date": "2026-04-24", "value": 1},
  {"id": 43, "trackId": 2, "date": "2026-04-24", "value": 3}
]
```

Only existing ticks are returned. A missing (track, date) pair means "not ticked".

#### `GET /api/ticks/bounds`
> Requires `features.tickBounds` (§1). On servers without it this route returns `404` — fall back to deriving the same information from a wide `GET /api/ticks` range.

The first and last tick date for each track, aggregated server-side. No params.

Response `data`:
```json
[
  {"trackId": 1, "oldest": "2026-03-07", "newest": "2026-07-28"},
  {"trackId": 2, "oldest": "2026-05-01", "newest": "2026-05-01"}
]
```

Notes:
- **Tracks with no ticks are omitted** — same sparse convention as the tick list. Don't expect one entry per track, and don't treat a missing entry as an error.
- Covers **all** tracks in one response; there is no per-track variant. The payload is bounded by the 99-track limit, so it's safe to fetch whole. For one track's whole history, see `GET /api/ticks` above.
- **Private tracks are included.** As everywhere else in this API, `private` is a display hint, not an access control — filter client-side if the user has private tracks hidden.
- Cheap: a single indexed aggregate query, no row scan of tick history.

Useful for sizing the initial sync window (don't page back past `oldest`), rendering "member since"-style stats, and showing a jump-to-start affordance without downloading the whole history first.

#### `POST /api/ticks/toggle`
Toggle a boolean tick. Only for `type=boolean` tracks — returns `400` for counter tracks.

Form params:
- `trackId` (int, required)
- `date` (string, required, `YYYY-MM-DD`)
- `note` (string, optional, requires `features.notes`): the day's note. Missing leaves it alone; sent, it replaces it and an empty value deletes it (see Notes below). When sent, the response also carries `"note"`, the whole stored note after the call (`""` if none).
- `appendNote` (string, optional, requires `features.notesAppend`): text to add to the day's note on a new line, as `POST /api/notes/append` (see Notes below). Not together with `note` (`400` `Send note or appendNote, not both`). When sent, the response carries `"note"` too.
- `allowDuplicateNote` (bool, optional, default `false`): append `appendNote` even if the note already holds it. The note is written whichever way the tick flips.

Response: `{"ticked": true, "value": 1}` if the tick now exists, `{"ticked": false, "value": 0}` if it was removed. Read `value`, which is 1 or 0 as in the tick list; `ticked` says the same and is kept for older clients. A server before 2.3.0 sends only `ticked`. A `date` that isn't a real `YYYY-MM-DD` date answers `400` `Date must be a date as YYYY-MM-DD` and changes nothing.

On an **archived** track nothing changes, and the response says whether a tick exists for that day (still `200`, so an offline queue keeps draining; the next pull drops the track). With `Prefer: handling=strict` (see §1, Read-only tracks) the answer is `423` instead, with nothing written. Unknown track is still `404` and a counter track still `400`.

Prefer `set` (with `features.booleanSet`) over `toggle` for anything that may be retried: a replayed toggle undoes itself, a replayed `set` doesn't. If you must toggle, send an `Idempotency-Key` (with `features.idempotencyKey`): see §1, Retrying writes safely.

#### `POST /api/ticks/set`
Set a tick to a state: a counter's absolute value, or (with `features.booleanSet`) whether a yes/no day is ticked.

Form params:
- `trackId` (int, required)
- `date` (string, required, `YYYY-MM-DD`)
- `value`:
  - **Counter**: a whole number from `0` to `2147483647`, as a JSON integer or a string of digits. `0` deletes the tick; more creates or updates it. A negative, missing or non-whole value (`-1`, `5abc`, `5.0`, `true`) answers `400` `Counter tracks take a whole number, 0 or more`; above the limit, `400` `Counter values can be at most 2147483647`.
  - **Yes/no** (requires `features.booleanSet`): `true` or `false`; also `1`/`0`, `on`/`off`, `yes`/`no`, in any letter case, and in a JSON body a JSON boolean or the numbers 1 and 0. Anything else, or no value, answers `400` `Yes/no tracks take a value of true or false`.
  - **Number** (requires `features.numberTracks`): a number with a point and no grouping (`"10.4"`, `"-1.5"`; no `+`, no exponent), or a JSON number, rounded to the track's decimal places half away from zero. `null` or `""` clears the day; leaving `value` out is `400`. Errors: `400` `Number tracks take a number, such as 10.4`; `400` `This track doesn't allow negative values` (while `allowNegative` is off); `400` `Numbers must be between -2147483.647 and 2147483.647`.
  - **Choice** (requires `features.choiceTracks`): the option's place, `1` to the number of options. `null` or `""` clears the day; leaving `value` out is `400` `Choice tracks take the number of an option, from 1 to 4`, as is a place the track doesn't have.
- `note` (string, optional, requires `features.notes`): the day's note. Missing leaves it alone; sent, it replaces it and an empty value deletes it (see Notes below). When sent, the response also carries `"note"`, the whole stored note after the call (`""` if none).
- `appendNote` (string, optional, requires `features.notesAppend`): text to add to the day's note on a new line, as `POST /api/notes/append` (see Notes below). Not together with `note` (`400` `Send note or appendNote, not both`). When sent, the response carries `"note"` too.
- `allowDuplicateNote` (bool, optional, default `false`): append `appendNote` even if the note already holds it.

Response: counter `{"value": <stored value>}` (`0` means no row exists); yes/no `{"value": 1}` or `{"value": 0}`; number and choice `{"value": <stored value>}`, or `{"value": null}` for a day cleared or without a value. Setting the state a day already has changes nothing and gives the same answer, so a retried request is always safe. Both answers are a number, as in `GET /api/ticks`: a counter's count, or 1/0 for a yes/no day, so one parser reads either; the track's type says what the number means.

Errors, in this order: `400` `allowDuplicateNote must be true or false`; `404` unknown track; `400` bad value (yes/no or counter); `400` `Date must be a date as YYYY-MM-DD`. On a server without `booleanSet`, a yes/no track answers `400` `Set is only available for counter tracks`.

On an **archived** track nothing changes and the response carries the state already stored (`0`/`false` if none), with `200`, as for `toggle`. With `Prefer: handling=strict` (see §1, Read-only tracks) the answer is `423` instead, with nothing written. A bad value or date still answers `400`.

Takes `Idempotency-Key` (with `features.idempotencyKey`). `set` is safe to repeat on its own; the key matters with `appendNote` and `allowDuplicateNote`, but is honoured on every `set`: see §1, Retrying writes safely.

#### `POST /api/ticks/increment`
> Requires `features.counterIncrement` (§1). On servers without it this route returns `404`.

Add a signed delta to a counter tick. Atomic: concurrent increments of the same day from any mix of devices all count, including the first write of a day.

Form params:
- `trackId` (int, required)
- `date` (string, required, `YYYY-MM-DD`)
- `delta` (int, required, not 0; negative to take away): a JSON integer or a string of digits with an optional minus. A result above `2147483647` answers `400` `The value would be more than 2147483647`, with nothing written; a delta below `-2147483647` counts as `-2147483647`.
- `note` (string, optional, requires `features.notes`): the day's note. Missing leaves it alone; sent, it replaces it and an empty value deletes it (see Notes below). When sent, the response also carries `"note"`, the whole stored note after the call (`""` if none).
- `appendNote` (string, optional, requires `features.notesAppend`): text to add to the day's note on a new line, as `POST /api/notes/append` (see Notes below). Not together with `note` (`400` `Send note or appendNote, not both`). When sent, the response carries `"note"` too.
- `allowDuplicateNote` (bool, optional, default `false`): append `appendNote` even if the note already holds it.

Response: `{"value": n}`, the value right after this request's write (under concurrency it may already include another device's delta). The value never goes below 0: a result of 0 or less deletes the tick and answers `{"value": 0}`. So a decrement that hits 0 isn't undone by a later increment of the same size (−3 on 2 gives 0, then +3 gives 3).

Errors, in this order: `400` `allowDuplicateNote must be true or false`; `404` unknown track; `400` `Increment is only available for counter tracks`; `400` `Delta must be a whole number other than 0` (also for `5abc`, `1.9` or a missing delta); `400` `The value would be more than 2147483647`; `400` `Date must be a date as YYYY-MM-DD`. On an archived counter nothing changes and the stored value comes back with `200`. With `Prefer: handling=strict` (see §1, Read-only tracks) the answer is `423` instead, with nothing written.

**An increment isn't safe to repeat**: if the server counted it and the answer was lost, a retry counts twice. Send an `Idempotency-Key` (with `features.idempotencyKey`) whenever the request may be retried: see §1, Retrying writes safely. Without that flag, don't retry an increment whose answer was lost.

With `note` or `appendNote`, every check of the tick call and the note's own checks (§ Notes, for `appendNote` including the length of the result) run before anything is written, so a `400` writes neither the tick nor the note. Then the tick is written, then the note. On an archived track neither changes and the response carries the stored state and, if `note` or `appendNote` was sent, the stored note (with `Prefer: handling=strict`: `423` for the whole call, after the note's own `400` checks). A `409` from `appendNote` (another writer kept changing the note) comes **after** the tick was written: don't replay a `toggle`, append the text with `POST /api/notes/append` instead.

### Notes

> Requires `features.notes` (§1). On servers without it these routes return `404`.

Checks on a note's text, wherever it is written (here, `note` on tick calls, and imports), each a `400` with nothing saved:
- longer than 500 characters after trimming: `Notes can be at most 500 characters`
- not valid UTF-8: `Notes must be UTF-8 text`
- control characters other than `\n` and `\t` (U+0000–U+001F, U+007F, U+0080–U+009F): `Notes can't contain control characters`

A JSON number is stored as its digits; a JSON `true` or `false` answers `400` `Notes must be UTF-8 text` (send `""` to delete).

#### `GET /api/notes?from=YYYY-MM-DD&to=YYYY-MM-DD[&trackId=n]`
Notes of every track (private and archived included) in the range, inclusive on both ends, newest first:

```json
[{"trackId": 3, "date": "2026-10-18", "text": "backup 03:14"}]
```

Both dates are required; a missing one or one that isn't a real date answers `400` `From and to must be dates as YYYY-MM-DD`, and `from` after `to` answers `400` `From must be on or before to`.

`trackId` (int, optional, requires `features.trackFilter`) works as on `GET /api/ticks`: one track's notes (also an archived track's), missing or `0` every track, `404` `trackNotFound` for a track that isn't yours. An older server ignores it, so filter by `trackId` yourself unless the flag is set.

#### `GET /api/notes/bounds`
> Requires `features.notesBounds` (§1). On servers without it this route returns `404`.

The first and last note date for each track, as `GET /api/ticks/bounds` does for ticks. No params.

```json
[{"trackId": 3, "oldest": "2026-09-02", "newest": "2026-10-18"}]
```

- **Tracks with no notes are omitted.** Private and archived tracks are included.
- **Independent of the ticks bounds**: a note can sit on a day without a tick, so a track can appear here and not there, or the other way round, and the dates can differ.

#### `POST /api/notes/set`
Form params: `trackId` (int), `date` (`YYYY-MM-DD`), `text` (string; empty deletes the note).

Response: `{"text": "…"}`, the stored text after trimming (`""` when deleted). Errors, in this order: `404` unknown track; `400` `Date must be a date as YYYY-MM-DD`; `400` text checks above. On an archived track nothing changes and the stored note comes back (`""` if none), with `200`. With `Prefer: handling=strict` (see §1, Read-only tracks) the answer is `423` instead, with nothing written.

#### `POST /api/notes/append`
> Requires `features.notesAppend` (§1). On servers without it this route returns `404`.

Add text to the day's note without overwriting what another device or script wrote meanwhile — for example an agent logging each new activity's link on the day it ticks Exercise. Form params: `trackId` (int), `date` (`YYYY-MM-DD`), `text` (string), `allowDuplicate` (bool, optional, default `false`; anything but a yes/no word is `400` `allowDuplicate must be true or false`).

- **No note yet:** the text is stored.
- **A note exists:** the result is the note, a line break (`\n`), and the text.
- **Already there:** if every line of the text already appears in the note, in order and as whole consecutive lines (case-sensitive, after the server's trimming), nothing changes and the call still answers `200`. So a script that runs every hour, or a retry after a network error, never adds the same line twice. A text that is only part of a line is appended. `allowDuplicate=true` appends it anyway.
- **Empty text** (after trimming) changes nothing; unlike `set`, it never deletes.
- **Too long:** if the result would be over 500 characters, `400` `The note would be longer than 500 characters`, nothing written.

Response: `{"text": "…"}`, the whole stored note afterwards (`""` if none). Errors, in this order: `404` unknown track; `400` `Date must be a date as YYYY-MM-DD`; `400` text checks above; `400` too long; `409` `The note changed while appending; try again` if other writers changed the note three times in a row while the server was appending (nothing written; retrying is safe). On an archived track nothing changes and the stored note comes back, with `200`. With `Prefer: handling=strict`: `423`, empty text included, and the length check doesn't run.

Without `allowDuplicate` a retry is already safe (the text is found and skipped); with it, send an `Idempotency-Key` (with `features.idempotencyKey`) so a retry can't add the text twice: see §1, Retrying writes safely.

#### `DELETE /api/notes?trackId=n&date=YYYY-MM-DD`
Deletes the day's note. `204`, also when there was none. `404` unknown track, `400` bad date. On an archived track nothing is deleted, still `204`; with `Prefer: handling=strict`, `423`.

### Stats

#### `GET /api/stats?today=YYYY-MM-DD[&from=YYYY-MM-DD][&to=YYYY-MM-DD][&trackId=n][&includeRuns=true][&includeArchived=true]`
> Requires `features.stats` (§1). On servers without it this route returns `404`.

Totals, streaks and highest/lowest value per track, worked out on the server with the same rule the web uses, so you don't need a track's whole history to show them.

Params:
- `today` — **the device's local date**. Whether today is still open decides where a streak ends, so always send it. If missing, the server's date is used (its default time zone, usually UTC). Not a real date: `400` `Today must be a date as YYYY-MM-DD`.
- `from`, `to` — optional, a period (requires `features.statsPeriod`); either may be given alone. Only the period's ticks count, and streaks and breaks crossing either edge are cut there. With `from`, **every day from `from` takes part**, not just from the first tick: unticked days at the start are a break, and a period with no ticks is one break covering it. Not a real date: `400` `From and to must be dates as YYYY-MM-DD`; `from` after `to`: `400` `From must be on or before to`. Comparing two periods is two calls.
- `trackId` — one track only (`404` if not yours). An archived track is returned even without `includeArchived`. The response is still a list, with one entry.
- `includeRuns` — add `runs`: every streak and break, oldest first.
- `includeArchived` — with all tracks, include archived ones (default: left out, as `GET /api/tracks`).

Every track gets an entry, also with no ticks, in track list order. Private tracks are included. Each track is worked out up to its **end day**: the earliest of `to`, `today` and, for an archived track, its `archivedAt`. Ticks after the end day are ignored everywhere. Its **first day** is `from`, else its first tick. Every field below is measured from the first day to the end day: `current` and `upToYesterday` are as of the end day (for a past period, how it ended), and an end day before the first day (say, archived before `from`) gives the empty answer, as for a track with no ticks.

```json
[{
  "trackId": 3, "total": 412, "weeklyMean": 9.58,
  "last7": 11, "previous7": 14, "peak7": 31,
  "current": {"isStreak": true, "length": 6, "from": "2026-10-11", "to": "2026-10-16"},
  "upToYesterday": true,
  "longestStreak": {"isStreak": true, "length": 41, "from": "2026-03-02", "to": "2026-04-11"},
  "longestBreak": {"isStreak": false, "length": 9, "from": "2026-07-20", "to": "2026-07-28"},
  "firstTick": "2025-12-21", "lastTick": "2026-10-16",
  "maxValue": 7, "minValue": 0
}]
```

- `total` — sum of values (yes/no: ticked days). `weeklyMean` — `total` ÷ (days from `from`, else `firstTick`, to the end day, counting both, ÷ 7), floored at one week; not rounded. Ticking every day gives exactly 7.
- `last7` / `previous7` — sums over the end day and the 6 before it, and the 7 days before those. `peak7` — the highest 7-day sum in the history. The web's trend arrow compares `last7` with `previous7`, scaled by `max(peak7, 7)`.
- `current`, `longestStreak`, `longestBreak` — runs `{isStreak, length, from, to}`, or `null` with no ticks; the first of equally long runs wins.
- `upToYesterday` — `true` when the current run is a streak ending yesterday because today isn't ticked yet. **An open today never ends a streak**: if today is unticked but yesterday is ticked, counting stops at yesterday; otherwise an open today joins the break.
- `maxValue` / `minValue` — over every day from `firstTick` to the end day, an unticked day counting as 0 (so `minValue` is 0 whenever a day was missed).
- `goals` (`features.goals`) — how each of the track's goals stands, `[]` without one: see §3 Goals. Goals ignore `from`; `to`, `today` and the archive day set their end day as for the rest of the entry.

### Preferences

#### `GET /api/preferences`
The web app's toolbar choices (`journalLayoutDesktop`/`Mobile`, `showPrivateDesktop`/`Mobile`, `editableDaysDesktop`/`Mobile`, `goalFilterDesktop`/`Mobile`): only the web reads those. With `features.goals`, also **`firstDayOfWeek`**, 0 (Sunday) to 6 (Saturday): the user's first day of the week as Nextcloud has it (Personal settings, else the locale's first day). It isn't Tickbuddy's and is read-only; goals' weeks start on it, and every client may read it, for an editor's "weeks start Monday" before any goal exists.

#### `PUT /api/preferences`
Changes only the toolbar fields sent. `firstDayOfWeek` is ignored if sent: it can only be changed in Nextcloud.

### Goals

Requires `features.goals`; older servers 404 the routes. A track may have a **goal**, one sentence measured over a period ("At least 3 times per week", "At most 15 per week", "At least 100 km in total per month"). Logging doesn't change: a goal only reads the log, once per period. **Progress, states and goal streaks are worked out on the server** (`goals` in `GET /api/stats`), the one implementation every client reads: never work them out yourself.

A goal keeps its id for life; each change is a **version** with its own dates. One goal per track for now (the tables allow more later).

```json
{
  "id": 12, "trackId": 7,
  "versions": [{
    "id": 30, "goalId": 12, "comparison": "atMost", "value": 72, "value2": null,
    "aggregate": "average", "period": {"type": "calendar", "unit": "week", "count": 1}, "options": null,
    "since": "2026-10-05", "until": "2026-12-02"
  }, {
    "id": 41, "goalId": 12, "comparison": "between", "value": 70, "value2": 72,
    "aggregate": "average", "period": {"type": "calendar", "unit": "week", "count": 1}, "options": null,
    "since": "2026-12-02", "until": null
  }]
}
```

- `comparison`: `atLeast`, `atMost`, `exactly`, `between` (both ends included). `value` is days (Yes/No, Choice), a Counter value or a Number's decimal; for `between` the lower end, `value2` the upper.
- `aggregate`: Number only, `sum` ("in total") or `average` ("on average", over the days with an entry); always `sum` on an `untilMet` goal (also when left out); on any other goal per day (count 1) either, `average` when left out (servers without `goalsUntilMet` refuse `sum` there); from 2 days either, required, as on weeks and months. A day in total counts an empty day as 0, so it can be missed; a day on average skips it. `null` on other types.
- `period`: `type`, `unit` `day`, `week` or `month`, and `count` 1 to 99 for every unit, days included (a write may leave a day's count out, meaning 1). The type goes with the unit: **`calendar`** for weeks, months and 1 day, **`fixed`** for days (2 or more days are always `fixed`); **a 1-day goal may be either, and both mean the same** (one day from `since`). N days count in blocks of N from the version's `since` itself (a 3-day goal from Mon 7 Dec: 7 to 9 Dec, 10 to 12 Dec, …), never from the week. Calendar weeks and months follow the calendar, N weeks or months counting in blocks from the week or month holding the version's `since`. **Weeks start on `firstDayOfWeek`** (preferences), read on every call: a change in Nextcloud moves past weekly results too.
- **`untilMet`** (`features.goalsUntilMet`), the third `period.type`: **the next period starts when the goal is met**. It takes any unit, `comparison` `atLeast` or `exactly`, a `value` above 0, and on a Number only `sum`. The first period starts on `since` itself; each one ends on the day its measure reaches `value`, early or late, and the next starts the day after with nothing carried over. "At least 1 time within 10 days" so means within 10 days of the last time. `count` and `unit` only say when a period is **expected** to be met: N days, 7 × N days (never calendar weeks) or N months from its first day (the day before the same date, month ends following the month end: from 28 Jan to 27 Feb, from 31 Jan to 28 Feb, from 28 Feb to 31 Mar). Not met by then, it stays open and is `overdue`; met after it, or past an `exactly` value, it counts as missed. These periods follow from the ticks, so an edit to an earlier day can move every later one: always read them from stats.
- `options`: Choice only, the chosen options' places, ascending; a day counts when it holds one of them.
- `since`: the version's first day, as sent; days before it inside its first period count. `until`: the first day it no longer applies (not counted); `null` while current. Each day belongs to at most one version; a whole period without a version is a gap.
- Every track carries **`goal`**: its current version, or `null` (no goal, or the goal ended).

**Forward compatibility.** Goals will grow (more period types, units, comparisons, aggregates and states, several goals per track), without a new flag for each:
- Show a goal as a goal (its sentence, states, texts, editing) only for this release's pairs of `period.type` and `period.unit`: `"calendar"` with `week`, `month` or a 1-day `day`, `"fixed"` with `day`, and, if your client implements it, `"untilMet"` with `day`, `week` or `month`. Treat a 1-day goal alike whether `calendar` or `fixed`. **Any other pair is shown read-only, even when you know both values** (a later `"fixed"` week, say). Read `period.count` for every unit, a day included, and never assume a day's count is 1.
- Compare periods by `type`, `unit` and `count`, after reading a 1-day `fixed` goal as `calendar`: a 1-day `calendar` goal and a 1-day `fixed` one are the same period, and the server's goal streaks carry on across them. An `untilMet` goal is a period of its own, 1 day included.
- A goal whose period type, unit, comparison or aggregate your client doesn't know is shown **read-only**, as its stored values, without states or texts, and your client never writes to it (no new version, fix, end or delete from that screen). This is how a track type your client doesn't know is handled (§2 Track).
- When `period.type` is none of `"calendar"`, `"fixed"` and `"untilMet"`, `period.unit` and `period.count` may be missing and other period fields may appear. Parse every period field as optional, and ignore fields you don't know, so one such goal doesn't fail the whole answer.
- A `state` your client doesn't know (in `GET /api/stats`, below) shows the goal's sentence and `progress`, with no state text and no theme colour.
- `goals` in a stats entry may hold more than one entry. Match each to its goal and version by `goalId` and `versionId`, never by position.
- Read every field documented as nullable as nullable, and `remaining`, `daysLeft` and `period` as nullable too when the state is one your client doesn't know.
- A version's `since` may be after today. The current version is the one with `until` `null` and `since` not after today; don't take the last version, or the one with `until` `null`, alone.

**Wording.** Clients word goals themselves, in their own language, from the fields above: the server sends no text. The English texts every client must match are in `tests/fixtures/goal-texts.json`: the goal sentence, progress, state, goal streak, Today's goal line and the one-line summary, for given goals, stats and today. Some cases also hold the open period's dates (`thisPeriod`) and a version's dates (`dates`); a case's `locale` says how its dates are written (`en-GB` when missing). The web produces them (`src/goals.ts`); run your client's tests against the file, and translate from there.

#### `GET /api/goals?trackId=n`
Every goal with every version (oldest first); `trackId` missing or 0 is every track's, an archived track's included. `404 trackNotFound`.

#### `POST /api/goals`
Params `trackId`, `comparison`, `value`, `value2` (between only), `aggregate` (Number only), `period` (`period[type]`, `period[unit]`, `period[count]` form-encoded, or a JSON object; `type` is optional: missing is `fixed` for 2 or more days and `calendar` otherwise, and on a Fix (`PUT …/versions/{versionId}`) a missing type keeps the version's own while it still fits the new unit and count; an unknown value, `calendar` on 2 or more days, or `fixed` on a week or month is `400 invalidValue` `Unknown value "fixed" for period type` with nothing saved), `options` (Choice only, `options[]`), `since` (optional, `YYYY-MM-DD`, not after today in the user's Nextcloud time zone; today if missing). `201` with the goal. Honours `Idempotency-Key`. Checks in order: track `404`; fields `400 invalidValue` (the message names the field, e.g. `Yes/No and Choice goals take a whole number of days, 0 to 14 per 2 weeks`, `At least starts at 1` (all but Number), `The first value must be below the second`; on `untilMet`: `A goal whose next period starts when it's met takes at least or exactly`, `… is always in total`, `… needs a value above 0`); dates `400`; `409 goalExists` (`This track already has a goal`, also after it ended: add a version instead); archived `423 archived`, **for every client**.

#### `POST /api/goals/{id}/versions`
The goal changes from `since` on (default today); a running current version ends that day. Same fields; `201` with the goal; honours `Idempotency-Key`. `404 goalNotFound`; `409 goalDatesOverlap` when `since` isn't after the current version's `since` (`A new goal must start after 2026-11-30`) or, with no current version, is before the last `until` (`A new goal can't start before 2026-12-02`).

#### `PUT /api/goals/{id}/versions/{versionId}`
Either **every** field, to fix the version in place (its dates stay, its periods are evaluated again), or **`until` alone**, to end the current version (`409 goalDatesOverlap`: `Only the current goal can be ended`, `A goal must end after it starts`). Both: `400 Send goal fields or until, not both`. `200` with the goal.

#### `DELETE /api/goals/{id}/versions/{versionId}`
`204`, also when already gone. Its days become a gap; deleting the only version deletes the goal. `404 goalNotFound` for a goal that isn't yours.

#### `DELETE /api/goals/{id}`
`204`, also when already gone. Deletes every version, and so the results. Ticks and notes aren't affected.

Every goal write on an archived track is `423 archived`, with or without `Prefer`, except the two `DELETE`s, which work as on an active track.

#### Goals in `GET /api/stats`
Each entry gains `goals`, one per goal:

```json
{
  "goalId": 12, "versionId": 41,
  "period": {"from": "2026-11-30", "to": "2026-12-06"},
  "progress": 1, "state": "neededToday", "remaining": 2, "daysLeft": 2, "neededAtDayStart": true,
  "current": {"isStreak": true, "length": 3, "from": "2026-11-09", "to": "2026-11-29"},
  "longestStreak": {"isStreak": true, "length": 6, "from": "2026-09-14", "to": "2026-10-25"},
  "periodsMet": 9, "periodsEvaluated": 11,
  "versions": [{"id": 30, "periodsMet": 3, "periodsEvaluated": 4}, {"id": 41, "periodsMet": 6, "periodsEvaluated": 7}]
}
```

- The **open period** is the one holding the end day (`today`, or `to`, or the archive day). `versionId` is its version; with none (the goal ended) `versionId`, `period`, `progress`, `state`, `remaining`, `daysLeft` and `current` are `null`. On an `untilMet` goal `period.to` is the **expected** last day: it can be in the past, and is never `null` while there is an open period. A period that closes today is still the open one, finished from tomorrow.
- `progress`: the measure so far: days counted, a Counter sum, a Number's sum or average (a decimal, the average rounded to the track's decimal places); `null` with `noEntries`.
- `state`:
  - `onTrack` — `remaining` more to reach the lower end, or `remaining` left below the upper end;
  - `neededToday` — counts: what's still needed equals the days left, today included and still open; totals: the period's last day, still open, and not yet met;
  - `met` — the period is sure to be met, whatever is still entered on its open days, for any comparison. An edit to an earlier day can still change it;
  - `cantBeMet` — sure to end below the lower end: a count that can't reach it in the days left, or a Number total or average whose last day has a value (worded "4 km below target" on a Number goal). A Counter, or a Number total with a day still open, never is. On an `untilMet` goal: can't be met by `period.to` ("Can't be met on time"); the period stays open and becomes `overdue`;
  - `atLimit` — at the upper end (for `exactly`, at its value) with days still open, so another entry would take it over;
  - `overLimit` — above the upper end: sure to stay there on counts, Counters and Number totals without negative values, and on a Number total or average whose last day has a value; on a Number total allowing negative values with days open, as it stands now;
  - `noEntries` — a Number average without entries so far;
  - `inProgress` — a Number average with entries and days still open; also an `atLeast` Number total on a track allowing negative values, at or above its goal with days still open (a later negative value can still take it under);
  - `overdue` — an `untilMet` goal past its expected last day (`period.to`) and not reached yet. Its period stays open until it is. `remaining` says what's still needed; `daysLeft` is 0. Work out the days overdue from `period.to` and today. Show it as you show `neededToday`;
  - `reachedLate` — an `untilMet` goal reached today, after its expected last day. The period closes today as missed; the next one starts tomorrow. Work out the days late as for `overdue`; on an `exactly` goal `progress` can be past `value`.

  A goal can be `met` before its period ends, whatever its comparison, once nothing still to be entered in the period can change the result. **Open days:** days before the end day are closed and count as they stand. The end day is open until it has an entry (a Yes/No tick, **any** Choice option, any Number value), and always on a Counter; every later day in the period is open. With no open day left, a Number period is settled.
- `remaining`: as above; `lo − progress` for `cantBeMet` on counts and totals; `null` for `met`, `atLimit`, `overLimit`, `reachedLate`, `noEntries`, `inProgress` and an average's `cantBeMet`. `daysLeft`: the open days, from the end day to the period's last, the end day left out once it has an entry (a Yes/No tick, any Choice option, any Number value), always included on a Counter; on an `untilMet` goal up to the expected last day, and 0 while `overdue` and on the day the period closes.
- `neededAtDayStart`: whether the goal needed a tick today **as the day began**: the `neededToday` rule with today's own entry left out, so a tick today never changes it (a daily goal ticked this morning reads `met` and `neededAtDayStart: true`). Never for an average or `atMost`; true on every overdue day, the day it is reached included. `false` with no current version, when the end day isn't today (`to` before today), and on an archived track. For a "needed today" list that holds still while the user ticks; show the state from `state`.
- `current`: the current **goal streak** (`isStreak: true`) or **goal break**, `length` in **periods** (multiply by `period.count` to show days, weeks or months: 4 blocks of 3 days is a "12-day goal streak"; not on an `untilMet` goal, whose periods have no fixed length: "4-period goal streak"), `null` before the first result. A finished period is met or missed; a Number average without entries has no result and is skipped. The open period never ends a goal streak, and joins it once `met`; on an `untilMet` goal, where it can stay open for weeks, it also counts as missed at once in the states `cantBeMet`, `overdue`, `reachedLate` and `overLimit`. A goal streak carries on across versions with the same period (type, unit and count, a 1-day goal alike whichever its type), and starts afresh when the period changes or a whole day, week or month (the period's unit, whatever its count) had no goal: a 3-month goal ended on 3 Dec and set again on 18 Feb starts afresh (January had none), set again on 10 Dec it carries on. Between two `untilMet` versions it takes 1 day, 7 days or a month counted from the first day without a goal.
- `longestStreak`, `periodsMet`, `periodsEvaluated`: over every version with the current version's period (as above); finished periods only for the counts.
- `versions`: each version's own counts, in the goal's order.
- **Progress can exceed 32 bits** (99 months of 2,147,483,647 a day): read `progress` and `remaining` into 64-bit integers or doubles.

### Public links

Requires `features.publicLinks`. A public link (also known as a ping URL or webhook) is a web address that ticks or reads **one track** without an app password: the token in the address is the credential. Each has a name, a permission (`tick` or `view`) and allowed days (Editable days' values: `activeDay`, `activeAndPrevious`, `oneWeek`, `allDays`), fixed when created; only the name can change. At most 99 live links per track.

A link object:

```json
{
  "id": 7,
  "trackId": 3,
  "name": "Backup server",
  "permission": "tick",
  "allowedDays": "activeAndPrevious",
  "url": "https://cloud.example.com/ocs/v2.php/apps/tickbuddy/ping/Hx4…",
  "lastUsedAt": 1763262720
}
```

`lastUsedAt` is Unix seconds, or `null` until the first call; updated at most once a minute, on every call that reaches the link (also one answered 400 or 403). The token appears only inside `url`, which the server builds; never show it on screen, offer a copy button.

#### `GET /api/public-links?trackId=n`
The track's live links, oldest first; `trackId` missing or 0 is every track's. Revoked links are never listed, so an archived track has none. `404 trackNotFound` for a track that isn't yours.

#### `POST /api/public-links`
Form params `trackId`, `name`, `permission`, `allowedDays`, all required. `201` with the link. Checks in order: track (`404 trackNotFound`), archived (`423 archived`, **for every client**, with or without `Prefer`), name (`400`, trimmed, 1 to 255 characters, may repeat), `permission` and `allowedDays` (`400 Unknown value "x" for …`), the limit (`403 publicLinkLimitReached`). Honours `Idempotency-Key`.

#### `PUT /api/public-links/{id}`
Form param `name`. `200` with the link. `404 publicLinkNotFound` for a link that isn't yours or is revoked. `permission` and `allowedDays` are ignored if sent.

#### `DELETE /api/public-links/{id}`
Revokes the link: `204`, also when it already was. `404 publicLinkNotFound` for a link that isn't yours.

#### The call: `GET`/`POST`/`HEAD` `{url}`
`/ocs/v2.php/apps/tickbuddy/ping/{token}`. **No `OCS-APIRequest`, no `Authorization`, no CSRF token**; a signed-in session grants nothing here, the link's owner is the user. The answer is the usual OCS envelope, **in JSON by default** (`?format=xml` or `Accept: application/xml` for XML). The day is today **in the owner's Nextcloud time zone** unless `date` (or `from`/`to`) says otherwise, and every day must be one of the link's allowed days and never after today, else `403 dayNotAllowed` and nothing is done.

A **Tick only** link takes `value`, `date` and `appendNote`, from the query string or a form or JSON body; or a `POST` body with `Content-Type: text/plain` as the text to append.

| Track | No `value` | With `value` |
|---|---|---|
| Yes/No | ticks the day (again: no change) | `true`/`false` (also `1`/`0`, `on`/`off`, `yes`/`no`), as `set` |
| Counter | adds 1 (as `increment`) | sets the day to it, 0 to 2147483647, 0 clears |

`appendNote` (or the text body) adds a line to the day's note, a line already there being skipped (there is no `allowDuplicateNote`). The answer is `{value}` (1 or 0 for yes/no), plus `note`, the whole stored note, when text was sent. Honours `Idempotency-Key`, whatever the method. A Tick link on another track type answers `400 wrongTrackType`.

A **View only** link takes `date`, or `from` and `to` (both, as on `GET /api/ticks`), and `includeNotes`. It answers `{ticks: [...]}`, and with `includeNotes=true` also `notes: [...]`, each exactly as `GET /api/ticks` and `GET /api/notes` give them for this track: newest first, sparse. `Idempotency-Key` is ignored.

Errors, each with `{message, reason}`:
- `404 publicLinkNotFound`: unknown or revoked token, or the owner is deleted, disabled or doesn't have Tickbuddy.
- `400 invalidValue`: a bad parameter, as on the API; `Send appendNote or a text body, not both`; `Send date, or from and to, not both`; a View link's parameters sent to a Tick link (`Tick only links don't read: leave out from, to and includeNotes`) or the other way round (`View only links don't tick: leave out value, appendNote and the body`).
- `403 dayNotAllowed`: `This link's allowed days (+1 day) don't include 2026-11-10`.
- `409`, `422` as on the API.
- `429`, from Nextcloud and without a `reason`: over 60 calls a minute from one address (all links together; an empty body), or, after 10 calls with tokens that never existed, brute-force protection (an OCS answer, XML unless you asked for JSON). Calls to a revoked link don't count as guesses.

### Import / Export

#### `GET /api/export?includePrivate=true|false`
Returns the full user data as a JSON blob:

```json
{
  "version": 1,
  "exportedAt": "2026-04-24T15:30:00+00:00",
  "tracks": [
    {"name": "Meditate", "type": "boolean", "sortOrder": 1, "private": false}
  ],
  "ticks": [
    {"track": "Meditate", "date": "2026-04-24", "value": 1}
  ]
}
```

Note: ticks reference tracks by **name**, not id, to be portable across instances. Track IDs are intentionally omitted.

Archived tracks are always exported (a private one only with `includePrivate=true`) and carry `"archivedAt": "YYYY-MM-DD"`; active tracks have no such key. The JSON import reads it back (missing or `null` means active) and rejects a value that isn't a real `YYYY-MM-DD` date.

Track names aren't unique, so when a name appears more than once in `tracks`, the ticks of those tracks also carry an optional `trackIndex`: the 0-based position of their track in the file's `tracks` list (after the private-track filter). It is only written for repeated names, so a file without duplicates has exactly the shape above:

```json
{"track": "Exercise", "trackIndex": 2, "date": "2026-03-01", "value": 1}
```

Importers should prefer `trackIndex` when present and fall back to the name otherwise. The server rejects a `trackIndex` that isn't a whole number within `tracks`, and a tick without one whose name matches several tracks (older backups), rather than guess.

When the user has notes, the file also has a `notes` list (files without notes have no such key). Notes reference their track like ticks, `trackIndex` included; a private track's notes are left out with its track:

```json
"notes": [{"track": "Backup", "date": "2026-10-18", "text": "done 03:14"}]
```

The JSON import fails the whole file, changing nothing, on a tick or note whose track can't be found, whose date isn't a real date, that repeats a track and day, or whose value or text its track can't take (note text: the checks in §3 Notes; a JSON `true`/`false` is not text). Empty notes are skipped. The import result gains `"notes": n` (always `0` for a Tickmate import).

When the user has goals (`features.goals`), the file also has a `goals` list after `notes` (files without goals have no such key), one entry per goal of an exported track, matched like ticks (`trackIndex` when the name repeats), its versions oldest first with only the fields that are set and values as the API answers them:

```json
"goals": [{"track": "Weight", "versions": [
  {"comparison": "between", "value": 70, "value2": 72, "aggregate": "average",
   "period": {"type": "calendar", "unit": "week", "count": 1}, "since": "2026-12-02"}]}]
```

The import checks every goal as `POST /api/goals` checks one (a version without `period.type` takes the default above, a type that is unknown or doesn't fit its unit fails the file), and its versions' dates (oldest first, each ended on or before the next one's `since`, none after today), and fails the whole file on any of them (`Goals of "Weight" overlap on 2026-11-30`). Replace deletes every goal first; Merge adds the file's goals to the new tracks. The result gains `"goals": n` only when the file has a `goals` key. Servers without `features.goals` ignore the key and import the rest.

#### `POST /api/import/json`  (multipart)
Import a previously exported JSON file.

Multipart form:
- `file` — the JSON file
- `mode` — `"replace"` (wipe all existing tracks, ticks and notes first) or `"merge"` (add non-conflicting)
- Max 20 MB
- At most 10 imports in 10 minutes per user (and the same again for `POST /api/import`); over that, Nextcloud answers `429` itself, with an empty body that isn't OCS JSON (`Content-Type: text/html`), so read the status, not the body. Wait, then try again.

Likely out of scope for a mobile client; mention only if you want to offer "restore from backup".

#### `POST /api/import`  (multipart)
Imports a Tickmate `.db` SQLite file (Android Tickmate app's export format). Also probably out of scope for mobile unless you want to offer Tickmate migration. Same form and limits as the JSON import, plus at most 200,000 ticks (`400` `The backup contains N ticks, which exceeds the limit of 200000.`). A file that isn't an SQLite database, or whose `tracks` and `ticks` tables aren't plain tables of stored columns (Tickmate never makes others), answers `400` `importFailed` with nothing imported.

---

## 4. Sync strategy (recommended)

As of the version this doc targets, the backend has no sync protocol of its own (no `modifiedAt`, no delta endpoint, no ETags, no push). So the mobile app must build sync client-side. Suggested approach below.

> **Forward-compat:** two of the sharpest edges here (full-range polling and lost counter increments) are fixed or slated to be fixed server-side, discoverable via capability flags (§1). Guard those code paths on `features.syncDelta`, `features.counterIncrement`, `features.idempotencyKey` and `features.booleanSet` so the app upgrades its own behavior when it detects a newer backend. The full-poll + absolute-set approach below remains the correct fallback whenever the flags are `false`.

### Local schema

Mirror the server shape, plus sync metadata:

```
tracks(local_id, server_id NULLABLE, name, type, sort_order, private,
       dirty INT, deleted INT, updated_at_local)

ticks(local_id, server_id NULLABLE, track_local_id, date, value,
      dirty INT, deleted INT, updated_at_local)
```

`dirty=1` means "local change not yet pushed". `deleted=1` is a tombstone until confirmed deleted on server.

### Pull

On app open, on pull-to-refresh, and periodically (e.g. every 15 min while foregrounded):

1. `GET /api/tracks` → reconcile by `server_id` (and fall back to `name` match for rows that have no `server_id` yet because they were created offline). Track rows missing from the response are considered deleted server-side → delete locally unless the local row is `dirty` (then it's a conflict — see below). A track archived elsewhere is missing from the default response too: it isn't deleted on the server (its ticks are kept), so if you need to tell the two apart, pull with `includeArchived=true` (requires `features.archivedTracks`) and treat a track with `archivedAt` set as archived rather than gone — in particular, don't recreate it from a dirty local edit.
2. `GET /api/ticks?from=X&to=Y` for the visible date range, plus any date range that has `dirty` ticks pending push. Reconcile by `(trackId, date)` — that's the natural key.

> On **first** sync you don't know how far back to go. If `features.tickBounds` is set, one `GET /api/ticks/bounds` (§3) tells you the earliest and latest tick date per track, so you can size the backfill exactly and stop paging when you reach `oldest` instead of walking blindly into empty ranges. Without the flag, page backwards until you hit a few consecutive empty windows and accept the guess.

> When `features.syncDelta` is `true` (§1), a future backend will let you replace step 2's full-window re-download with an incremental "changed since X" pull. Until then, full-range polling is required. One caveat to design for now: because storage is sparse (a removed tick is a *deleted row*, not a zero), any future delta mechanism will need to convey deletions too — don't assume a delta pull can be a simple "rows where modifiedAt > X" over live rows.

### Push

Walk dirty rows in order: **track creates → track updates → track deletes → tick changes**. The order matters because ticks reference tracks.

- Track created offline: `POST /api/tracks`, store returned `id` as `server_id`, clear `dirty`. With `features.idempotencyKey`, give the queued create an `Idempotency-Key` when it is queued and send it on every attempt, so a create whose answer was lost doesn't make a second track.
- Track renamed: `PUT /api/tracks/{server_id}`.
- Track deleted: `DELETE /api/tracks/{server_id}`; on 404 treat as already gone.
- Tick toggled (boolean): queue the **desired end state** (`ticked: true/false`), not "toggle". With `features.booleanSet`, push it with `POST /api/ticks/set` and `value=true|false`: idempotent, always safe to replay. Without the flag, `POST /api/ticks/toggle` is idempotent *per tap*, not per state — replaying a queued toggle that was already applied flips it back — so fetch the current server value before pushing, and only toggle if it differs.
- Tick counter set: `POST /api/ticks/set` with the desired value — this IS idempotent, always safe to replay. With `features.counterIncrement` **and** `features.idempotencyKey`, prefer queuing taps as deltas, each with its own key (see Conflict resolution).

### Conflict resolution

Two devices edit the same track name, or toggle the same tick. Recommended policy: **last-write-wins, server authoritative after pull**. When reconciling pull:

- If server row differs from local, and local is not `dirty`: take server value (silent overwrite).
- If server row differs and local IS `dirty`: push local on next push cycle; accept whatever server returns. For deletes specifically: if server shows a track the user deleted locally (and the delete is still queued), push the delete. If the user edited a track the server has deleted, create a new track with the local name + type.

Counter ticks are the trickiest case — if both devices incremented the same tick offline, both push the same absolute value and one increment is silently lost. Note this is **not** a last-write-wins timing problem you can fix with a timestamp: both writes carry the same wrong value. The real fix is a commutative operation. When `features.counterIncrement` and `features.idempotencyKey` are both `true` (§1), send user taps as signed deltas to `POST /api/ticks/increment` and let the server compose them; concurrent increments then merge correctly. An increment isn't safe to retry by itself, so give each queued delta a new `Idempotency-Key` when it is queued, keep the key with the queued change until the server answers, and resend it on every retry (§1, Retrying writes safely). With `counterIncrement` alone, a retried increment whose first answer was lost counts twice: an offline queue that retries should then stay on `set`. While the flags are `false`, fall back to `POST /api/ticks/set`, live with the lost-increment risk for v1, and consider a subtle UI hint when a counter was edited on multiple devices.

### Offline queue

All writes go to the local DB first (optimistic). A `WorkManager` job with `NetworkType.CONNECTED` constraint drains the dirty queue. On `401` stop the worker and surface a re-auth prompt. On `5xx` exponential-backoff retry.

---

## 5. Gotchas and non-obvious behaviors

- **`OCS-APIRequest: true` is not optional.** Without it, Nextcloud's router may return HTML login pages or 404s instead of JSON, and the error will be cryptic. Hardcode this in your HTTP client.
- **Boolean encoding.** Every boolean flag (`includeArchived`, `includeRuns`, `includePrivate`, `private`, `archived`, `allowDuplicate`, `allowDuplicateNote`) takes `true`/`false`, `1`/`0`, `on`/`off` or `yes`/`no` in any case, or a JSON boolean. Anything else, an empty value included, answers `400` `<name> must be true or false`, checked before anything else. Older servers read every non-empty string but `false` as true, so send `true`/`false`.
- **Reorder puts unlisted tracks last.** `PUT /api/tracks/reorder` numbers the listed tracks `1..n` and the rest (archived ones, or ones you didn't know about) after them, in their previous order. Send the tracks you show, which should be active ones only: a list naming an archived track changes nothing (`423` with `Prefer: handling=strict`).
- **An older server ignores `note` on tick calls without an error.** It drops the unknown parameter and answers `200`, so the note is lost. Check `features.notes` before sending one.
- **Missing `note` and empty `note` differ.** Leave the parameter out to keep the day's note; send it empty to delete it.
- **An older notes server ignores `appendNote` the same way.** Check `features.notesAppend` before sending one, and say "needs a newer Tickbuddy" rather than lose the text.
- **Ticks on archived tracks are quietly dropped, unless you ask to be told.** Without `Prefer: handling=strict`, `toggle`, `set` and `increment` answer `200` with the unchanged state rather than an error, so an upload queue never stalls on one; reconcile from the response or the next pull. With it they answer `423` (`reason: "archived"`): drop that one queued write. Check `Preference-Applied` to know which you got.
- **`value` on boolean ticks is always 1** in `GET /api/ticks`. Don't write UI logic that assumes it could be 2. Don't send a value to `/toggle`.
- **Every answer writes a yes/no day as 1 or 0**, as `GET /api/ticks` does. Read a yes/no value as 'above 0'.
- **`toggle`, `set` and `increment` reject a date that isn't `YYYY-MM-DD` with `400`.** `2026-2-3` and `2026-02-30` included; nothing is stored. Send `LocalDate.toString()`.
- **Stats needs the client's today.** Send `today` on every `GET /api/stats`: where a streak ends depends on whether today is still open, and the server's date (usually UTC) can be a day off for the user.
- **Date range query is inclusive on both ends.** `from=2026-04-01&to=2026-04-30` includes both the 1st and the 30th.
- **Private tracks are soft-hidden, not encrypted.** Any client that reads `GET /api/tracks` sees them. The `private` flag controls default visibility in the web UI (there's a "Show private tracks" toggle) and whether they appear in exports. The mobile app should offer the same UX — a toggle/PIN gate on showing private tracks — but do not rely on `private` for any security claim.
- **No pagination.** Track and tick endpoints return all matching rows. Ticks are bounded by the `from/to` window. Tracks are capped at 99 per user so unbounded list is fine.
- **No push / websockets.** The mobile app has to poll.
- **Capabilities live on the core endpoint, not the app endpoint.** Version/feature discovery is `GET /ocs/v2.php/cloud/capabilities` (§1) — under `/cloud`, not `/apps/tickbuddy`. It still needs `OCS-APIRequest: true`. If `data.capabilities.tickbuddy` is absent, the app isn't installed on that server; treat it as a setup failure, not an empty result.
- **Don't gate features on the version string.** Parse `apiVersion` (int) or check individual `features` flags. String-comparing `version` ("1.0.5" vs "1.0.10") is a footgun.
- **Nextcloud hosts this app; the domain is NOT under our control.** Don't assume HTTPS, don't pin certificates. Allow any user-supplied hostname that validates via system trust store.
- **Time zones in `exportedAt`.** The export timestamp uses the server's timezone (PHP `date('c')`). Don't rely on it matching the user's timezone.
- **`OCS-APIRequest` header is case-insensitive in HTTP, but Nextcloud reads it as given.** Most HTTP clients normalize — verify yours does.

---

## 6. Minimal curl examples for manual testing

```bash
NC=https://cloud.example.com
USER=alice
APP_PASS=xxxx-xxxx-xxxx

# Discover version + features (core endpoint, note the /cloud path)
curl -u "$USER:$APP_PASS" \
  -H "OCS-APIRequest: true" -H "Accept: application/json" \
  "$NC/ocs/v2.php/cloud/capabilities"
# → look for .ocs.data.capabilities.tickbuddy

# List tracks
curl -u "$USER:$APP_PASS" \
  -H "OCS-APIRequest: true" -H "Accept: application/json" \
  "$NC/ocs/v2.php/apps/tickbuddy/api/tracks"

# Create a boolean track
curl -u "$USER:$APP_PASS" \
  -H "OCS-APIRequest: true" -H "Accept: application/json" \
  -d "name=Meditate&type=boolean" \
  "$NC/ocs/v2.php/apps/tickbuddy/api/tracks"

# Toggle today
curl -u "$USER:$APP_PASS" \
  -H "OCS-APIRequest: true" -H "Accept: application/json" \
  -d "trackId=1&date=2026-04-24" \
  "$NC/ocs/v2.php/apps/tickbuddy/api/ticks/toggle"

# Fetch a range
curl -u "$USER:$APP_PASS" \
  -H "OCS-APIRequest: true" -H "Accept: application/json" \
  "$NC/ocs/v2.php/apps/tickbuddy/api/ticks?from=2026-04-01&to=2026-04-30"

# Where does the history start and end? (404 = server predates features.tickBounds)
curl -u "$USER:$APP_PASS" \
  -H "OCS-APIRequest: true" -H "Accept: application/json" \
  "$NC/ocs/v2.php/apps/tickbuddy/api/ticks/bounds"

# One track's ticks (features.trackFilter; an older server answers every track)
curl -u "$USER:$APP_PASS" \
  -H "OCS-APIRequest: true" -H "Accept: application/json" \
  "$NC/ocs/v2.php/apps/tickbuddy/api/ticks?from=2026-01-01&to=2026-11-15&trackId=1"

# Tick a track with a public link: no headers, no credentials (features.publicLinks)
curl -fsS -m 10 --retry 3 "$LINK"
printf 'Backup OK' | curl -fsS --data-binary @- -H 'Content-Type: text/plain' "$LINK"

# First and last note per track (404 = server predates features.notesBounds)
curl -u "$USER:$APP_PASS" \
  -H "OCS-APIRequest: true" -H "Accept: application/json" \
  "$NC/ocs/v2.php/apps/tickbuddy/api/notes/bounds"
```

If any of those return HTML, you forgot `OCS-APIRequest: true`.

---

## 7. Checklist for a minimum-viable mobile client

- [ ] Server URL + login + app password entry with validation round-trip (`GET /api/tracks` with the credentials — a 200 proves all three)
- [ ] Read `GET /ocs/v2.php/cloud/capabilities` on connect: confirm `tickbuddy` is present (app installed), cache `version` + `features`, gate optional code paths on the flags
- [ ] Credentials in Keystore-backed encrypted storage
- [ ] Local SQLite mirror with `dirty` / `deleted` flags
- [ ] Read: pull tracks on open, pull ticks for visible range
- [ ] Write: optimistic local apply, queued push, retry on network
- [ ] Today screen: grid of tracks with checkbox (boolean) / ±buttons (counter)
- [ ] History screen: scrollable back by day, matches web "View journal"
- [ ] Track management: add/edit/delete/reorder, respect 99-track limit
- [ ] Private tracks: local toggle to show/hide, no security claim
- [ ] 401 handler that clears session and prompts re-auth
- [ ] Handle `type` immutability in UI (no "change type" button)
- [ ] Don't send `value=0` to `/toggle`; don't send toggles to counter tracks
- [ ] Show installed backend `version` in an About/server-info screen
- [ ] Archive/restore only when `features.archivedTracks` is set; send the device's today as `archivedAt`
- [ ] Gate `tickBounds` / `counterIncrement` / `booleanSet` / `stats` / `notes` / `notesAppend` / `trackFilter` / `notesBounds` / `syncDelta` code paths on capability flags so the app upgrades behavior automatically against newer backends, with a working fallback when each is `false`

Nice-to-have:
- [ ] Nextcloud Login Flow v2 instead of pasted app password
- [ ] Widget for today's boolean tracks
- [ ] Export/import UI using `GET /api/export` and `POST /api/import/json`
- [ ] Notification/daily reminder (purely client-side)
