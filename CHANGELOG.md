# Changelog

## 0.22.0 (2026-12-23)

Support for API tokens limited to projects. No existing method changes its signature.

- `vps()->get()` and `baremetal()->get()` throw an `APIError` with status 404 (so `isNotFound()` works) instead of a plain `RuntimeException`. `APIError` now extends `RuntimeException`, so a `catch (\RuntimeException)` around them still works. The message keeps the text and ends in "not found"; with a limited token it says the resource may be outside the projects of the token. `projects()->get()` says the same.
- `isLimited()` is true once an answer carried the `X-CubePath-Limited` header, which the API sends on every answer to a token limited to projects. It never goes back to false.
- `account()->me()` (`GET /account/me`, scope `account:read`) returns the account with `project_access`: mode, the projects the token reaches and whether the token is limited.
- `isForbidden()` of `APIError` (already there) is documented for the 403 of the routes of the organization.
- README: a "not found" can also mean "outside the projects of the token", and a create call without a project id gets `project.id_required`.

## 0.21.0 (2026-12-19)

- Notification channel types PagerDuty, Squadcast, signed webhook, Teams and Telegram: `createNotificator()` documents the `config` of each type.
- `listNotificatorTypes()` (`GET /triggers/notificators/types`) returns the types and the settings of each one.
- `rotateNotificatorSecret()` creates a new signing secret for a signed webhook channel; the previous one works for 24 hours.
- Secret settings in `config` come back masked for every type, Slack and Discord included. A new signed webhook returns its `signing_secret` once.
- `listNotificatorTypes()` docblock follows what the API serves (no `needs_plan`). `rotateNotificatorSecret()` returns the whole channel with the new `signing_secret`.
