=== Panel Forge – AI Comic Book Creator ===
Requires at least: 6.3
Requires PHP: 7.4
Stable tag: 0.3.0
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

Everything happens on one standalone page of your site, yoursite.com/forge (any capitalisation works, e.g. /Forge). It doesn't use your theme and isn't listed in menus or search engines. Visitors who aren't logged in are sent to the login screen; Authors and Editors can use the studio, and only Administrators see Settings. Images can be uploaded straight from the page or picked from the Media Library. The old wp-admin menu entry now just opens the page, and [panel_forge] in any post shows a link to it.

== Workflow ==

Series screen (bible and characters)
* Series bible: the full markdown bible. Claude reads all of it for every script, rewrite and review.
* Prompt kit: the Style block, optional scene blocks (e.g. Spacewalk), Scene template, Avoid block, and one locked prompt block per character. These are pasted word for word into every image prompt, which is what keeps characters on model.
* Reference art: add approved model sheets per character (the first image is the main reference) and one or two style references. "Draw model sheet" makes one with Nano Banana from the character's block; keep the good ones.
* "Ask Claude to update the bible": describe a change ("add a squid smuggler villain with a prompt block"). Claude proposes an updated bible and kit; nothing changes until you click "Use this". Pasted a new bible? Ask "Extract the prompt kit from this bible".

Issue screen
1. Write a synopsis (keep any lines or scenes you want verbatim), choose page count, page shape (2:3 default), resolution and lettering mode, then "Write the issue with Claude". Claude writes a cover plus every page as panel-by-panel scripts with dialogue, and tags which kit characters and scene blocks each page uses.
2. Read and edit any page. "Full image prompt and references" shows exactly what will be sent to Nano Banana.
3. "Draw" (or "Draw pages without art" for all). Each page is sent with its characters' reference sheets, the style references and, optionally, the previous page for continuity.
4. "Review with Claude" checks the art against the bible, the script and the reference sheets, reads every balloon for garbled text, and suggests a verdict. "Apply suggested fix" asks Nano Banana for a targeted edit of that image.
5. Every drawing is kept as a version under the page; click a thumbnail to swap it back in. Tick "Approved for the book".
6. "Build PDF" assembles the cover and pages in order (optionally approved pages only) into a PDF in the Media Library.

Lettering modes
* Drawn into the art: Nano Banana letters the dialogue. Fast, but image models sometimes misspell; review catches it.
* Empty balloons / No balloons: letter the pages yourself afterwards.

== Models ==

* Claude: claude-opus-5-5 by default, adaptive thinking, structured JSON output, refusal fallback on by default. Change the model id or effort in Settings.
* Images: gemini-3-pro-image (Nano Banana Pro) by default; gemini-nano-banana-2.1 is faster and cheaper. Uses Google's Interactions API (v1beta/interactions); a generateContent fallback is in Settings.

== Costs ==

Every Claude call and every image is billed to your own API accounts. A 22-page issue is roughly 23 image generations plus any redraws and edits, and one Claude call per write, rewrite or review.

== Hosting notes ==

* Drawing a page can take 30 to 120 seconds, and writing a full 22-page issue a few minutes. The plugin raises PHP's time limit and keeps working if the browser connection drops. If your host cuts long requests (a 504 or timeout), the studio shows a notice and refreshes after a minute to pick up the result.
* PDF building needs GD or Imagick (standard on most hosts) to convert PNG pages to JPEG.
* Images go to the Media Library and are tagged with the _pf_generated meta key.

== Updates ==

Panel Forge updates itself from the GitHub releases of adamjyo/panel-forge. In Settings, paste a GitHub fine-grained token that has read-only Contents access to that repository (the repository is private), and leave "Install new releases automatically" ticked. WordPress checks twice a day; "Check for updates now" checks right away.

== Data ==

Series and issues are private custom post types (pf_series, pf_issue) with their data in post meta. Deleting a series or issue moves it to the trash; images stay in the Media Library.
