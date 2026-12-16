---
paths:
  - "lib/Dashboard/**"
  - "src/dashboard.ts"
  - "src/dashboard.css"
  - "src/dashboardApp.ts"
  - "src/components/DashboardWidget.vue"
---

# Dashboard widget

How Nextcloud's dashboard behaves (`load()` on every visit, lazy import, 288 × 424px,
no buttons for Vue widgets): the nextcloud `dashboard-widget` skill. Tickbuddy's
widget follows it.

`lib/Dashboard/WeekWidget.php` (`IIconWidget`) + `src/components/DashboardWidget.vue`: one row per **non-private** track (always hidden here, whatever the app's eye says) in journal order, the last seven days as heatmap squares (**today first**, on the left), and the current streak or break at the end. Read-only. Loads `GET /api/tracks`, `GET /api/stats?today=…` and the last seven days of `GET /api/ticks` (never the whole history); streaks and counter shading (`maxValue`) come from the stats, so they match Analytics. `today` is reactive state that follows midnight (timer) and tab focus/visibility, with a quiet reload on day change or when data is over 5 minutes old.

- **Columns**: `minmax(0, 1fr) 18px repeat(7, 16px) 34px`, `column-gap: 3px`: the name, the goal target (16px at the start of its own 18px column before the first square, empty without a goal), seven 16px squares, the number. The name text fills its column (`flex: 1 1 auto; min-width: 0`), so a short name never breaks mid-word.
- **Goals**: the target is grey (`--color-text-maxcontrast`), and `--color-primary-element` when the goal is needed today or overdue (`isNeededState`); then today's square, while still open, gets a solid 2px inset outline in that colour instead of the grey dashed one (other states keep the dashed one). The row link spans the name and the target, with no hover background (a pointer and the tooltip; on `:focus-visible` core's link focus ring, a 2px `--color-main-text` outline, drawn inside). A track with a goal always gets one tooltip on it: the name as the bold title (as a square's), then the target (12px, aria-hidden, the tooltip's text colour) and the sentence and state as Today's goal line writes them (`goalSummary`: "At most 16 per week · 16 under the limit", "At least 100 per month · 17 more by 31 Dec", "… · On target so far"; no period added, "Met this week" keeps its own); the link's `aria-label` keeps words ("Coffee. Goal: at most 16 per week, 16 under the limit"); both from `widgetGoalText`. A track without a goal keeps the name tooltip only when the clamp cuts the name, the name bold there too (the title alone). The Streak/Break column counts days and its tooltip stays the widget's own ("Streak since …", "Break since …"), with no goal in it. From the tracks' `goal` and the stats' `goals`, so no extra request.
- **The widget id `tickbuddy-week` is permanent**: it is stored in every user's dashboard layout. `WeekWidget::ID` and `WIDGET_ID` in `src/dashboard.ts` must match. A future editable widget gets its own id.
