# RivianTrackr Owner Requests

A board on riviantrackr.com where owners post Rivian software bugs and feature wishes and upvote them. Claude checks new requests for duplicates before they are posted, and matches Rivian release notes to open requests so they move to In early access and Shipped on their own (after one click of approval).

## What it does

- **Board** at `/requests/` (`[riviantrackr_requests]`): search, Top / Trending / New / Planned / Shipped tabs (Trending ranks member votes from the last 21 days), Bugs and Wishes chips and a vehicle filter. Every published request is in the HTML, so the page caches whole on Cloudflare.
- **Request pages** at `/requests/{slug}/` with the vote button, type, status, vehicle and comments (the passkeys comment section). Planned shows its source when there is one. In early access and Shipped link to the release. An optional reply from RivianTrackr shows under the request. Follow lets a member hear when it's planned or ships without voting. Under the title, a history line shows when it was Planned, reached early access and shipped. The og:image and twitter:image is a 1200×630 card laid out like a board row (vote box, title, logo, status) drawn with GD into `uploads/rtr-cards/`.
- **Editing**: moderators only (Edit on the request page, REST `edit`). Members can't change a request once posted.
- **Votes**: one upvote per member per request, can be undone. Reading is open to everyone. Posting and voting need a free account. A signed-out reader who taps Vote goes through sign-in or signup and comes back with the vote counted.
- **Duplicate check**: when a member presses Continue, the site picks about 40 candidates by wording plus everything Planned or in early access, and Claude (Opus 5.5, low effort) returns the ones that ask for the same thing, each with a one-line reason. Only IDs from the candidate list are accepted. The member picks Vote instead (optionally adding their text as a comment) or Mine is different. Members only, 10 checks an hour each, cached by text, 8 second timeout with a fallback to wording matches. Only the request text and public titles are sent to Claude.
- **Release check**: when a `rivian-software-updates` post is saved with an Early access or Released date, a cron job a minute later asks Claude which open requests the notes cover. Every match must quote the notes word for word. Matches wait under Owner requests → Release matches. Approve moves the request to In early access or Shipped, linked to that post. When the post later gets its Released date, linked requests move to Shipped automatically with no second AI call.
- **News check**: when a `news` article or blog post from the last 14 days is saved, a cron job a minute later asks Claude once which open requests it confirms Rivian is working on, each with a word-for-word quote and an "According to …" label. Matches join Release matches; Approve marks the request Planned with the article as its source.
- **Moderation**: a member's first request is held for approval, Akismet checks every request, 3 requests a day per member, and a Report link on requests and their comments.
- **Newsletter**: answers `riviantrackr_newsletter_requests` so RivianTrackr Weekly lists requests newly Planned in its window and up to four new requests by votes.
- **Emails**: one email to the author, voters and followers the first time a request is Planned or In early access, and one when it ships, in the passkeys plugin's branded template (plain text without it) (members can turn it off). Alerts to the owner for held requests, reports and release matches.
- **Board summary**: an opt-in email a day (8 AM site time, the day before) or a week (Mondays, the week before) with what was added, planned, put in early access or shipped. Votes and comments don't count, and nothing is sent when there is nothing to report. Members pick Off, Daily or Weekly on the Notifications tab (passkeys 1.20.0), or switch and stop from the email's footer.
- **My account**: a Requests tab on the passkeys account page listing what the member posted and voted for, with the email setting.
- **SEO**: the board is indexed. Requests are noindex until they have 10 votes (setting), and closed ones stay noindex.
- **What's new** at `/requests/whats-new/` (`[riviantrackr_requests_whats_new]`) from `WHATS-NEW.md`.

## Setup

1. Upload to `wp-content/plugins/riviantrackr-requests` and activate. Activation creates the votes table and two draft pages: Owner requests (`/requests/`) and its What's new child page.
2. The Anthropic key comes from `RTR_ANTHROPIC_API_KEY` in `wp-config.php`, or the tire guide's `RTG_ANTHROPIC_API_KEY`. Refusal fallback is on (`fallbacks: "default"`), so a declined request reruns on a fallback model inside the same call.
3. Owner requests → Settings: alert email, Claude on or off, the vote count for indexing.
4. Seed a few requests, then publish the two pages. Exclude nothing from caching: per-user state comes from `admin-ajax.php?action=rtr_state`, which sends no-cache headers.

Works with riviantrackr-passkeys (account tab, comment section, sign-in pages), rivian-software-updates (release meta), Akismet and the Cloudflare plugin (the board is purged with each request). Each is optional.

## Data

- Post type `rt_request`. Meta: `_rtr_type` (bug, wish), `_rtr_status` (open, planned, early, shipped, closed), `_rtr_votes`, `_rtr_vehicle`, `_rtr_update_id`, `_rtr_source_url`, `_rtr_source_label`, `_rtr_closed_reason`, `_rtr_closed_note`, `_rtr_duplicate_of`, `_rtr_check`, `_rtr_reports`, `_rtr_report_why`, `_rtr_official`, `_rtr_followers`, `_rtr_planned_at`, `_rtr_history`, `_rtr_planned_mailed`.
- Table `{prefix}riviantrackr_request_votes` (request_id, user_id, created; unique per pair).
- On update posts and articles: `_rtr_suggestions`, `_rtr_release_hash`, `_rtr_news_checked`.
- User meta: `riviantrackr_requests_email_off`, `riviantrackr_requests_summary` (daily or weekly; missing means off), `_rtr_summary_sent`, `_rtr_following`, `_rtr_hits_*` (rate limits).
- Option `riviantrackr_requests_options`.

## REST

Namespace `riviantrackr-requests/v1`, all POST, signed-in members only: `vote`, `check`, `submit`, `report`, `edit`, `delete`, `follow`. State comes from `admin-ajax.php?action=rtr_state`.

## Hooks

- `riviantrackr_requests_status_changed` (action): `$id, $status, $old`.

## Tests

```bash
composer install
vendor/bin/phpunit
```
