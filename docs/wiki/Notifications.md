# Notifications

Channels: e-mail, SMS (REST API, presets for 46elks and Twilio), Telegram, Signal, webhook (Slack, Teams, Discord or generic JSON), ntfy and Web Push.

## Set up a channel

**Configuration → Notifications.** Every channel has its own tab with its settings and a test button. A green dot marks channels that are configured and switched on.

## Switch a channel on or off

Every channel has an enable switch. A channel can be configured but switched off, and then no alert rule uses it. For example, with e-mail, Telegram, webhook and SMS configured and e-mail and Telegram switched off, alert rules can only offer webhook and SMS.

## ntfy

Topic and optional access token (for a reserved topic) each have their own field. You can use your own ntfy server instead of ntfy.sh.

## Web Push

Subscribe a browser or an installed app from the Web Push tab. Tapping a push notification opens the device page of the alert. See [Mobile and themes](Mobile-and-themes).

## Testing

Use the test button on each tab. Test sends are recorded in the Audit log as for example "Sent an SMS test". To test the channels of the separate watchdog container, see its wiki.
