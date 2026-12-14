# Changelog

## [0.1.2] - 2026-12-14

### Changed
- What's new opens as a dialog from the board footer, built like the tire guide's Changelog: title and bordered close button, scrolling body, bottom sheet on phones, a dot until this browser has opened the newest release (localStorage `rtr_seen_version`), and an Open as a page link. Native `<dialog>`, so Escape, focus and the backdrop come from the browser. The link still goes to the page without JS.
- Release cards restyled to match the tire guide (gold version pill, Latest badge, dot bullets). `WhatsNew::list_html()` renders them for both the page and the dialog.

## [0.1.1] - 2026-12-14

### Changed
- Request pages print Mediavine's no-ads marker, so they load without ads like the board and What's new pages. Filter `riviantrackr_requests_no_ads` turns it off.

## [0.1.0] - 2026-12-13

### Added
- Owner requests board, request pages, upvotes, post form with Claude duplicate check, release-notes check with one-click approval, held first requests, Akismet, reports, ship emails, My account tab, SEO rules and What's new page.
