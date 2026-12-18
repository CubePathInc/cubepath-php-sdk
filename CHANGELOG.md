# Changelog

## Unreleased

- Notification channel types PagerDuty, Squadcast, Better Stack, signed webhook, Teams and Telegram: `createNotificator()` documents the `config` of each type.
- `listNotificatorTypes()` (`GET /triggers/notificators/types`) returns the types and the settings of each one.
- `rotateNotificatorSecret()` creates a new signing secret for a signed webhook channel; the previous one works for 24 hours.
- Secret settings in `config` come back masked for every type, Slack and Discord included. A new signed webhook returns its `signing_secret` once.
- `listNotificatorTypes()` docblock follows what the API serves (no `needs_plan`). `rotateNotificatorSecret()` returns the whole channel with the new `signing_secret`.
