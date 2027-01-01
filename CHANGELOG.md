# Changelog

## [1.5.2] - 2027-01-01

### Fixed
- **Requests list on an open foldable, tablets and small laptops.** Between 783px and about 1280px wide the title column had no width left, so titles ran one letter per line and the table ran past its card. Columns now tighten first, then Author and Date, the Vehicle column and Similar step aside as the list gets narrower. Where the Vehicle column is hidden, the models sit under the type. The list measures its own width, so it works with the WordPress menu open or folded.

## [1.5.1] - 2026-12-29

### Fixed
- Dates in the lines under a request's title use the same font and size as the words beside them.

## [1.5.0] - 2026-12-28

### Changed
- **The summary email is weekly for every member until they choose.** It was off until they turned it on. Members who turned off emails about their requests don't get it by default. The weekly footer says why they get it.

### Fixed
- Off is saved as a choice. Before, it was the same as never choosing.

## [1.4.3] - 2026-12-24

### Changed
- The vehicle picker on the board stays a 14px chip on desktop and goes to 16px on touch screens, so iPhones don't zoom in when it opens.

## [1.4.2] - 2026-12-21

### Removed
- **Owner requests in RivianTrackr Weekly.** The plugin no longer answers `riviantrackr_newsletter_requests` (`Digest` is gone), so the newsletter leaves out its "From the requests board" section, in new issues and on past issue pages. The summary email covers this now.

## [1.4.1] - 2026-12-21

### Changed
- **Cleaner summary email.** "RivianTrackr Owner requests board" sits above the heading and in the footer line. The heading says what happened in one sentence ("3 owner requests shipped last week") and the next one covers the rest. Sections are Shipped, Early access, Planned and New, each with a line on what it means. Type labels are gone, votes show only on new requests, titles have no underline, and new requests link out through the button. Needs passkeys 1.20.1 for the board name and footer line.

## [1.4.0] - 2026-12-21

### Added
- **Board summary email** (`Summary`). Members pick Off, Daily or Weekly on My account → Notifications (needs passkeys 1.20.0; older versions don't show the row). Off until they choose, kept in user meta `riviantrackr_requests_summary`. At 8 AM site time a cron job covers the day before, and on Mondays the week before, Monday through Sunday.
  - What counts: requests added, moved to Planned, put in early access or shipped in that time, read from `Requests::history()`. Votes and comments don't. With nothing to report, nothing is sent.
  - Sections in that order of news: shipped, early access, planned, new. Most votes first, five rows a day or three a week, then a link to the rest on the board. A request posted and planned in the same window is listed once, as planned.
  - Footer links switch between daily and weekly or stop it. They are signed, show a button first (mail scanners open links) and work as one-click unsubscribe.
  - Sent 50 at a time, once per member and period (`_rtr_summary_sent`), so a rerun never sends twice. The next run is booked each time, so it stays 8 AM when the clocks change.
- `Notifier::send()` is public and takes extra mail headers.
- **Email when a request is planned.** The first time a request moves to Planned or In early access, its poster, voters and followers get one email (`Notifier::PLANNED_EVENT`, a minute after the change so the source or release saved with it is in, sent once per request via `_rtr_planned_mailed`). It carries the source label and link, or the release notes. Opt-outs are respected, and the Shipped email still follows when it ships. Requests already Planned before this release get no email until their next step.
- **Planned check on new articles** (`NewsCheck`). When a `news` article or blog post published in the last 14 days is saved, a cron job a minute later asks Claude (low effort, once per article via `_rtr_news_checked`) which open requests it confirms Rivian is working on. Each match must quote the article word for word and comes with an "According to …" source label. Matches join Requests → Release matches and the owner gets an email; Approve marks the request Planned with the article as its source and the label as its message. Software update posts are left to the release check. Post types via the `riviantrackr_requests_news_post_types` filter.
- **History line on request pages.** Under "Posted by", a muted line shows when a request was Planned, reached early access and shipped, like "Planned Dec 17 · Early access Dec 30 · Shipped Jan 8, 2027". Steps are recorded from now on in `_rtr_history`; for older requests the current step falls back to the Planned time or the release's Early access since / Released date. Open and closed requests show no line. A step that wraps on a phone doesn't start with a dot.

### Changed
- Member email footnotes, the Notifications setting and the Follow toast now say "planned or ships".

## [1.3.5] - 2026-12-19

### Changed
- **Links in the reply from RivianTrackr.** Web addresses (http and https only) typed into the "From RivianTrackr" note show as links in the article link style. riviantrackr.com links open in the same tab, others in a new tab with `rel="noopener"`. Trailing punctuation stays outside the link, and long addresses wrap. Everything else in the note is still escaped as plain text.

## [1.3.4] - 2026-12-15

### Changed
- **Admin in sentence case.** Insights table headers and the requests list footer drop the uppercase and tracking. Nothing visible to owners.

## [1.3.3] - 2026-12-15

### Changed
- **Clearer fields and focus.** Text fields, the outline buttons and the option chips in the post form use the site's control border (`--rtc-control-line`, 3:1 in both modes), and focus rings use `--rtc-focus`: brass in light, gold in dark. A focused field gets a 2px ring instead of the gold glow.
- **Colors come from the site.** Every color reads the site's `--rtc-*` token, with the dark value as fallback, so a palette change on riviantrackr.com reaches the board without a plugin release. The light block only keeps the tokens the site may not have yet (deep, green, blue, red).
- **40px tap areas on phones.** The status tabs, the Bugs/Wishes chips, the vehicle picker, the similar-request buttons and Unfollow are 40px tall at 600px and below (were 36px).
- **No text under 12px.** The "votes" label in the account tab was 11px.
- **Admin:** Insights stat labels are sentence case, and table headers are 12px (were 11px).

## [1.3.2] - 2026-12-15

### Changed
- **No gold dot on "What's new".** The footer link is plain text now and no longer tracks the last version seen.
- **Plainer empty board.** With no requests in view, the board says "No requests match." instead of "Nothing here yet. Be the first to post one."

## [1.3.1] - 2026-12-15

### Changed
- **New share card.** The 1200×630 image for links on X and Threads now looks like a row on the board: the vote box (gold chevron, count, "votes") on the left, the title on the right at 64px (or 50px over three lines), the RivianTrackr logo and "Owner requests" above, the status in brass and riviantrackr.com/requests below. Full-bleed paper, no inner card or pill. Drawn at 2× and scaled down for smooth corners. Logo in `assets/card-logo.png`. Every card is redrawn on its next share.

## [1.3.0] - 2026-12-15

### Added
- **Insights** (Owner requests → Insights, editors and admins): total votes (with X and Threads votes), members who voted and how many are new this week, votes per voter (average and median), votes this week against the week before, requests and votes per request, members who posted, follows. A votes-per-day chart (from the first vote, 7 to 30 days), Top 5, Bottom 5 (open requests with the fewest votes), Biggest growth (member votes in the last 7 days against the 7 before), Most active voters, a votes-per-voter breakdown, and requests and votes by status, type and model. Published requests only, cached for 10 minutes and cleared when a request is saved or changes status.

### Changed
- The wp-admin sidebar item is "Requests" instead of "Owner requests".

## [1.2.3] - 2026-12-14

### Changed
- **Less space before the comments on desktop.** About 40px now sits between Follow and Report and "Add a comment", down from about 150px. The theme's container and comments padding are trimmed on request pages at every width, 32px on phones as before.
- **Tap targets.** The "← Owner requests" back link and the board's "What's new" link have 40px tap areas without moving anything.
- **iPhone mono font.** The admin mono stack starts with `ui-monospace`.

## [1.2.2] - 2026-12-14

### Added
- With RivianTrackr Passkeys 1.17.0 or later, the account Overview gets a "Request votes" tile (`riviantrackr_passkeys_overview_stats`) and the member's latest posted requests and votes in Recent activity (`riviantrackr_passkeys_overview_activity`). The automatic vote on their own request is left out. New `Votes::latest_for_user()`.

## [1.2.1] - 2026-12-14

### Changed
- With RivianTrackr Passkeys 1.16.0 or later, the Email updates setting is an "Owner requests" switch on My account → Notifications (`riviantrackr_passkeys_notifications` filter, saves as it changes). The Requests tab shows "Email updates are on/off. Manage emails" in its place, and emails link to `#notifications`. Older passkeys versions keep the form on the Requests tab.

## [1.2.0] - 2026-12-14

### Added
- Trending tab, after Top: open requests with member votes in the last 21 days, most first (`data-trend`, `Votes::recent()`), `?tab=trending`.
- Reply from RivianTrackr: an optional note (up to 600 characters) set in wp-admin or the moderator panel, shown under the request in the same box as the Update notes in articles (gold-tinted card, thin gold border, brass label), labelled From RivianTrackr (`_rtr_official`).
- Follow, Edit and Report on the request page are outlined pill buttons with icons, Report on the right. Following turns the Follow pill gold.
- Follow: a Follow button on the request page for members who want the shipped email without voting. Hidden for voters, who hear anyway. REST `follow`, kept in `_rtr_followers` (post) and `_rtr_following` (user). The shipped email goes to followers too, worded for them. My account → Requests lists them under You follow, each with an Unfollow button (shipped ones drop off).
- Share card: each request page's og:image and twitter:image is a 1200×630 card with the title, votes and status, drawn with GD into uploads/rtr-cards/ and redrawn when those change.
- Newsletter section: the `riviantrackr_newsletter_requests` filter gives RivianTrackr Weekly the requests newly Planned in an issue's window (`_rtr_planned_at`, set the first time a request is Planned or In early access) and up to four new requests by votes.

## [1.1.1] - 2026-12-14

### Removed
- Members can no longer edit their requests. Once approved, a request could be rewritten without another look, so Edit and REST `edit` are moderators only now. Taken out of What's new.

## [1.1.0] - 2026-12-14

### Added
- Planned tab on the board, between New and Shipped. It lists the requests marked Planned or In early access, newest first, matching the planned count in the header. They stay in Top and New too. On phones the tabs fit the board width.
- Requests → Tidy up: Claude reads the open and held requests and suggests a clearer title and description for the ones that need it, keeping the owner's meaning and voice. Each suggestion shows the current text, with the new title and description to edit, then Apply or Skip. A skipped or tidied request isn't suggested again until its wording changes. The owner's original wording is kept on the request (`_rtr_original`), and Restore original on its edit screen puts it back. The scan runs from cron.
- Vehicle filter on the board, after Bugs and Wishes: All vehicles (default), R1T, R1S or R2. Requests for every model show under each one. `?vehicle=R2` links straight to it.
- Closed because: Hardware. The request page says "Closed. This board is for software, and this asks for a hardware change."
- Report asks why. A dialog offers Duplicate, Already in the software, Hardware, not software, Spam or an ad, Rude or offensive and Something else (comments get the last three), plus an optional note, with a hint to paste the original's link when Duplicate is picked. The reason and note are in the report email, in the request's edit box with who sent it, and on the Reported list. Stored per member in `_rtr_report_why`, cleared with the reports.
- The poster gets an email when their held request is approved ("Your request is live") and when it's closed or merged, with the reason and the closed note. Sent from cron a minute later, once each (`_rtr_approved_mailed`, `_rtr_closed_mailed`), skipped for editors and anyone who turned email off. A held request merged away gets only the closed email.

### Changed
- A Planned (or sourced Shipped) request reads "Planned – your message" instead of "Planned, according to …". The source text is shown as written, followed by a Source link when there's a link. A link with no text shows its site name.
- My account: the email setting is now Email updates, covering approved, closed and shipped.

## [1.0.0] - 2026-12-13

First stable release. Rolls up 0.1.0 through 0.1.4 and adds a Hardware type.

### Added
- Closed note: an optional one-line note (up to 280 characters) on a closed request, set in wp-admin or the moderator panel on the request page, shown after the closed reason.
- Removed the Hardware type. The board is software only: no Hardware filter or post option, and the five hardware requests were moved to the trash. A request saved with an unknown type reads as a wish.
- Closed requests no longer show on the Shipped tab. They're left off the board, and their own pages still load with the closed note.
- Every member's new request is held for approval, not only their first. Editors' own requests still go live. The post form and the thanks message say so.
- Admin sidebar: Held for a look sits under All requests with its own count and opens only the held requests. Reported shows there too while anything is reported. All requests no longer carries a count.
- All requests: the Add request button no longer runs into the Screen Options tab.
- Admin sidebar: Owner requests shows a count of everything waiting (held, reported, release matches, duplicates), and All requests shows held and reported.
- All requests: closed requests are left out unless you pick Closed, and the list sorts by votes, most first, unless you click another column.
- Duplicates: the board is scanned every morning at 8 (site time), and the alert address gets one email listing new suggestions. A suggestion is only emailed once. The scan button has room around it, and Duplicates sits above Settings in the menu.
- Requests → Duplicates: Claude scans every open request and suggests groups to merge, each with a new title and description for the request that stays. Edit the copy, untick any request, then Merge (votes move, the others close as duplicates) or Keep apart (that pair is never suggested again). The scan runs from cron.
- Request page: names up to three members who voted most recently (first names, the author left out), then the other members and the X and Threads votes as counts. Replaces the X and Threads line when anyone is named.
- My account, Requests: Your name on requests, on by default, lets members vote without their name shown. Changing it purges the pages that named them.
- A vote purges its request's page, so the names stay current.
- Phone: Top / New / Shipped spans the board's width, matching Type in the post sheet.
- My account, Requests: Email when it ships is a plain section under a divider instead of a bordered box inside the card.
- iPhone: dates and vote counts use the system mono font instead of falling back to Courier.
- Phone: the gap between a request and its comments is about 32px instead of 122px.
- Post a request opens in the same sheet as Edit: a bottom sheet on phones with a title and close button, a dialog on wider screens. The board no longer jumps, and on a phone the keyboard waits until you tap a field.
- iPhone: the theme's label margin pushed the Type and Vehicle picks up. Cleared on the pickers.
- Even spacing in the post and edit forms: the character count keeps its line, so every field is 20px from the next whether the count shows or not.
- Safari: the picked Type option sat high in its box because the space before its label drew an extra line. Labels are flex now, and the hidden radio takes no room.
- Gold picked states like the tire guide's Help me choose: Top / New / Shipped and the post form's Type are segmented controls with a gold pick, type filters and vehicles are pills that turn gold.
- The request page's meta line uses the same dot separators as board rows, in two lines: "Wish · All models", then "Posted by … · date".
- No models picked now means all models: the request page, admin list and edit form say "All models", the forms say "Leave blank for all models". Board rows name models only when a request is limited to some. R3 is no longer offered.
- Moderators can delete a request from its page: Delete request at the end of the Edit request dialog moves it to the trash.
- Admin list on phones: title and Add request on one line, one filter row, votes and status under each title, details toggle no longer covers titles. Edit screen gets even side margins.
- Account Requests tab: one compact card per section, three rows before Show all, each row one tap to the request.
- Hardware request type next to Bug and Wish: a radio in the post form, a Hardware chip on the board, and a type in the editor. Hardware can be marked Shipped with a source link instead of a software release (the tag and the request page link to the source, and the ship email says where we saw it). In early access still needs a release. The release-notes check skips hardware requests.
- Authors can edit their own request (type, title, details) while it is Open: an Edit link on the request page, shown once `rtr_state` returns the reader's `userId` and it matches the author, opens a dialog in the What's new shell. REST `POST edit {id, type, title, details}` checks author, status (`Rest::editable()`), the same validation as posting, 10 edits an hour and Akismet, then `wp_update_post` (the Cloudflare plugin purges the page and the board). Votes, comments and the slug stay. `_rtr_edited` records the time.
- The board prints its own header above the card (Blocksy's page title is turned off for the page holding `[riviantrackr_requests]`): the title, a short lede, counts from `Board::counts()` (requests, planned including early access, shipped) and the Post a request button. The intro row inside the card is gone, so the card starts with search.
- Requests list in wp-admin: status links (Open, Planned, In early access, Shipped, Closed, Reported) and a type filter, colored status pills, Type and Vehicle columns, a one-click Approve on held requests, bulk Approve and Set status, and Quick edit for type, status and vehicles. Status changes keep the source and release rules and say which request needs them.
- Votes from elsewhere: a number on the request's edit screen for owners who asked outside the site, like replies on X. It's added to the vote count, carried over on Merge, and the request page says how many are included ("on X and Threads").
- The list's duplicate check is now a single Similar pill ("1 possible duplicate" or "2 related") that opens the request, where the matches and Merge buttons stay.
- Saving a request in wp-admin no longer turns its comments off. Hiding the Discussion box had made WordPress save comments as closed.
- The board shows 25 requests at a time with a Show more button under the list. Switching tab or type, or searching, starts again from the first 25. Every request is still in the page for search engines.
- Edit on a request page now works for admins and editors on every request at any status, with Status, Release, Source link, Source name and Closed because added to the dialog. Those fields load only for moderators, so they never sit in the cached page.
- Every new request from a member emails the Alerts address, with its type, vehicle, who posted it (name and email) and a link to check it. The held-for-approval email shows the same line. Held requests still get the approval email instead. Requests posted by editors don't send one.
- Planned no longer needs a source link. The source is optional: a link, a name, or both. A name with no link shows as plain text ("Planned, according to Rivian at Autonomy Day."), and the board footer says Planned shows its source when there is one.
- The request edit screen matches the tire guide's Edit tire: an All requests back link, the type, status, votes and ID under the title, a View request button, white cards, a gold Update button, and one Request details card under the description with field rows (type and status side by side, vehicles as tick boxes, source, release, closed reason). SEO boxes (including the AIOSEO Writing Assistant), slug, custom fields and discussion boxes are removed for requests. Source fields stack, dropdowns are 40px with their chevron, and side-by-side fields line up with help text underneath.
- The Requests list, Settings and Release matches screens use the tire guide admin look (`assets/requests-admin.css`, `rtra-` prefix): paper and ink with a gold primary button and brass links. The list gets a title with a one-line description and a gold Add request button, status links as pills, filters and the table in one white card with uppercase headers, and drops the SEO score and comment columns. Settings has counts (live, held, matches waiting), sectioned settings with a toggle for the Claude duplicate check; Release matches shows its table in a card.
- The account Requests tab shows five rows per section, with a Show all button for the rest.
- Board rows end in one meta line, "Wish · Planned · R1T, R2 · 23 comments", instead of bordered chips, so gold stays on the main button.
- Title and details show a live character count ("12 more characters needed" under the minimum, then "45 / 4,000").
- Post and edit forms tidied: fields capped at 680px wide, type and vehicle buttons sized to their label (full width on phones), picked buttons outlined in ink, even spacing between fields.
- Vehicles are a fixed list (R1T, R1S, R2, R3) members can tick more than one of, in the post form and the edit form, instead of a picker tied to the garage. Stored as `R1T, R2` and shown as one tag per model on the board. `rtr_state` no longer sends the garage.
- Board rows show the first line of the description (160 characters, one line with an ellipsis) and the vehicle as a tag.
- Asset URLs carry the file time after the version, so fixes inside one version reach browsers and Cloudflare.
- Board emails (the ship email to members, and the owner's alerts for held requests, reports and release matches) use the passkeys plugin's branded template through `Plugin::instance()->invites()->render_branded()` and `deliver()`: logo, palette, a gold button (View request, Review it, Look at it, Approve or skip), its from address, and a Stop these emails link to My account on the ship email. Plain text through `wp_mail` when passkeys is inactive. Owner alert subjects drop the `[Owner requests]` prefix.
- `Requests::status_link()` picks the status tag link (release, or the source for shipped hardware). `Requests::index()` rows carry `type`.

### Changed
- Board intro now reads "a Rivian software bug, a software feature or a hardware change you want."
- The editor's "Planned source" field is now "Source".
- What's new (`WHATS-NEW.md`) holds a single 1.0.0 entry that sums up the board for readers. The developer history below stays.

## [0.1.4] - 2026-12-14

### Changed
- The Requests tab on My account is built on the passkeys account classes (`rtpk-account__list`, `__item`, `rtpk-badge`, `rtpk-account__empty`, `rtpk-account__card`, `rtpk-btn`), so it matches Reviews and Saved tires: vote count in the thumb slot, title with a status badge, type, vehicle and posted date, a View button, dashed empty states, and the email setting as a card with a primary Save. Old `.rtr-acct-list` styles removed.

## [0.1.3] - 2026-12-14

### Changed
- Request pages draw their own header: Blocksy's hero (title plus uppercase author and date) is turned off for `rt_request` through `blocksy:hero:custom-source`, and the plugin prints the back link, the vote button beside the h1, then type, status, vehicle, who posted it and the date. The whole request sits in a 750px column, the same width as the comment section below it.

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
