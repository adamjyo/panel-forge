=== Panel Forge – AI Comic Book Creator ===
Requires at least: 6.3
Requires PHP: 7.4
Stable tag: 0.5.0
License: GPLv2 or later

Keep a comic series bible, let Claude write consistent page scripts and image prompts, draw pages with Google's Nano Banana image models using your reference art, review and redraw pages, and assemble the issue into a PDF.

== Setup ==

1. Plugins → Add New → Upload Plugin → choose panel-forge.zip → Activate.
2. Go to yoursite.com/forge (log in if asked) → Settings:
   * Anthropic API key (console.anthropic.com → API keys).
   * Google Gemini API key (aistudio.google.com → Get API key; image models need billing turned on).
   * Click "Test connections".
3. Open yoursite.com/forge (the address can be changed in Settings) → "Add The Otternauts (sample bible)" to start from the Otternauts bible and prompt kit, or "New series" for a blank one.

Keys are stored in the WordPress database (wp_options, not autoloaded), used only on the server, and never sent back to the browser.

== The studio page ==

Everything happens on one standalone page of your site, yoursite.com/forge (any capitalisation works, e.g. /Forge). It doesn't use your theme and isn't listed in menus or search engines. Visitors who aren't logged in see the Forge login screen. The header has a menu to jump to any issue or start a new one. Images can be uploaded straight from the page or picked from the Media Library. The old wp-admin menu entry now just opens the page, and [panel_forge] in any post shows a link to it.

== People ==

People (Managers and Owners) adds logins without sending any email, like the SongPress members tool. Enter a first and last name (the username becomes first.last, e.g. corey.page), pick a class, and either set a password yourself or leave it to them. You get an invitation text to copy and send any way you like: with a password, or with a set-password link that works once, for 7 days. Classes: Owner (everything, including Settings; site Administrators are always Owners), Manager (studio and people), Creator (studio). New logins are WordPress Subscribers, so they can't reach wp-admin.

== Workflow ==

Bible screen (series)
* Art style, and every character, ship and creature, has the same layout: a preview on the left with "Generate preview" (Nano Banana draws a model sheet, or a sample panel for the style), and on the right an Idea box, "Load sketch", "Make into prompt" (Claude writes the locked prompt block from your idea and sketch) and the Prompt box. "Use as reference" adds a good preview to the reference art sent with every page.
* Add, rename and remove characters, ships and creatures right on the page (the list at the top jumps to each one).
* Every entry has a permanent 🔒 code. Pages tag entries by code, so nothing is left behind. When you rename an entry or change its short names (e.g. "Chowder"), saving replaces the old name everywhere in the series: the bible, prompt blocks, plotting notes, stories, page ideas, page prompts and session starters.
* "Bring from another series" (and the New series screen) copies characters from another series with their prompt, short names, sketch, previews and reference art. Copies get their own code, so editing one series never changes another.
* Prompt blocks are pasted word for word into every image prompt, which is what keeps characters on model.
* "Ask Claude to update the bible" proposes changes to the whole bible and kit; nothing changes until you click "Use this".

Issue screen
1. Plotting: type your ideas, then "Write the full story with Claude". Claude writes the story and puts an idea for every page into that page's Idea box (pages with art keep theirs).
2. How this issue is drawn: by default the Issue 1 method. Every page sends the session starter prompt (style, every character, lettering, never-list), then the page prompt. New issues copy the starter from the series' last issue.
3. Each page has a heading, the art preview on the left with "Generate" and "Upload art", and on the right the Idea box, "Load sketch", "Make into prompt" and the Prompt box. A sketch guides Claude and is sent to Nano Banana as the layout. "Make all prompts with Claude" does every page at once.
4. "Full prompt sent to Nano Banana" shows exactly what was sent for the art shown, or what Generate will send now.
5. "Review with Claude" checks the art against the bible, the prompt and the reference art, and reads every balloon. "Apply suggested fix" asks Nano Banana for a targeted edit.
6. Every drawing or upload is kept as a version; click a thumbnail to swap it back. All art is saved in the Media Library, attached to its issue. "Add art from files" matches files named cover, page-01, page-02… to pages.
7. "Build PDF" assembles the pages in order into a PDF in the Media Library.

The Otternauts sample adds the bible and Issue 1, The Fish Head Nebula: the session starter, the cover and pages 0 to 22 with their prompts, the finished art from the Gemini app, and the notes on how it was made. For an Otternauts series you already have, use "Add Issue 1" on the Studio home.

Lettering modes
* Drawn into the art: Nano Banana letters the dialogue. Fast, but image models sometimes misspell; review catches it.
* Empty balloons / No balloons: letter the pages yourself afterwards.

== Models ==

* Claude: claude-opus-5-5 by default, adaptive thinking, structured JSON output, refusal fallback on by default. Change the model id or effort in Settings.
* Images: gemini-3-pro-image (Nano Banana Pro) by default; gemini-nano-banana-2.1 is faster and cheaper. Uses Google's Interactions API (v1beta/interactions); a generateContent fallback is in Settings.

== Costs ==

Every Claude request sends the series bible and prompt kit as a cached block (prompt caching). Calls on the same series within 5 minutes of each other, such as "Make into prompt" page after page or reviewing a run of pages, read the bible at a tenth of the normal input price.

Every Claude call and every image is billed to your own API accounts. A 22-page issue is roughly 23 image generations plus any redraws and edits, and one Claude call per write, rewrite or review.

== Hosting notes ==

* Drawing a page can take 30 to 120 seconds, and writing a full 22-page issue a few minutes. The plugin raises PHP's time limit and keeps working if the browser connection drops. If your host cuts long requests (a 504 or timeout), the studio shows a notice and refreshes after a minute to pick up the result.
* PDF building needs GD or Imagick (standard on most hosts) to convert PNG pages to JPEG.
* Images go to the Media Library and are tagged with the _pf_generated meta key.

== Updates ==

Panel Forge updates itself from the GitHub releases of adamjyo/panel-forge. The repository is public, so no token is needed: leave "Install new releases automatically" ticked. WordPress checks twice a day; "Check for updates now" checks right away.

== Data ==

Series and issues are private custom post types (pf_series, pf_issue) with their data in post meta. Deleting a series or issue moves it to the trash; images stay in the Media Library.
