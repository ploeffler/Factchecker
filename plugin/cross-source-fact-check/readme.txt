=== Cross-Source Fact Check ===
Contributors: ploeffler
Tags: news, fact check, rss, aggregator, ai
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 2.2.6
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Collects news from many feeds, groups reports about the same event and checks each event across sources with AI. Publishes events as posts.

== Description ==

Cross-Source Fact Check (short: Factchecker) reads any number of RSS feeds and web pages, groups the reports of different outlets about the same event and checks every event across its sources with a language model:

* **Grouping:** reports about the same event are grouped by title and text similarity; borderline cases can be decided by the language model.
* **Cross-source check:** the model names the core claims of an event and, for every source, whether it supports or contradicts each claim, with a verbatim quote. The plugin verifies every quote against the stored text; invented evidence is rejected.
* **Ratings:** confirmed by several outlets, officially confirmed, single source, contradictory, not verifiable. Different numbers (injured, dead) and contradicting wording are detected without AI.
* **Ready-made source lists:** 678 researched feeds of authorities, civil protection, weather services, CERTs, news agencies and broadcasters come with the plugin; import them with one click, by list and country, without researching feeds yourself.
* **Verifiable source details** instead of political labels: owner, funding, type, country, press council. Official primary sources (police, authorities) can be classified as "secured".
* **Posts:** every event with enough outlets becomes a normal WordPress post laid out as a check report: result overview, evidence matrix (which source supports or contradicts which claim), verbatim quotes to expand, coverage bars by type and country and a table of the sources with owner, funding, type and country. In a section below a parent category, with tags, rating and country.
* **Event list for visitors:** block "Checked events", widget and shortcode `[factchecker_events]` with rating, backed claims and outlets; visitors filter by section, rating and country. `image="1"` shows the featured image, `subtitle="1"` the excerpt as a subtitle and `link="0"` turns the link to the event page off; the reports and the claims of an event open with a symbol next to the title and next to the backed count, and the setting "Small images (about 150 × 150) before the event title" (off by default) shows the featured image before the title. Theme-neutral styles with CSS custom properties and dark mode.
* **Breaking news:** detected from markers, severity, top-office changes or urgent events in your region; published at once with a banner, block and shortcode.
* **Ticker, top keywords, related reports:** breaking news as a running ticker above the header, a "Top keywords" block and shortcode `[factchecker_keywords]` with aliases, "Related reports" as block, widget and shortcode `[factchecker_related]`.
* **Focus topics:** long-running topics with their own archive page, a "Focus" block, `[factchecker_focus]` and `[factchecker_focus_running]`; the block offers three designs (A, B, C) with previews and the shortcode takes `design="a|b|c"` (B is the default: small picture on the left, title and first sentence next to it, events across the full width); all events stand in one table, `visible="3"` puts the further ones into an accordion; the AI can suggest a topic for a post, you confirm it.
* **Front page limits and source archive:** limit how many posts of one source or section show up in a row (also in blocks, widgets and shortcodes: `per_source`, `per_ressort`, `mix`) and a page with all posts of a source.
* **Featured images:** a sortable chain of stages picks the picture: image of the source (only with approved rights), free picture from Wikimedia Commons, AI image, image of the focus topic the post belongs to, default image. The default image is fixed at the end, sensitive topics only use the source image and the default image, and a picture you set yourself is never replaced.
* **Approval:** per section, posts can wait for approval by an editor; breaking news is never held back.
* **Official confirmation:** reports of alert feeds (authorities, weather services) are assigned to an existing event and shown as an official confirmation in the event list and on the post.
* **Source evaluation:** key figures per source — statements, articles, quality, same wording, speed, section coverage, countries and owners, ratings over time and images with the estimated AI costs — with filters by section, folder, language and country, sorting, CSV export, 30 against 90 days and a single-source view with the daily history, the same-wording pairs and the events the source reported first. A share appears from 20 cases only. Plus a "How it works" page, the tool log and cost limits for tools (MCP).
* **Blocksy:** with the Blocksy theme the start page and single posts can be switched to the plugin layout in the Customizer, each with a preview tile next to the theme's own choice, and the header builder gets five elements of the plugin: breaking news ticker, fact-check traffic light, focus topic choice, language switch and search with a prefilter.
* **Connections:** one page for every service the plugin talks to. AI providers (Ollama local, Anthropic, OpenAI, any OpenAI-compatible server, OpenHands), image services (fal.ai, OpenAI Images) and optional fetch and search services (Yep, Tavily, Apify), each with status, daily limit and last error. Services that cost money only run once you set a limit.

The rating is an automatic consistency and evidence check across the sources collected. It is not an independent determination of truth.

Runs are started by WP-CLI (`wp factchecker run`), a secret cron URL, page views or a button in the admin.

== Installation ==

1. Install and activate the plugin.
2. Under *Factchecker › Connections* add an AI provider, enter the key if it needs one, set a limit if it costs money and check the connection.
3. Under *Factchecker › Import sources* pick one of the ready-made lists (authorities, alert feeds, news agencies), paste feed addresses or upload an OPML file.
4. Set up a cron job for `wp factchecker run` or the cron URL shown under *Factchecker › Settings*.

== Frequently Asked Questions ==

= Which language model should I use? =

Locally with Ollama, `qwen3.5:4b` runs on a normal CPU with 8 GB RAM. Hosted models (Anthropic, OpenAI) are faster and more precise but cost money and receive the article texts.

= Which languages are supported? =

The admin is in English with German, French, Hungarian, Polish, Slovak, Croatian, Czech, Spanish, Italian, Dutch, Portuguese, Romanian, Bulgarian, Danish, Swedish, Irish, Maltese, Slovenian, Greek, Finnish, Estonian, Lithuanian and Latvian translations. All translations except German are machine translations that have not been reviewed by native speakers. The new texts of this release are AI translations in every language, German included, and can be reviewed by a native speaker. Corrections are welcome on GitHub. Grouping and the AI instructions are currently tuned for German-language news.

= Does the plugin decide what is true? =

No. It checks whether the sources it collected agree with each other and whether the evidence the model cites really appears in them.

== External services ==

This plugin connects to the following services. Nothing is sent before you configure them.

* **News feeds and web pages you add as sources.** The plugin downloads the feeds and, if enabled for a source, the linked article pages to read their text. Only the address is requested; no data about your site or visitors is sent. The terms of each publisher apply.
* **Yep** (`https://platform.yep.com`), only if you enter a Yep key, set a limit and create a source of type "News search": receives the search terms of that source (and its language, country and allowed domains). At most the limit you set. [Terms and privacy](https://yep.com/).
* **Tavily** (`https://api.tavily.com`), only if you enter a Tavily key and set a limit: receives the address of an article page (to read its text) or of a front page (to find article links) when the plugin's own fetching fails or finds nothing. robots.txt is checked first. [Terms](https://www.tavily.com/terms), [Privacy](https://www.tavily.com/privacy).
* **Apify** (`https://api.apify.com`), only if you enter an Apify token and set a limit: runs the actor "Website Content Crawler" for one article page when the plugin's own fetching fails (off by default). Receives the address of that page; every run has a cost cap you set. robots.txt is checked first. [Terms](https://docs.apify.com/legal/terms-and-conditions), [Privacy](https://docs.apify.com/legal/privacy-policy).
* **fal.ai** (`https://queue.fal.run`, `https://api.fal.ai`), only if you enter a fal.ai key and set a limit, as one of the image connections: receives a prompt built from the headline and section (no names of readers or site data) and returns an AI image; the price list is read from the pricing endpoint. [Terms](https://fal.ai/terms), [Privacy](https://fal.ai/privacy).
* **Ollama** (your own server, default `http://ollama:11434`): receives the titles and texts of the reports of an event for grouping decisions and checks. Runs on your infrastructure.
* **Anthropic API** (`https://api.anthropic.com`), only if selected as provider: receives titles and texts of the reports of an event and the check instructions. If you switch on "Tools (MCP)" for it, Anthropic also connects to the MCP server address you enter (with the bearer token you enter) and calls its allowed tools; this is off by default, results only count as hints, and the connector is not available for zero data retention. [Terms](https://www.anthropic.com/legal/commercial-terms), [Privacy](https://www.anthropic.com/legal/privacy).
* **OpenAI API** (`https://api.openai.com`), only if selected: same data. [Terms](https://openai.com/policies/terms-of-use), [Privacy](https://openai.com/policies/privacy-policy).
* **OpenAI image API** (`https://api.openai.com/v1/images`), only if you set up an OpenAI Images connection with a key and a limit: receives a prompt built from the headline (no names of readers or site data). [Terms](https://openai.com/policies/terms-of-use), [Privacy](https://openai.com/policies/privacy-policy).
* **Wikimedia Commons** (`https://commons.wikimedia.org`, `https://upload.wikimedia.org`), only if you add an "Image search" connection (no key needed): receives the search terms for a place or institution (no headline, no names of readers, no site data) and returns free images with licence and author; the chosen file is downloaded into your media library. Answers are kept for a week, a search without hits for a day, so the same place is not asked again in that time; a place that comes up often gets a picture that was not used in the last month. The user agent carries the contact address from the image settings, by default the admin email of the site. Only topics without people and violence are searched. [Terms](https://foundation.wikimedia.org/wiki/Policy:Terms_of_Use), [Privacy](https://foundation.wikimedia.org/wiki/Policy:Privacy_policy).
* **OpenAI MCP** (`https://api.openai.com/v1/responses`), only if you switch on "Tools (MCP)" for an OpenAI connection: OpenAI receives the address, the token and the allow-list of the MCP server you enter and calls that server itself; texts of the reports are sent as with any check. Needs a cost limit. Not tested live yet.
* **Connectors (MCP)**, only if you add a connector, enter its token, set limits and assign it to an AI connection: Apify (`https://mcp.apify.com`), Tavily (`https://mcp.tavily.com`), fal.ai (`https://mcp.fal.ai`) and Yep (the address you enter). The address of the connector, its token and allow-list go to the assigned AI provider (Anthropic, OpenAI) which calls the server itself, or the plugin calls the server (Ollama, OpenAI-compatible, connector check, fetching). Data sent: the search terms or page addresses of the task, and for checks the report texts through the AI provider. Terms and privacy of each service apply (e.g. https://fal.ai/terms, https://fal.ai/privacy).
* **OAuth sign-in** (the server of a connector and its authorization server), only after you press "Sign in": discovery, client registration, token and revocation requests (use "Sign out" before you delete the plugin to revoke the tokens); sent are the return address of your site, the client name "Factchecker" and PKCE data, no content.
* **Display instance, pull** (a "Display (pull)" connection): the plugin fetches posts from the address you enter and offers a pickup route (`/wp-json/factchecker/v1/mirror/pickup`) protected by a key. Nothing is fetched without a configured connection.
* **Display instance** (the WordPress site whose address you enter under a "Display" connection), only if you add one: receives your posts, section names, tags, featured images and the deletions of posts, sent with the application password you enter, over HTTPS only. Nothing is sent without a configured display. The terms of the operator of that site apply.
* **OpenAI and OpenHands key check** (the address of your OpenAI, OpenAI-compatible or OpenHands connection): the "Check key and rights" button reads the model list and account data (never writes). No texts are sent.
* **Anthropic key check** (`https://api.anthropic.com`): the "Check" button also lists models and reads (never writes) the Managed Agents and environments of your account to show what the key may do. No texts are sent.
* **MCP server address you enter** (connector check): the check asks it for its list of tools (no texts are sent).
* **Exchange rates:** limits can be shown in your currency. The rates are built into the plugin and entered by hand; there is no online lookup and nothing is sent.
* **GitHub** (`https://api.github.com`), only in the GitHub and Docker builds, never in the WordPress.org package: asks for the latest release to offer updates; the link "Check for updates" in the plugin list asks right away. [Terms](https://docs.github.com/en/site-policy/github-terms/github-terms-of-service), [Privacy](https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement).
* **Images of your sources**: if a source provides an image and you set its image rights to "approved", the plugin downloads it from the publisher's server into your media library and shows credit below it. Sources with unknown or blocked rights supply no image; only photos of at least 1000 px width are used, no logos or placeholders.
* **OpenAI-compatible server** at the address you enter, only if selected: same data. The terms of that server's operator apply.
* **OpenHands** (`https://app.all-hands.dev` or your own server), only if selected: same data, sent to a sandbox conversation in your account. If another plugin on your site creates a job through Factchecker, its task and input files are sent there too. [Terms](https://openhands.dev/tos), [Privacy](https://openhands.dev/privacy).

== Screenshots ==

1. A published event with rating, claims, evidence and coverage.
2. Settings for posts and breaking news.

== Changelog ==

= 2.2.6 =
* Fixed: when a run spent several minutes on borderline cases and then on checks, the server could end it. A run started over the web now spends at most 90 seconds on borderline cases and starts no further check after 200 seconds. The rest follows in the next run. Runs on the command line are not limited.
* Added: the run trace also notes which event is being checked.

= 2.2.5 =
* Fixed: the server ended runs while the model was asked about borderline cases, and every run started over. Each answer is now saved at once. After a run that ended this way, the following runs spend less time on the model, or none, and finish.

= 2.2.4 =
* Added: each grouping step notes how far it got, with seconds and memory, so that a run the server ends without a message shows where it stopped. The run history can be read over REST (factchecker/v1/runs, administrators).

= 2.2.3 =
* Fixed: runs stopped in the grouping step on sites with many reports. Reports and events were compared with almost all others; now only with those that share headline words, names or an answer of the model. Same results, far less time.

= 2.2.2 =
* Fixed: grouping stopped on sites with many reports. The second comparison by headline (since 2.0.9) went through every pair of events again; it now only looks at events whose headlines share words.

= 2.2.1 =
* Fixed: comparing the headlines of events cost extra time for every pair of events, also when there was nothing to compare.
* Changed: a run asks the server for more time and memory, so that a low limit of page requests does not end it.
* New: a step that PHP ends without an error (time or memory limit) now shows up in the Runs tab with its reason.

= 2.2.0 =
* New: in the repair tool you choose the period in which posts about the same story are merged.
* Fixed: with the Docker and Portainer stacks, the first start now sets up WordPress and activates the plugin. It no longer waits forever for the database.

= 2.1.1 =
* Fixed: OpenHands checks no longer time out once the base conversation holds more than 100 events. The event log is read from its end.

= 2.1.0 =
* New: an interface for other plugins (version 1.0.0): read events with claims, evidence and sources by PHP and REST, and actions when a post is published or updated.
* New: other plugins can send AI text tasks over your connections. Limits and cost counting apply; the use is shown per plugin under Costs.
* New: other plugins can hand jobs with a file result (audio, video, images, text) to your OpenHands environment. The result lands in the media library.

= 2.0.9 =
* Fixed: one story in sources of different languages no longer appears as two posts. The titles of the events are compared as well, both in the normal run and in the repair tool.
* Fixed: feeds are fetched under the plugin's own name, so that servers which refuse WordPress's default user agent answer. Feeds that are dead are disabled in the source lists.
* Fixed: hits of a news search outside the requested domains are dropped.
* New: 18 public broadcasters in Austria, Germany and Switzerland in the broadcaster list, with a usage note per feed.

= 2.0.8 =
* New: the repair tool "Merge posts about the same story" compares the posts of the last 72 hours. The older post stays, the newer one goes to the trash and its address leads to the older one.

= 2.0.7 =
* Fixed: one story no longer appears as two posts when one outlet names the country and another the city. After grouping, the language model also compares whole events with each other. Two events that both already have a post are not merged.
* Fixed: focus topics keep their keyword rules, image, period and status when they are updated by REST, WP-CLI or quick edit.

= 2.0.6 =
* Fixed: newer texts of the backend (image choice, person rule, focus topic descriptions and others) were missing from the translation template and showed in English in every language. They are now translated (machine translation).

= 2.0.5 =
* New: interface translations for Slovenian, Greek, Finnish, Estonian, Lithuanian and Latvian (machine-translated, not reviewed by native speakers).
* New: the button "Generate descriptions now" for focus topics (#518).
* Changed: an event whose sources all go back to one text and include a trusted source is no longer checked a second time. The check can report that a source supports only a part of a claim (#517).
* Fixed: a contradicting full text now shows "Contradictory" instead of "Officially confirmed"; a contradiction from a teaser or metadata alone no longer counts in the verdict (#517).
* Fixed: "Create proposal" for new focus topics no longer fails with HTTP 400 (#515).
* Fixed: the backend tables and buttons are readable in dark mode, the tables of events and source evaluation fit on phones, and the filter lists have names for screen readers (#508).
* New: the filter hooks for extensions are documented in the repository (docs/hooks.md).

= 2.0.4 =
* New: the page "Create image" shows the image choice of the post, and the focus stage is counted in the route (#513).

= 2.0.3 =
* Fixed: the tab "Work areas" in the top bar of the backend is no longer empty.
* New: a read-only diagnosis route for the image choice of a post (`/wp-json/factchecker/v1/image-route/{post_id}`, needs the right to edit posts). The event view shows the image decision per event.

= 2.0.2 =
* New: the navigation has the tab "Quellen & Ordner" (sources and folders together); the tab "Ordner" is gone from the top bar, the folders stay in the left menu and are linked from the sources page. The top bar is now: Events, Sources & Folders, Import / Export, Connections, Costs, Settings.
* New: the sources and folders pages show the same logo title as the other tabs.
* New: the person rule for images (public role only) has a switch in the settings, off by default. It runs only with a documented legal review reference in the settings.
* New: the focus topic description is updated automatically when new events are added (at most once a day, off by default for manual text; switches globally and per focus topic).
* New: the start page grid shows the meta line (time, "Created automatically", source or folder) with switches `time`, `auto` and `source`.
* Fixed: the feature image of focus topic variants A, B and C has the same size; two to three sentences of the summary show under the title.
* Fixed: the image preset for post images has the three choices "as listed", "the default image" and "no image".

= 2.0.1 =
* New: cards and list rows of the start page grid (`[factchecker_home_feed]` and the block `factchecker/home-feed`) show the meta line of a post: the marker "Created automatically" for posts the plugin created, the time (today only the hour, older posts date and hour) and the sections the post is filed in, comma-separated. The shortcode and the block take the switches `time`, `auto` and `source` (default on); `date` and `time` work independently.
* New: in the event table the reports and the claims open with a small symbol next to the event title and next to "2/3", without a line of text of its own; the summary keeps an accessible name for screen readers. The new setting "Small images (about 150 × 150) before the event title" (tab "Focus topics", off by default) shows the featured image small before the title, lazy loaded.
* New: the focus topic block and the shortcode `[factchecker_focus]` show every event in one table, without the accordion "N more". The new attribute `visible` (block and shortcode, default 0) sets the number of rows above the accordion; a positive number keeps the accordion as before. `count` stays the total limit (20 in the shortcode, 50 in the block), so the hard cap of 50 events per list is unchanged.
* New: alert sources count as breaking news from a severity you set per source (`fc_cap_severity`: Severe and Extreme (default), Extreme only, never). One source is enough. Cancelled alerts end at the time they were sent.
* New: alerts disappear when their `expires` time has passed: expired alerts are no longer grouped, no longer start breaking news and are hidden in the limit, the banner and the ticker. This closes the note of 2.0.0.
* New: limits per connection in the unit of the provider (`calls`, `usd`, `credits`, `tokens`). The form "Limit: amount per day" takes the unit, a filter `factchecker_connection_limit_unit` allows a different one. The gate stops at the credit or token limit ("Credit limit reached", "Token limit reached"); the usage keeps tokens and credits with a history of 31 days.
* New: the page "Costs" (between "Connections" and "Reset") shows per connection the unit of the provider, the own counter for today, the last 7 and the last 30 days, the limit and the costs in USD for the same periods. Only own counters, no requests to the provider.
* New: the settings tab "Breaking news" edits all trigger lists, a line per term: marked words, death words, serious words, offices, prominent people, words that change an office, urgent words. A `*` at the end matches every ending. The new list "Prominent people: additional roles and categories" reports the death of an actor, singer or athlete as breaking news even without an office.
* New: the page "Source evaluation", tab "Sources", has one row per domain; the figures of the sources of a domain are summed and shares are calculated from the sums. Opening the row shows the single sources with their figures and the link to the single-source view.
* New: the "Position" of an event (GeoRSS) appears as text under the title of an event in the event list and next to the source in the "Sources" block, for example "46.5° N, 13.25° E". Several differing positions appear once each. No map.
* New: the source fields are readable through the REST API (`/wp-json/wp/v2/fc_source`) under `meta`: feed address, last error, failures in a row, last fetch and the other source attributes. The write rights stay as they were.
* New: the preview in the settings tab "Repair" appears without reloading the page; only the area next to the table is filled. The endpoint checks the capability `manage_options` and a nonce; "Apply" stays a normal form with nonce, and without JavaScript the preview works as before.
* New: the core areas of the backend (settings, sources, connections) have a common design: colour tokens for light and dark, contrasts to WCAG AA, a visible keyboard focus, WordPress-like tabs, panels and tables, a save bar and mobile views under 782 and 480 px. Function, markup and stored settings are unchanged.
* New: interface translations for all 17 shipped languages include the new texts.
* Changed: a preset for the featured image and the source list below it no longer contradict each other: above the list a note says whether the list matches the preset or is your own list ("Own list: order or switches differ from the preset above. The list counts."). The note follows every change in the browser. The presets that include a focus image name it.
* Changed: the Tavily counter matches the account: consumption and limit in credits, for example "1,210 of 3,000 credits used (40 %)".
* Changed: slow feeds get 20 seconds instead of 10 before the fetch is stopped.
* Changed: the person rule for images stays off and only runs when the documented legal review is recorded; the switch alone enables nothing. A person counts as public only with a public role (office, spokesperson, mandate), and victims, suspects, minors and private persons never get a person image.
* Changed: the settings tab "Images" now offers the person rule as a normal switch ("Person rule for images", `factchecker_image_public_person_rule`) and a text field ("Evidence of the legal review", `factchecker_image_public_person_legal_review`). The rule stays off by default and stays off without the evidence, even when the switch is on.
* Changed: the AI suggestion lists in the tab "Focus topics" stay hidden when the page loads and appear after a click: "Show (N)" opens the queue, "Create proposal" opens the result of the click and the confirmation list. The cache stays, a second click does not start a new AI request.
* Changed: the database schema is now 13 with two columns on `articles` (`alert_breaking`, `expires_at`) and an index on `expires_at`. They are added automatically.
* Fixed: the tiles in the Customizer are selectable again: "FactChecker Start Page" in the start page layout and "FactChecker Post" in the single post. The radio field of the tile had no `name`, so the click only changed the look and the setting stayed on the theme.
* Fixed: the five bpb sources use the current feed addresses `https://www.bpb.de/rss-feed/<id>.rss`.
* Internal: a regression test holds the image size choice at fal.ai (three presets, `landscape_16_9` without a stored size, only a known preset is stored).
* Internal: the paid edition (Pro) is not part of this version.

= 2.0.0 =
* New: alert sources (type "Alert (CAP document or feed with CAP links)") read CAP 1.2 alerts from public https addresses. Updates replace the alert they refer to and cancellations are shown as cancelled, so one warning stays one article.
* New: earthquake feeds with GeoRSS points (georss:point or geo:lat and geo:long) store the position of each article; invalid positions are dropped and the article is kept.
* New: filter hooks for extensions: factchecker_section_hints, factchecker_source_counts_in_section, factchecker_source_weight and factchecker_manage_source. The default behaviour is unchanged.
* Note: the breaking-news link for alerts with severity Severe or Extreme and the hiding of alerts after their expiry time follow in a later update.
* Note: the database schema changes to version 12 (one column for the position of an article). It is added automatically.
* Not in this version: the paid edition (Pro). Its license and features come later.

= 1.19.0 =
* New: the page "Source evaluation" shows key figures per source: statements, articles, quality, same wording, speed, section coverage, countries and owners, ratings over time and images with the estimated AI costs.
* New: the key figures are calculated at night (04:40 UTC) and stored in the table `stat_report`; a button recalculates them right away. The page reads the stored figures instead of the raw data.
* New: the page filters by section, folder, language and country; sorting and the CSV export follow the filters. A note on the data volume names sources, articles and statements, and the 30-day period stands next to a comparison with 90 days.
* New: one source opens with its own view: the daily history, the same-wording pairs in both directions and the events the source reported first, with the lead of the other sources in minutes.
* New: further evaluations: section coverage per source with the sections that rest on one outlet, countries and owners, ratings over time per week and section, and images by origin with the estimated cost of the AI images.
* New: the image chain is a sortable list of stages with checkbox and arrows; the default image is fixed at the end and a preset only fills the list in. A one-time migration takes the switches of 1.18 over and keeps the previous chain; below the list the chain is shown as a preview.
* New: the image of the focus topic a post belongs to is a stage before the default image; it is stored in the media library with the topic as credit.
* New: alert reports are assigned to an existing event and shown as an official confirmation in the event list as well; before, only the post and the backend event page showed it.
* New: the OpenHands tab shows the credit balance and the sandbox starts of the day; the start counter is kept per day, so the starts of an earlier day do not block a start today.
* New: the OpenHands tab shows the running sessions against the limit of 5 and the model handed over at the last start; a changed model setting asks for "Rebuild" instead of switching silently.
* New: the run wakes the sandbox itself before the stages begin, so it starts next to the feed fetch.
* New: with the Blocksy theme the Customizer offers "FactChecker Start Page" next to the theme's own choice, with a preview tile. The automatic output of the feed can be switched off when you place the shortcode or the block yourself.
* New: the single post layout is a Customizer choice as well: "FactChecker Post" replaces the theme layout of a single blog post with the plugin layout (title, date and author, featured image, check report). Pages, archives and other post types keep their theme layout.
* New: five elements for the Blocksy header builder: breaking news ticker, fact-check traffic light with the overall rating of the checked events, focus topic choice, language switch and search with a prefilter by section and focus topic. Each element brings its own options into the header builder.
* New: interface translations for all shipped languages include the new texts.
* Changed: the database schema is now 11 with the tables `stat_pairs`, `stat_claims`, `stat_clusters` and `stat_report`; the daily counters and the cluster assignment of a check are stored permanently.
* Changed: the plugin registers its own element folder with the Blocksy header builder, so its elements sit next to the theme's own and keep their IDs when saving.
* Fixed: the image size choice at fal.ai stayed empty; the three sizes are selectable again in the dropdown.
* Internal: a test bench for MCP and the managed agent with a hard daily limit of 5 EUR and masked keys; decisions for 2.0 and CAP test fixtures.

= 1.18.0 =
* New: the start page grid `[factchecker_home_feed]` takes options for the number of rows, the cycle, the columns, image, title, subtitle and date as well as a filter by section and focus topic; the same grid is available as the block `factchecker/home-feed` with a sidebar.
* New: query loops marked with the class `fc-dedupe` share their posts, so no post shows up twice on the start page (off by default).
* New: the repair tab shows the result of the last preview next to the table, with the affected posts and the reason.
* New: a "Runs" tab shows the last runs with time, kind, result and error.
* New: stage 3 passes the claim type through to the status, so only facts count as verifiable. At most six claims per event, a second check on a 25 % sample, a check cache and a "pending" state when the daily limit is reached.
* New: stage 5 adds editorial feedback per claim (correct, wrong, not verifiable) with a note, hiding a claim with a reason and a change log; the database schema is now 9 with the tables `claim_reviews` and `claim_log`.
* New: the external evidence search only accepts hits from the allowlist, logs the query and the block reason and has a shared daily cap of 1 EUR. A hit counts only when the text is stored and the quote is found in the stored text; paywalls and consent pages are not bypassed.
* Changed: place spellings such as Kiew, Kyjiw, Kyiv and Київ lead to one event instead of duplicates.
* Changed: violence with a known place gets a neutral local scene; the preview counts Wikimedia Commons only when it finds a picture.
* Changed: posts in the trash and check logs are deleted after a deadline of 90 days by default.
* Changed: the person rule for images is in place but off by default until the legal review is documented.
* Internal: preparations for a later Pro version without a change in behaviour.
* New: interface translations for all shipped languages include the new texts.

= 1.17.1 =
* New: the event list (block, widget, shortcode `[factchecker_events]`) takes `image`, `subtitle` and `link`, and every event opens an accordion with its reports and claims.
* New: the focus block offers three designs (A, B, C) with previews; B is recommended and is the default: small picture on the left, title and first sentence on the right, events across the full width. The shortcode `[factchecker_focus]` takes `design="a|b|c"`.
* New: focus list rows are taller, can show the first sentence of the description and get an accordion arrow.
* New: statistics tab "Source reliability (test set)" with a hit rate per source against the confirmed labels of the test set, separated by covered, partly and not verifiable. `wp factchecker sources-quality tests/faktencheck/ergebnis.json` stores the result; a share appears from 20 confirmed claims per source.
* New: on request the AI proposes up to five new focus topics from the events of the last 14 days, each under one country ("Create proposal" in the settings tab Focus topics, off by default, one AI call per click, nothing is created before you confirm).
* Changed: reports about missing persons and identifiable minors or victims get a neutral picture of the town only, never the street, the building of the incident, a person or a police vehicle in focus.
* New: interface translations for Irish and Maltese.

= 1.17.0 =
* New: focus topic list with the shortcode [factchecker_focus] and a block, with options for how the running focus topics are shown.
* New: "Generate image" per post shows the reasons of the image check and lets you override them.
* New: repair tasks are shown as striped rows in the admin table. Images from Wikimedia Commons can be taken over in the repair block.
* Changed: the image filter no longer blocks police pictures. Pictures of missing persons and minors are only used with a neutral local scene.
* Changed: image sources are tried AI first, and Wikimedia Commons results need a minimum relevance.
* Changed: default-image cases in the repair block are postponed for 12 hours.
* Fixed: the repair buttons stay on the Repair tab.

= 1.16.0 =
* Changed: images for violence and administrative topics use a neutral local scene instead of being left out.
* New: the source name is shown as a bar at the bottom of images from secured sources.
* New: the start page has a new grid and a feed with focus topics.
* New: every source reference [Q1], [Q2] and so on links to its row in the source table.

= 1.15.0 =
* Changed: the image filter is looser. Only violence, victims, deaths and minors stay blocked; "no image" is no longer a block reason.
* New: each post shows the reason of the image check in the preview.
* New: a separate "Repair" tab in the settings. The repair block moved out of the "Newsrooms" tab, its content is unchanged.
* New: stage 3 keeps its results, re-checks on request and shows a traffic light and summary per post.
* New: external evidence search (Yep, Tavily) for stages 3 and 4. It is limited per day and by a price cap.
* New: tests for the image filter and for the new check stages.

= 1.14.0 =
* New: anchors. A source an administrator classifies as secured (with a required reason) or an official source from the authority feeds counts as the main evidence for a claim.
* New: a status for every claim: "Covered", "Partially covered", "Contradicted", "Conflicting" or "Not verifiable", assigned by fixed rules from the verified evidence. The rules make no AI calls; teasers and metadata never count as covered.
* New: every claim stores its status, the rule and its evidence. The check state (date, sources, model, rule version) is stored with the post; posts with older data stay readable.
* New: the coverage line and the source table name anchors and the text tier of each source (full text, teaser, metadata).
* New: the check state below the post, also for posts without a completed check, and an always-visible notice: "Automatic review of the source situation. No determination of truth."

= 1.13.0 =
* New: image rights per source ("unknown", "approved" or "blocked"). It replaces the old switch "Do not use images of this source"; an existing tick counts as "blocked".
* New: only sources with "approved" image rights supply the featured image, and only photos of at least 1000 px width; logos, placeholders and the same image repeated by one source are rejected.
* New: repair task "Replace source images with unclear rights". The preview shows the new stage per post, the cost and the daily limit. Apply replaces in the order approved source, Wikimedia Commons, AI image (within the daily limit) and default image; images you set yourself are skipped and the original stays in the media library.
* New: repair task "Catch up the picture briefing of older posts" with a cost preview: one AI call per post (headline and summary only), up to 20 posts per click, nothing runs by itself.
* New: a place that comes up again and again in the Commons search gets a picture that was not used in the last month.
* Change: existing sources start as "unknown", so they supply no source image until you set their image rights to "approved".

= 1.12.0 =
* New: a daily start counter for OpenHands sessions with a cost hint (quota), and a session limit with a model handover.
* New: a health block for the OpenHands connection (shows what is missing before a run starts).
* New: alarm feeds can be assigned to an existing event as an official confirmation (1.11 decision #213).
* New: the image briefing for event images, with a rule that blocks violent scenes.
* New: Wikimedia Commons as an image source (licensed images only).
* New: a clear order of image sources with one switch per step (licensed source image, Commons, AI scene, default image last). The four old modes stay as presets. Sensitive topics use only the licensed step or the default image.
* New: the sandbox can be warmed up when a run starts.

= 1.11.2 =
* Fix: saving the settings no longer lands on options.php; forms outside the settings form are focused correctly.

= 1.11.1 =
* Fix: events whose title stayed in the language of the source (for example a provisional breaking-news title) are brought into the target language; the new "Foreign-language titles" repair task (Settings, Repair) translates them in small batches with a preview. Ticker marks such as "++" are removed. Posts you edited are skipped.
* Fix: the daily limit of checks now names the limit and links to its setting when checks stop.
* Fix: the settings tabs "Rights & pages" to "Breaking news" were empty in 1.11.0 (the repair form was nested in the settings form).
* Fix: the bundled import lists now carry funding, genre, country and language.
* Fix: the OAuth hint of a connector is shown only while it is not signed in (fal.ai).
* Not tested live: the foreign-title repair task and the new limit text on a real site; the display instance is untested.

= 1.11.0 =
* New: reset of the test system (*Factchecker › Reset*, only in test mode: constant `FACTCHECKER_ALLOW_RESET` or the setting "Test mode" on the Run tab). Preview with numbers, confirmation word, trash by default, batches, log. Settings, keys, sources and focus topics stay. The reset has never been run on a real system.
* New: AI assignment of existing posts to a focus topic (tab Focus topics): preview with cost estimate, background run in batches, suggestions go to the confirmation queue.
* New: menu placeholder "Running focus topics" (custom link `#factchecker-running-focus`) with the running focus topics as sub-entries; setting "at most N entries". Not tried in a real WordPress menu editor.
* New: repair task "Fill in missing featured images" with preview, default image first and AI images only within the daily limit.
* New: the translation linkage of the display instance (language and group of a post, Polylang and WPML adapters, filter `factchecker_translation_adapter`). Built after a concept and not tested live, neither with Polylang nor with WPML.
* Change: the ticker shows the longer headline as running text; the Blocksy hook was checked against the Blocksy 2.1.66 source.
* Fix: new posts without a featured image (the default image is set first, a dead run is retried); breaking news get a title in the target language; breaking news word filter narrowed; the OAuth hint of a connector is shown only while it is not signed in (1.11.1 fix #217).
* Not tested live: reset, menu placeholder, translation linkage, import lists. The display instance is untested.
* New: Romanian (ro_RO) and Bulgarian (bg_BG) interface (machine-translated, not reviewed by native speakers; corrections are welcome). The fixed labels in posts are translated as well, and the post language "Bulgarian" is available.
* New: ready-made source lists in the import (*Factchecker › Import / export*): 4 lists with 660 researched feeds (authorities core 192, authorities further 291, news agencies 117, broadcasters and EU media 60), filter by country or institution. Sources you already have are not changed. Not included: outdated and unofficial feeds (level 3) and feeds that could not be confirmed live.
* New: source role "alert feed" (field `role` in JSON and OPML export). Warnings and alarms of civil protection, weather services, CERTs and product warnings are collected, but not grouped, not counted as breaking news, not checked and not published as posts. 95 of the shipped feeds are alert feeds. Alert feeds never act as breaking feeds.
* New: source field "Terms of use" (`license_note`, in the export as well). ANSA and ČTK allow non-commercial use only; the import page and the source screen show a notice. The operator is responsible for the terms of use.
* Note: official sources are classified as secured and are checked on their own. Import the lists in steps (core first) and use filter rules to limit the number of posts. The German reasons and terms of use in the lists are not translated.

= 1.10.0 =
* New: Dutch and Portuguese interface (machine-translated, not reviewed by native speakers; corrections are welcome). The fixed labels in posts are translated as well.
* New: connectors (tools via MCP) for every AI provider. A curated list (Apify, Tavily, Yep, fal.ai) with token, allow-list and limits per connector, a total daily limit over all connectors, up to 3 connectors per connection, warnings for tools that write. Filter `factchecker_connector_catalog` adds services. The tool settings of Anthropic and OpenAI move into connectors on update (same behaviour).
* New: Anthropic and OpenAI use several connectors at once. Ollama and OpenAI-compatible providers get their own tool loop in the plugin (MCP client, several rounds, call limit). For OpenHands the assignment is a permission and a hint; the servers are still set up in OpenHands ("Adopt from OpenHands" suggests them).
* New: fetching (search and page text) can run through a connector. The text delivered is stored and quoted from; robots.txt and paywall tier of the address are checked first. Fetching and checking share one budget.
* Change: the direct connections Yep, Tavily and Apify are now called "replacement" (tried after the connectors) and will phase out in a later release.
* New: OAuth sign-in for connectors (PKCE, dynamic client registration, discovery); tokens are stored encrypted and revoked on sign-out. Off unless you press "Sign in". fal.ai needs it.
* New: evaluation tabs: events without multiple confirmation, run times and errors, quality of the AI check per provider.
* Fix: duplicate posts for one event (the link to the post is saved right after it is created). New repair task "Remove duplicate event posts" with preview; duplicates go to the trash.
* Not yet: translation linkage of the display instance (#163) comes in 1.11; the public evaluation page too. Live tests of tools, connectors and OAuth are still open; this release is not tested live; the display instance (pull, reconcile, clean-up) is untested and will be checked later in a Docker container.

= 1.9.0 =
* New: the table of rights moved to its own tab "Rights & pages". The old address `tab=sections` now shows the Sections tab. Settings tabs: Run, Grouping & check, Posts, Sections, Rights & pages, Images, Focus topics, Filters, Breaking news.
* New: breaking news can run as a ticker above the header (setting "Ticker" replaces the top banner; hooks `factchecker_ticker_hook`, `_text`, `_speed`). The hook `blocksy:header:after` was checked against the source of Blocksy 2.1.66; other themes use `wp_body_open`.
* New: "Top keywords" block and shortcode, keyword aliases and merge of duplicate tags.
* New: front page limits per source and section, mixed order, source archive `/quelle/<slug>/`; `per_source`, `per_ressort` and `mix` in block, widget and shortcode.
* New: approval per section with mail to the editors; breaking news is never held back.
* New: focus topics (archive page, blocks, shortcodes; `[factchecker_events]` gets `tag`, `days`, `focus`) and AI suggestion of a focus topic.
* New: related reports ("Continued with:" line, block, widget, shortcode) and repair tasks (tags, front page source, focus topics, related reports, source archive).
* New: source statistics (nightly, database schema 7: tables `fc_stats`, `fc_stat_pairs`), page "How it works" (block and `[factchecker_how]`), tool log and limits.
* New: OpenAI MCP tools; routine, check and hard models per provider (OpenAI luna/terra/sol, Anthropic haiku-5-5/sonnet-5-5/opus-5-5).
* New: display instance: pull, nightly reconcile, clean-up plans, section mapping and author mode.
* Change: tools (MCP) need a cost limit. The earlier default model opus-5-5 for everything is gone.
* Not yet: translation linkage (#77) comes in 1.10. The A/B model comparison and live tests of the AI, MCP and display functions are still open; this release is not tested live; the display instance (pull, reconcile, clean-up) is untested and will be checked later in a Docker container.

= 1.8.2 =
* New: titles are no longer cut with "...". The AI writes a short title and a full one-sentence headline; the headline becomes the excerpt and the lead of the post (the summary is no longer repeated as a near-identical paragraph). Source headlines of breaking news stay complete; cards limit them by CSS only (up to four lines). New setting "Title length" (default 90, 40 to 160).
* New: display style of posts and event lists is selectable under Settings, Posts: the current mix (default), A (calm, typographic), B (cards with coverage bar) or C (check log with evidence matrix), with a preview. Applies when shown, stored posts are not changed; blocks, widgets and shortcodes can override it (`style="a"`).
* New: five building blocks for the sidebar of the single view (rating, sources, basis of the check, state of the check, topics), each as widget, block and shortcode (`[factchecker_rating]`, `[factchecker_sources]`, `[factchecker_basis]`, `[factchecker_status]`, `[factchecker_topics]`). They show only stored data and print nothing outside a checked event.
* New: "Check key and rights" for OpenAI, OpenAI-compatible servers and OpenHands (read only): key type, model list, rate limits, account and sandbox state where the service provides them.
* Change: Docker images are built only for releases with a two-part version (1.8, 1.9, 2.0), not for patch releases.

= 1.8.1 =
* New: three neutral default featured images come with the plugin (light mosaic, network, convergence; no photo, no text, no people). The light mosaic is the default; choose another one or none under Settings, Images. A default image from the media library still takes precedence. Used when neither a source nor the AI supplies an image.

= 1.8.0 =
* Change: the rating is stricter. "Confirmed by several outlets" now needs at least two independent outlets with full text; teasers and metadata only never count as independent confirmation (the post says "Only a teaser evaluated" instead). Reports that copy one another (similar leads, numbers, names, agency marks) count once. A check mode in the settings shows the similarity values per pair; thresholds are adjustable.
* New: posts based on teasers or metadata stay published but are marked in the post header, the excerpt and the event list. Setting "Publish from" (default: as before, marked). Full texts are fetched first for events with teaser sources, free sources before paywalled ones.
* New: breaking news. Commemorations and anniversaries ("two years ago") are no breaking news; the provisional headline is chosen by the weightiest fact (deaths before consequences) and marked as provisional until the check is done.
* New: AI cover images. The image prompt no longer contains the headline: the AI describes a neutral scene without names or people, with a hint of the place. Topics about people, scandals, violence or victims get the default image. Every AI image carries a mark (logo and "AI") in the top left corner of the picture file.
* New: front page cards. Titles are shorter (default at most 70 characters), the excerpt is always set from the summary, optional card styles keep the grid even (switchable).
* New: language fallback. Regional variants and missing translations fall back to the base language of the site (de_AT to de_DE, fr_CA to fr_FR, pt_BR and pt_PT). Default sections, the parent category and breaking news follow the post language; sub-sections matching a known section name are assigned to it instead of creating a duplicate (Sport = Sports). Admin buttons with a preview merge existing duplicate sections and repair Markdown headings in existing posts; nothing runs automatically.
* Fix: Markdown headings ("## ...") no longer appear as raw text in posts.
* New: OpenHands: more patient. Time to start and idle time while waiting for the answer are adjustable (answers are monitored instead of aborted), a robust JSON reader with a correction round and automatic re-initialisation.
* New: Connections page with tabs: overview, one tab per AI provider, images, news search, page text and currency. The Anthropic check detects the key type (admin keys are rejected), shows models and their abilities, retirement dates and, read-only, access to Managed Agents. The provider check shows which services are linked as connectors (MCP) per provider.
* New: display instance (first step). A connection of type "Display" pushes posts, sections, images and deletions to another WordPress site (REST with an application password, HTTPS only) with a queue, retries and status. Off by default; without a configured display nothing changes. Pull, reconciliation and clean-up plans follow later.
* New: sources page with a side panel for quick edits. A source only counts as faulty after 3 failed fetches in a row.
* New: Croatian and Czech interface (machine-translated, not reviewed by native speakers; corrections are welcome). The fixed labels in posts are translated as well.
* New options: Publish from, title length, thresholds for common origin, check mode, error threshold of sources, card styles, budget for priority full-text fetches. Existing values are kept.

= 1.7.0 =
* New: page "Connections" replaces "AI provider". Every service (AI providers, image services, search and fetch services) is a connection with its own settings, status check (free of charge), response time, last error, balance or usage, daily limit and order (main provider, then fallbacks). AI providers are tabs; several connections of the same kind are possible. The old address redirects.
* New: services that cost money only run once you set a limit (number of calls or an amount per day). Limits can be shown in the currency of your site or another currency with an adjustable rate; amounts are approximations. Your existing AI connection gets a one-time limit of 200 calls per day, marked "please review" (change it any time or with the filter `factchecker_adopted_call_limit`). Yep, Tavily and AI images keep their old daily limits (50, 50, 5). Your old settings are kept.
* New: Apify as an optional fetch service for article text (Website Content Crawler, cost cap per run, bearer token, off by default). Yep and Tavily are connections now.
* New: fal.ai (FLUX schnell by default) and OpenAI Images as image connections, with fallback to the next one.
* New: optional tools (MCP) for Anthropic and OpenHands, off by default: server address, bearer token, allowed tools, daily limit. What a tool finds only counts as a hint; evidence still has to appear in texts the plugin has stored. Not tested live yet with all providers (needs your own keys).
* New: link "Check for updates" in the plugin list (GitHub build).
* New: Polish and Slovak interface (machine-translated, not reviewed by native speakers; corrections are welcome). The fixed labels in posts are translated as well.

= 1.6.0 =
* New: settings are sorted into tabs (Run, Grouping & check, Posts, Sections, Images, Filters, Breaking news) with search, units, defaults and a "reset to defaults" per part. The sources list has status views, language and country filters, search in feed addresses, sortable columns and more bulk actions.
* New: sections and sub-sections. The section tree is edited in the settings (drag and drop). The AI also names a sub-section; feed categories and address paths are used as hints, a fixed section per source is possible, and a daily limit and a block list keep the tree tidy. Existing posts can be assigned in the background.
* New: groups and rights per section: who sees events, who checks, who publishes; publishing without the right creates a pending post. Optional default page per section.
* New: export and import of sources as JSON or OPML with folders and all settings. Web addresses with credentials are asked about on every export (default: removed).
* New: French and Hungarian interface (machine-translated, not reviewed by native speakers; corrections are welcome). The fixed labels in posts (ratings, headings) are translated into both languages, even when WordPress has no language pack for them installed.
* New: sources without a feed. The import tries well-known feed paths and sitemaps; sources of type "Sitemap" and "Links from a web page" with selection rules per source and a preview of what would be fetched. robots.txt, crawl delay, paywall and TDM rules are respected. Optional, with your own key and a daily limit: Yep for news search, Tavily for article text and link finding (see External services).
* New: reports in different languages about the same event are merged. Candidates are found by shared names and numbers, the AI decides (two calls per pair; switchable).
* New: plugin logo, icon and banner. Fix: Markdown is removed from AI answers.
* Database: new column "categories" for articles (added automatically).

= 1.5.1 =
* Fix: titles of foreign-language reports are now translated. The AI check writes the event headline in the post language; the post title uses it (until the check, the source headline is shown).
* Fix: breaking news only for recent events. An event must have begun within the new setting "Event began at most this many hours ago" (default 12), so a new report on a two-day-old story is no longer breaking news. Marks and banner entries end after the new setting "Show as breaking news for this many hours" (default 6, was fixed 24). The banner shows the date for entries from other days.
* New: image mode "AI illustration first"; the image settings show whether AI images are possible and the last error of the image service (previously failures were silent).
* Database: new column "title" for events (added automatically).

= 1.5.0 =
* Multilingual: every source has a language, and grouping and the rule-based pre-check use a language profile (German, English, French; other languages run with a neutral profile). Reports in different languages are merged with the help of the AI (since 1.6).
* New setting "Language of posts": summary, claims and section names are written in this language whatever language the sources use (default: the site language). Quotes stay in their original language.
* AI instructions are now written in English with the target language as a parameter.
* Anthropic: optional workspace ID for keys tied to a workspace.

= 1.4.0 =
* Adjustable post length: short (summary only), medium or detailed (summary plus full text with a word target), globally and per language. The full text only uses statements from the sources and marks them with [Q1], [Q2].
* Paywall sources: every article is graded as full text, teaser only or metadata only. The grade shows in the source list, in the AI check and in the post. `robots.txt` and TDM reservations are respected before a page is loaded; paywalls are never bypassed.
* Featured images: the image of a source with credit by default; otherwise an AI image (OpenAI, daily limit, clearly marked as AI-generated, never real people or events). Opt-out per source, a manually set image is never replaced.

= 1.3.0 =
* Source folders (nestable) with a filter and bulk actions in the source list; shared settings (active, article text, interval) can be applied to a whole folder. Folders in OPML files are created on import.
* Filter rules by keyword, section, language and age, to include or exclude, combinable. Global, per folder and per source.
* Article text: better detection of paywall, consent and login pages, `main` as text source, and a note per source whether article text works.

= 1.1.0 =
* Event posts now carry schema.org ClaimReview markup (JSON-LD), one review per checked claim with the rating as a number and the sources where the claim appeared. Can be switched off under Settings.
* New check report for visitors with evidence matrix, coverage bars and event list.

= 1.0.0 =
* First stable release.
* Collects news from any number of RSS feeds and source pages and groups them into events.
* Checks each event across sources with AI (Ollama, OpenHands, Anthropic, OpenAI or any OpenAI-compatible service).
* Sources can be marked as secured (for example official authorities).
* Publishes events as posts under one parent category, with follow-up posts and an edit lock.
* Detects breaking news and shows a banner, block and shortcode.
* English interface with German translation.

= 0.1.0 =
* First version: sources, grouping, cross-source check, posts, breaking news.

== Upgrade Notice ==

= 2.2.6 =
Runs stay below common time limits of web servers. No setting changes.

= 2.2.5 =
Runs finish even when the server cuts off model questions. No setting changes.

= 2.2.4 =
Shows where a run stops. No setting changes.

= 2.2.3 =
Much faster grouping, for runs that still stop there. No setting changes.

= 2.2.2 =
Fixes runs that stop in the grouping step. No setting changes.

= 2.2.1 =
For runs that stop after fetching: less work when grouping, more time and memory, and the reason in the Runs tab. No setting changes.

= 2.2.0 =
Selectable period in the repair tool, and new Docker images in which the first start works. No setting changes.

= 2.1.1 =
A patch release: OpenHands answers are found in long conversations. No setting changes.

= 2.1.0 =
Adds an interface for other plugins (reading events, AI tasks, OpenHands file jobs). No setting changes.

= 2.0.9 =
A patch release: fewer duplicate posts across languages, repaired feeds and more public broadcasters. No setting changes.

= 2.0.8 =
A patch release: a repair tool merges existing duplicate posts. No setting changes.

= 2.0.7 =
A patch release: fewer duplicate posts, and focus topics keep their rules on updates. No setting changes.

= 2.0.6 =
A patch release: newer backend texts are now translated in all languages. No setting changes.

= 2.0.5 =
Six new interface languages, a button for focus topic descriptions and fixes to the check rules and the backend. No setting changes.

= 2.0.4 =
A patch release: the Create image page shows the image choice and counts the focus stage. No setting changes.

= 2.0.3 =
A patch release: the empty top bar tab "Work areas" is fixed, and an image diagnosis route for editors is added. No setting changes.

= 2.0.2 =
Navigation: the tab "Ordner" moves into "Quellen & Ordner". Nothing else changes; the person rule for images stays off until you switch it on in the settings with a documented legal review.

= 2.0.1 =
Alert sources count as breaking news from a severity you set per source, and alerts disappear when their `expires` time has passed. Limits per connection are set in the unit of the provider (calls, credits, tokens, USD) with a new page "Costs", the settings tab "Breaking news" edits all trigger lists, the source evaluation groups by domain, events show their position as text, the REST API delivers the source fields, and the repair preview runs per AJAX. The core areas of the backend have a common design for light and dark. The database is updated automatically to version 13 (two columns on `articles`); existing posts and checks stay readable. The new texts are AI translations in every language and can be reviewed by a native speaker.

= 2.0.0 =
Alert sources (CAP 1.2) and GeoRSS positions for earthquake feeds, plus filter hooks for extensions. The database is updated automatically to version 12. Behaviour without new sources and filters is unchanged.

= 1.19.0 =
The page "Source evaluation" with key figures per source (section coverage, countries and owners, ratings over time, images and AI image costs, single-source view with history), a sortable image chain with the focus topic image as a stage, the official confirmation of alert reports in the event list, credit balance and sessions in the OpenHands tab, the sandbox woken before the run, and the Blocksy start page, the single post layout and five header elements as Customizer and header builder choices. The database schema goes to 11 with four new tables; existing posts and checks stay readable. The new texts are AI translations in every language and can be reviewed by a native speaker.

= 1.18.0 =
New start page grid as block and shortcode with filters by section and focus topic, a "Runs" tab, stage 3 with claim type, second check, cache and pending state, stage 5 with editorial feedback and hiding claims, external evidence search with an allowlist and a 1 EUR daily cap, and one event for different spellings of a place. The database schema goes to 9 with two new tables; existing posts and checks stay readable. The person rule for images is off by default. The new texts are AI translations in every language and can be reviewed by a native speaker.

= 1.17.1 =
New options for the event list (picture, subtitle, link, accordion per event) and the focus block (design A, B or C), a taller focus list with subtitle, AI proposals for new focus topics on click, a statistics tab for the source reliability on the test set, and neutral town pictures for missing persons and minors. The new German and other translations of the new texts were made by AI and can be reviewed by a native speaker. No database changes.

= 1.17.0 =
Focus topic list with a shortcode and block, a per-post image check with reasons, and a repair table with Commons images. The image filter no longer blocks police pictures. The new German and other translations of the new texts were made by AI and can be reviewed by a native speaker. No database changes.

= 1.16.0 =
New start page layout and feed with focus topics, a source bar on images from secured sources, and neutral scenes for sensitive image topics. No database changes.

= 1.15.0 =
The image filter is looser: only violence, victims, deaths and minors stay blocked. The preview shows the reason of each image check. The repair block moved to its own "Repair" tab. Stage 3 and 4 may use external evidence search (Yep, Tavily) with a daily limit and price cap. The new German and other translations of the new texts were made by AI and can be reviewed by a native speaker. No database changes.

= 1.14.0 =
Anchors and a status for every claim are added. Existing posts and checks stay readable and unchanged; new checks store status, evidence and check state. No database changes.

= 1.13.0 =
Image rights per source: all sources start as unknown, so no source image is used until you approve a source. Everything new is off until you use it.

= 1.12.0 =
New image source order with switches per step; the old modes stay as presets, so existing settings keep working. Images without a licensed source are no longer used as a default. Everything new is off until you use it.

= 1.11.2 =
Fix for the settings save, nothing else changes.

= 1.11.1 =
Fixes for 1.11.0: empty settings tabs, foreign-language event titles (new repair task, uses a few AI calls within your limit), limit text, import list metadata, connector OAuth hint. Everything new is off until you use it.

= 1.11.0 =
New: ready-made source lists (alert feeds are collected but not published), reset for test systems (off unless test mode is on), Romanian and Bulgarian (machine translated). Everything new is off until you use it. Not tested live yet; the display instance and the translation linkage are untested.

= 1.10.0 =
Tool settings of Anthropic and OpenAI are moved into the new connectors on update; tools stay off without a limit. Direct connections (Yep, Tavily, Apify) are now "replacement". Dutch (nl_NL) and Portuguese (pt_PT) are added (machine translated). Everything new is off until you set it up. Not tested live yet; the display instance is untested.

= 1.9.0 =
Adds database schema 7 (two statistics tables, created on update). The table of rights is now in the tab "Rights & pages". Tools (MCP) need a cost limit. Models are chosen per provider; the old single default is gone. The top banner is replaced by a ticker. New features are off or appear only where you add them. Not tested live yet.

= 1.8.2 =
Titles are no longer cut with "..."; new posts get a full headline as excerpt and lead. Existing posts are not changed. New optional settings: title length and display style (default: as before). New sidebar blocks and widgets appear only where you add them. No database changes.

= 1.8.1 =
Posts without a source or AI image now get a neutral built-in default image (changeable or switchable off in the settings). Existing featured images are not touched. No database changes.

= 1.8.0 =
The rating is stricter: "Confirmed by several outlets" now needs two independent outlets with full text, so some posts will show a weaker rating after their next check. Posts based on teasers only are marked. Nothing is changed in existing posts automatically; duplicate sections and old Markdown headings are repaired with buttons that show a preview first. No database changes.

= 1.7.0 =
The page "AI provider" is now "Connections". Services that cost money only run once a limit is set: your current AI connection gets a one-time limit of 200 calls per day (marked, please review and change it if needed), Yep, Tavily and AI images keep their daily limits. Your old settings stay in the database. New optional services: Apify, fal.ai, tools (MCP); all off until you enter a key.

= 1.6.0 =
Settings are reorganized into tabs; your values are kept. New: sub-sections, rights per section, export/import, French and Hungarian, sources without a feed, cross-language grouping. Adds a column to the articles table automatically. Optional paid services (Yep, Tavily) are off until you enter a key.

= 1.5.1 =
Fixes untranslated titles and old events in the breaking-news banner. Adds a column to the events table automatically; new breaking-news time settings.

= 1.5.0 =
Adds language profiles and a target language for posts. Existing sources keep German as their language; set the language of English or French feeds in the source. No database changes.

= 1.4.0 =
Adds post length levels, paywall grades and featured images. AI images are only made with an OpenAI key and are limited per day (default 5; set 0 to turn off). Database table gets one new column automatically.

= 1.3.0 =
Adds source folders, filter rules and article text hints. No changes to existing sources.

= 1.1.0 =
Adds ClaimReview markup to event posts. Older posts get it on their first view.

= 1.0.0 =
First stable release.
