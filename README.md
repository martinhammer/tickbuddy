# Tickbuddy

Tickbuddy is a daily habit and event tracker for Nextcloud.

Tickbuddy lets you keep track of what happens each day, such as your meditation, exercise, or how many cups of coffee you had. Your scripts and AI agents can also log automatically, for example to record nightly backups. Tickbuddy is flexible: use it for habits, chores, keeping an eye on automations, or anything else that matters to you. Over time, analyse patterns and statistics with the built-in analytics.

Tickbuddy is published on the [Nextcloud app store](https://apps.nextcloud.com/apps/tickbuddy) and comes with a rich set of companion apps: 
- [Tickdroid](https://github.com/martinhammer/tickdroid), the Android app, available on [F-Droid](https://f-droid.org/packages/com.martinhammer.tickdroid/)
- [Tickcli](https://github.com/martinhammer/tickcli), a command-line client for your scripts and automations
- [TickLLMe](https://github.com/martinhammer/tickllme), an MCP server that lets your AI agents log and read your entries

You can learn more about Tickbuddy and the companion apps over at [tickbuddy.app](http://tickbuddy.app).

### Features

Key features available now:
* Four track types: Yes/No, Counter, Number, Choice
* Today screen to tick each track for one day, with the last seven days, the current streak, goal definition, status, hint and goal streak, and the day's note
* Journal screen in two layouts (days down or tracks down), with a choice of which days can be changed, notes in the cells, and "Go to date"
* Tracks screen to add, rename, reorder, archive, restore and delete tracks (i.e. events to be tracked), and to import and export
* Short free-text notes on any track's day
* Per track goal definition and tracking
* Analytics screen with stats and various visualizations
* Nextcloud dashboard widget
* Import/export data in JSON format
* Import data from Tickmate backup file
* Public links (also known as ping URLs or webhooks) let your scripts and home automations tick a track, or read it, without an app password
* A rich set of APIs leveraged by companion apps: [Tickdroid](https://github.com/martinhammer/tickdroid), [Tickcli](https://github.com/martinhammer/tickcli), [TickLLMe](https://github.com/martinhammer/tickllme)

Planned features:
* Analytics enhancements
* Potential further enhancements to goals
* Migration options from other tools
* Support for translations and accessibility
* Maybe even a smartwatch app

Please refer to the [roadmap](https://tickbuddy.app/features#roadmap) for a more complete list of upcoming features and ideas.

### Motivation
Tickbuddy started as a habit tracker for Nextcloud, motivated by the lack of such an app in the Nextcloud ecosystem. Whilst habit tracking is still the major use case, it has been evolving towards a more flexible "daily everything-tracker" concept which supports many use cases beyond its original scope, in particular via integration with automations and AI agents.

The original inspiration for Tickbuddy and Tickdroid was the "one-bit journal" Android app [Tickmate](https://f-droid.org/en/packages/de.smasi.tickmate/).

This is a personal hobby project. Significant portion of the code has been written by Claude Code.

### Found a bug? Do you have some suggestions or a feature request?

Feel free to get in touch and/or submit an issue.

### Screenshots

Today screen
![Screenshot of view journal screen](img/Today_20261207.png)

Journal screen
![Screenshot of edit journal screen](img/Journal_20261207.png)

Analytics screen
![Screenshot of analytics screen](img/Analytics_20261207.png)

Tracks screen
![Screenshot of settings screen](img/Tracks_20261207.png)

Dashboard Widget
![Screenshot of dashboard widget](img/Dashboard_20261207.png)
