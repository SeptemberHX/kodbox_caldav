<?php
return array(
	// meta
	'calDav.meta.name'  => 'CalDAV Calendar',
	'calDav.meta.title' => 'CalDAV / ICS Task Calendar',
	'calDav.meta.desc'  => 'Expose the current user\'s tasks from the Project/Task plugin to calendar clients (Apple Calendar, Thunderbird, DAVx5, Outlook, Google Calendar) as a standard CalDAV account or a webcal/ICS subscription. Runs inside kodbox as the logged-in user, so no kodbox username/password needs to be stored externally.',

	// config tabs
	'calDav.cfg.tabSubscribe' => 'Subscription',
	'calDav.cfg.tabFilter'   => 'Range & Filter',
	'calDav.cfg.tabDisplay'  => 'Display',
	'calDav.cfg.tabAdvanced' => 'Advanced',
	'calDav.cfg.tabAuth'     => 'Access',

	// config items
	'calDav.cfg.isOpen'     => 'Enable service',
	'calDav.cfg.isOpenDesc' => 'When off, all CalDAV / subscription links stop responding.',

	'calDav.cfg.pastMonths'     => 'Past months',
	'calDav.cfg.pastMonthsDesc' => 'Only include tasks within the last N months (and the future range), to keep the calendar small. 0 = no past limit.',
	'calDav.cfg.futureMonths'     => 'Future months',
	'calDav.cfg.futureMonthsDesc' => 'Include tasks within the next N months. 0 = no future limit.',
	'calDav.cfg.completedAgeMonths'     => 'Keep completed (months)',
	'calDav.cfg.completedAgeMonthsDesc' => 'Completed tasks finished earlier than N months ago are filtered out.',

	'calDav.cfg.calendarNamePrefix'     => 'Calendar name prefix',
	'calDav.cfg.calendarNamePrefixDesc' => 'Optional; prepended to every project calendar name.',
	'calDav.cfg.timezone'     => 'Timezone',
	'calDav.cfg.timezoneDesc' => 'Timezone used when generating events. Default Asia/Shanghai (UTC+8).',
	'calDav.cfg.defaultColors'     => 'Default colors',
	'calDav.cfg.defaultColorsDesc' => 'Comma-separated hex colors, assigned to project calendars in rotation.',

	'calDav.cfg.tokenTtlDays'     => 'Subscription token TTL (days)',
	'calDav.cfg.tokenTtlDaysDesc' => 'How many days the token inside subscription links stays valid. Default 365; reopen this page to get a fresh link after expiry.',

	'calDav.tips.line1' => 'Open "CalDAV Calendar" in the left main menu to get your subscription / account links.',
	'calDav.tips.line2' => 'webcal/ICS links are read-only one-way subscriptions (no password); the full CalDAV account uses your kodbox username + password.',
	'calDav.tips.line3' => 'If your server runs Apache and drops the auth header, configure .htaccess as described in the readme.',

	// front-end UI
	'calDav.ui.title'         => 'CalDAV Calendar',
	'calDav.ui.subTitle'      => 'Subscribe your tasks into any calendar client',
	'calDav.ui.loading'       => 'Loading…',
	'calDav.ui.loginFirst'    => 'Please log in first to see your subscription links.',
	'calDav.ui.perProjectHint'=> 'Single-project subscriptions follow this pattern (projectId per project):',
	'calDav.ui.notOpen'       => 'The plugin service is disabled. Turn on "Enable service" under "Range & Filter".',
	'calDav.ui.empty'         => 'No project data. Make sure the Project/Task plugin is installed and you have tasks.',
	'calDav.ui.allCalendars'  => 'All projects (combined)',
	'calDav.ui.perProject'    => 'Per-project subscriptions',
	'calDav.ui.webcalTitle'   => 'webcal / ICS subscription (read-only, no password)',
	'calDav.ui.caldavTitle'   => 'Full CalDAV account (read-only)',
	'calDav.ui.serverUrl'     => 'Server URL',
	'calDav.ui.username'      => 'Username',
	'calDav.ui.password'      => 'Password',
	'calDav.ui.usePwd'        => 'your kodbox login password',
	'calDav.ui.copy'          => 'Copy',
	'calDav.ui.copied'        => 'Copied',
	'calDav.ui.regen'         => 'Refresh links',
	'calDav.ui.openInClient'  => 'Open in calendar',
	'calDav.ui.webcalHelp'    => 'Copy a link into Outlook / Google Calendar / Apple Calendar (subscribed) / Thunderbird to subscribe.',
	'calDav.ui.caldavHelp'    => 'In DAVx5 / Apple Calendar / Thunderbird, add a CalDAV account using the server URL below and your kodbox username + password. Read-only: creates/edits/deletes in the calendar app are NOT written back to kodbox (edit tasks inside kodbox).',
);
